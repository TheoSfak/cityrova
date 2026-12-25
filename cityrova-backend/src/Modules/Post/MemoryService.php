<?php

declare(strict_types=1);

namespace Cityrova\Modules\Post;

use Cityrova\Core\Database;
use Cityrova\Modules\Media\MediaService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Social\UserCards;

/**
 * "A month ago you walked with Maria": walks shared with a Walking Buddy, on the day they turn a month, half a year
 * or some years old, and the third one the two of them had. Only for the person themselves; nothing is posted unless
 * they write it. Never about someone who is no longer a buddy, or whom either has muted or blocked.
 */
final class MemoryService
{
    private const ZONE = 'Europe/Athens';
    private const THIRD_DAYS = 2;

    /** GET /me/memories: today's, at most one. @return list<array> */
    public static function today(int $userId, ?int $now = null): array
    {
        if ((int) Database::fetchValue('SELECT show_memories FROM user_privacy_settings WHERE user_id = :u', ['u' => $userId]) !== 1) {
            return [];
        }
        $today = (new \DateTimeImmutable('@' . ($now ?? time())))->setTimezone(new \DateTimeZone(self::ZONE))->setTime(0, 0);
        $days = [];
        foreach ([5, 4, 3, 2, 1] as $years) {
            $days[] = ['year', $years, self::back($today, 12 * $years)];
        }
        $days[] = ['half_year', 6, self::back($today, 6)];
        $days[] = ['month', 1, self::back($today, 1)];
        foreach ($days as [$kind, $n, $day]) {
            foreach ($day ? self::walks($userId, $day, $day->modify('+1 day')) : [] as $found) {
                return [['key' => $kind . $n . ':' . $found['ref'], 'kind' => $kind, 'n' => $n] + self::card($userId, $found)];
            }
        }
        foreach (self::walks($userId, $today->modify('-' . (self::THIRD_DAYS - 1) . ' days'), $today->modify('+1 day')) as $recent) {
            foreach ($recent['people'] as $buddyId) {
                if (self::together($userId, $buddyId) === 3) {
                    return [['key' => 'third:' . $buddyId, 'kind' => 'third', 'n' => 3] + self::card($userId, ['people' => [$buddyId]] + $recent)];
                }
            }
        }
        return [];
    }

    /** The same day some months before; null when that month has no such day (31 → none in June). */
    private static function back(\DateTimeImmutable $today, int $months): ?\DateTimeImmutable
    {
        $day = $today->modify("-{$months} months");
        return $day->format('j') === $today->format('j') ? $day : null;
    }

    /** The walks of that time shared with at least one buddy: the recorded ones, then the group walks. @return \Generator<array> */
    private static function walks(int $userId, \DateTimeImmutable $from, \DateTimeImmutable $to): \Generator
    {
        $utc = new \DateTimeZone('UTC');
        $range = ['from' => $from->setTimezone($utc)->format('Y-m-d H:i:s'), 'to' => $to->setTimezone($utc)->format('Y-m-d H:i:s')];
        $sessions = [];
        foreach (Database::fetchAll(
            "SELECT s.id, s.started_at, s.distance_meters, IF(b.user_a_id = s.user_id, b.user_b_id, b.user_a_id) AS other
             FROM walking_sessions s JOIN walk_together_bonuses b ON b.session_a_id = s.id OR b.session_b_id = s.id
             WHERE s.user_id = :u1 AND s.status = 'completed' AND s.started_at >= :from AND s.started_at < :to
             UNION ALL
             SELECT s.id, s.started_at, s.distance_meters, c.companion_user_id AS other
             FROM walking_sessions s JOIN walk_session_companions c ON c.session_id = s.id AND c.status = 'accepted'
             WHERE s.user_id = :u2 AND s.status = 'completed' AND s.started_at >= :from2 AND s.started_at < :to2
             ORDER BY id",
            ['u1' => $userId, 'u2' => $userId, 'from2' => $range['from'], 'to2' => $range['to']] + $range
        ) as $r) {
            $sessions[(int) $r['id']] = ['row' => $r, 'people' => [...($sessions[(int) $r['id']]['people'] ?? []), (int) $r['other']]];
        }
        foreach ($sessions as $id => ['row' => $r, 'people' => $people]) {
            $people = self::buddies($userId, $people);
            if ($people) {
                yield ['ref' => 's' . $id, 'session_id' => $id, 'event_id' => null, 'title' => null,
                    'date' => $r['started_at'], 'distance_meters' => (int) $r['distance_meters'], 'people' => $people];
            }
        }
        foreach (Database::fetchAll(
            "SELECT e.id, e.title, e.starts_at FROM walk_events e
             JOIN walk_event_participants me ON me.event_id = e.id AND me.user_id = :u AND me.status = 'going'
             WHERE e.status = 'completed' AND e.starts_at >= :from AND e.starts_at < :to ORDER BY e.id LIMIT 5",
            ['u' => $userId] + $range
        ) as $e) {
            $people = self::buddies($userId, array_map('intval', array_column(Database::fetchAll(
                "SELECT user_id FROM walk_event_participants WHERE event_id = :e AND status = 'going' AND user_id <> :u",
                ['e' => (int) $e['id'], 'u' => $userId]
            ), 'user_id')));
            if ($people) {
                yield ['ref' => 'e' . $e['id'], 'session_id' => null, 'event_id' => (int) $e['id'], 'title' => $e['title'],
                    'date' => $e['starts_at'], 'distance_meters' => null, 'people' => $people];
            }
        }
    }

    /** Of these people, the ones who are Walking Buddies now, with no mute or block either way. @return list<int> */
    private static function buddies(int $userId, array $ids): array
    {
        $ids = array_values(array_unique(array_diff(array_map('intval', $ids), [$userId])));
        if (!$ids) {
            return [];
        }
        [$in, $params] = Database::in($ids, 'mb');
        return array_map('intval', array_column(Database::fetchAll(
            "SELECT u.id FROM users u
             JOIN user_follows f1 ON f1.follower_user_id = :v1 AND f1.followed_user_id = u.id AND f1.status = 'accepted'
             JOIN user_follows f2 ON f2.follower_user_id = u.id AND f2.followed_user_id = :v2 AND f2.status = 'accepted'
             WHERE u.id IN ({$in}) AND u.status = 'active'
               AND NOT EXISTS (SELECT 1 FROM user_mutes m WHERE (m.muter_user_id = :v3 AND m.muted_user_id = u.id) OR (m.muter_user_id = u.id AND m.muted_user_id = :v4))"
            . GraphService::notBlockedSql('u.id', $userId) . ' ORDER BY u.id',
            $params + ['v1' => $userId, 'v2' => $userId, 'v3' => $userId, 'v4' => $userId] + GraphService::notBlockedParams($userId)
        ), 'id'));
    }

    /** How many walks the two have shared: recorded together, tagged, or the same group walk; one a day at most. */
    private static function together(int $a, int $b): int
    {
        $times = array_column(Database::fetchAll(
            "SELECT window_start AS at FROM walk_together_bonuses WHERE (user_a_id = :a1 AND user_b_id = :b1) OR (user_a_id = :b2 AND user_b_id = :a2)
                UNION SELECT s.started_at FROM walk_session_companions c JOIN walking_sessions s ON s.id = c.session_id AND s.status = 'completed'
                    WHERE c.status = 'accepted' AND ((s.user_id = :a3 AND c.companion_user_id = :b3) OR (s.user_id = :b4 AND c.companion_user_id = :a4))
                UNION SELECT e.starts_at FROM walk_events e
                    JOIN walk_event_participants pa ON pa.event_id = e.id AND pa.user_id = :a5 AND pa.status = 'going'
                    JOIN walk_event_participants pb ON pb.event_id = e.id AND pb.user_id = :b5 AND pb.status = 'going'
                    WHERE e.status = 'completed'",
            ['a1' => $a, 'b1' => $b, 'b2' => $b, 'a2' => $a, 'a3' => $a, 'b3' => $b, 'b4' => $b, 'a4' => $a, 'a5' => $a, 'b5' => $b]
        ), 'at');
        // The day as people lived it, not as UTC counts it.
        $zone = new \DateTimeZone(self::ZONE);
        return count(array_unique(array_map(static fn (string $at): string => (new \DateTimeImmutable($at, new \DateTimeZone('UTC')))->setTimezone($zone)->format('Y-m-d'), $times)));
    }

    private static function card(int $userId, array $w): array
    {
        // Only a photo the person took themselves.
        $photo = $w['session_id'] !== null
            ? Database::fetch(
                "SELECT m.* FROM walk_moments w JOIN media_files m ON m.id = w.media_id AND m.status = 'ready' AND m.deleted_at IS NULL
                 WHERE w.session_id = :s AND w.user_id = :u ORDER BY w.id LIMIT 1",
                ['s' => $w['session_id'], 'u' => $userId]
            )
            : Database::fetch(
                "SELECT m.* FROM walk_event_album a JOIN media_files m ON m.id = a.media_id AND m.status = 'ready' AND m.deleted_at IS NULL
                 WHERE a.event_id = :e AND a.user_id = :u ORDER BY a.id LIMIT 1",
                ['e' => $w['event_id'], 'u' => $userId]
            );
        $people = array_slice($w['people'], 0, 3);
        $cards = UserCards::load($people);
        return [
            'date' => iso8601($w['date']),
            'title' => $w['title'],
            'distance_meters' => $w['distance_meters'],
            'session_id' => $w['session_id'],
            'event_id' => $w['event_id'],
            'people' => array_values(array_filter(array_map(static fn (int $id) => $cards[$id] ?? null, $people))),
            'photo' => $photo ? MediaService::toApi($photo) : null,
        ];
    }
}
