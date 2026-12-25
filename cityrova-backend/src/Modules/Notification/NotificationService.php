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
 * In-app notifications, and which of them reach the phone. The aim is under one push a day for most people:
 *
 *  - What a person says to you (a reply, a mention, an invitation, a message) is pushed at once.
 *  - Comments on your post and live cheers: the first at once, then at most one push per THROTTLE_MIN for the same
 *    post or walk, counting everyone since ("Maria and 3 others").
 *  - Reactions and hearts: one push in the evening, and only if they are unread and nothing else was just pushed.
 *  - What the game says (points, cards, bingo, neighbourhoods) waits in the app.
 *
 * Notifications about the same thing share a group_key, so the app lists them as one.
 */
final class NotificationService
{
    public const TYPES = [
        'new_follower', 'follow_request', 'follow_accepted', 'buddy_joined', 'post_reaction', 'post_comment', 'comment_reply',
        'mention', 'comment_reaction', 'walk_recap', 'event_again',
        'club_join_request', 'club_join_approved', 'club_deleted', 'club_removed', 'walk_ping', 'walk_invite', 'ping_response', 'ping_seen', 'ping_cancelled', 'export_ready',
        'event_join_request', 'event_joined', 'event_approved', 'event_invite', 'event_reminder',
        'event_updated', 'event_cancelled', 'event_completed', 'event_thanks',
        'cowalk_tag', 'cowalk_accepted', 'walk_cheer', 'walk_together',
        'live_location_shared', 'location_shared', 'challenge_invite', 'challenge_completed', 'achievement_unlocked',
        'route_challenge', 'route_walked', 'tour_completed', 'month_recap', 'guide_approved', 'guide_declined',
        'squad_invite', 'squad_joined', 'squad_week_met', 'squad_nudge', 'squad_week_reminder', 'bingo_full',
        'turf_taken', 'turf_lost', 'turf_month', 'place_cards', 'mission_done', 'city_close', 'coupon_won',
    ];

    public const PUSH_TYPES = [
        'new_follower', 'follow_request', 'follow_accepted', 'buddy_joined', 'post_comment', 'comment_reply', 'mention',
        'club_join_request', 'club_join_approved', 'club_deleted', 'club_removed', 'walk_ping', 'walk_invite', 'ping_response', 'ping_seen', 'ping_cancelled',
        'event_join_request', 'event_joined', 'event_approved', 'event_invite', 'event_reminder',
        'event_updated', 'event_cancelled', 'event_completed', 'event_thanks',
        'cowalk_tag', 'cowalk_accepted', 'walk_cheer', 'walk_together',
        'live_location_shared', 'location_shared', 'challenge_invite',
        'route_challenge', 'route_walked', 'tour_completed', 'month_recap', 'guide_approved', 'guide_declined',
        'squad_invite', 'squad_week_met', 'squad_nudge', 'squad_week_reminder', 'coupon_won',
    ];

    /** Shown as one when they are about the same thing: type => the payload field that says which (null: the same day). */
    private const GROUPED = [
        'post_reaction' => 'post_id', 'post_comment' => 'post_id', 'comment_reaction' => 'comment_id', 'walk_cheer' => 'session_id',
        'event_thanks' => 'event_id', 'event_again' => 'event_id', 'event_joined' => 'event_id', 'new_follower' => null,
    ];

    /** Pushed at once the first time, then at most once per THROTTLE_MIN minutes for the same group. */
    private const THROTTLED = ['post_comment', 'walk_cheer'];
    private const THROTTLE_MIN = 30;

    /** Not pushed one by one: the evening push counts them. */
    public const DIGEST_TYPES = ['post_reaction', 'comment_reaction'];
    /** The evening push goes out between these local hours, unless something else was pushed in the last hours. */
    private const DIGEST_FROM = 19;
    private const DIGEST_TO = 21;
    private const DIGEST_QUIET_HOURS = 3;
    private const DIGEST_ZONE = 'Europe/Athens';

    public static function notify(int $userId, string $type, ?int $actorUserId = null, array $payload = []): void
    {
        if ($actorUserId !== null && $actorUserId === $userId) {
            return;
        }
        if ($actorUserId !== null && GraphGuard::blockedEither($userId, $actorUserId)) {
            return;
        }
        $group = self::groupKey($type, $payload);
        $id = Database::insert(
            'INSERT INTO notifications (user_id, event_type, actor_user_id, payload_json, group_key, created_at)
             VALUES (:u, :t, :a, :p, :g, UTC_TIMESTAMP())',
            ['u' => $userId, 't' => $type, 'a' => $actorUserId, 'p' => $payload ? json_encode($payload, JSON_UNESCAPED_UNICODE) : null, 'g' => $group]
        );
        if (in_array($type, self::PUSH_TYPES, true)) {
            PushService::queueNotifications([$id], $group !== null && in_array($type, self::THROTTLED, true) ? self::wait($userId, $group) : 0);
        }
    }

    private static function groupKey(string $type, array $payload): ?string
    {
        if (!array_key_exists($type, self::GROUPED)) {
            return null;
        }
        $field = self::GROUPED[$type];
        if ($field === null) {
            return $type . ':' . gmdate('Y-m-d');
        }
        return isset($payload[$field]) ? $type . ':' . (int) $payload[$field] : null;
    }

    /** Seconds until this group may ring the phone again; 0 when it has been quiet. */
    private static function wait(int $userId, string $group): int
    {
        $ago = Database::fetchValue(
            'SELECT TIMESTAMPDIFF(SECOND, MAX(pushed_at), UTC_TIMESTAMP()) FROM notifications WHERE user_id = :u AND group_key = :g AND pushed_at IS NOT NULL',
            ['u' => $userId, 'g' => $group]
        );
        return $ago === null ? 0 : max(0, self::THROTTLE_MIN * 60 - (int) $ago);
    }

    /**
     * Worker: pushes stored notifications that have not been pushed (or read) yet; one that is grouped takes along
     * everything of its group still waiting. The text names the actor and, for walks, the walk title; never places,
     * coordinates or message contents.
     */
    public static function deliverPush(array $ids): void
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        foreach ($ids as $id) {
            $n = Database::fetch(
                "SELECT n.*, u.locale, a.status AS actor_status FROM notifications n JOIN users u ON u.id = n.user_id AND u.status = 'active'
                 LEFT JOIN users a ON a.id = n.actor_user_id
                 WHERE n.id = :id AND n.pushed_at IS NULL AND n.read_at IS NULL",
                ['id' => $id]
            );
            // Blocked since it was written, or (when what they did is all it says) gone: the phone stays quiet.
            if (!$n || ($n['group_key'] !== null && $n['actor_user_id'] !== null && $n['actor_status'] !== 'active') || ($n['actor_user_id'] !== null && GraphGuard::blockedEither((int) $n['user_id'], (int) $n['actor_user_id']))) {
                continue;
            }
            $waiting = $n['group_key'] === null ? [$id] : array_map('intval', array_column(Database::fetchAll(
                'SELECT id FROM notifications WHERE user_id = :u AND group_key = :g AND pushed_at IS NULL AND read_at IS NULL',
                ['u' => (int) $n['user_id'], 'g' => $n['group_key']]
            ), 'id'));
            [$in, $params] = Database::in($waiting, 'np');
            $others = count($waiting) < 2 ? 0 : (int) Database::fetchValue(
                "SELECT COUNT(DISTINCT n.actor_user_id) FROM notifications n JOIN users a ON a.id = n.actor_user_id AND a.status = 'active'
                 WHERE n.id IN ({$in}) AND n.actor_user_id <> :a" . self::fromPeople('n'),
                $params + ['a' => (int) $n['actor_user_id']]
            );
            self::pushOne($n, $others);
            Database::execute("UPDATE notifications SET pushed_at = UTC_TIMESTAMP() WHERE id IN ({$in})", $params);
        }
    }

    /** @param int $others how many more people did the same since the last push */
    private static function pushOne(array $n, int $others): void
    {
        $payload = $n['payload_json'] ? (array) json_decode($n['payload_json'], true) : [];
        $actor = $n['actor_user_id'] !== null ? UserCards::one((int) $n['actor_user_id']) : null;
        $body = Lang::using((string) $n['locale'], static function () use ($n, $payload, $actor, $others): string {
            $values = [
                'name' => self::withOthers((string) ($actor['display_name'] ?? 'CITYROVA'), $others),
                // An achievement's name in the recipient's language.
                'title' => (string) ($payload['title'] ?? (isset($payload['achievement']) ? __('achievement.' . $payload['achievement']) : '')),
                'reason' => (string) ($payload['reason'] ?? ''),
            ] + self::monthParams($payload) + self::gapParam($payload);
            return __('push.' . $n['event_type'] . ($others > 0 ? '_many' : ''), $values);
        });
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
        // One tray entry per walk event, ping, cheered walk or post with new comments: a burst replaces itself.
        $collapse = isset($payload['event_id']) ? 'event-' . $payload['event_id']
            : (isset($payload['ping_id']) ? 'ping-' . $payload['ping_id']
            : (isset($payload['session_id']) ? 'walk-' . $payload['session_id']
            : ($n['event_type'] === 'post_comment' ? 'post-' . $payload['post_id'] : null)));
        PushService::send([(int) $n['user_id']], 'CITYROVA', $body, $data, $collapse);
    }

    /** "Maria", "Maria and 1 other", "Maria and 4 others", in the recipient's language. */
    private static function withOthers(string $name, int $others): string
    {
        return $others === 0 ? $name : __($others === 1 ? 'push.and_one' : 'push.and_others', ['name' => $name, 'n' => $others]);
    }

    /**
     * Worker housekeeping: the evening push for the day's reactions. Once a day per person, in their city's evening,
     * and not when something else was pushed in the last hours. Returns how many people got one.
     */
    public static function eveningDigest(?int $now = null): int
    {
        if (config('push.driver', 'log') === 'none') {
            return 0;
        }
        $now ??= time();
        // Only the places where it is evening now.
        $zones = array_filter(
            array_unique([self::DIGEST_ZONE, ...array_column(Database::fetchAll('SELECT DISTINCT timezone FROM cities'), 'timezone')]),
            static function (string $zone) use ($now): bool {
                $hour = (int) (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone($zone))->format('G');
                return $hour >= self::DIGEST_FROM && $hour < self::DIGEST_TO;
            }
        );
        if (!$zones) {
            return 0;
        }
        [$inZones, $zoneParams] = Database::in(array_values($zones), 'dz');
        [$in, $types] = Database::in(self::DIGEST_TYPES, 'dt');
        [$in2, $types2] = Database::in(self::DIGEST_TYPES, 'du');
        $at = gmdate('Y-m-d H:i:s', $now);
        $due = Database::fetchAll(
            "SELECT n.user_id, u.locale, COUNT(DISTINCT n.actor_user_id) AS people, MAX(n.id) AS last_id
             FROM notifications n
             JOIN users u ON u.id = n.user_id AND u.status = 'active'
             JOIN users a ON a.id = n.actor_user_id AND a.status = 'active'
             JOIN user_profiles p ON p.user_id = n.user_id LEFT JOIN cities c ON c.id = p.city_id
             WHERE n.event_type IN ({$in}) AND n.pushed_at IS NULL AND n.read_at IS NULL
               AND COALESCE(c.timezone, :zone) IN ({$inZones})
               AND n.created_at > :since - INTERVAL 2 DAY" . self::fromPeople('n') . "
               AND EXISTS (SELECT 1 FROM notification_devices d WHERE d.user_id = n.user_id)
               AND NOT EXISTS (SELECT 1 FROM notifications q WHERE q.user_id = n.user_id AND q.pushed_at > :quiet - INTERVAL " . self::DIGEST_QUIET_HOURS . " HOUR)
               AND NOT EXISTS (SELECT 1 FROM notifications e WHERE e.user_id = n.user_id AND e.event_type IN ({$in2}) AND e.pushed_at > :today - INTERVAL 20 HOUR)
             GROUP BY n.user_id, u.locale ORDER BY n.user_id LIMIT 500",
            ['zone' => self::DIGEST_ZONE, 'since' => $at, 'quiet' => $at, 'today' => $at] + $types + $types2 + $zoneParams
        );
        $sent = 0;
        foreach ($due as $d) {
            $userId = (int) $d['user_id'];
            $actorId = (int) Database::fetchValue('SELECT actor_user_id FROM notifications WHERE id = :id', ['id' => (int) $d['last_id']]);
            $claimed = Database::execute(
                "UPDATE notifications SET pushed_at = :at WHERE user_id = :u AND event_type IN ({$in}) AND pushed_at IS NULL AND read_at IS NULL",
                ['at' => $at, 'u' => $userId] + $types
            );
            if ($claimed === 0) {
                continue;
            }
            $actor = UserCards::one($actorId);
            $others = max(0, (int) $d['people'] - 1);
            $body = Lang::using((string) $d['locale'], static fn (): string => __($others > 0 ? 'push.digest_many' : 'push.digest', [
                'name' => self::withOthers((string) ($actor['display_name'] ?? 'CITYROVA'), $others),
            ]));
            PushService::send([$userId], 'CITYROVA', $body, ['type' => 'digest'], 'digest');
            $sent++;
        }
        return $sent;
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

    /**
     * Newest first. $grouped: notifications about the same thing come as one, at the place of the newest, with
     * `count` (how many different people), `others` (the next one of them) and `read` as the newest.
     * @return array{0:list<array>,1:?string}
     */
    public static function list(int $userId, mixed $cursor, mixed $limit, bool $grouped = false): array
    {
        $limit = Cursor::limit($limit, 30, 100);
        $rows = Database::fetchAll(
            'SELECT n.* FROM notifications n
             WHERE n.user_id = :u AND n.id < :c' . self::fromPeople('n')
            . ($grouped ? ' AND (n.group_key IS NULL OR NOT EXISTS (
                    SELECT 1 FROM notifications newer WHERE newer.user_id = n.user_id AND newer.group_key = n.group_key AND newer.id > n.id' . self::fromPeople('newer') . '))' : '') .
            ' ORDER BY n.id DESC LIMIT ' . ($limit + 1),
            ['u' => $userId, 'c' => Cursor::decode($cursor)]
        );
        [$rows, $next] = Cursor::page($rows, $limit);
        $more = $grouped ? self::groupPeople($userId, array_values(array_filter(array_column($rows, 'group_key')))) : [];
        $actors = UserCards::load(array_values(array_filter(array_merge(
            array_map(static fn ($r) => (int) $r['actor_user_id'], $rows),
            ...array_values($more)
        ))));
        $items = array_map(static function (array $n) use ($actors, $more, $grouped): array {
            $people = $n['group_key'] !== null ? array_values(array_diff($more[$n['group_key']] ?? [], [(int) $n['actor_user_id']])) : [];
            return [
                'id' => (int) $n['id'],
                'type' => $n['event_type'],
                'actor' => $n['actor_user_id'] !== null ? ($actors[(int) $n['actor_user_id']] ?? null) : null,
                'data' => $n['payload_json'] ? json_decode($n['payload_json'], true) : (object) [],
                'read' => $n['read_at'] !== null,
                'created_at' => iso8601($n['created_at']),
            ] + ($grouped ? ['count' => count($people) + 1, 'others' => isset($people[0], $actors[$people[0]]) ? [$actors[$people[0]]] : []] : []);
        }, $rows);
        return [$items, $next];
    }

    /** SQL: not from someone the reader has blocked, or who has blocked them. */
    private static function fromPeople(string $alias): string
    {
        return " AND ({$alias}.actor_user_id IS NULL OR NOT EXISTS (
                    SELECT 1 FROM user_blocks b{$alias}
                    WHERE (b{$alias}.blocker_user_id = {$alias}.user_id AND b{$alias}.blocked_user_id = {$alias}.actor_user_id)
                       OR (b{$alias}.blocker_user_id = {$alias}.actor_user_id AND b{$alias}.blocked_user_id = {$alias}.user_id)))";
    }

    /** @param list<string> $keys @return array<string,list<int>> group => its people, the newest first */
    private static function groupPeople(int $userId, array $keys): array
    {
        if (!$keys) {
            return [];
        }
        [$in, $params] = Database::in($keys, 'gk');
        $out = [];
        foreach (Database::fetchAll(
            "SELECT n.group_key, n.actor_user_id FROM notifications n
             WHERE n.user_id = :u AND n.group_key IN ({$in}) AND n.actor_user_id IS NOT NULL" . self::fromPeople('n') . '
             GROUP BY n.group_key, n.actor_user_id ORDER BY MAX(n.id) DESC',
            ['u' => $userId] + $params
        ) as $r) {
            $out[$r['group_key']][] = (int) $r['actor_user_id'];
        }
        return $out;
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

    /** $grouped: counts what the grouped list shows as one, once. */
    public static function unreadCount(int $userId, bool $grouped = false): int
    {
        return (int) Database::fetchValue(
            'SELECT COUNT(' . ($grouped ? "DISTINCT COALESCE(n.group_key, CONCAT('#', n.id))" : '*') . ') FROM notifications n
             WHERE n.user_id = :u AND n.read_at IS NULL' . self::fromPeople('n'),
            ['u' => $userId]
        );
    }

    /** The bell's entry about this person's answer to this ping is read: its author answered it from the card on top. */
    public static function readPingAnswer(int $userId, int $actorId, int $pingId): void
    {
        Database::execute(
            "UPDATE notifications SET read_at = UTC_TIMESTAMP()
             WHERE user_id = :u AND read_at IS NULL AND event_type = 'ping_response' AND actor_user_id = :a AND JSON_VALUE(payload_json, '$.ping_id') = :p",
            ['u' => $userId, 'a' => $actorId, 'p' => $pingId]
        );
    }

    /** Marks the given ids, with whatever is grouped with them (or everything when $ids is null), as read. */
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
        $groups = array_filter(array_column(Database::fetchAll("SELECT DISTINCT group_key FROM notifications WHERE user_id = :u AND id IN ({$in})", $params + ['u' => $userId]), 'group_key'));
        [$in2, $params2] = Database::in(array_values($groups), 'g');
        return Database::execute(
            "UPDATE notifications SET read_at = UTC_TIMESTAMP() WHERE user_id = :u AND read_at IS NULL AND (id IN ({$in}) OR group_key IN ({$in2}))",
            $params + $params2 + ['u' => $userId]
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
