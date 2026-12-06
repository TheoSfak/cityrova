<?php

declare(strict_types=1);

namespace Cityrova\Modules\Message;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\Queue;
use Cityrova\Core\RateLimiter;
use Cityrova\Core\Validator;
use Cityrova\Modules\Media\MediaService;
use Cityrova\Modules\Push\PushService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Social\UserCards;
use Cityrova\Support\Cursor;

/**
 * Direct Messages (Phase 8, "DM expansion"): one-to-one conversations with text and a photo.
 *
 * Who may write to whom is the recipient's choice (user_privacy_settings.allow_messages_from):
 * their Walking Buddies (default), people they follow, or nobody. The rule is checked on every
 * message, so it covers replies too; history already exchanged stays readable. A block either way
 * hides the conversation from both people and stops all messages.
 *
 * Delivery works like the group walk chat: the app polls GET …/messages?after_id= every
 * poll_after_ms while a thread is open; push goes only to a recipient who is not looking at it,
 * once per burst, naming the sender and never the text.
 */
final class DirectMessageService
{
    public const POLL_MS = 5000;
    private const PUSH_DELAY_SECONDS = 5;
    private const ACTIVE_SECONDS = 15;
    private const NEW_CONVERSATIONS_PER_DAY = 30;

    /** Whether $senderId may send a message to $recipientId right now. */
    public static function canMessage(int $senderId, int $recipientId): bool
    {
        return self::refusal($senderId, $recipientId) === null;
    }

    /** null when allowed, otherwise the reason (for the API's error). */
    private static function refusal(int $senderId, int $recipientId): ?string
    {
        if ($senderId === $recipientId) {
            return 'self';
        }
        $row = Database::fetch(
            "SELECT u.status, COALESCE(s.allow_messages_from, 'buddies') AS allow_from FROM users u
             LEFT JOIN user_privacy_settings s ON s.user_id = u.id WHERE u.id = :id",
            ['id' => $recipientId]
        );
        if (!$row || $row['status'] !== 'active' || GraphService::blockedEither($senderId, $recipientId)) {
            return 'unavailable';
        }
        return match ($row['allow_from']) {
            'buddies' => GraphService::areBuddies($senderId, $recipientId) ? null : 'buddies_only',
            'following' => GraphService::isFollowing($recipientId, $senderId) ? null : 'following_only',
            default => 'nobody',
        };
    }

    // ------------------------------------------------------------------ conversations

    /** POST /conversations {user_id}: the conversation with that person, created on first use. */
    public static function open(int $viewerId, array $input): array
    {
        $data = Validator::validate($input, ['user_id' => 'required|int']);
        $otherId = (int) $data['user_id'];
        [$low, $high] = $viewerId < $otherId ? [$viewerId, $otherId] : [$otherId, $viewerId];
        $existing = Database::fetch('SELECT * FROM dm_conversations WHERE user_low_id = :l AND user_high_id = :h', ['l' => $low, 'h' => $high]);
        if ($existing && !GraphService::blockedEither($viewerId, $otherId)) {
            self::ensureMember((int) $existing['id'], $viewerId);
            return self::summary($existing, $viewerId);
        }
        self::requireAllowed($viewerId, $otherId);
        RateLimiter::enforce('dm-new:' . $viewerId, self::NEW_CONVERSATIONS_PER_DAY, 86400);
        $id = Database::transaction(static function () use ($low, $high): int {
            Database::execute(
                'INSERT IGNORE INTO dm_conversations (user_low_id, user_high_id, created_at) VALUES (:l, :h, UTC_TIMESTAMP())',
                ['l' => $low, 'h' => $high]
            );
            $id = (int) Database::fetchValue('SELECT id FROM dm_conversations WHERE user_low_id = :l AND user_high_id = :h', ['l' => $low, 'h' => $high]);
            foreach ([$low, $high] as $u) {
                Database::execute('INSERT IGNORE INTO dm_members (conversation_id, user_id) VALUES (:c, :u)', ['c' => $id, 'u' => $u]);
            }
            return $id;
        });
        return self::summary(self::find($id), $viewerId);
    }

    /** GET /conversations — newest first; conversations with blocked people and cleared ones are left out. */
    public static function inbox(int $viewerId, mixed $cursor, mixed $limit): array
    {
        $limit = Cursor::limit($limit, 30, 50);
        $rows = Database::fetchAll(
            'SELECT c.* FROM dm_conversations c
             JOIN dm_members me ON me.conversation_id = c.id AND me.user_id = :v
             WHERE c.last_message_id IS NOT NULL AND c.last_message_id > me.cleared_through_id AND c.last_message_id < :cur
               AND NOT EXISTS (SELECT 1 FROM user_blocks b
                   WHERE (b.blocker_user_id = :v2 AND b.blocked_user_id = IF(c.user_low_id = :v3, c.user_high_id, c.user_low_id))
                      OR (b.blocked_user_id = :v4 AND b.blocker_user_id = IF(c.user_low_id = :v5, c.user_high_id, c.user_low_id)))
             ORDER BY c.last_message_id DESC LIMIT ' . ($limit + 1),
            ['v' => $viewerId, 'v2' => $viewerId, 'v3' => $viewerId, 'v4' => $viewerId, 'v5' => $viewerId, 'cur' => Cursor::decode($cursor)]
        );
        [$rows, $next] = Cursor::page($rows, $limit, 'last_message_id');
        return [self::summaries($rows, $viewerId), $next];
    }

    /** Unread messages across all conversations (the app's badge). */
    public static function unreadCount(int $viewerId): int
    {
        return (int) Database::fetchValue(
            'SELECT COUNT(*) FROM dm_members me
             JOIN dm_conversations c ON c.id = me.conversation_id
             JOIN dm_messages m ON m.conversation_id = c.id AND m.id > GREATEST(me.last_read_message_id, me.cleared_through_id)
                  AND m.sender_user_id <> :v1 AND m.deleted_at IS NULL
             WHERE me.user_id = :v2' . GraphService::notBlockedSql('m.sender_user_id', $viewerId),
            ['v1' => $viewerId, 'v2' => $viewerId] + GraphService::notBlockedParams($viewerId)
        );
    }

    public static function show(int $viewerId, int $conversationId): array
    {
        return self::summary(self::requireMember($viewerId, $conversationId), $viewerId);
    }

    /** PATCH /conversations/{id} {muted} — no push for this conversation. */
    public static function update(int $viewerId, int $conversationId, array $input): array
    {
        $conversation = self::requireMember($viewerId, $conversationId);
        if (array_key_exists('muted', $input)) {
            Database::execute(
                'UPDATE dm_members SET muted = :m WHERE conversation_id = :c AND user_id = :u',
                ['m' => in_array($input['muted'], [true, 1, '1', 'true'], true) ? 1 : 0, 'c' => $conversationId, 'u' => $viewerId]
            );
        }
        return self::summary($conversation, $viewerId);
    }

    /** DELETE /conversations/{id} — clears it from my inbox and history; the other person keeps theirs. */
    public static function clear(int $viewerId, int $conversationId): void
    {
        $conversation = self::requireMember($viewerId, $conversationId);
        Database::execute(
            'UPDATE dm_members SET cleared_through_id = :m, last_read_message_id = GREATEST(last_read_message_id, :m2) WHERE conversation_id = :c AND user_id = :u',
            ['m' => (int) $conversation['last_message_id'], 'm2' => (int) $conversation['last_message_id'], 'c' => $conversationId, 'u' => $viewerId]
        );
    }

    // ------------------------------------------------------------------ messages

    /** @return array{0:list<array>,1:array<string,mixed>} messages oldest first, and polling meta */
    public static function messages(int $viewerId, int $conversationId, array $query): array
    {
        $conversation = self::requireMember($viewerId, $conversationId);
        $me = self::member($conversationId, $viewerId);
        $otherId = self::otherId($conversation, $viewerId);
        $limit = Cursor::limit($query['limit'] ?? null, 50, 100);
        $afterId = isset($query['after_id']) && ctype_digit((string) $query['after_id']) ? (int) $query['after_id'] : null;
        $beforeId = isset($query['before_id']) && ctype_digit((string) $query['before_id']) ? (int) $query['before_id'] : null;
        $floor = (int) $me['cleared_through_id'];

        $hasMoreBefore = false;
        if ($afterId !== null) {
            $rows = Database::fetchAll(
                'SELECT * FROM dm_messages WHERE conversation_id = :c AND id > :a ORDER BY id ASC LIMIT ' . ($limit + 1),
                ['c' => $conversationId, 'a' => max($afterId, $floor)]
            );
            $hasMoreAfter = count($rows) > $limit;
            $rows = array_slice($rows, 0, $limit);
        } else {
            $hasMoreAfter = false;
            $rows = Database::fetchAll(
                'SELECT * FROM dm_messages WHERE conversation_id = :c AND id > :f AND id < :b ORDER BY id DESC LIMIT ' . ($limit + 1),
                ['c' => $conversationId, 'f' => $floor, 'b' => $beforeId ?? PHP_INT_MAX]
            );
            $hasMoreBefore = count($rows) > $limit;
            $rows = array_reverse(array_slice($rows, 0, $limit));
        }

        $maxId = $rows ? (int) end($rows)['id'] : 0;
        Database::execute(
            'UPDATE dm_members SET last_polled_at = UTC_TIMESTAMP(), last_read_message_id = GREATEST(last_read_message_id, :m) WHERE conversation_id = :c AND user_id = :u',
            ['m' => $maxId, 'c' => $conversationId, 'u' => $viewerId]
        );
        $other = self::member($conversationId, $otherId);
        return [self::hydrate($rows, $viewerId), [
            'poll_after_ms' => self::POLL_MS,
            'last_id' => $maxId ?: $afterId,
            // Read receipt: the other person has seen everything up to this id.
            'other_read_through_id' => (int) ($other['last_read_message_id'] ?? 0),
            'can_send' => self::canMessage($viewerId, $otherId),
            'has_more_before' => $hasMoreBefore,
            'has_more_after' => $hasMoreAfter,
        ]];
    }

    public static function post(int $viewerId, int $conversationId, array $input): array
    {
        $conversation = self::requireMember($viewerId, $conversationId);
        $otherId = self::otherId($conversation, $viewerId);
        self::requireAllowed($viewerId, $otherId);
        $data = Validator::validate($input, ['body' => 'nullable|string|max:2000', 'media_id' => 'nullable|int']);
        $body = isset($data['body']) ? trim((string) $data['body']) : '';
        $mediaId = $data['media_id'] ?? null;
        if ($body === '' && !$mediaId) {
            throw new ValidationException(['body' => __('validation.required')]);
        }
        if ($mediaId) {
            MediaService::requireOwned($viewerId, $mediaId, 'media_id');
            if (MediaService::attached([$mediaId])) {
                throw new ValidationException(['media_id' => __('media.already_used')]);
            }
        }
        RateLimiter::enforce('dm-msg:' . $viewerId, 60, 60);
        $id = Database::transaction(static function () use ($conversationId, $viewerId, $otherId, $body, $mediaId): int {
            $id = Database::insert(
                'INSERT INTO dm_messages (conversation_id, sender_user_id, body, media_id, created_at) VALUES (:c, :u, :b, :m, UTC_TIMESTAMP())',
                ['c' => $conversationId, 'u' => $viewerId, 'b' => $body !== '' ? $body : null, 'm' => $mediaId]
            );
            Database::execute('UPDATE dm_conversations SET last_message_id = :m, last_message_at = UTC_TIMESTAMP() WHERE id = :c', ['m' => $id, 'c' => $conversationId]);
            Database::execute(
                'UPDATE dm_members SET last_read_message_id = :m, last_polled_at = UTC_TIMESTAMP() WHERE conversation_id = :c AND user_id = :u',
                ['m' => $id, 'c' => $conversationId, 'u' => $viewerId]
            );
            // A conversation the recipient cleared comes back to their inbox with the new message only.
            self::ensureMember($conversationId, $otherId);
            return $id;
        });
        Queue::push('dm.push', ['conversation_id' => $conversationId, 'message_id' => $id], 'push', self::PUSH_DELAY_SECONDS);
        return self::hydrate([Database::fetch('SELECT * FROM dm_messages WHERE id = :id', ['id' => $id])], $viewerId)[0];
    }

    /** The sender deletes a message for both people: the text and photo are erased, a tombstone stays. */
    public static function delete(int $viewerId, int $conversationId, int $messageId): void
    {
        self::requireMember($viewerId, $conversationId);
        $message = Database::fetch(
            'SELECT * FROM dm_messages WHERE id = :id AND conversation_id = :c AND deleted_at IS NULL',
            ['id' => $messageId, 'c' => $conversationId]
        );
        if (!$message) {
            throw HttpException::notFound(__('messages.not_found'));
        }
        if ((int) $message['sender_user_id'] !== $viewerId) {
            throw HttpException::forbidden(__('messages.own_only'));
        }
        self::erase([$messageId]);
    }

    /** Soft-deletes messages and purges their photos (sender, moderation, account deletion). */
    public static function erase(array $messageIds): void
    {
        $messageIds = array_values(array_filter(array_map('intval', $messageIds)));
        if (!$messageIds) {
            return;
        }
        [$in, $params] = Database::in($messageIds, 'dm');
        $media = array_map('intval', array_column(Database::fetchAll(
            "SELECT media_id FROM dm_messages WHERE id IN ({$in}) AND media_id IS NOT NULL",
            $params
        ), 'media_id'));
        Database::execute("UPDATE dm_messages SET body = NULL, media_id = NULL, deleted_at = UTC_TIMESTAMP() WHERE id IN ({$in})", $params);
        MediaService::purge($media);
    }

    /** Account deletion: every photo the user sent goes before the rows cascade away with the user. */
    public static function purgeUser(int $userId): void
    {
        $media = array_map('intval', array_column(Database::fetchAll(
            'SELECT m.media_id FROM dm_messages m JOIN dm_conversations c ON c.id = m.conversation_id
             WHERE (c.user_low_id = :u1 OR c.user_high_id = :u2) AND m.media_id IS NOT NULL',
            ['u1' => $userId, 'u2' => $userId]
        ), 'media_id'));
        Database::execute('DELETE FROM dm_conversations WHERE user_low_id = :u1 OR user_high_id = :u2', ['u1' => $userId, 'u2' => $userId]);
        MediaService::purge($media);
    }

    /** Worker (dm.push): push the recipient unless they are looking at the thread, muted it, or a newer message has its own job. */
    public static function deliverPush(int $conversationId, int $messageId): void
    {
        $conversation = self::find($conversationId);
        $message = Database::fetch('SELECT * FROM dm_messages WHERE id = :id AND deleted_at IS NULL', ['id' => $messageId]);
        if (!$conversation || !$message || (int) $conversation['last_message_id'] !== $messageId) {
            return;
        }
        $senderId = (int) $message['sender_user_id'];
        $recipientId = self::otherId($conversation, $senderId);
        $member = Database::fetch(
            "SELECT me.* FROM dm_members me JOIN users u ON u.id = me.user_id AND u.status = 'active'
             WHERE me.conversation_id = :c AND me.user_id = :u AND me.muted = 0 AND me.last_read_message_id < :m
               AND (me.last_polled_at IS NULL OR me.last_polled_at < UTC_TIMESTAMP() - INTERVAL :w SECOND)",
            ['c' => $conversationId, 'u' => $recipientId, 'm' => $messageId, 'w' => self::ACTIVE_SECONDS]
        );
        if (!$member || GraphService::blockedEither($senderId, $recipientId)) {
            return;
        }
        $sender = UserCards::one($senderId);
        PushService::sendLocalized(
            [$recipientId],
            static fn (): string => __('push.dm_message', ['name' => $sender['display_name'] ?? 'CITYROVA']),
            ['type' => 'dm_message', 'conversation_id' => (string) $conversationId, 'message_id' => (string) $messageId],
            'dm-' . $conversationId
        );
    }

    /** For reports: the message, if the reporter is in its conversation (else null). */
    public static function messageForMember(int $viewerId, int $messageId): ?array
    {
        $row = Database::fetch(
            'SELECT m.* FROM dm_messages m JOIN dm_members me ON me.conversation_id = m.conversation_id AND me.user_id = :v
             WHERE m.id = :id',
            ['v' => $viewerId, 'id' => $messageId]
        );
        return $row ?: null;
    }

    /** Export: the conversations of a user with the messages they sent (the other side's text is theirs). */
    public static function export(int $userId): array
    {
        $rows = Database::fetchAll(
            'SELECT c.id, c.user_low_id, c.user_high_id, c.created_at FROM dm_conversations c
             WHERE c.user_low_id = :u1 OR c.user_high_id = :u2 ORDER BY c.id',
            ['u1' => $userId, 'u2' => $userId]
        );
        $cards = UserCards::load(array_map(static fn ($c) => self::otherId($c, $userId), $rows));
        return array_map(static fn (array $c): array => [
            'with' => $cards[self::otherId($c, $userId)]['username'] ?? null,
            'started_at' => iso8601($c['created_at']),
            'my_messages' => array_map(static fn (array $m): array => [
                'body' => $m['body'],
                'photo' => $m['media_id'] !== null,
                'deleted' => $m['deleted_at'] !== null,
                'created_at' => iso8601($m['created_at']),
            ], Database::fetchAll(
                'SELECT body, media_id, deleted_at, created_at FROM dm_messages WHERE conversation_id = :c AND sender_user_id = :u ORDER BY id',
                ['c' => (int) $c['id'], 'u' => $userId]
            )),
        ], $rows);
    }

    // ------------------------------------------------------------------ helpers

    public static function find(int $id): ?array
    {
        return Database::fetch('SELECT * FROM dm_conversations WHERE id = :id', ['id' => $id]);
    }

    /** A conversation of the viewer's with someone they have not blocked (and who has not blocked them); else 404. */
    private static function requireMember(int $viewerId, int $conversationId): array
    {
        $conversation = self::find($conversationId);
        if (!$conversation || !in_array($viewerId, [(int) $conversation['user_low_id'], (int) $conversation['user_high_id']], true)
            || GraphService::blockedEither($viewerId, self::otherId($conversation, $viewerId))) {
            throw HttpException::notFound(__('messages.conversation_not_found'));
        }
        self::ensureMember($conversationId, $viewerId);
        return $conversation;
    }

    private static function requireAllowed(int $senderId, int $recipientId): void
    {
        $reason = self::refusal($senderId, $recipientId);
        if ($reason === 'unavailable' || $reason === 'self') {
            throw HttpException::notFound(__('social.user_not_found'));
        }
        if ($reason !== null) {
            throw new HttpException(403, 'MESSAGES_NOT_ALLOWED', __('messages.not_allowed_' . $reason));
        }
    }

    private static function ensureMember(int $conversationId, int $userId): void
    {
        Database::execute('INSERT IGNORE INTO dm_members (conversation_id, user_id) VALUES (:c, :u)', ['c' => $conversationId, 'u' => $userId]);
    }

    private static function member(int $conversationId, int $userId): ?array
    {
        return Database::fetch('SELECT * FROM dm_members WHERE conversation_id = :c AND user_id = :u', ['c' => $conversationId, 'u' => $userId]);
    }

    private static function otherId(array $conversation, int $viewerId): int
    {
        return (int) $conversation['user_low_id'] === $viewerId ? (int) $conversation['user_high_id'] : (int) $conversation['user_low_id'];
    }

    private static function summary(array $conversation, int $viewerId): array
    {
        return self::summaries([$conversation], $viewerId)[0];
    }

    private static function summaries(array $rows, int $viewerId): array
    {
        if (!$rows) {
            return [];
        }
        $others = array_map(static fn ($c) => self::otherId($c, $viewerId), $rows);
        $cards = UserCards::load($others);
        [$in, $params] = Database::in(array_map(static fn ($c) => (int) $c['id'], $rows), 'dc');
        $mine = [];
        foreach (Database::fetchAll("SELECT * FROM dm_members WHERE user_id = :v AND conversation_id IN ({$in})", $params + ['v' => $viewerId]) as $m) {
            $mine[(int) $m['conversation_id']] = $m;
        }
        $unread = [];
        foreach (Database::fetchAll(
            "SELECT m.conversation_id, COUNT(*) AS n FROM dm_messages m
             JOIN dm_members me ON me.conversation_id = m.conversation_id AND me.user_id = :v1
             WHERE m.conversation_id IN ({$in}) AND m.sender_user_id <> :v2 AND m.deleted_at IS NULL
               AND m.id > GREATEST(me.last_read_message_id, me.cleared_through_id)
             GROUP BY m.conversation_id",
            $params + ['v1' => $viewerId, 'v2' => $viewerId]
        ) as $u) {
            $unread[(int) $u['conversation_id']] = (int) $u['n'];
        }
        $lastIds = array_values(array_filter(array_map(static fn ($c) => (int) $c['last_message_id'], $rows)));
        $last = [];
        if ($lastIds) {
            [$in, $lastParams] = Database::in($lastIds, 'dl');
            foreach (Database::fetchAll("SELECT * FROM dm_messages WHERE id IN ({$in})", $lastParams) as $m) {
                $last[(int) $m['id']] = $m;
            }
        }
        return array_map(static function (array $c) use ($viewerId, $cards, $mine, $unread, $last): array {
            $id = (int) $c['id'];
            $otherId = self::otherId($c, $viewerId);
            $me = $mine[$id] ?? ['cleared_through_id' => 0, 'muted' => 0];
            $m = $last[(int) $c['last_message_id']] ?? null;
            $visible = $m !== null && (int) $m['id'] > (int) $me['cleared_through_id'];
            return [
                'id' => $id,
                'with' => $cards[$otherId] ?? UserCards::unknown($otherId),
                'last_message' => $visible ? [
                    'id' => (int) $m['id'],
                    'is_mine' => (int) $m['sender_user_id'] === $viewerId,
                    'preview' => $m['deleted_at'] !== null ? null : ($m['body'] !== null ? mb_substr((string) $m['body'], 0, 120) : null),
                    'has_photo' => $m['deleted_at'] === null && $m['media_id'] !== null,
                    'deleted' => $m['deleted_at'] !== null,
                    'created_at' => iso8601($m['created_at']),
                ] : null,
                'unread_count' => $unread[$id] ?? 0,
                'muted' => (bool) $me['muted'],
                'can_send' => self::canMessage($viewerId, $otherId),
            ];
        }, $rows);
    }

    private static function hydrate(array $rows, int $viewerId): array
    {
        if (!$rows) {
            return [];
        }
        $cards = UserCards::load(array_map(static fn ($r) => (int) $r['sender_user_id'], $rows));
        $mediaIds = array_values(array_filter(array_map(static fn ($r) => (int) $r['media_id'], $rows)));
        $media = [];
        if ($mediaIds) {
            [$in, $params] = Database::in($mediaIds, 'dmm');
            foreach (Database::fetchAll("SELECT * FROM media_files WHERE id IN ({$in}) AND deleted_at IS NULL", $params) as $m) {
                $media[(int) $m['id']] = MediaService::toApi($m);
            }
        }
        return array_map(static function (array $m) use ($cards, $media, $viewerId): array {
            $deleted = $m['deleted_at'] !== null;
            $mine = (int) $m['sender_user_id'] === $viewerId;
            return [
                'id' => (int) $m['id'],
                'sender' => $cards[(int) $m['sender_user_id']] ?? UserCards::unknown((int) $m['sender_user_id']),
                'body' => $deleted ? null : $m['body'],
                'media' => !$deleted && $m['media_id'] !== null ? ($media[(int) $m['media_id']] ?? null) : null,
                'deleted' => $deleted,
                'is_mine' => $mine,
                'can_delete' => !$deleted && $mine,
                'created_at' => iso8601($m['created_at']),
            ];
        }, $rows);
    }
}
