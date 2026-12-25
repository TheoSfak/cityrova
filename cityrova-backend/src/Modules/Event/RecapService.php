<?php

declare(strict_types=1);

namespace Cityrova\Modules\Event;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\RateLimiter;
use Cityrova\Core\Validator;
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\Club\ClubService;
use Cityrova\Modules\Media\MediaService;
use Cityrova\Modules\Notification\NotificationService;
use Cityrova\Modules\Post\PostService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Social\UserCards;

/**
 * The recap of a group walk: one post the people who went make together after it.
 *
 *  - One per walk. The organizer has the first day to make it; after that anyone who went may.
 *  - Its photos are the album photos whose own uploader said "show it in the recap": nobody publishes another's photo.
 *  - It names only people who said yes; the rest are "and N more" (no number for a walk of two).
 *  - It shows the walk's title, day and city, never the meeting point.
 *  - Everyone who went sees it. A wider audience needs a public walk, or the organizer as its author.
 */
final class RecapService
{
    private const ORGANIZER_FIRST_HOURS = 24;
    private const WITHIN_DAYS = 30;
    private const MAX_PHOTOS = 10;

    /** The recap part of a group walk, for someone who went; null before the end and for anyone else. */
    public static function state(array $event, ?array $me, int $viewerId): ?array
    {
        if (!$me || $me['status'] !== 'going' || EventService::phase($event) !== 'ended' || (int) $event['participant_count'] < 2) {
            return null;
        }
        $isOrganizer = (int) $event['organizer_user_id'] === $viewerId;
        $post = self::find((int) $event['id']);
        $visible = $post && PostService::findVisible($viewerId, (int) $post['id']);
        $end = EventService::ts($event['ends_at']);
        $first = $end + self::ORGANIZER_FIRST_HOURS * 3600;
        $open = !$post && time() < $end + self::WITHIN_DAYS * 86400;
        return [
            'post_id' => $visible ? (int) $post['id'] : null,
            'can_create' => $open && ($isOrganizer || time() >= $first),
            // Said to the others while the organizer has the first word.
            'organizer_first_until' => $open && !$isOrganizer && time() < $first ? iso8601(gmdate('Y-m-d H:i:s', $first)) : null,
            'audiences' => self::audiences($event, $viewerId),
            'show_my_name' => $me['show_name'] !== null ? (bool) $me['show_name'] : null,
            'again' => [
                'mine' => (bool) $me['wants_again'],
                'can' => !$isOrganizer,
                'count' => $isOrganizer ? self::againCount((int) $event['id']) : null,
            ],
        ];
    }

    public static function againCount(int $eventId): int
    {
        return (int) Database::fetchValue(
            "SELECT COUNT(*) FROM walk_event_participants p JOIN users u ON u.id = p.user_id AND u.status = 'active'
             WHERE p.event_id = :e AND p.status = 'going' AND p.wants_again = 1",
            ['e' => $eventId]
        );
    }

    /** @return list<string> "private" here means: only those who came */
    public static function audiences(array $event, int $userId): array
    {
        $out = ['private'];
        if ($event['club_id'] !== null && ($m = ClubService::membership((int) $event['club_id'], $userId)) && $m['status'] === 'active'
            && ClubService::isActive((int) $event['club_id'])) {
            $out[] = 'club';
        }
        if ($event['visibility'] === 'public' || (int) $event['organizer_user_id'] === $userId) {
            array_push($out, 'buddies', 'followers', 'city', 'public');
        }
        return $out;
    }

    /** POST /walk-events/{id}/recap */
    public static function create(int $userId, int $eventId, array $input): array
    {
        $event = self::requireWent($userId, $eventId);
        $data = Validator::validate($input, [
            'text' => 'nullable|string|max:2000',
            'visibility' => 'in:private,club,buddies,followers,city,public',
        ]);
        $visibility = $data['visibility'] ?? 'private';
        if (!in_array($visibility, self::audiences($event, $userId), true)) {
            throw new ValidationException(['visibility' => __('recap.audience')]);
        }
        $cityId = $visibility === 'city' ? PostService::cityForPost($userId) : null;
        $text = trim((string) ($data['text'] ?? ''));
        RateLimiter::enforce('post-create:' . $userId, 30, 3600);
        $postId = Database::transaction(static function () use ($userId, $event, $eventId, $visibility, $cityId, $text): int {
            // One recap per walk, also when two people tap at the same moment.
            Database::fetch('SELECT id FROM walk_events WHERE id = :id FOR UPDATE', ['id' => $eventId]);
            if (self::find($eventId)) {
                throw new HttpException(409, 'RECAP_EXISTS', __('recap.exists'));
            }
            $end = EventService::ts($event['ends_at']);
            if (time() >= $end + self::WITHIN_DAYS * 86400) {
                throw new HttpException(409, 'RECAP_CLOSED', __('recap.closed', ['days' => self::WITHIN_DAYS]));
            }
            if ((int) $event['organizer_user_id'] !== $userId && time() < $end + self::ORGANIZER_FIRST_HOURS * 3600) {
                throw new HttpException(409, 'RECAP_ORGANIZER_FIRST', __('recap.organizer_first'));
            }
            // Whoever publishes it does so under their own name.
            Database::execute('UPDATE walk_event_participants SET show_name = 1 WHERE event_id = :e AND user_id = :u', ['e' => $eventId, 'u' => $userId]);
            return Database::insert(
                "INSERT INTO posts (user_id, club_id, post_type, text_content, walk_event_id, visibility, city_id, created_at, updated_at)
                 VALUES (:u, :c, 'walk_recap', :x, :e, :v, :city, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
                [
                    'u' => $userId, 'c' => $visibility === 'club' ? (int) $event['club_id'] : null, 'x' => $text !== '' ? $text : null,
                    'e' => $eventId, 'v' => $visibility, 'city' => $cityId,
                ]
            );
        });
        foreach (EventService::memberIds($eventId, ['going'], $userId) as $memberId) {
            NotificationService::notify($memberId, 'walk_recap', $userId, EventService::payload($event) + ['post_id' => $postId]);
        }
        return PostService::show($userId, $postId);
    }

    /** PUT /walk-events/{id}/recap/name: whether the recap may name me. */
    public static function showName(int $userId, int $eventId, bool $show): array
    {
        self::requireWent($userId, $eventId);
        $post = self::find($eventId);
        if (!$show && $post && (int) $post['user_id'] === $userId) {
            throw new HttpException(409, 'RECAP_AUTHOR', __('recap.author_named'));
        }
        Database::execute(
            'UPDATE walk_event_participants SET show_name = :s WHERE event_id = :e AND user_id = :u',
            ['s' => $show ? 1 : 0, 'e' => $eventId, 'u' => $userId]
        );
        return EventService::show($userId, $eventId);
    }

    /** PATCH /walk-events/{id}/album/{photoId}: my own photo into the recap, or out of it. */
    public static function showPhoto(int $userId, int $eventId, int $photoId, bool $show): void
    {
        self::requireWent($userId, $eventId);
        $photo = Database::fetch('SELECT id FROM walk_event_album WHERE id = :id AND event_id = :e AND user_id = :u', ['id' => $photoId, 'e' => $eventId, 'u' => $userId]);
        if (!$photo) {
            throw HttpException::notFound(__('events.photo_not_found'));
        }
        if ($show && (int) Database::fetchValue('SELECT COUNT(*) FROM walk_event_album WHERE event_id = :e AND in_recap = 1 AND id <> :id', ['e' => $eventId, 'id' => $photoId]) >= self::MAX_PHOTOS) {
            throw new HttpException(409, 'RECAP_FULL', __('recap.full', ['max' => self::MAX_PHOTOS]));
        }
        Database::execute('UPDATE walk_event_album SET in_recap = :s WHERE id = :id', ['s' => $show ? 1 : 0, 'id' => $photoId]);
    }

    /** PUT /walk-events/{id}/again: "I'd come again", or not after all. */
    public static function again(int $userId, int $eventId, bool $on): array
    {
        $event = self::requireWent($userId, $eventId);
        if ((int) $event['organizer_user_id'] === $userId) {
            throw HttpException::forbidden(__('events.participants_only'));
        }
        $changed = Database::execute(
            'UPDATE walk_event_participants SET wants_again = :w WHERE event_id = :e AND user_id = :u AND wants_again <> :w2',
            ['w' => $on ? 1 : 0, 'e' => $eventId, 'u' => $userId, 'w2' => $on ? 1 : 0]
        );
        if ($on && $changed > 0 && RateLimiter::hit("again:{$userId}:{$eventId}", 1, 86400 * 7) === 0) {
            NotificationService::notify((int) $event['organizer_user_id'], 'event_again', $userId, EventService::payload($event));
        }
        return EventService::show($userId, $eventId);
    }

    /** The walk is repeated: those who said "I'd come again" are invited, once. */
    public static function inviteAgain(array $source, array $next): int
    {
        $n = 0;
        $organizerId = (int) $source['organizer_user_id'];
        // A club's own walk is for whoever is still in the club.
        $club = $next['visibility'] === 'club' && $source['club_id'] !== null ? (int) $source['club_id'] : null;
        foreach (Database::fetchAll(
            "SELECT p.user_id FROM walk_event_participants p JOIN users u ON u.id = p.user_id AND u.status = 'active'
             WHERE p.event_id = :e AND p.status = 'going' AND p.wants_again = 1 AND p.user_id <> :o"
            . ($club ? " AND EXISTS (SELECT 1 FROM walking_club_members m WHERE m.club_id = :club AND m.user_id = p.user_id AND m.status = 'active')" : '')
            . GraphService::notBlockedSql('p.user_id', $organizerId),
            ['e' => (int) $source['id'], 'o' => $organizerId] + ($club ? ['club' => $club] : []) + GraphService::notBlockedParams($organizerId)
        ) as $p) {
            $n += Database::execute(
                "INSERT IGNORE INTO walk_event_participants (event_id, user_id, role, status, requested_at)
                 VALUES (:e, :u, 'participant', 'invited', UTC_TIMESTAMP())",
                ['e' => (int) $next['id'], 'u' => (int) $p['user_id']]
            );
            NotificationService::notify((int) $p['user_id'], 'event_invite', $organizerId, EventService::payload($next));
        }
        Database::execute('UPDATE walk_event_participants SET wants_again = 0 WHERE event_id = :e', ['e' => (int) $source['id']]);
        return $n;
    }

    /** The recap post was deleted: its photos go back to being only the album's, and a new one asks for names anew. */
    public static function forget(int $eventId): void
    {
        Database::execute('UPDATE walk_event_participants SET show_name = NULL WHERE event_id = :e', ['e' => $eventId]);
        Database::execute('UPDATE walk_event_album SET in_recap = 0 WHERE event_id = :e', ['e' => $eventId]);
    }

    public static function find(int $eventId): ?array
    {
        return Database::fetch("SELECT * FROM posts WHERE walk_event_id = :e AND post_type = 'walk_recap' AND deleted_at IS NULL LIMIT 1", ['e' => $eventId]);
    }

    // ------------------------------------------------------------------ in a post

    /**
     * @param list<array> $posts post rows
     * @return array{0:array<int,array>, 1:array<int,list<array>>} post id => recap block, post id => photos
     */
    public static function blocks(array $posts, int $viewerId): array
    {
        $byEvent = [];
        foreach ($posts as $p) {
            if ($p['post_type'] === 'walk_recap' && $p['walk_event_id'] !== null) {
                $byEvent[(int) $p['walk_event_id']] = (int) $p['id'];
            }
        }
        if (!$byEvent) {
            return [[], []];
        }
        [$in, $params] = Database::in(array_keys($byEvent), 'rc');
        $blocks = $photos = $named = $went = [];
        foreach (Database::fetchAll(
            "SELECT p.event_id, p.user_id, p.show_name, p.thanked_organizer FROM walk_event_participants p
             JOIN users u ON u.id = p.user_id AND u.status = 'active'
             WHERE p.event_id IN ({$in}) AND p.status = 'going' ORDER BY p.role = 'organizer' DESC, p.id",
            $params
        ) as $r) {
            $went[(int) $r['event_id']][] = $r;
        }
        // On the web nobody is named, only counted: people said yes to the app, not to the whole internet.
        if ($viewerId) {
            foreach (Database::fetchAll(
                "SELECT p.event_id, p.user_id FROM walk_event_participants p JOIN users u ON u.id = p.user_id AND u.status = 'active'
                 WHERE p.event_id IN ({$in}) AND p.status = 'going' AND p.show_name = 1" . GraphService::notBlockedSql('p.user_id', $viewerId) . '
                 ORDER BY p.role = \'organizer\' DESC, p.id',
                $params + GraphService::notBlockedParams($viewerId)
            ) as $r) {
                $named[(int) $r['event_id']][] = (int) $r['user_id'];
            }
        }
        $cards = UserCards::load(array_merge([], ...array_values($named)));
        foreach (Database::fetchAll("SELECT * FROM walk_events WHERE id IN ({$in}) AND status <> 'removed'", $params) as $e) {
            $id = (int) $e['id'];
            $people = array_values(array_filter(array_map(static fn (int $u) => $cards[$u] ?? null, $named[$id] ?? [])));
            $total = count($went[$id] ?? []);
            $iWent = in_array($viewerId, array_map(static fn ($r) => (int) $r['user_id'], $went[$id] ?? []), true);
            $city = CityService::find((int) $e['city_id']);
            $blocks[$byEvent[$id]] = [
                'event_id' => $iWent ? $id : null,
                'title' => $e['title'],
                'date' => iso8601($e['starts_at']),
                'timezone' => $city['timezone'] ?? null,
                'city' => $city ? CityService::toApi($city) : null,
                'distance_meters' => $e['expected_distance_meters'] !== null ? (int) $e['expected_distance_meters'] : null,
                'people' => $people,
                'more' => $total < 3 ? null : max(0, $total - count($people)),
                'thanks' => count(array_filter($went[$id] ?? [], static fn ($r) => (int) $r['thanked_organizer'] === 1)),
                'i_went' => $iWent,
            ];
        }
        foreach (Database::fetchAll(
            "SELECT a.event_id, a.user_id AS added_by, m.* FROM walk_event_album a JOIN media_files m ON m.id = a.media_id AND m.deleted_at IS NULL AND m.status = 'ready'
             JOIN users u ON u.id = a.user_id AND u.status = 'active'
             WHERE a.event_id IN ({$in}) AND a.in_recap = 1" . GraphService::notBlockedSql('a.user_id', $viewerId) . ' ORDER BY a.id',
            $params + GraphService::notBlockedParams($viewerId)
        ) as $m) {
            $photos[$byEvent[(int) $m['event_id']]][] = MediaService::toApi($m) + ['added_by' => $viewerId ? (int) $m['added_by'] : null];
        }
        return [$blocks, $photos];
    }

    /** The walk, for someone who went and once it is over; otherwise 403, 404 or 409. */
    private static function requireWent(int $userId, int $eventId): array
    {
        $event = EventService::requireVisible($userId, $eventId);
        if (!EventService::isGoing($eventId, $userId)) {
            throw HttpException::forbidden(__('events.participants_only'));
        }
        if (EventService::phase($event) !== 'ended') {
            throw new HttpException(409, 'EVENT_NOT_ENDED', __('events.not_ended'));
        }
        return $event;
    }
}
