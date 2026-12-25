<?php

declare(strict_types=1);

namespace Cityrova\Modules\Event;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\RateLimiter;
use Cityrova\Core\Validator;
use Cityrova\Modules\Media\MediaService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Social\UserCards;
use Cityrova\Support\Cursor;

/**
 * After-Party Album: the shared photos of a group walk. Only people who were going see it and add
 * to it, from the start of the walk until EventService::ALBUM_DAYS after it ends. Photos are
 * uploaded first (POST /media, purpose=event) and attached here by id; EXIF is already stripped.
 */
final class EventAlbumService
{
    private const PER_USER = 30;
    private const PER_CALL = 10;

    /** @return array{0:list<array>,1:?string} newest first */
    public static function list(int $viewerId, int $eventId, mixed $cursor, mixed $limit): array
    {
        $event = self::requireAccess($viewerId, $eventId);
        $limit = Cursor::limit($limit, 30, 60);
        $rows = Database::fetchAll(
            "SELECT a.*, m.status AS media_status FROM walk_event_album a
             JOIN media_files m ON m.id = a.media_id AND m.deleted_at IS NULL
             JOIN users u ON u.id = a.user_id AND u.status = 'active'
             WHERE a.event_id = :e AND a.id < :cursor AND (m.status = 'ready' OR a.user_id = :me)"
            . GraphService::notBlockedSql('a.user_id', $viewerId) .
            ' ORDER BY a.id DESC LIMIT ' . ($limit + 1),
            ['e' => $eventId, 'cursor' => Cursor::decode($cursor), 'me' => $viewerId] + GraphService::notBlockedParams($viewerId)
        );
        [$rows, $next] = Cursor::page($rows, $limit);
        return [self::hydrate($rows, $viewerId, (int) $event['organizer_user_id']), $next];
    }

    /** @return list<array> the added items */
    public static function add(int $viewerId, int $eventId, array $input): array
    {
        $event = self::requireAccess($viewerId, $eventId);
        if (!EventService::albumOpen($event, true)) {
            throw new HttpException(409, 'ALBUM_CLOSED', __('events.album_closed'));
        }
        $data = Validator::validate($input, ['caption' => 'nullable|string|max:300']);
        $ids = $input['media_ids'] ?? null;
        if (!is_array($ids) || !$ids) {
            throw new ValidationException(['media_ids' => __('validation.required')]);
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (count($ids) > self::PER_CALL) {
            throw new ValidationException(['media_ids' => __('validation.max', ['max' => self::PER_CALL])]);
        }
        foreach ($ids as $id) {
            MediaService::requireOwned($viewerId, $id);
        }
        if (MediaService::attached($ids)) {
            throw new ValidationException(['media_ids' => __('media.already_used')]);
        }
        $mine = (int) Database::fetchValue(
            'SELECT COUNT(*) FROM walk_event_album WHERE event_id = :e AND user_id = :u',
            ['e' => $eventId, 'u' => $viewerId]
        );
        if ($mine + count($ids) > self::PER_USER) {
            throw new ValidationException(['media_ids' => __('events.album_limit', ['max' => self::PER_USER])]);
        }
        RateLimiter::enforce('event-album:' . $viewerId, 60, 3600);
        $caption = isset($data['caption']) && trim($data['caption']) !== '' ? trim($data['caption']) : null;
        $added = Database::transaction(static function () use ($ids, $eventId, $viewerId, $caption): array {
            $added = [];
            foreach ($ids as $mediaId) {
                $added[] = Database::insert(
                    'INSERT INTO walk_event_album (event_id, user_id, media_id, caption, created_at) VALUES (:e, :u, :m, :c, UTC_TIMESTAMP())',
                    ['e' => $eventId, 'u' => $viewerId, 'm' => $mediaId, 'c' => $caption]
                );
            }
            return $added;
        });
        [$in, $params] = Database::in($added, 'aa');
        $rows = Database::fetchAll(
            "SELECT a.*, m.status AS media_status FROM walk_event_album a JOIN media_files m ON m.id = a.media_id WHERE a.id IN ({$in}) ORDER BY a.id DESC",
            $params
        );
        return self::hydrate($rows, $viewerId, (int) $event['organizer_user_id']);
    }

    /** The uploader or the organizer; the photo itself is deleted too. */
    public static function remove(int $viewerId, int $eventId, int $itemId): void
    {
        $event = self::requireAccess($viewerId, $eventId);
        $item = Database::fetch('SELECT * FROM walk_event_album WHERE id = :id AND event_id = :e', ['id' => $itemId, 'e' => $eventId]);
        if (!$item) {
            throw HttpException::notFound(__('events.photo_not_found'));
        }
        if ((int) $item['user_id'] !== $viewerId && (int) $event['organizer_user_id'] !== $viewerId) {
            throw HttpException::forbidden(__('events.organizer_only'));
        }
        MediaService::purge([(int) $item['media_id']]); // the album row goes with it (FK cascade)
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
        $cards = UserCards::load(array_map(static fn ($r) => (int) $r['user_id'], $rows));
        [$in, $params] = Database::in(array_map(static fn ($r) => (int) $r['media_id'], $rows), 'am');
        $media = [];
        foreach (Database::fetchAll("SELECT * FROM media_files WHERE id IN ({$in})", $params) as $m) {
            $media[(int) $m['id']] = MediaService::toApi($m);
        }
        return array_map(static fn (array $a): array => [
            'id' => (int) $a['id'],
            'user' => $cards[(int) $a['user_id']] ?? UserCards::unknown((int) $a['user_id']),
            'media' => $media[(int) $a['media_id']] ?? null,
            'caption' => $a['caption'],
            'is_mine' => (int) $a['user_id'] === $viewerId,
            'in_recap' => (bool) $a['in_recap'],
            'can_delete' => (int) $a['user_id'] === $viewerId || $organizerId === $viewerId,
            'created_at' => iso8601($a['created_at']),
        ], $rows);
    }
}
