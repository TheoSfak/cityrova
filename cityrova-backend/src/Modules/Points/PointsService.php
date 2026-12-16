<?php

declare(strict_types=1);

namespace Cityrova\Modules\Points;

use Cityrova\Core\Database;
use Cityrova\Modules\City\CityService;
use Cityrova\Support\Cursor;

/**
 * Points (spec §4.8): supportive gamification, never a competition. Points are shown only to
 * their owner and are earned by walking, not by posting or reacting.
 *
 * The ledger is append-only: this class only inserts. Every event is written once (a unique
 * idempotency key per person and event), with the points actually credited after that kind's
 * daily cap (Athens calendar day). A capped event is still written, with 0 points, so it counts
 * for achievements and cannot be credited later. Points already earned are kept when a walk is
 * deleted later; nothing is ever taken back.
 *
 *  - walk_completed:  a validated walk, 10 + 2 per full km, at most 40 a walk; 80 a day.
 *  - co_walk:         a validated walk with a buddy who confirmed the tag: the walker and each buddy, once per walk; 10, 20 a day.
 *  - group_walk:      a group walk the person was going to and recorded a validated walk during; 20, 40 a day.
 *  - group_walk_host: the organizer, once per walk, when at least one other person earned group_walk; 15, 30 a day.
 *  - challenge_completed: a challenge reached; 25, 50 a day.
 *  - tour_completed:  every stop of a walking tour reached, once per tour; 30, 60 a day.
 *  - tour_quiz:       a stop's question answered right, once per stop; 5, 40 a day.
 *  - squad_week:      a squad met its weekly goal and the person walked that week, once per squad and week; 15, 30 a day.
 *  - walk_together:   a buddy's walk stayed within 50 m for 10+ minutes of this one, once per pair of walks; 15, 30 a day.
 *  - bingo_line:      a full line on the week's bingo card, once per line; 10, 80 a day (all eight lines).
 *  - bingo_card:      the whole bingo card, once a week; 50, 50 a day.
 *  - explore_new:     a walk that cleared at least 25 cells of fog the person had never walked; 5, 20 a day.
 *  - turf_month:      a neighbourhood held when its month ended, once per neighbourhood and month; 20, 100 a day.
 *  - place_card:      a place card unlocked by a walk, once per place; 3, 30 a day.
 *  - place_card_rare: a rare place card (one with a Wikipedia article) unlocked by a walk, once per place; 10, 50 a day.
 *  - mission:         the mission of the day, done by a walk (MissionService); 15, 15 a day.
 *  - chest:           a treasure chest opened on a walk (RewardService); 5–15 each, 40 a day.
 */
final class PointsService
{
    /** reason => [points, daily cap]. walk_completed's points depend on the distance. */
    public const RULES = [
        'walk_completed' => [null, 80],
        'co_walk' => [10, 20],
        'group_walk' => [20, 40],
        'group_walk_host' => [15, 30],
        'challenge_completed' => [25, 50],
        'tour_completed' => [30, 60],
        'tour_quiz' => [5, 40],
        'squad_week' => [15, 30],
        'walk_together' => [15, 30],
        'bingo_line' => [10, 80],
        'bingo_card' => [50, 50],
        'explore_new' => [5, 20],
        'turf_month' => [20, 100],
        'place_card' => [3, 30],
        'place_card_rare' => [10, 50],
        'mission' => [15, 15],
        'chest' => [10, 40],
    ];

    /** A group walk counts when the person's walk overlaps its planned time, with this much leeway (minutes). */
    public const GROUP_WALK_SLACK_MINUTES = 30;

    public static function walkPoints(int $metres): int
    {
        return min(40, 10 + 2 * intdiv(max(0, $metres), 1000));
    }

    /**
     * Writes one ledger row for an event, once. Returns the points credited (0 when capped), or
     * null when this event was already written. Serialized per person, so caps hold under concurrency.
     */
    public static function award(int $userId, string $reason, string $sourceType, ?int $sourceId, string $eventKey, ?int $points = null): ?int
    {
        [$base, $cap] = self::RULES[$reason] ?? throw new \InvalidArgumentException("Unknown reason {$reason}");
        $points ??= (int) $base;
        $key = $reason . ':' . $userId . ':' . $eventKey;
        $day = (new \DateTimeImmutable('now', CityService::zoneOfUser($userId)))->format('Y-m-d'); // the person's own day
        return Database::transaction(static function () use ($userId, $reason, $sourceType, $sourceId, $key, $points, $cap, $day): ?int {
            // Lock the person's row: two awards at once cannot both see room under the cap.
            if (Database::fetchValue("SELECT id FROM users WHERE id = :u AND status = 'active' FOR UPDATE", ['u' => $userId]) === null) {
                return null;
            }
            if (Database::fetchValue('SELECT 1 FROM points_ledger WHERE idempotency_key = :k', ['k' => $key]) !== null) {
                return null;
            }
            $today = (int) Database::fetchValue(
                'SELECT COALESCE(SUM(points_delta), 0) FROM points_ledger WHERE user_id = :u AND reason_code = :r AND local_day = :d',
                ['u' => $userId, 'r' => $reason, 'd' => $day]
            );
            $credited = max(0, min($points, $cap - $today));
            Database::insert(
                'INSERT INTO points_ledger (user_id, source_type, source_id, points_delta, reason_code, idempotency_key, local_day, created_at)
                 VALUES (:u, :st, :si, :p, :r, :k, :d, UTC_TIMESTAMP())',
                ['u' => $userId, 'st' => $sourceType, 'si' => $sourceId, 'p' => $credited, 'r' => $reason, 'k' => $key, 'd' => $day]
            );
            return $credited;
        });
    }

    // ------------------------------------------------------------------ hooks

    /** After the GPS worker finished a walk: the walk, its confirmed buddies, and group walks it was part of. */
    public static function walkProcessed(int $sessionId): void
    {
        $s = self::validWalk($sessionId);
        if ($s === null) {
            return;
        }
        $ownerId = (int) $s['user_id'];
        self::award($ownerId, 'walk_completed', 'walk_session', $sessionId, (string) $sessionId, self::walkPoints((int) $s['distance_meters']));
        $touched = [$ownerId];
        foreach (Database::fetchAll(
            "SELECT companion_user_id FROM walk_session_companions WHERE session_id = :s AND status = 'accepted'",
            ['s' => $sessionId]
        ) as $c) {
            $touched = array_merge($touched, self::coWalk($s, (int) $c['companion_user_id']));
        }
        foreach (Database::fetchAll(
            "SELECT e.id FROM walk_event_participants p JOIN walk_events e ON e.id = p.event_id
             WHERE p.user_id = :u AND p.status = 'going' AND e.status = 'completed'
               AND e.starts_at <= :f + INTERVAL :m1 MINUTE AND e.ends_at >= :st - INTERVAL :m2 MINUTE",
            ['u' => $ownerId, 'f' => $s['finished_at'], 'st' => $s['started_at'], 'm1' => self::GROUP_WALK_SLACK_MINUTES, 'm2' => self::GROUP_WALK_SLACK_MINUTES]
        ) as $e) {
            $touched = array_merge($touched, self::groupWalk((int) $e['id'], $ownerId));
        }
        AchievementService::checkMany($touched);
    }

    /** A buddy confirmed a co-walk tag. Counts once the walk is processed and valid. */
    public static function coWalkAccepted(int $sessionId, int $companionId): void
    {
        $s = self::validWalk($sessionId);
        if ($s !== null) {
            AchievementService::checkMany(self::coWalk($s, $companionId));
        }
    }

    /** A group walk ended: everyone going who recorded a valid walk during it (walks processed later count through walkProcessed). */
    public static function groupWalkCompleted(int $eventId): void
    {
        $e = Database::fetch("SELECT * FROM walk_events WHERE id = :id AND status = 'completed'", ['id' => $eventId]);
        if (!$e) {
            return;
        }
        $touched = [];
        foreach (Database::fetchAll(
            "SELECT DISTINCT p.user_id FROM walk_event_participants p
             JOIN walking_sessions s ON s.user_id = p.user_id AND s.status = 'completed' AND s.validation_status = 'valid'
             WHERE p.event_id = :e AND p.status = 'going'
               AND s.started_at <= :ends + INTERVAL :m1 MINUTE AND s.finished_at >= :starts - INTERVAL :m2 MINUTE",
            ['e' => $eventId, 'ends' => $e['ends_at'], 'starts' => $e['starts_at'], 'm1' => self::GROUP_WALK_SLACK_MINUTES, 'm2' => self::GROUP_WALK_SLACK_MINUTES]
        ) as $p) {
            $touched = array_merge($touched, self::groupWalk($eventId, (int) $p['user_id']));
        }
        AchievementService::checkMany($touched);
    }

    public static function challengeCompleted(int $challengeId, int $userId): void
    {
        self::award($userId, 'challenge_completed', 'challenge', $challengeId, (string) $challengeId);
        AchievementService::check($userId);
    }

    // ------------------------------------------------------------------ reads

    /** GET /points: the owner's total, today's points and history, newest first. */
    public static function summary(int $userId, mixed $cursor, mixed $limit): array
    {
        $limit = Cursor::limit($limit, 30, 100);
        $rows = Database::fetchAll(
            'SELECT id, reason_code, source_type, source_id, points_delta, created_at FROM points_ledger
             WHERE user_id = :u AND id < :c ORDER BY id DESC LIMIT ' . ($limit + 1),
            ['u' => $userId, 'c' => Cursor::decode($cursor)]
        );
        [$rows, $next] = Cursor::page($rows, $limit);
        $day = (new \DateTimeImmutable('now', CityService::zoneOfUser($userId)))->format('Y-m-d'); // the person's own day
        return [
            'total' => self::total($userId),
            'today' => (int) Database::fetchValue(
                'SELECT COALESCE(SUM(points_delta), 0) FROM points_ledger WHERE user_id = :u AND local_day = :d',
                ['u' => $userId, 'd' => $day]
            ),
            'items' => array_map(static fn (array $r): array => [
                'id' => (int) $r['id'],
                'reason' => $r['reason_code'],
                'points' => (int) $r['points_delta'],
                'source_type' => $r['source_type'],
                'source_id' => $r['source_id'] !== null ? (int) $r['source_id'] : null,
                'created_at' => iso8601($r['created_at']),
            ], $rows),
            'next_cursor' => $next,
        ];
    }

    /** Google Local Guides-style Walker XP levels (1 to 10). */
    public const LEVELS = [
        1 => 0,
        2 => 30,
        3 => 100,
        4 => 250,
        5 => 500,
        6 => 1000,
        7 => 2000,
        8 => 3500,
        9 => 6000,
        10 => 10000,
    ];

    /** @return array{level:int, floor_xp:int, next_xp:?int, pct:int} */
    public static function levelFromXp(int $xp): array
    {
        $xp = max(0, $xp);
        $level = 1;
        foreach (self::LEVELS as $lvl => $threshold) {
            if ($xp >= $threshold) {
                $level = $lvl;
            }
        }
        $floor = self::LEVELS[$level];
        $next = self::LEVELS[$level + 1] ?? null;
        $pct = $next === null ? 100 : (int) min(100, max(0, round((($xp - $floor) / max(1, $next - $floor)) * 100)));
        return ['level' => $level, 'floor_xp' => $floor, 'next_xp' => $next, 'pct' => $pct];
    }

    /** @return array{level:int, floor_xp:int, next_xp:?int, pct:int, xp:int} */
    public static function levelSummary(int $userId): array
    {
        $xp = self::total($userId);
        return self::levelFromXp($xp) + ['xp' => $xp];
    }

    /**
     * Batch XP level lookup for public profile cards (does not expose raw point totals).
     * @param list<int> $userIds
     * @return array<int, int>
     */
    public static function levelsForUsers(array $userIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        if (!$ids) {
            return [];
        }
        [$in, $params] = Database::in($ids, 'lv');
        $rows = Database::fetchAll(
            "SELECT user_id, COALESCE(SUM(points_delta), 0) AS xp FROM points_ledger WHERE user_id IN ({$in}) GROUP BY user_id",
            $params
        );
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = 1;
        }
        foreach ($rows as $r) {
            $out[(int) $r['user_id']] = self::levelFromXp((int) $r['xp'])['level'];
        }
        return $out;
    }

    public static function total(int $userId): int
    {
        return (int) Database::fetchValue('SELECT COALESCE(SUM(points_delta), 0) FROM points_ledger WHERE user_id = :u', ['u' => $userId]);
    }

    /** How many times each reason was earned (capped ones included): achievements use these. */
    public static function counts(int $userId): array
    {
        $out = [];
        foreach (Database::fetchAll('SELECT reason_code, COUNT(*) AS n FROM points_ledger WHERE user_id = :u GROUP BY reason_code', ['u' => $userId]) as $r) {
            $out[$r['reason_code']] = (int) $r['n'];
        }
        return $out;
    }

    public static function export(int $userId): array
    {
        return array_map(static fn (array $r): array => [
            'reason' => $r['reason_code'],
            'points' => (int) $r['points_delta'],
            'source_type' => $r['source_type'],
            'source_id' => $r['source_id'] !== null ? (int) $r['source_id'] : null,
            'created_at' => iso8601($r['created_at']),
        ], Database::fetchAll('SELECT * FROM points_ledger WHERE user_id = :u ORDER BY id', ['u' => $userId]));
    }

    /** Account deletion (GDPR erasure): the one time ledger rows are removed. */
    public static function purgeUser(int $userId): void
    {
        Database::execute('DELETE FROM points_ledger WHERE user_id = :u', ['u' => $userId]);
        Database::execute('DELETE FROM user_achievements WHERE user_id = :u', ['u' => $userId]);
    }

    // ------------------------------------------------------------------ helpers

    private static function validWalk(int $sessionId): ?array
    {
        return Database::fetch(
            "SELECT id, user_id, distance_meters, started_at, finished_at FROM walking_sessions
             WHERE id = :id AND status = 'completed' AND validation_status = 'valid'",
            ['id' => $sessionId]
        );
    }

    /** @return list<int> the people credited */
    private static function coWalk(array $session, int $companionId): array
    {
        $sessionId = (int) $session['id'];
        $ownerId = (int) $session['user_id'];
        $done = [];
        foreach ([$ownerId, $companionId] as $userId) {
            // Once per walk for each person, however many buddies were tagged.
            if (self::award($userId, 'co_walk', 'walk_session', $sessionId, (string) $sessionId) !== null) {
                $done[] = $userId;
            }
        }
        return $done;
    }

    /** @return list<int> */
    private static function groupWalk(int $eventId, int $userId): array
    {
        $done = [];
        if (self::award($userId, 'group_walk', 'walk_event', $eventId, (string) $eventId) !== null) {
            $done[] = $userId;
        }
        $organizerId = (int) Database::fetchValue('SELECT organizer_user_id FROM walk_events WHERE id = :id', ['id' => $eventId]);
        if ($organizerId && $organizerId !== $userId
            && self::award($organizerId, 'group_walk_host', 'walk_event', $eventId, (string) $eventId) !== null) {
            $done[] = $organizerId;
        }
        return $done;
    }
}
