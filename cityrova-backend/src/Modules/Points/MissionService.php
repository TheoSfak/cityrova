<?php

declare(strict_types=1);

namespace Cityrova\Modules\Points;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\Explore\ExploreService;
use Cityrova\Modules\Notification\NotificationService;
use Cityrova\Modules\Walk\Geo;

/**
 * Mission of the day ("🎲 Δώσε μου αποστολή"): before (or during) a walk the person asks for one small mission,
 * drawn at random from the pool below. Every mission is measured from what a walk already records, so nothing
 * new is collected. One mission per person and local day (their city's zone), with one re-draw.
 *
 *  - The first validated walk that finishes after the draw, on the same day, and meets the mission completes it.
 *  - A completed mission pays 'mission' points once and sends a notification.
 *  - The app holds the missions' texts; the server knows only the codes.
 */
final class MissionService
{
    /** code => what a walk must do. */
    public const POOL = ['km2', 'min30', 'streets', 'place', 'moment', 'loop', 'far'];
    public const REROLLS = 1;
    public const KM2_M = 2000;
    public const MIN30_S = 1800;
    public const LOOP_M = 150;       // a round walk ends this close to where it began
    public const LOOP_MIN_M = 800;   // and is at least this long
    public const FAR_M = 1000;       // the farthest point, as the crow flies from the start

    public static function today(int $userId): array
    {
        return self::toApi(self::row($userId, self::day($userId)));
    }

    /** Draws today's mission, or returns the one already drawn. */
    public static function draw(int $userId): array
    {
        $day = self::day($userId);
        if (!self::row($userId, $day)) {
            $yesterday = (string) Database::fetchValue(
                'SELECT code FROM user_missions WHERE user_id = :u AND local_day < :d ORDER BY local_day DESC LIMIT 1',
                ['u' => $userId, 'd' => $day]
            );
            Database::execute(
                'INSERT IGNORE INTO user_missions (user_id, local_day, code, drawn_at) VALUES (:u, :d, :c, UTC_TIMESTAMP())',
                ['u' => $userId, 'd' => $day, 'c' => self::pick([$yesterday])]
            );
        }
        return self::today($userId);
    }

    /** A different mission for today, once, while today's is not done. */
    public static function reroll(int $userId): array
    {
        $day = self::day($userId);
        $row = self::row($userId, $day);
        if (!$row) {
            return self::draw($userId);
        }
        if ($row['completed_at'] !== null) {
            throw new HttpException(409, 'MISSION_DONE', __('missions.done'));
        }
        if ((int) $row['rerolls'] >= self::REROLLS) {
            throw new HttpException(409, 'MISSION_NO_REROLL', __('missions.no_reroll'));
        }
        Database::execute(
            'UPDATE user_missions SET code = :c, rerolls = rerolls + 1, drawn_at = UTC_TIMESTAMP()
             WHERE user_id = :u AND local_day = :d AND completed_at IS NULL',
            ['c' => self::pick([(string) $row['code']]), 'u' => $userId, 'd' => $day]
        );
        return self::today($userId);
    }

    /** After a walk was processed (with its fog and place cards): does it complete today's mission? */
    public static function walkProcessed(int $sessionId): bool
    {
        $s = Database::fetch(
            "SELECT id, user_id, distance_meters, active_duration_seconds, finished_at FROM walking_sessions
             WHERE id = :id AND status = 'completed' AND validation_status = 'valid'",
            ['id' => $sessionId]
        );
        if (!$s || $s['finished_at'] === null) {
            return false;
        }
        $userId = (int) $s['user_id'];
        $day = (new \DateTimeImmutable((string) $s['finished_at'], new \DateTimeZone('UTC')))
            ->setTimezone(CityService::zoneOfUser($userId))->format('Y-m-d');
        $m = self::row($userId, $day);
        if (!$m || $m['completed_at'] !== null || (string) $s['finished_at'] < (string) $m['drawn_at']) {
            return false;
        }
        if (!self::meets((string) $m['code'], $s)) {
            return false;
        }
        $won = Database::execute(
            'UPDATE user_missions SET completed_at = UTC_TIMESTAMP(), session_id = :s
             WHERE user_id = :u AND local_day = :d AND completed_at IS NULL',
            ['s' => $sessionId, 'u' => $userId, 'd' => $day]
        ) > 0;
        if ($won) {
            PointsService::award($userId, 'mission', 'walk_session', $sessionId, 'day:' . $day);
            NotificationService::notify($userId, 'mission_done', null, ['code' => (string) $m['code'], 'session_id' => $sessionId]);
        }
        return $won;
    }

    public static function meets(string $code, array $s): bool
    {
        $id = (int) $s['id'];
        return match ($code) {
            'km2' => (int) $s['distance_meters'] >= self::KM2_M,
            'min30' => (int) $s['active_duration_seconds'] >= self::MIN30_S,
            'streets' => ExploreService::walkNewCells($id, (int) $s['user_id']) >= ExploreService::NEW_CELLS_FOR_POINTS,
            'place' => Database::fetchValue('SELECT 1 FROM user_place_cards WHERE session_id = :s LIMIT 1', ['s' => $id]) !== null,
            'moment' => Database::fetchValue('SELECT 1 FROM walk_moments WHERE session_id = :s LIMIT 1', ['s' => $id]) !== null,
            'loop' => (int) $s['distance_meters'] >= self::LOOP_MIN_M && ($e = self::ends($id)) !== null
                && Geo::distance($e[0][0], $e[0][1], $e[1][0], $e[1][1]) <= self::LOOP_M,
            'far' => self::farthest($id) >= self::FAR_M,
            default => false,
        };
    }

    public static function export(int $userId): array
    {
        return Database::fetchAll('SELECT local_day, code, completed_at FROM user_missions WHERE user_id = :u ORDER BY local_day', ['u' => $userId]);
    }

    public static function purgeUser(int $userId): void
    {
        Database::execute('DELETE FROM user_missions WHERE user_id = :u', ['u' => $userId]);
    }

    // ------------------------------------------------------------------ helpers

    private static function day(int $userId): string
    {
        return (new \DateTimeImmutable('now', CityService::zoneOfUser($userId)))->format('Y-m-d');
    }

    private static function row(int $userId, string $day): ?array
    {
        return Database::fetch('SELECT * FROM user_missions WHERE user_id = :u AND local_day = :d', ['u' => $userId, 'd' => $day]);
    }

    /** @param list<string> $avoid */
    private static function pick(array $avoid): string
    {
        $pool = array_values(array_diff(self::POOL, $avoid)) ?: self::POOL;
        return $pool[random_int(0, count($pool) - 1)];
    }

    /** @return list<array{0:float,1:float}> the walk's accepted fixes in order */
    private static function fixes(int $sessionId): array
    {
        return array_map(static fn (array $r): array => [(float) $r['latitude'], (float) $r['longitude']], Database::fetchAll(
            'SELECT latitude, longitude FROM walking_points WHERE session_id = :s AND is_accepted = 1 ORDER BY segment_number, sequence_number',
            ['s' => $sessionId]
        ));
    }

    /** @return ?array{0:array,1:array} the first and last accepted fix */
    private static function ends(int $sessionId): ?array
    {
        $f = self::fixes($sessionId);
        return count($f) >= 2 ? [$f[0], $f[count($f) - 1]] : null;
    }

    private static function farthest(int $sessionId): float
    {
        $f = self::fixes($sessionId);
        $max = 0.0;
        foreach ($f as $p) {
            $max = max($max, Geo::distance($f[0][0], $f[0][1], $p[0], $p[1]));
        }
        return $max;
    }

    private static function toApi(?array $row): array
    {
        if (!$row) {
            return ['mission' => null, 'points' => PointsService::RULES['mission'][0]];
        }
        return [
            'mission' => [
                'code' => (string) $row['code'],
                'day' => (string) $row['local_day'],
                'done' => $row['completed_at'] !== null,
                'completed_at' => $row['completed_at'] !== null ? gmdate('c', strtotime($row['completed_at'] . ' UTC')) : null,
                'session_id' => $row['session_id'] !== null ? (int) $row['session_id'] : null,
                'rerolls_left' => max(0, self::REROLLS - (int) $row['rerolls']),
            ],
            'points' => PointsService::RULES['mission'][0],
        ];
    }
}
