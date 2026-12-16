<?php

declare(strict_types=1);

namespace Cityrova\Modules\Notification;

use Cityrova\Core\Database;
use Cityrova\Core\Lang;
use Cityrova\Core\Validator;
use Cityrova\Modules\Push\PushService;
use Cityrova\Modules\Social\UserCards;
use Cityrova\Support\Cursor;

/**
 * In-app notifications. Types in PUSH_TYPES are also pushed (FCM) by the worker; reactions and
 * other high-volume events stay in-app only.
 */
final class NotificationService
{
    public const TYPES = [
        'new_follower', 'follow_request', 'follow_accepted', 'buddy_joined', 'post_reaction', 'post_comment', 'comment_reply',
        'club_join_request', 'club_join_approved', 'club_deleted', 'club_removed', 'walk_ping', 'walk_invite', 'ping_response', 'ping_cancelled', 'export_ready',
        'event_join_request', 'event_joined', 'event_approved', 'event_invite', 'event_reminder',
        'event_updated', 'event_cancelled', 'event_completed', 'event_thanks',
        'cowalk_tag', 'cowalk_accepted', 'walk_cheer', 'walk_together',
        'live_location_shared', 'location_shared', 'challenge_invite', 'challenge_completed', 'achievement_unlocked',
        'route_challenge', 'route_walked', 'tour_completed', 'month_recap', 'guide_approved', 'guide_declined',
        'squad_invite', 'squad_joined', 'squad_week_met', 'squad_nudge', 'squad_week_reminder', 'bingo_full',
        'turf_taken', 'turf_lost', 'turf_month', 'place_cards', 'mission_done', 'city_close', 'coupon_won',
    ];

    public const PUSH_TYPES = [
        'new_follower', 'follow_request', 'follow_accepted', 'buddy_joined', 'post_comment', 'comment_reply',
        'club_join_request', 'club_join_approved', 'club_deleted', 'club_removed', 'walk_ping', 'walk_invite', 'ping_response', 'ping_cancelled',
        'event_join_request', 'event_joined', 'event_approved', 'event_invite', 'event_reminder',
        'event_updated', 'event_cancelled', 'event_completed', 'event_thanks',
        'cowalk_tag', 'cowalk_accepted', 'walk_cheer', 'walk_together',
        'live_location_shared', 'location_shared', 'challenge_invite', 'challenge_completed', 'achievement_unlocked',
        'route_challenge', 'route_walked', 'tour_completed', 'month_recap', 'guide_approved', 'guide_declined',
        'squad_invite', 'squad_week_met', 'squad_nudge', 'squad_week_reminder', 'bingo_full',
        'turf_taken', 'turf_lost', 'turf_month', 'place_cards', 'mission_done', 'city_close', 'coupon_won',
    ];

    public static function notify(int $userId, string $type, ?int $actorUserId = null, array $payload = []): void
    {
        if ($actorUserId !== null && $actorUserId === $userId) {
            return;
        }
        if ($actorUserId !== null && GraphGuard::blockedEither($userId, $actorUserId)) {
            return;
        }
        $id = Database::insert(
            'INSERT INTO notifications (user_id, event_type, actor_user_id, payload_json, created_at)
             VALUES (:u, :t, :a, :p, UTC_TIMESTAMP())',
            ['u' => $userId, 't' => $type, 'a' => $actorUserId, 'p' => $payload ? json_encode($payload, JSON_UNESCAPED_UNICODE) : null]
        );
        if (in_array($type, self::PUSH_TYPES, true)) {
            PushService::queueNotifications([$id]);
        }
    }

    /**
     * Worker: pushes stored notifications that have not been pushed (or read) yet. The text names
     * the actor and, for walks, the walk title; never places, coordinates or message contents.
     */
    public static function deliverPush(array $ids): void
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) {
            return;
        }
        [$in, $params] = Database::in($ids, 'np');
        $rows = Database::fetchAll(
            "SELECT n.*, u.locale FROM notifications n JOIN users u ON u.id = n.user_id AND u.status = 'active'
             WHERE n.id IN ({$in}) AND n.pushed_at IS NULL AND n.read_at IS NULL",
            $params
        );
        $actors = UserCards::load(array_values(array_filter(array_map(static fn ($r) => (int) $r['actor_user_id'], $rows))));
        foreach ($rows as $n) {
            $payload = $n['payload_json'] ? (array) json_decode($n['payload_json'], true) : [];
            $actor = $n['actor_user_id'] !== null ? ($actors[(int) $n['actor_user_id']] ?? null) : null;
            $body = Lang::using((string) $n['locale'], static fn (): string => __('push.' . $n['event_type'], [
                'name' => $actor['display_name'] ?? 'CITYROVA',
                // An achievement's name in the recipient's language.
                'title' => (string) ($payload['title'] ?? (isset($payload['achievement']) ? __('achievement.' . $payload['achievement']) : '')),
                'reason' => (string) ($payload['reason'] ?? ''),
            ] + self::monthParams($payload) + self::gapParam($payload)));
            $data = ['type' => (string) $n['event_type'], 'notification_id' => (string) $n['id']];
            // Who it is about, so a tap on a follow can open that profile.
            if ($n['actor_user_id'] !== null) {
                $data['actor_id'] = (string) $n['actor_user_id'];
            }
            foreach ($payload as $key => $value) {
                if (is_scalar($value) && $key !== 'title') {
                    $data[$key] = (string) $value;
                }
            }
            // One tray entry per walk event, ping or cheered walk: a burst of cheers replaces itself.
            $collapse = isset($payload['event_id']) ? 'event-' . $payload['event_id']
                : (isset($payload['ping_id']) ? 'ping-' . $payload['ping_id']
                : (isset($payload['session_id']) ? 'walk-' . $payload['session_id'] : null));
            PushService::send([(int) $n['user_id']], 'CITYROVA', $body, $data, $collapse);
            Database::execute('UPDATE notifications SET pushed_at = UTC_TIMESTAMP() WHERE id = :id', ['id' => (int) $n['id']]);
        }
    }

    /** The city battle's gap in km, in the recipient's language (called inside Lang::using). */
    private static function gapParam(array $payload): array
    {
        if (!isset($payload['gap'])) {
            return [];
        }
        $el = \Cityrova\Core\Lang::locale() === 'el';
        return ['gap' => number_format((float) $payload['gap'], 1, $el ? ',' : '.', $el ? '.' : ',')];
    }

    /** The month recap's numbers, in the recipient's language (called inside Lang::using). */
    private static function monthParams(array $payload): array
    {
        if (!isset($payload['month']) || !preg_match('/^\d{4}-(\d{2})$/', (string) $payload['month'], $m)) {
            return [];
        }
        $el = \Cityrova\Core\Lang::locale() === 'el';
        return [
            'month' => __('month.' . (int) $m[1]),
            'km' => number_format((float) ($payload['km'] ?? 0), 1, $el ? ',' : '.', $el ? '.' : ','),
            'walks' => (int) ($payload['walks'] ?? 0),
        ];
    }

    /** @return array{0:list<array>,1:?string} */
    public static function list(int $userId, mixed $cursor, mixed $limit): array
    {
        $limit = Cursor::limit($limit, 30, 100);
        $rows = Database::fetchAll(
            'SELECT n.* FROM notifications n
             WHERE n.user_id = :u AND n.id < :c
               AND (n.actor_user_id IS NULL OR NOT EXISTS (
                    SELECT 1 FROM user_blocks b
                    WHERE (b.blocker_user_id = :u2 AND b.blocked_user_id = n.actor_user_id)
                       OR (b.blocker_user_id = n.actor_user_id AND b.blocked_user_id = :u3)))
             ORDER BY n.id DESC LIMIT ' . ($limit + 1),
            ['u' => $userId, 'u2' => $userId, 'u3' => $userId, 'c' => Cursor::decode($cursor)]
        );
        [$rows, $next] = Cursor::page($rows, $limit);
        $actors = UserCards::load(array_values(array_filter(array_map(static fn ($r) => (int) $r['actor_user_id'], $rows))));
        $items = array_map(static fn (array $n): array => [
            'id' => (int) $n['id'],
            'type' => $n['event_type'],
            'actor' => $n['actor_user_id'] !== null ? ($actors[(int) $n['actor_user_id']] ?? null) : null,
            'data' => $n['payload_json'] ? json_decode($n['payload_json'], true) : (object) [],
            'read' => $n['read_at'] !== null,
            'created_at' => iso8601($n['created_at']),
        ], $rows);
        return [$items, $next];
    }

    /** Days a notification is kept: read ones go sooner than ones never opened. */
    public const KEEP_READ_DAYS = 90;
    public const KEEP_UNREAD_DAYS = 180;

    /** Worker housekeeping: deletes old notifications, in batches so one sweep never holds the table long. */
    public static function housekeeping(int $batch = 5000): int
    {
        $deleted = 0;
        foreach ([
            'read_at IS NOT NULL AND created_at < UTC_TIMESTAMP() - INTERVAL ' . self::KEEP_READ_DAYS . ' DAY',
            'created_at < UTC_TIMESTAMP() - INTERVAL ' . self::KEEP_UNREAD_DAYS . ' DAY',
        ] as $tooOld) {
            do {
                $n = Database::execute('DELETE FROM notifications WHERE ' . $tooOld . ' LIMIT ' . max(1, $batch));
                $deleted += $n;
            } while ($n >= $batch);
        }
        return $deleted;
    }

    public static function unreadCount(int $userId): int
    {
        return (int) Database::fetchValue(
            'SELECT COUNT(*) FROM notifications WHERE user_id = :u AND read_at IS NULL',
            ['u' => $userId]
        );
    }

    /** Marks the given ids (or everything when $ids is null) as read. */
    public static function markRead(int $userId, ?array $ids): int
    {
        if ($ids === null) {
            return Database::execute(
                'UPDATE notifications SET read_at = UTC_TIMESTAMP() WHERE user_id = :u AND read_at IS NULL',
                ['u' => $userId]
            );
        }
        $ids = array_slice(array_values(array_filter(array_map('intval', $ids))), 0, 200);
        if (!$ids) {
            return 0;
        }
        [$in, $params] = Database::in($ids, 'n');
        return Database::execute(
            "UPDATE notifications SET read_at = UTC_TIMESTAMP() WHERE user_id = :u AND read_at IS NULL AND id IN ({$in})",
            $params + ['u' => $userId]
        );
    }

    public static function registerDevice(int $userId, array $input): void
    {
        $data = Validator::validate($input, [
            'token' => 'required|string|min:20|max:255',
            'platform' => 'in:android,ios,web',
        ]);
        // A token belongs to one install; re-registering moves it to the signed-in user.
        Database::execute(
            'INSERT INTO notification_devices (user_id, platform, push_token, created_at, last_seen_at)
             VALUES (:u, :p, :t, UTC_TIMESTAMP(), UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), platform = VALUES(platform), last_seen_at = UTC_TIMESTAMP()',
            ['u' => $userId, 'p' => $data['platform'] ?? 'android', 't' => $data['token']]
        );
    }

    public static function removeDevice(int $userId, string $token): void
    {
        Database::execute('DELETE FROM notification_devices WHERE user_id = :u AND push_token = :t', ['u' => $userId, 't' => $token]);
    }
}
