<?php

declare(strict_types=1);

namespace Cityrova\Modules\Ping;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\RateLimiter;
use Cityrova\Core\Validator;
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\Notification\NotificationService;
use Cityrova\Modules\Push\PushService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Social\UserCards;

/**
 * «Πάμε μια βόλτα;» – a short-lived invitation that only Walking Buddies see.
 * It carries an area label, never coordinates. One active ping per user.
 * The mini chat is open to the creator and responders until expiry, readable for 24h after.
 */
final class PingService
{
    private const DEFAULT_TTL_MIN = 120;
    private const CHAT_READ_GRACE = 86400;

    public static function create(int $userId, array $input): array
    {
        $data = Validator::validate($input, [
            'message' => 'required|string|min:2|max:200',
            'area_label' => 'nullable|string|max:80',
            'city_id' => 'nullable|int',
            'duration_minutes' => 'int',
        ]);
        if (!empty($data['city_id']) && !CityService::isActive($data['city_id'])) {
            throw new \Cityrova\Core\Http\ValidationException(['city_id' => __('validation.city')]);
        }
        $minutes = max(30, min(240, (int) ($data['duration_minutes'] ?? self::DEFAULT_TTL_MIN)));
        if (self::activeFor($userId)) {
            throw new HttpException(409, 'PING_ACTIVE', __('pings.already_active'));
        }
        RateLimiter::enforce('ping-create:' . $userId, 10, 86400);
        $cityId = $data['city_id'] ?? Database::fetchValue('SELECT city_id FROM user_profiles WHERE user_id = :u', ['u' => $userId]);

        $pingId = Database::insert(
            'INSERT INTO walk_pings (user_id, city_id, area_label, message, expires_at, status, created_at)
             VALUES (:u, :c, :a, :m, UTC_TIMESTAMP() + INTERVAL :t MINUTE, \'active\', UTC_TIMESTAMP())',
            ['u' => $userId, 'c' => $cityId !== null ? (int) $cityId : null, 'a' => $data['area_label'] ?? null, 'm' => $data['message'], 't' => $minutes]
        );
        // Fan-out to buddies who accept pings, in one statement.
        Database::execute(
            "INSERT INTO notifications (user_id, event_type, actor_user_id, payload_json, created_at)
             SELECT f.follower_user_id, 'walk_ping', :u1, :payload, UTC_TIMESTAMP()
             FROM user_follows f
             JOIN user_follows back ON back.follower_user_id = f.followed_user_id AND back.followed_user_id = f.follower_user_id AND back.status = 'accepted'
             JOIN user_privacy_settings s ON s.user_id = f.follower_user_id AND s.allow_walk_pings = 1
             JOIN users u ON u.id = f.follower_user_id AND u.status = 'active'
             WHERE f.followed_user_id = :u2 AND f.status = 'accepted'
               AND NOT EXISTS (SELECT 1 FROM user_mutes m WHERE m.muter_user_id = f.follower_user_id AND m.muted_user_id = :u3)",
            ['u1' => $userId, 'u2' => $userId, 'u3' => $userId, 'payload' => json_encode(['ping_id' => $pingId], JSON_UNESCAPED_UNICODE)]
        );
        PushService::queueNotifications(array_column(Database::fetchAll(
            "SELECT id FROM notifications WHERE event_type = 'walk_ping' AND actor_user_id = :u AND payload_json = :p",
            ['u' => $userId, 'p' => json_encode(['ping_id' => $pingId], JSON_UNESCAPED_UNICODE)]
        ), 'id'));
        return self::show($userId, $pingId);
    }

    public static function activeFor(int $userId): ?array
    {
        return Database::fetch(
            'SELECT * FROM walk_pings WHERE user_id = :u AND status = \'active\' AND expires_at > UTC_TIMESTAMP() ORDER BY id DESC LIMIT 1',
            ['u' => $userId]
        );
    }

    /** Active pings from my buddies (who still have me as a buddy, and whom I have not muted) plus my own. */
    public static function list(int $viewerId): array
    {
        $rows = Database::fetchAll(
            "SELECT p.* FROM walk_pings p JOIN users u ON u.id = p.user_id AND u.status = 'active'
             WHERE p.status = 'active' AND p.expires_at > UTC_TIMESTAMP()
               AND (p.user_id = :v1 OR (
                    EXISTS (SELECT 1 FROM user_follows a WHERE a.follower_user_id = :v2 AND a.followed_user_id = p.user_id AND a.status = 'accepted')
                AND EXISTS (SELECT 1 FROM user_follows b WHERE b.follower_user_id = p.user_id AND b.followed_user_id = :v3 AND b.status = 'accepted')
                AND NOT EXISTS (SELECT 1 FROM user_mutes m WHERE m.muter_user_id = :v5 AND m.muted_user_id = p.user_id)))
             ORDER BY (p.user_id = :v4) DESC, p.id DESC LIMIT 50",
            ['v1' => $viewerId, 'v2' => $viewerId, 'v3' => $viewerId, 'v4' => $viewerId, 'v5' => $viewerId]
        );
        return self::hydrate($rows, $viewerId);
    }

    public static function show(int $viewerId, int $pingId): array
    {
        return self::hydrate([self::requireVisible($viewerId, $pingId)], $viewerId)[0];
    }

    /** @param string $status in | maybe | none */
    public static function respond(int $viewerId, int $pingId, string $status): array
    {
        if (!in_array($status, ['in', 'maybe', 'none'], true)) {
            throw new \Cityrova\Core\Http\ValidationException(['status' => __('validation.in')]);
        }
        $ping = self::requireVisible($viewerId, $pingId);
        if ((int) $ping['user_id'] === $viewerId) {
            throw new HttpException(422, 'OWN_PING', __('pings.own_ping'));
        }
        if (!self::isOpen($ping)) {
            throw new HttpException(409, 'PING_CLOSED', __('pings.closed'));
        }
        if ($status === 'none') {
            Database::execute('DELETE FROM walk_ping_responses WHERE ping_id = :p AND user_id = :u', ['p' => $pingId, 'u' => $viewerId]);
        } else {
            $changed = Database::execute(
                'INSERT INTO walk_ping_responses (ping_id, user_id, status, created_at, updated_at)
                 VALUES (:p, :u, :s, UTC_TIMESTAMP(), UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE status = VALUES(status), updated_at = UTC_TIMESTAMP()',
                ['p' => $pingId, 'u' => $viewerId, 's' => $status]
            );
            if ($changed > 0) {
                NotificationService::notify((int) $ping['user_id'], 'ping_response', $viewerId, ['ping_id' => $pingId, 'status' => $status]);
            }
        }
        return self::show($viewerId, $pingId);
    }

    public static function cancel(int $userId, int $pingId): void
    {
        $updated = Database::execute(
            'UPDATE walk_pings SET status = \'cancelled\' WHERE id = :id AND user_id = :u AND status = \'active\'',
            ['id' => $pingId, 'u' => $userId]
        );
        if ($updated === 0) {
            throw HttpException::notFound(__('pings.not_found'));
        }
        // Whoever said they are coming hears that it is off.
        foreach (Database::fetchAll('SELECT user_id FROM walk_ping_responses WHERE ping_id = :p', ['p' => $pingId]) as $r) {
            NotificationService::notify((int) $r['user_id'], 'ping_cancelled', $userId, ['ping_id' => $pingId]);
        }
    }

    public static function messages(int $viewerId, int $pingId, int $afterId): array
    {
        return self::messagesWithMeta($viewerId, $pingId, $afterId)[0];
    }

    /**
     * Messages after afterId, and whether the chat still takes messages (chat_open) with when to ask again.
     * @return array{0:list<array>,1:array}
     */
    public static function messagesWithMeta(int $viewerId, int $pingId, int $afterId): array
    {
        $ping = self::requireChatAccess($viewerId, $pingId);
        if (strtotime($ping['expires_at'] . ' UTC') + self::CHAT_READ_GRACE < time()) {
            throw HttpException::notFound(__('pings.not_found'));
        }
        $rows = Database::fetchAll(
            'SELECT * FROM walk_ping_messages WHERE ping_id = :p AND id > :a AND deleted_at IS NULL ORDER BY id ASC LIMIT 200',
            ['p' => $pingId, 'a' => max(0, $afterId)]
        );
        $cards = UserCards::load(array_map(static fn ($r) => (int) $r['sender_user_id'], $rows));
        $items = array_map(static fn (array $m): array => [
            'id' => (int) $m['id'],
            'sender' => $cards[(int) $m['sender_user_id']] ?? UserCards::unknown((int) $m['sender_user_id']),
            'body' => $m['body'],
            'is_mine' => (int) $m['sender_user_id'] === $viewerId,
            'created_at' => iso8601($m['created_at']),
        ], $rows);
        // Messages the viewer may already hold that their sender has since deleted.
        $deleted = $afterId > 0 ? array_map('intval', array_column(Database::fetchAll(
            'SELECT id FROM walk_ping_messages WHERE ping_id = :p AND id <= :a AND deleted_at IS NOT NULL ORDER BY id DESC LIMIT 200',
            ['p' => $pingId, 'a' => $afterId]
        ), 'id')) : [];
        $open = self::isOpen($ping);
        return [$items, [
            'chat_open' => $open,
            'last_id' => $items ? end($items)['id'] : null,
            'deleted_ids' => $deleted,
            'poll_after_ms' => $open ? 5000 : null,
        ]];
    }

    /** The sender deletes their own message while the chat can still be read; the text is wiped. */
    public static function deleteMessage(int $viewerId, int $pingId, int $messageId): void
    {
        $ping = self::requireChatAccess($viewerId, $pingId);
        if (strtotime($ping['expires_at'] . ' UTC') + self::CHAT_READ_GRACE < time()) {
            throw HttpException::notFound(__('pings.not_found'));
        }
        $message = Database::fetch(
            'SELECT sender_user_id FROM walk_ping_messages WHERE id = :id AND ping_id = :p AND deleted_at IS NULL',
            ['id' => $messageId, 'p' => $pingId]
        );
        if (!$message || (int) $message['sender_user_id'] !== $viewerId) {
            throw HttpException::notFound(__('pings.message_not_found'));
        }
        Database::execute(
            "UPDATE walk_ping_messages SET body = '', deleted_at = UTC_TIMESTAMP() WHERE id = :id",
            ['id' => $messageId]
        );
    }

    public static function postMessage(int $viewerId, int $pingId, array $input): array
    {
        $ping = self::requireChatAccess($viewerId, $pingId);
        if (!self::isOpen($ping)) {
            throw new HttpException(409, 'PING_CLOSED', __('pings.closed'));
        }
        $data = Validator::validate($input, ['body' => 'required|string|min:1|max:500']);
        RateLimiter::enforce('ping-msg:' . $viewerId, 30, 60);
        $id = Database::insert(
            'INSERT INTO walk_ping_messages (ping_id, sender_user_id, body, created_at) VALUES (:p, :u, :b, UTC_TIMESTAMP())',
            ['p' => $pingId, 'u' => $viewerId, 'b' => $data['body']]
        );
        return self::messages($viewerId, $pingId, $id - 1)[0];
    }

    /** Worker housekeeping: close expired pings, drop chats older than 7 days. */
    public static function housekeeping(): void
    {
        Database::execute('UPDATE walk_pings SET status = \'expired\' WHERE status = \'active\' AND expires_at <= UTC_TIMESTAMP()');
        Database::execute(
            'DELETE m FROM walk_ping_messages m JOIN walk_pings p ON p.id = m.ping_id WHERE p.expires_at < UTC_TIMESTAMP() - INTERVAL 7 DAY'
        );
    }

    private static function isOpen(array $ping): bool
    {
        return $ping['status'] === 'active' && strtotime($ping['expires_at'] . ' UTC') > time();
    }

    /** Creator, or a current buddy of the creator (blocked users are never buddies). */
    private static function requireVisible(int $viewerId, int $pingId): array
    {
        $ping = Database::fetch(
            "SELECT p.* FROM walk_pings p JOIN users u ON u.id = p.user_id AND u.status = 'active'
             WHERE p.id = :id AND p.status <> 'removed'",
            ['id' => $pingId]
        );
        if (!$ping || ((int) $ping['user_id'] !== $viewerId && !GraphService::areBuddies($viewerId, (int) $ping['user_id']))) {
            throw HttpException::notFound(__('pings.not_found'));
        }
        return $ping;
    }

    private static function requireChatAccess(int $viewerId, int $pingId): array
    {
        $ping = self::requireVisible($viewerId, $pingId);
        if ((int) $ping['user_id'] !== $viewerId && !Database::fetchValue(
            'SELECT 1 FROM walk_ping_responses WHERE ping_id = :p AND user_id = :u',
            ['p' => $pingId, 'u' => $viewerId]
        )) {
            throw HttpException::forbidden(__('pings.respond_first'));
        }
        return $ping;
    }

    private static function hydrate(array $rows, int $viewerId): array
    {
        if (!$rows) {
            return [];
        }
        $ids = array_map(static fn ($r) => (int) $r['id'], $rows);
        [$in, $params] = Database::in($ids, 'wp');
        $responses = [];
        foreach (Database::fetchAll("SELECT * FROM walk_ping_responses WHERE ping_id IN ({$in}) ORDER BY created_at", $params) as $r) {
            $responses[(int) $r['ping_id']][] = $r;
        }
        $userIds = array_map(static fn ($r) => (int) $r['user_id'], $rows);
        foreach ($responses as $list) {
            foreach ($list as $r) {
                $userIds[] = (int) $r['user_id'];
            }
        }
        $cards = UserCards::load($userIds);
        $cities = [];

        return array_map(static function (array $p) use ($responses, $cards, $viewerId, &$cities): array {
            $id = (int) $p['id'];
            $isMine = (int) $p['user_id'] === $viewerId;
            $list = $responses[$id] ?? [];
            $mine = null;
            $counts = ['in' => 0, 'maybe' => 0];
            foreach ($list as $r) {
                $counts[$r['status']]++;
                if ((int) $r['user_id'] === $viewerId) {
                    $mine = $r['status'];
                }
            }
            $cityId = $p['city_id'] !== null ? (int) $p['city_id'] : null;
            if ($cityId && !isset($cities[$cityId])) {
                $city = CityService::find($cityId);
                $cities[$cityId] = $city ? CityService::toApi($city) : null;
            }
            return [
                'id' => $id,
                'author' => $cards[(int) $p['user_id']] ?? UserCards::unknown((int) $p['user_id']),
                'message' => $p['message'],
                'area_label' => $p['area_label'],
                'city' => $cityId ? $cities[$cityId] : null,
                'status' => $p['status'] === 'active' && strtotime($p['expires_at'] . ' UTC') <= time() ? 'expired' : $p['status'],
                'expires_at' => iso8601($p['expires_at']),
                'created_at' => iso8601($p['created_at']),
                'is_mine' => $isMine,
                'counts' => $counts,
                'my_response' => $mine,
                // Only the creator sees who answered.
                'responders' => $isMine ? array_values(array_filter(array_map(
                    static fn ($r) => isset($cards[(int) $r['user_id']]) ? ['user' => $cards[(int) $r['user_id']], 'status' => $r['status']] : null,
                    $list
                ))) : null,
            ];
        }, $rows);
    }
}
