<?php

declare(strict_types=1);

namespace Cityrova\Modules\Event;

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
 * MVP Event Group Chat: everyone going (organizer included) is in it automatically.
 *
 * Smart polling: the app polls GET …/messages?after_id=<last id> every poll_after_ms (5 s, inside
 * the spec's 4–6 s) only while the chat screen is open, and stops when meta.chat_open is false.
 * Each poll stamps last_polled_at; push goes only to members who have not polled in the last
 * 15 s, i.e. who are not looking at the chat. Bursts are coalesced: a push job only fires if its
 * message is still the newest one a few seconds later.
 *
 * The chat turns read-only 48 h after the walk ends (at once if the walk is cancelled).
 */
final class EventChatService
{
    public const POLL_MS = 5000;
    private const PUSH_DELAY_SECONDS = 5;
    private const ACTIVE_SECONDS = 15;

    /** @return array{0:list<array>,1:array<string,mixed>} messages oldest first, and polling meta */
    public static function messages(int $viewerId, int $eventId, array $query): array
    {
        $event = self::requireAccess($viewerId, $eventId);
        $limit = Cursor::limit($query['limit'] ?? null, 50, 100);
        $afterId = isset($query['after_id']) && ctype_digit((string) $query['after_id']) ? (int) $query['after_id'] : null;
        $beforeId = isset($query['before_id']) && ctype_digit((string) $query['before_id']) ? (int) $query['before_id'] : null;
        $notBlocked = GraphService::notBlockedSql('m.sender_user_id', $viewerId);
        $params = ['e' => $eventId] + GraphService::notBlockedParams($viewerId);

        $hasMoreBefore = false;
        $hasMoreAfter = false;
        if ($afterId !== null) {
            $rows = Database::fetchAll(
                "SELECT m.* FROM walk_event_messages m WHERE m.event_id = :e AND m.id > :a{$notBlocked} ORDER BY m.id ASC LIMIT " . ($limit + 1),
                $params + ['a' => $afterId]
            );
            $hasMoreAfter = count($rows) > $limit;
            $rows = array_slice($rows, 0, $limit);
        } else {
            $rows = Database::fetchAll(
                "SELECT m.* FROM walk_event_messages m WHERE m.event_id = :e AND m.id < :b{$notBlocked} ORDER BY m.id DESC LIMIT " . ($limit + 1),
                $params + ['b' => $beforeId ?? PHP_INT_MAX]
            );
            $hasMoreBefore = count($rows) > $limit;
            $rows = array_reverse(array_slice($rows, 0, $limit));
        }

        $maxId = $rows ? (int) end($rows)['id'] : 0;
        Database::execute(
            'UPDATE walk_event_participants SET last_polled_at = UTC_TIMESTAMP(), last_read_message_id = GREATEST(last_read_message_id, :m)
             WHERE event_id = :e AND user_id = :u',
            ['m' => $maxId, 'e' => $eventId, 'u' => $viewerId]
        );
        $open = EventService::chatOpen($event);
        return [self::hydrate($rows, $viewerId, (int) $event['organizer_user_id']), [
            'chat_open' => $open,
            'closes_at' => iso8601($event['chat_closes_at']),
            'poll_after_ms' => $open ? self::POLL_MS : null,
            'last_id' => $maxId ?: $afterId,
            'has_more_before' => $hasMoreBefore,
            'has_more_after' => $hasMoreAfter,
        ]];
    }

    public static function post(int $viewerId, int $eventId, array $input): array
    {
        $event = self::requireAccess($viewerId, $eventId);
        if (!EventService::chatOpen($event)) {
            throw new HttpException(409, 'CHAT_CLOSED', __('events.chat_closed'));
        }
        $data = Validator::validate($input, ['body' => 'nullable|string|max:1000', 'media_id' => 'nullable|int']);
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
        RateLimiter::enforce('event-msg:' . $viewerId, 30, 60);
        $id = Database::insert(
            'INSERT INTO walk_event_messages (event_id, sender_user_id, body, media_id, created_at) VALUES (:e, :u, :b, :m, UTC_TIMESTAMP())',
            ['e' => $eventId, 'u' => $viewerId, 'b' => $body !== '' ? $body : null, 'm' => $mediaId]
        );
        Database::execute(
            'UPDATE walk_event_participants SET last_read_message_id = :m, last_polled_at = UTC_TIMESTAMP() WHERE event_id = :e AND user_id = :u',
            ['m' => $id, 'e' => $eventId, 'u' => $viewerId]
        );
        Queue::push('event.chat_push', ['event_id' => $eventId, 'message_id' => $id], 'push', self::PUSH_DELAY_SECONDS);
        $row = Database::fetch('SELECT * FROM walk_event_messages WHERE id = :id', ['id' => $id]);
        return self::hydrate([$row], $viewerId, (int) $event['organizer_user_id'])[0];
    }

    /** The sender or the organizer. The text and photo are erased; a tombstone stays in the thread. */
    public static function delete(int $viewerId, int $eventId, int $messageId): void
    {
        $event = self::requireAccess($viewerId, $eventId);
        $message = Database::fetch(
            'SELECT * FROM walk_event_messages WHERE id = :id AND event_id = :e AND deleted_at IS NULL',
            ['id' => $messageId, 'e' => $eventId]
        );
        if (!$message) {
            throw HttpException::notFound(__('events.message_not_found'));
        }
        if ((int) $message['sender_user_id'] !== $viewerId && (int) $event['organizer_user_id'] !== $viewerId) {
            throw HttpException::forbidden(__('events.organizer_only'));
        }
        self::erase([$messageId]);
    }

    /** Soft-deletes messages and purges their photos. */
    public static function erase(array $messageIds): void
    {
        if (!$messageIds) {
            return;
        }
        [$in, $params] = Database::in(array_map('intval', $messageIds), 'em');
        $media = array_map('intval', array_column(Database::fetchAll(
            "SELECT media_id FROM walk_event_messages WHERE id IN ({$in}) AND media_id IS NOT NULL",
            $params
        ), 'media_id'));
        Database::execute("UPDATE walk_event_messages SET body = NULL, media_id = NULL, deleted_at = UTC_TIMESTAMP() WHERE id IN ({$in})", $params);
        MediaService::purge($media);
    }

    /** Worker (event.chat_push): push to members who are not on the chat screen right now. */
    public static function deliverPush(int $eventId, int $messageId): void
    {
        $event = EventService::find($eventId);
        if (!$event || !EventService::chatOpen($event)) {
            return;
        }
        $latest = (int) Database::fetchValue(
            'SELECT MAX(id) FROM walk_event_messages WHERE event_id = :e AND deleted_at IS NULL',
            ['e' => $eventId]
        );
        if ($latest !== $messageId) {
            return; // a newer message has its own job, which covers this one
        }
        $message = Database::fetch('SELECT * FROM walk_event_messages WHERE id = :id', ['id' => $messageId]);
        $senderId = (int) $message['sender_user_id'];
        $recipients = array_map('intval', array_column(Database::fetchAll(
            "SELECT p.user_id FROM walk_event_participants p JOIN users u ON u.id = p.user_id AND u.status = 'active'
             WHERE p.event_id = :e AND p.status = 'going' AND p.user_id <> :s
               AND p.last_read_message_id < :m
               AND (p.last_polled_at IS NULL OR p.last_polled_at < UTC_TIMESTAMP() - INTERVAL :w SECOND)"
            . GraphService::notBlockedSql('p.user_id', $senderId),
            ['e' => $eventId, 's' => $senderId, 'm' => $messageId, 'w' => self::ACTIVE_SECONDS] + GraphService::notBlockedParams($senderId)
        ), 'user_id'));
        if (!$recipients) {
            return;
        }
        $sender = UserCards::one($senderId);
        PushService::sendLocalized(
            $recipients,
            static fn (): string => __('push.event_message', ['name' => $sender['display_name'] ?? 'CITYROVA', 'title' => $event['title']]),
            ['type' => 'event_message', 'event_id' => (string) $eventId, 'event_slug' => $event['slug'], 'message_id' => (string) $messageId],
            'event-' . $eventId . '-chat'
        );
    }

    private static function requireAccess(int $viewerId, int $eventId): array
    {
        $event = EventService::requireVisible($viewerId, $eventId);
        if ($event['status'] === 'removed' || !EventService::isGoing($eventId, $viewerId)) {
            throw HttpException::forbidden(__('events.participants_only'));
        }
        return $event;
    }

    private static function hydrate(array $rows, int $viewerId, int $organizerId): array
    {
        if (!$rows) {
            return [];
        }
        $cards = UserCards::load(array_map(static fn ($r) => (int) $r['sender_user_id'], $rows));
        $mediaIds = array_values(array_filter(array_map(static fn ($r) => (int) $r['media_id'], $rows)));
        $media = [];
        if ($mediaIds) {
            [$in, $params] = Database::in($mediaIds, 'cm');
            foreach (Database::fetchAll("SELECT * FROM media_files WHERE id IN ({$in}) AND deleted_at IS NULL", $params) as $m) {
                $media[(int) $m['id']] = MediaService::toApi($m);
            }
        }
        return array_map(static function (array $m) use ($cards, $media, $viewerId, $organizerId): array {
            $deleted = $m['deleted_at'] !== null;
            $mine = (int) $m['sender_user_id'] === $viewerId;
            return [
                'id' => (int) $m['id'],
                'sender' => $cards[(int) $m['sender_user_id']] ?? UserCards::unknown((int) $m['sender_user_id']),
                'body' => $deleted ? null : $m['body'],
                'media' => !$deleted && $m['media_id'] !== null ? ($media[(int) $m['media_id']] ?? null) : null,
                'deleted' => $deleted,
                'is_mine' => $mine,
                'can_delete' => !$deleted && ($mine || $viewerId === $organizerId),
                'created_at' => iso8601($m['created_at']),
            ];
        }, $rows);
    }
}
