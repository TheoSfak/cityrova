<?php

declare(strict_types=1);

namespace Cityrova\Modules\Walk;

use Cityrova\Core\Database;
use Cityrova\Modules\Notification\NotificationService;
use Cityrova\Modules\Points\AchievementService;
use Cityrova\Modules\Points\PointsService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Social\UserCards;

/**
 * Walk together, earn more: no tagging, nothing to confirm. When a walk is processed, every Walking
 * Buddy's own walk that overlapped it in time is checked, point by point, for a stretch of at least
 * MIN_TOGETHER_S where the two tracks never drifted more than PROXIMITY_M apart. Found once, it is a
 * walk_together_bonuses row the two of them share: a bonus for both, and a private "X & you, N km
 * together" card neither buddy's feed, post or profile ever shows to anyone else.
 */
final class TogetherService
{
    /** How close two tracks must stay to count as together. */
    public const PROXIMITY_M = 50.0;
    /** How long, continuously, for it to be "together" rather than a passing crossing. */
    public const MIN_TOGETHER_S = 600;
    /** Two fixes more than this apart in time are never compared (a gap in one phone's samples). */
    public const MAX_TIME_GAP_S = 90;

    /** Worker hook, right after a walk is processed: checks it against every buddy's overlapping walk. */
    public static function detect(int $sessionId): void
    {
        $session = WalkSessionService::find($sessionId);
        if (!$session || $session['status'] !== 'completed' || $session['validation_status'] !== 'valid') {
            return;
        }
        $ownerId = (int) $session['user_id'];
        $others = Database::fetchAll(
            "SELECT s2.* FROM walking_sessions s2
             JOIN user_follows f1 ON f1.follower_user_id = :o1 AND f1.followed_user_id = s2.user_id AND f1.status = 'accepted'
             JOIN user_follows f2 ON f2.follower_user_id = s2.user_id AND f2.followed_user_id = :o2 AND f2.status = 'accepted'
             WHERE s2.user_id <> :o3 AND s2.status = 'completed' AND s2.validation_status = 'valid'
               AND s2.started_at < :end AND s2.finished_at > :start
               AND NOT EXISTS (
                   SELECT 1 FROM walk_together_bonuses b
                   WHERE (b.session_a_id = :s1 AND b.session_b_id = s2.id) OR (b.session_a_id = s2.id AND b.session_b_id = :s2v)
               )",
            [
                'o1' => $ownerId, 'o2' => $ownerId, 'o3' => $ownerId,
                'start' => $session['started_at'], 'end' => $session['finished_at'],
                's1' => $sessionId, 's2v' => $sessionId,
            ]
        );
        foreach ($others as $other) {
            $buddyId = (int) $other['user_id'];
            if (GraphService::blockedEither($ownerId, $buddyId)) {
                continue;
            }
            self::checkPair($session, $other);
        }
    }

    /** The two sessions' accepted points, matched for a stretch of at least MIN_TOGETHER_S within PROXIMITY_M. */
    private static function checkPair(array $sessionA, array $sessionB): void
    {
        $pointsA = self::points((int) $sessionA['id']);
        $pointsB = self::points((int) $sessionB['id']);
        $window = self::matchWindow($pointsA, $pointsB);
        if ($window === null) {
            return;
        }
        [$userA, $userB] = [(int) $sessionA['user_id'], (int) $sessionB['user_id']];
        [$lowUser, $lowSession, $highUser, $highSession] = $userA < $userB
            ? [$userA, (int) $sessionA['id'], $userB, (int) $sessionB['id']]
            : [$userB, (int) $sessionB['id'], $userA, (int) $sessionA['id']];
        $bonusId = Database::transaction(static function () use ($lowUser, $lowSession, $highUser, $highSession, $window): ?int {
            $inserted = Database::execute(
                'INSERT IGNORE INTO walk_together_bonuses
                    (user_a_id, user_b_id, session_a_id, session_b_id, together_meters, together_seconds, window_start, window_end, created_at)
                 VALUES (:ua, :ub, :sa, :sb, :m, :s, :ws, :we, UTC_TIMESTAMP())',
                [
                    'ua' => $lowUser, 'ub' => $highUser, 'sa' => $lowSession, 'sb' => $highSession,
                    'm' => $window['meters'], 's' => $window['seconds'],
                    'ws' => gmdate('Y-m-d H:i:s', $window['start']), 'we' => gmdate('Y-m-d H:i:s', $window['end']),
                ]
            );
            if ($inserted === 0) {
                return null;
            }
            return (int) Database::fetchValue(
                'SELECT id FROM walk_together_bonuses WHERE session_a_id = :sa AND session_b_id = :sb',
                ['sa' => $lowSession, 'sb' => $highSession]
            );
        });
        if ($bonusId === null) {
            return;
        }
        $credited = [];
        foreach ([$lowUser, $highUser] as $userId) {
            if (PointsService::award($userId, 'walk_together', 'walk_together_bonus', $bonusId, (string) $bonusId) !== null) {
                $credited[] = $userId;
            }
        }
        NotificationService::notify($lowUser, 'walk_together', $highUser, ['bonus_id' => $bonusId, 'session_id' => $lowSession]);
        NotificationService::notify($highUser, 'walk_together', $lowUser, ['bonus_id' => $bonusId, 'session_id' => $highSession]);
        AchievementService::checkMany($credited);
    }

    /** @return list<array{ts:int,lat:float,lng:float}> accepted points of a session, in time order */
    private static function points(int $sessionId): array
    {
        return array_map(static fn (array $r): array => [
            'ts' => strtotime($r['recorded_at'] . ' UTC'),
            'lat' => (float) $r['latitude'],
            'lng' => (float) $r['longitude'],
        ], Database::fetchAll(
            'SELECT latitude, longitude, recorded_at FROM walking_points WHERE session_id = :s AND is_accepted = 1 ORDER BY recorded_at',
            ['s' => $sessionId]
        ));
    }

    /**
     * The longest stretch of A's points each matched (within MAX_TIME_GAP_S) to a close enough point of
     * B, at least MIN_TOGETHER_S long. together_meters is how far A walked during that stretch.
     * @param list<array{ts:int,lat:float,lng:float}> $pointsA
     * @param list<array{ts:int,lat:float,lng:float}> $pointsB
     * @return null|array{start:int,end:int,seconds:int,meters:int}
     */
    public static function matchWindow(array $pointsA, array $pointsB): ?array
    {
        if (!$pointsA || !$pointsB) {
            return null;
        }
        $j = 0;
        $n = count($pointsB);
        $best = null;
        $runStart = null;
        $runLastTs = null;
        $runMeters = 0.0;
        $prev = null;
        foreach ($pointsA as $p) {
            while ($j < $n - 1 && abs($pointsB[$j + 1]['ts'] - $p['ts']) <= abs($pointsB[$j]['ts'] - $p['ts'])) {
                $j++;
            }
            $b = $pointsB[$j];
            $close = abs($b['ts'] - $p['ts']) <= self::MAX_TIME_GAP_S
                && Geo::distance($p['lat'], $p['lng'], $b['lat'], $b['lng']) <= self::PROXIMITY_M;
            if ($close) {
                if ($runStart === null) {
                    $runStart = $p['ts'];
                    $runMeters = 0.0;
                } elseif ($prev !== null) {
                    $runMeters += Geo::distance($prev['lat'], $prev['lng'], $p['lat'], $p['lng']);
                }
                $runLastTs = $p['ts'];
                $prev = $p;
                continue;
            }
            $best = self::betterRun($best, $runStart, $runLastTs, $runMeters);
            $runStart = null;
            $prev = null;
            $runMeters = 0.0;
        }
        $best = self::betterRun($best, $runStart, $runLastTs, $runMeters);
        return $best;
    }

    /** @return null|array{start:int,end:int,seconds:int,meters:int} */
    private static function betterRun(?array $best, ?int $start, ?int $end, float $meters): ?array
    {
        if ($start === null || $end === null || $end - $start < self::MIN_TOGETHER_S) {
            return $best;
        }
        $seconds = $end - $start;
        if ($best !== null && $best['seconds'] >= $seconds) {
            return $best;
        }
        return ['start' => $start, 'end' => $end, 'seconds' => $seconds, 'meters' => (int) round($meters)];
    }

    /** A block: the shared card goes (points already earned from it are kept, like everywhere else). */
    public static function forgetBetween(int $a, int $b): void
    {
        Database::execute(
            'DELETE FROM walk_together_bonuses WHERE user_a_id = :lo AND user_b_id = :hi',
            ['lo' => min($a, $b), 'hi' => max($a, $b)]
        );
    }

    /**
     * GET /walk-sessions/{id}/together — for the session's owner: every "walked together" moment it was
     * part of, each with the buddy who shares it and the two of them's own distance together. Visible to
     * nobody else, because the bonus row names only the pair.
     */
    public static function forSession(int $viewerId, int $sessionId): array
    {
        $session = WalkSessionService::owned($viewerId, $sessionId);
        $rows = Database::fetchAll(
            'SELECT * FROM walk_together_bonuses WHERE session_a_id = :s1 OR session_b_id = :s2 ORDER BY id',
            ['s1' => $sessionId, 's2' => $sessionId]
        );
        $buddyIds = array_map(static fn (array $r): int => (int) $r['user_a_id'] === $viewerId ? (int) $r['user_b_id'] : (int) $r['user_a_id'], $rows);
        $cards = UserCards::load($buddyIds);
        return array_map(static fn (array $r, int $buddyId): array => [
            'id' => (int) $r['id'],
            'buddy' => $cards[$buddyId] ?? UserCards::unknown($buddyId),
            'together_meters' => (int) $r['together_meters'],
            'together_seconds' => (int) $r['together_seconds'],
            'window_start' => iso8601($r['window_start']),
            'window_end' => iso8601($r['window_end']),
        ], $rows, $buddyIds);
    }

}
