<?php

declare(strict_types=1);

namespace Cityrova\Modules\Ping;

use Cityrova\Core\Database;
use Cityrova\Core\Queue;
use Cityrova\Modules\Walk\LocationShareService;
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
 * It carries an area label, never coordinates. One active ping to all buddies per user.
 * A ping can also go to one buddy (invitee_user_id): only the two of them see it, the invitee may
 * chat at once, and there is one active invite per pair.
 * Or to some buddies (is_group, walk_ping_invitees): only they and the author see it, only the author sees who
 * else was asked, and the chat opens to those who answer, as with a ping to all. One active group ping per user.
 * The mini chat is open to the creator, the invitee and responders until expiry, readable for 24h after.
 * The app polls the chat every 2 s while it is open; a push goes to the others who are not looking.
 */
final class PingService
{
    private const DEFAULT_TTL_MIN = 120;
    private const CHAT_READ_GRACE = 86400;
    public const POLL_MS = 2000;
    private const PUSH_DELAY_SECONDS = 5;
    private const ACTIVE_SECONDS = 15;
    /** How often the open app asks for news of answers: soon after something happened, and later on. */
    private const PULSE_MS = 5000;
    private const PULSE_SLOW_MS = 20000;
    private const PULSE_FRESH_SECONDS = 600;
    /** How many people one invitation can name. */
    public const MAX_INVITEES = 20;

    public static function create(int $userId, array $input): array
    {
        $data = Validator::validate($input, [
            'message' => 'required|string|min:2|max:200',
            'area_label' => 'nullable|string|max:80',
            'city_id' => 'nullable|int',
            'duration_minutes' => 'int',
            'invitee_user_id' => 'nullable|int',
        ]);
        $inviteeId = !empty($data['invitee_user_id']) ? (int) $data['invitee_user_id'] : null;
        $field = 'invitee_user_id';
        $group = [];
        if ($inviteeId === null && isset($input['invitee_user_ids'])) {
            $field = 'invitee_user_ids';
            $group = self::inviteeIds($input['invitee_user_ids']);
            if (count($group) === 1) { // one person is the invitation to one, whichever way it was asked for
                $inviteeId = $group[0];
                $group = [];
            }
        }
        foreach ($inviteeId !== null ? [$inviteeId] : $group as $id) {
            if ($id === $userId || !GraphService::areBuddies($userId, $id)
                || !Database::fetchValue("SELECT 1 FROM users WHERE id = :id AND status = 'active'", ['id' => $id])) {
                throw new \Cityrova\Core\Http\ValidationException([$field => __('pings.buddies_only')]);
            }
        }
        if (!empty($data['city_id']) && !CityService::isActive($data['city_id'])) {
            throw new \Cityrova\Core\Http\ValidationException(['city_id' => __('validation.city')]);
        }
        $minutes = max(30, min(240, (int) ($data['duration_minutes'] ?? self::DEFAULT_TTL_MIN)));
        if ($group && self::activeGroup($userId)) {
            throw new HttpException(409, 'GROUP_ACTIVE', __('pings.group_active'));
        }
        if ($inviteeId === null && !$group && self::activeFor($userId)) {
            throw new HttpException(409, 'PING_ACTIVE', __('pings.already_active'));
        }
        if ($inviteeId !== null && self::activeInvite($userId, $inviteeId)) {
            throw new HttpException(409, 'INVITE_ACTIVE', __('pings.invite_active'));
        }
        RateLimiter::enforce(($inviteeId === null ? 'ping-create:' : 'ping-invite:') . $userId, $inviteeId === null ? 10 : 30, 86400);
        $cityId = $data['city_id'] ?? Database::fetchValue('SELECT city_id FROM user_profiles WHERE user_id = :u', ['u' => $userId]);

        $pingId = Database::transaction(static function () use ($userId, $inviteeId, $group, $cityId, $data, $minutes): int {
            $id = Database::insert(
                'INSERT INTO walk_pings (user_id, invitee_user_id, is_group, city_id, area_label, message, expires_at, status, created_at)
                 VALUES (:u, :i, :g, :c, :a, :m, UTC_TIMESTAMP() + INTERVAL :t MINUTE, \'active\', UTC_TIMESTAMP())',
                ['u' => $userId, 'i' => $inviteeId, 'g' => $group ? 1 : 0, 'c' => $cityId !== null ? (int) $cityId : null, 'a' => $data['area_label'] ?? null, 'm' => $data['message'], 't' => $minutes]
            );
            foreach ($group as $invited) {
                Database::execute('INSERT INTO walk_ping_invitees (ping_id, user_id) VALUES (:p, :u)', ['p' => $id, 'u' => $invited]);
            }
            return $id;
        });
        if ($inviteeId !== null || $group) {
            // Those invited hear about it unless they turned walk invitations off or muted the author.
            foreach ($group ?: [$inviteeId] as $id) {
                $wants = Database::fetchValue(
                    'SELECT 1 FROM user_privacy_settings s WHERE s.user_id = :i AND s.allow_walk_pings = 1
                       AND NOT EXISTS (SELECT 1 FROM user_mutes m WHERE m.muter_user_id = :i2 AND m.muted_user_id = :u)',
                    ['i' => $id, 'i2' => $id, 'u' => $userId]
                );
                if ($wants) {
                    NotificationService::notify($id, 'walk_invite', $userId, ['ping_id' => $pingId]);
                }
            }
            return self::show($userId, $pingId);
        }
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

    /** @return list<int> the people named in a request, each once */
    private static function inviteeIds(mixed $value): array
    {
        $ids = is_array($value) ? array_map(static fn ($v) => is_scalar($v) ? (int) $v : 0, array_values($value)) : [0];
        $ids = array_values(array_unique($ids));
        if (!$ids || min($ids) < 1) {
            throw new \Cityrova\Core\Http\ValidationException(['invitee_user_ids' => __('pings.pick_people')]);
        }
        if (count($ids) > self::MAX_INVITEES) {
            throw new \Cityrova\Core\Http\ValidationException(['invitee_user_ids' => __('pings.too_many_people', ['n' => self::MAX_INVITEES])]);
        }
        return $ids;
    }

    /** The person's active ping to some of their buddies, if any. */
    public static function activeGroup(int $userId): ?array
    {
        return Database::fetch(
            'SELECT * FROM walk_pings WHERE user_id = :u AND is_group = 1 AND status = \'active\' AND expires_at > UTC_TIMESTAMP() ORDER BY id DESC LIMIT 1',
            ['u' => $userId]
        );
    }

    /** The person's active ping to all their buddies (invites to one person or to some are not counted). */
    public static function activeFor(int $userId): ?array
    {
        return Database::fetch(
            'SELECT * FROM walk_pings WHERE user_id = :u AND invitee_user_id IS NULL AND is_group = 0 AND status = \'active\' AND expires_at > UTC_TIMESTAMP() ORDER BY id DESC LIMIT 1',
            ['u' => $userId]
        );
    }

    /** The person's active invite to this one buddy, if any. */
    public static function activeInvite(int $userId, int $inviteeId): ?array
    {
        return Database::fetch(
            'SELECT * FROM walk_pings WHERE user_id = :u AND invitee_user_id = :i AND status = \'active\' AND expires_at > UTC_TIMESTAMP() ORDER BY id DESC LIMIT 1',
            ['u' => $userId, 'i' => $inviteeId]
        );
    }

    /**
     * Active pings from my buddies (who still have me as a buddy, and whom I have not muted) plus my own:
     * mine first, then invites to me by name, then the rest. An invite to someone else never shows.
     */
    public static function list(int $viewerId): array
    {
        $rows = Database::fetchAll(
            "SELECT p.* FROM walk_pings p JOIN users u ON u.id = p.user_id AND u.status = 'active'
             WHERE p.status = 'active' AND p.expires_at > UTC_TIMESTAMP()
               AND (p.user_id = :v1 OR (
                    ((p.invitee_user_id IS NULL AND p.is_group = 0) OR p.invitee_user_id = :v6
                     OR (p.is_group = 1 AND EXISTS (SELECT 1 FROM walk_ping_invitees i WHERE i.ping_id = p.id AND i.user_id = :v8)))
                AND EXISTS (SELECT 1 FROM user_follows a WHERE a.follower_user_id = :v2 AND a.followed_user_id = p.user_id AND a.status = 'accepted')
                AND EXISTS (SELECT 1 FROM user_follows b WHERE b.follower_user_id = p.user_id AND b.followed_user_id = :v3 AND b.status = 'accepted')
                AND NOT EXISTS (SELECT 1 FROM user_mutes m WHERE m.muter_user_id = :v5 AND m.muted_user_id = p.user_id)))
             ORDER BY (p.user_id = :v4) DESC, (p.is_group = 1 OR p.invitee_user_id <=> :v7) DESC, p.id DESC LIMIT 50",
            ['v1' => $viewerId, 'v2' => $viewerId, 'v3' => $viewerId, 'v4' => $viewerId, 'v5' => $viewerId, 'v6' => $viewerId, 'v7' => $viewerId, 'v8' => $viewerId]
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
            // Leaving the invite also ends any "where I am" shares with its people.
            if ($ping['invitee_user_id'] === null || (int) $ping['invitee_user_id'] !== $viewerId) {
                LocationShareService::endForPingUser($pingId, $viewerId);
            }
        } else {
            $changed = Database::execute(
                'INSERT INTO walk_ping_responses (ping_id, user_id, status, created_at, updated_at)
                 VALUES (:p, :u, :s, UTC_TIMESTAMP(), UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE seen_at = IF(status = VALUES(status), seen_at, NULL), status = VALUES(status), updated_at = UTC_TIMESTAMP()',
                ['p' => $pingId, 'u' => $viewerId, 's' => $status]
            );
            if ($changed > 0) {
                NotificationService::notify((int) $ping['user_id'], 'ping_response', $viewerId, ['ping_id' => $pingId, 'status' => $status]);
            }
        }
        return self::show($viewerId, $pingId);
    }

    /**
     * The one who invited tells these people that their answer was seen and that they are expected.
     * Each person hears it once per answer.
     * @param mixed $userIds list of ids of people who answered
     */
    public static function seen(int $userId, int $pingId, mixed $userIds): array
    {
        $ping = self::requireVisible($userId, $pingId);
        if ((int) $ping['user_id'] !== $userId) {
            throw HttpException::notFound(__('pings.not_found'));
        }
        if (!self::isOpen($ping)) {
            throw new HttpException(409, 'PING_CLOSED', __('pings.closed'));
        }
        $ids = is_array($userIds) ? array_slice(array_values(array_unique(array_filter(array_map(static fn ($v) => is_scalar($v) ? (int) $v : 0, $userIds)))), 0, 100) : [];
        if (!$ids) {
            throw new \Cityrova\Core\Http\ValidationException(['user_ids' => __('validation.required')]);
        }
        foreach ($ids as $id) {
            $changed = Database::execute(
                'UPDATE walk_ping_responses SET seen_at = UTC_TIMESTAMP() WHERE ping_id = :p AND user_id = :u AND seen_at IS NULL',
                ['p' => $pingId, 'u' => $id]
            );
            if ($changed > 0) {
                NotificationService::notify($id, 'ping_seen', $userId, ['ping_id' => $pingId]);
                NotificationService::readPingAnswer($userId, $id, $pingId);
            }
        }
        return self::show($userId, $pingId);
    }

    /**
     * What the open app shows on top of any screen: answers to my open pings that I have not said I saw, and
     * my own answers that were seen. poll_after_ms says when to ask again; null while nobody is waiting for anything.
     */
    public static function pulse(int $userId): array
    {
        $mine = Database::fetchAll(
            "SELECT p.id, p.message, p.invitee_user_id, p.created_at AS asked_at,
                    IF(p.is_group = 1, (SELECT COUNT(*) FROM walk_ping_invitees i WHERE i.ping_id = p.id), NULL) AS invited,
                    r.user_id AS person_id, r.status AS answer, r.updated_at, r.seen_at
             FROM walk_pings p LEFT JOIN walk_ping_responses r ON r.ping_id = p.id
             WHERE p.user_id = :u AND p.status = 'active' AND p.expires_at > UTC_TIMESTAMP()
             ORDER BY r.updated_at, r.user_id",
            ['u' => $userId]
        );
        $theirs = Database::fetchAll(
            "SELECT p.id, p.message, p.user_id AS person_id, r.updated_at, r.seen_at
             FROM walk_ping_responses r JOIN walk_pings p ON p.id = r.ping_id
             WHERE r.user_id = :u AND p.status = 'active' AND p.expires_at > UTC_TIMESTAMP()
             ORDER BY r.seen_at",
            ['u' => $userId]
        );
        $people = array_filter(array_map('intval', array_merge(array_column($mine, 'person_id'), array_column($theirs, 'person_id'))));
        $cards = $people ? UserCards::load(array_values(array_unique($people))) : [];
        $item = static fn (array $r): array => [
            'ping' => ['id' => (int) $r['id'], 'message' => $r['message']],
            'user' => $cards[(int) $r['person_id']],
            'answered_at' => iso8601($r['updated_at']),
        ];
        $answers = $seen = [];
        $waiting = false;
        $last = 0;
        $settled = []; // per ping: the people who said "in" and heard that it was seen
        foreach ($mine as $r) {
            $settled[$r['id']] = ($settled[$r['id']] ?? 0) + ($r['seen_at'] !== null && $r['answer'] === 'in' ? 1 : 0);
        }
        foreach ($mine as $r) {
            // A ping to all may always get one more answer; an invite by name ends when all its people are settled.
            $invited = $r['invitee_user_id'] !== null ? 1 : ($r['invited'] !== null ? (int) $r['invited'] : PHP_INT_MAX);
            if ($settled[$r['id']] < $invited) {
                $waiting = true;
                $last = max($last, strtotime($r['asked_at'] . ' UTC'), $r['updated_at'] !== null ? strtotime($r['updated_at'] . ' UTC') : 0);
            }
            if ($r['person_id'] !== null && $r['seen_at'] === null && isset($cards[(int) $r['person_id']])) {
                $answers[] = $item($r) + ['status' => $r['answer']];
            }
        }
        foreach ($theirs as $r) {
            if ($r['seen_at'] === null) {
                $waiting = true;
                $last = max($last, strtotime($r['updated_at'] . ' UTC'));
            } elseif (isset($cards[(int) $r['person_id']])) {
                $seen[] = $item($r) + ['seen_at' => iso8601($r['seen_at'])];
            }
        }
        return [
            'answers' => $answers,
            'seen' => $seen,
            'poll_after_ms' => !$waiting ? null : (time() - $last < self::PULSE_FRESH_SECONDS ? self::PULSE_MS : self::PULSE_SLOW_MS),
        ];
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
        LocationShareService::endForPing($pingId);
        // Whoever said they are coming hears that it is off, and so does the person it was for.
        $told = array_map('intval', array_column(Database::fetchAll('SELECT user_id FROM walk_ping_responses WHERE ping_id = :p', ['p' => $pingId]), 'user_id'));
        $invitee = Database::fetchValue('SELECT invitee_user_id FROM walk_pings WHERE id = :p', ['p' => $pingId]);
        if ($invitee !== null) {
            $told[] = (int) $invitee;
        }
        foreach (Database::fetchAll('SELECT user_id FROM walk_ping_invitees WHERE ping_id = :p', ['p' => $pingId]) as $row) {
            $told[] = (int) $row['user_id'];
        }
        foreach (array_unique($told) as $who) {
            NotificationService::notify($who, 'ping_cancelled', $userId, ['ping_id' => $pingId]);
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
        self::markRead($pingId, $viewerId, $items ? end($items)['id'] : 0);
        $open = self::isOpen($ping);
        return [$items, [
            'chat_open' => $open,
            'last_id' => $items ? end($items)['id'] : null,
            'deleted_ids' => $deleted,
            'poll_after_ms' => $open ? self::POLL_MS : null,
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
        Queue::push('ping.chat_push', ['ping_id' => $pingId, 'message_id' => $id], 'push', self::PUSH_DELAY_SECONDS);
        return self::messages($viewerId, $pingId, $id - 1)[0];
    }

    /** Remembers that the viewer is on the chat screen now and has read up to messageId. */
    private static function markRead(int $pingId, int $userId, int $messageId): void
    {
        Database::execute(
            'INSERT INTO walk_ping_reads (ping_id, user_id, last_read_message_id, last_polled_at) VALUES (:p, :u, :m, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE last_read_message_id = GREATEST(last_read_message_id, VALUES(last_read_message_id)), last_polled_at = UTC_TIMESTAMP()',
            ['p' => $pingId, 'u' => $userId, 'm' => $messageId]
        );
    }

    /**
     * Worker (ping.chat_push): push the chat's other people who are not looking at it. A burst is one
     * push: the job fires only if its message is still the newest a few seconds later. The text names
     * the sender, never the message.
     */
    public static function deliverPush(int $pingId, int $messageId): void
    {
        $ping = Database::fetch('SELECT * FROM walk_pings WHERE id = :id', ['id' => $pingId]);
        if (!$ping || !self::isOpen($ping)) {
            return;
        }
        $latest = (int) Database::fetchValue('SELECT MAX(id) FROM walk_ping_messages WHERE ping_id = :p AND deleted_at IS NULL', ['p' => $pingId]);
        if ($latest !== $messageId) {
            return;
        }
        $senderId = (int) Database::fetchValue('SELECT sender_user_id FROM walk_ping_messages WHERE id = :id', ['id' => $messageId]);
        $people = array_values(array_diff(self::people($ping), [$senderId]));
        if (!$people) {
            return;
        }
        [$in, $params] = Database::in($people, 'pp');
        $recipients = array_map('intval', array_column(Database::fetchAll(
            "SELECT u.id FROM users u LEFT JOIN walk_ping_reads r ON r.ping_id = :p AND r.user_id = u.id
             WHERE u.id IN ({$in}) AND u.status = 'active'
               AND (r.user_id IS NULL OR (r.last_read_message_id < :m
                    AND (r.last_polled_at IS NULL OR r.last_polled_at < UTC_TIMESTAMP() - INTERVAL :w SECOND)))"
            . GraphService::notBlockedSql('u.id', $senderId),
            $params + ['p' => $pingId, 'm' => $messageId, 'w' => self::ACTIVE_SECONDS] + GraphService::notBlockedParams($senderId)
        ), 'id'));
        if (!$recipients) {
            return;
        }
        $sender = UserCards::one($senderId);
        PushService::sendLocalized(
            $recipients,
            static fn (): string => __('push.ping_message', ['name' => $sender['display_name'] ?? 'CITYROVA']),
            ['type' => 'ping_message', 'ping_id' => (string) $pingId, 'message_id' => (string) $messageId, 'actor_id' => (string) $senderId],
            'ping-' . $pingId . '-chat'
        );
    }

    /** Worker housekeeping: close expired pings, drop chats older than 7 days. */
    public static function housekeeping(): void
    {
        Database::execute('UPDATE walk_pings SET status = \'expired\' WHERE status = \'active\' AND expires_at <= UTC_TIMESTAMP()');
        Database::execute(
            'DELETE m FROM walk_ping_messages m JOIN walk_pings p ON p.id = m.ping_id WHERE p.expires_at < UTC_TIMESTAMP() - INTERVAL 7 DAY'
        );
        Database::execute(
            'DELETE r FROM walk_ping_reads r JOIN walk_pings p ON p.id = r.ping_id WHERE p.expires_at < UTC_TIMESTAMP() - INTERVAL 7 DAY'
        );
    }

    /**
     * For the meet-up map: the ping (403/404 unless the viewer may use its chat), whether it is still open,
     * and its people: the author, the invitee and whoever answered.
     */
    public static function meetContext(int $viewerId, int $pingId): array
    {
        $ping = self::requireChatAccess($viewerId, $pingId);
        return [$ping, self::isOpen($ping), self::people($ping)];
    }

    /** The author, the invitee (if any) and everyone who answered. */
    private static function people(array $ping): array
    {
        $people = array_map('intval', array_column(Database::fetchAll('SELECT user_id FROM walk_ping_responses WHERE ping_id = :p', ['p' => (int) $ping['id']]), 'user_id'));
        $people[] = (int) $ping['user_id'];
        if ($ping['invitee_user_id'] !== null) {
            $people[] = (int) $ping['invitee_user_id'];
        }
        return array_values(array_unique($people));
    }

    private static function isOpen(array $ping): bool
    {
        return $ping['status'] === 'active' && strtotime($ping['expires_at'] . ' UTC') > time();
    }

    /** Creator, or a current buddy of the creator (blocked users are never buddies); an invite by name only the people it names. */
    private static function requireVisible(int $viewerId, int $pingId): array
    {
        $ping = Database::fetch(
            "SELECT p.* FROM walk_pings p JOIN users u ON u.id = p.user_id AND u.status = 'active'
             WHERE p.id = :id AND p.status <> 'removed'",
            ['id' => $pingId]
        );
        if (!$ping || ((int) $ping['user_id'] !== $viewerId && (
            ($ping['invitee_user_id'] !== null && (int) $ping['invitee_user_id'] !== $viewerId)
            || ($ping['is_group'] && !Database::fetchValue('SELECT 1 FROM walk_ping_invitees WHERE ping_id = :p AND user_id = :u', ['p' => $pingId, 'u' => $viewerId]))
            || !GraphService::areBuddies($viewerId, (int) $ping['user_id'])))) {
            throw HttpException::notFound(__('pings.not_found'));
        }
        return $ping;
    }

    private static function requireChatAccess(int $viewerId, int $pingId): array
    {
        $ping = self::requireVisible($viewerId, $pingId);
        $isInvitee = $ping['invitee_user_id'] !== null && (int) $ping['invitee_user_id'] === $viewerId;
        if ((int) $ping['user_id'] !== $viewerId && !$isInvitee && !Database::fetchValue(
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
        $invited = [];
        if (array_filter(array_column($rows, 'is_group'))) {
            foreach (Database::fetchAll("SELECT ping_id, user_id FROM walk_ping_invitees WHERE ping_id IN ({$in}) ORDER BY user_id", $params) as $r) {
                $invited[(int) $r['ping_id']][] = (int) $r['user_id'];
            }
        }
        $userIds = array_merge(array_map(static fn ($r) => (int) $r['user_id'], $rows), ...array_values($invited));
        foreach ($rows as $r) {
            if ($r['invitee_user_id'] !== null) {
                $userIds[] = (int) $r['invitee_user_id'];
            }
        }
        foreach ($responses as $list) {
            foreach ($list as $r) {
                $userIds[] = (int) $r['user_id'];
            }
        }
        $cards = UserCards::load($userIds);
        $cities = [];

        return array_map(static function (array $p) use ($responses, $invited, $cards, $viewerId, &$cities): array {
            $id = (int) $p['id'];
            $isMine = (int) $p['user_id'] === $viewerId;
            $list = $responses[$id] ?? [];
            $mine = null;
            $mineSeen = false;
            $counts = ['in' => 0, 'maybe' => 0];
            foreach ($list as $r) {
                $counts[$r['status']]++;
                if ((int) $r['user_id'] === $viewerId) {
                    $mine = $r['status'];
                    $mineSeen = $r['seen_at'] !== null;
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
                // An invite to one person: who it is for (only its two people ever see it).
                'invitee' => $p['invitee_user_id'] !== null ? ($cards[(int) $p['invitee_user_id']] ?? UserCards::unknown((int) $p['invitee_user_id'])) : null,
                // An invite to some: how many were asked; who they are is for its author only.
                'invited_count' => $p['is_group'] ? count($invited[$id] ?? []) : null,
                'invitees' => $p['is_group'] && $isMine ? array_values(array_intersect_key($cards, array_flip($invited[$id] ?? []))) : null,
                'can_chat' => $isMine || $mine !== null || ($p['invitee_user_id'] !== null && (int) $p['invitee_user_id'] === $viewerId),
                'counts' => $counts,
                'my_response' => $mine,
                // The one who invited said they saw it and are waiting.
                'my_response_seen' => $mineSeen,
                // Only the creator sees who answered.
                'responders' => $isMine ? array_values(array_filter(array_map(
                    static fn ($r) => isset($cards[(int) $r['user_id']]) ? ['user' => $cards[(int) $r['user_id']], 'status' => $r['status'], 'seen' => $r['seen_at'] !== null] : null,
                    $list
                ))) : null,
            ];
        }, $rows);
    }
}
