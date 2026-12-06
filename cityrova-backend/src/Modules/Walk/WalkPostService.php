<?php

declare(strict_types=1);

namespace Cityrova\Modules\Walk;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\RateLimiter;
use Cityrova\Core\Validator;
use Cityrova\Modules\Media\MediaService;
use Cityrova\Modules\Post\PostService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Social\UserCards;

/**
 * A walk in the feed. Every walk has at most one post (posts.session_id is unique): a "route" post
 * when the owner shares it, which becomes a "co_walk" post once a tagged buddy confirms they walked
 * together (spec §4.3 A). The post carries the shareable polyline only. Route visibility (the
 * public /r/{slug} page) is set by publish/unpublish; the post's own visibility decides who sees
 * the walk in feeds.
 */
final class WalkPostService
{
    public const PUBLISH_VISIBILITIES = ['public', 'followers', 'buddies'];
    public const ALBUM_PER_CALL = 10;
    public const ALBUM_PER_PERSON = 30;

    /** POST /routes/{id}/publish */
    public static function publish(int $userId, int $routeId, array $input): array
    {
        $route = self::ownedRoute($userId, $routeId);
        $data = Validator::validate($input, [
            'visibility' => 'required|in:' . implode(',', self::PUBLISH_VISIBILITIES),
            'text' => 'nullable|string|max:2000',
            'share_to_feed' => 'nullable|bool',
        ]);
        $session = WalkSessionService::find((int) $route['session_id']);
        if (!$session || $session['validation_status'] !== 'valid' || $route['moderation_status'] === 'removed') {
            throw new HttpException(422, 'ROUTE_NOT_SHAREABLE', __('walks.not_shareable'));
        }
        Database::execute(
            'UPDATE walking_routes SET visibility = :v, published_at = COALESCE(published_at, UTC_TIMESTAMP()), updated_at = UTC_TIMESTAMP() WHERE id = :id',
            ['v' => $data['visibility'], 'id' => $routeId]
        );
        $postId = null;
        if ($data['share_to_feed'] ?? true) {
            $text = array_key_exists('text', $data) ? trim((string) $data['text']) : null;
            $postId = self::ensurePost((int) $session['id'], $data['visibility'], $text, true);
        }
        return [
            'route' => RouteService::toOwnerApi(Database::fetch('SELECT * FROM walking_routes WHERE id = :id', ['id' => $routeId])),
            'post_id' => $postId ?? self::postIdFor((int) $session['id']),
            'web_url' => absolute_url('/r/' . $route['slug']),
        ];
    }

    /** POST /routes/{id}/unpublish — the route goes back to private; an existing post stays (the owner may delete it). */
    public static function unpublish(int $userId, int $routeId): array
    {
        self::ownedRoute($userId, $routeId);
        Database::execute(
            "UPDATE walking_routes SET visibility = 'private', published_at = NULL, updated_at = UTC_TIMESTAMP() WHERE id = :id",
            ['id' => $routeId]
        );
        return RouteService::show($userId, $routeId);
    }

    /**
     * Creates or updates the walk's post. Returns the post id, or null when the walk cannot have a
     * post yet (still recording, not processed, not valid) or its post was removed by moderation.
     */
    public static function ensurePost(int $sessionId, ?string $visibility = null, ?string $text = null, bool $explicit = false): ?int
    {
        $session = WalkSessionService::find($sessionId);
        $route = Database::fetch('SELECT * FROM walking_routes WHERE session_id = :s', ['s' => $sessionId]);
        if (!$session || $session['status'] !== 'completed' || $session['validation_status'] !== 'valid' || !$route) {
            return null;
        }
        $type = self::acceptedCount($sessionId) > 0 ? 'co_walk' : 'route';
        $post = Database::fetch('SELECT * FROM posts WHERE session_id = :s', ['s' => $sessionId]);
        if ($post) {
            if ($post['moderation_status'] === 'removed') {
                if ($explicit) {
                    throw new HttpException(409, 'POST_REMOVED', __('walks.post_removed'));
                }
                return null;
            }
            $sets = ['post_type = :t'];
            $params = ['t' => $type, 'id' => (int) $post['id']];
            if ($visibility !== null) {
                $sets[] = 'visibility = :v';
                $params['v'] = $visibility;
            }
            if ($text !== null) {
                $sets[] = 'text_content = :x';
                $params['x'] = $text !== '' ? $text : null;
            }
            Database::execute('UPDATE posts SET ' . implode(', ', $sets) . ', updated_at = UTC_TIMESTAMP() WHERE id = :id', $params);
            return (int) $post['id'];
        }
        $visibility ??= (string) (Database::fetchValue(
            'SELECT default_post_visibility FROM user_privacy_settings WHERE user_id = :u',
            ['u' => (int) $session['user_id']]
        ) ?? 'followers');
        if (!in_array($visibility, PostService::VISIBILITIES, true)) {
            $visibility = 'followers';
        }
        return Database::insert(
            'INSERT INTO posts (user_id, post_type, text_content, route_id, session_id, visibility, created_at, updated_at)
             VALUES (:u, :t, :x, :r, :s, :v, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
            [
                'u' => (int) $session['user_id'], 't' => $type, 'x' => $text !== null && $text !== '' ? $text : null,
                'r' => (int) $route['id'], 's' => $sessionId, 'v' => $visibility,
            ]
        );
    }

    /**
     * Keeps the post in step with the companions: the first confirmed companion creates the co-walk
     * post (when the walk is processed); when nobody confirmed any more it turns back into a route post.
     */
    public static function sync(int $sessionId): void
    {
        $post = Database::fetch('SELECT id, post_type, moderation_status FROM posts WHERE session_id = :s AND deleted_at IS NULL', ['s' => $sessionId]);
        if (self::acceptedCount($sessionId) > 0) {
            self::ensurePost($sessionId);
        } elseif ($post && $post['post_type'] === 'co_walk') {
            Database::execute("UPDATE posts SET post_type = 'route', updated_at = UTC_TIMESTAMP() WHERE id = :id", ['id' => (int) $post['id']]);
        }
    }

    public static function postIdFor(int $sessionId): ?int
    {
        $id = Database::fetchValue('SELECT id FROM posts WHERE session_id = :s AND deleted_at IS NULL', ['s' => $sessionId]);
        return $id !== null ? (int) $id : null;
    }

    // ------------------------------------------------------------------ shared co-walk album

    /** POST /posts/{id}/album — the owner and confirmed companions add their own photos. */
    public static function addPhotos(int $userId, int $postId, array $input): array
    {
        $post = self::albumPost($userId, $postId);
        $ids = $input['media_ids'] ?? null;
        if (!is_array($ids) || !$ids || count($ids) > self::ALBUM_PER_CALL) {
            throw new ValidationException(['media_ids' => __('validation.format')]);
        }
        $mediaIds = [];
        foreach ($ids as $id) {
            if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
                throw new ValidationException(['media_ids' => __('validation.format')]);
            }
            $mediaIds[] = (int) $id;
        }
        $mediaIds = array_values(array_unique($mediaIds));
        foreach ($mediaIds as $mediaId) {
            MediaService::requireOwned($userId, $mediaId);
        }
        if (MediaService::attached($mediaIds)) {
            throw new ValidationException(['media_ids' => __('media.already_used')]);
        }
        $mine = (int) Database::fetchValue(
            'SELECT COUNT(*) FROM post_media WHERE post_id = :p AND COALESCE(added_by_user_id, :o) = :u',
            ['p' => $postId, 'o' => (int) $post['user_id'], 'u' => $userId]
        );
        if ($mine + count($mediaIds) > self::ALBUM_PER_PERSON) {
            throw new ValidationException(['media_ids' => __('walks.album_limit', ['max' => self::ALBUM_PER_PERSON])]);
        }
        RateLimiter::enforce('album-add:' . $userId, 60, 3600);
        $order = (int) Database::fetchValue('SELECT COALESCE(MAX(sort_order), -1) FROM post_media WHERE post_id = :p', ['p' => $postId]);
        foreach ($mediaIds as $mediaId) {
            Database::insert(
                'INSERT INTO post_media (post_id, media_id, added_by_user_id, sort_order) VALUES (:p, :m, :u, :o)',
                ['p' => $postId, 'm' => $mediaId, 'u' => $userId, 'o' => min(255, ++$order)]
            );
        }
        return PostService::show($userId, $postId);
    }

    /** DELETE /posts/{id}/album/{mediaId} — the person who added the photo, or the post owner. */
    public static function removePhoto(int $userId, int $postId, int $mediaId): void
    {
        $post = PostService::requireVisible($userId, $postId);
        $row = Database::fetch('SELECT * FROM post_media WHERE post_id = :p AND media_id = :m', ['p' => $postId, 'm' => $mediaId]);
        $adder = $row ? (int) ($row['added_by_user_id'] ?? $post['user_id']) : 0;
        if (!$row || ($adder !== $userId && (int) $post['user_id'] !== $userId)) {
            throw HttpException::notFound();
        }
        Database::execute('DELETE FROM post_media WHERE id = :id', ['id' => (int) $row['id']]);
        MediaService::purge([$mediaId]);
    }

    // ------------------------------------------------------------------ hydration for posts

    /**
     * The "walk" block of route/co-walk posts: stats, the shareable polyline, confirmed companions
     * and moments with snapped pins. Never the private polyline, raw points or privacy zones.
     * @param list<array> $posts post rows
     * @return array<int,array> post id => walk block
     */
    public static function blocks(array $posts, int $viewerId): array
    {
        $bySession = [];
        $postRows = [];
        foreach ($posts as $p) {
            if (!empty($p['session_id'])) {
                $bySession[(int) $p['session_id']] = (int) $p['id'];
                $postRows[(int) $p['session_id']] = $p;
            }
        }
        if (!$bySession) {
            return [];
        }
        [$in, $params] = Database::in(array_keys($bySession), 'wb');
        $rows = Database::fetchAll(
            "SELECT s.id AS sid, s.started_at, s.active_duration_seconds, s.distance_meters, s.average_pace_sec_per_km,
                    s.cheer_count, s.validation_status, r.id AS rid, r.slug, r.title, r.polyline_shareable,
                    r.min_lat, r.max_lat, r.min_lng, r.max_lng, r.shareable_distance_meters, r.visibility AS route_visibility,
                    r.moderation_status AS route_moderation, r.city_id
             FROM walking_sessions s JOIN walking_routes r ON r.session_id = s.id
             WHERE s.id IN ({$in})",
            $params
        );
        $shareable = [];
        foreach ($rows as $r) {
            if ($r['validation_status'] === 'valid' && $r['route_moderation'] !== 'removed') {
                $shareable[(int) $r['sid']] = RouteService::pieces($r['polyline_shareable']);
            }
        }
        $moments = MomentService::publicFor($shareable);
        $companions = self::companionCards(array_keys($shareable), $viewerId);
        // Sessions where the viewer is a confirmed companion: they may add photos to the co-walk album.
        $companionOf = [];
        if ($viewerId && $shareable) {
            [$cin, $cparams] = Database::in(array_keys($shareable), 'ca');
            foreach (Database::fetchAll(
                "SELECT session_id FROM walk_session_companions WHERE session_id IN ({$cin}) AND companion_user_id = :v AND status = 'accepted'",
                $cparams + ['v' => $viewerId]
            ) as $c) {
                $companionOf[(int) $c['session_id']] = true;
            }
        }

        $out = [];
        foreach ($rows as $r) {
            $sid = (int) $r['sid'];
            if (!isset($shareable[$sid])) {
                continue;
            }
            $out[$bySession[$sid]] = [
                'session_id' => $sid,
                'started_at' => iso8601($r['started_at']),
                'distance_meters' => (int) $r['distance_meters'],
                'duration_seconds' => (int) $r['active_duration_seconds'],
                'average_pace_sec_per_km' => $r['average_pace_sec_per_km'] !== null ? (int) $r['average_pace_sec_per_km'] : null,
                'cheer_count' => (int) $r['cheer_count'],
                'route' => [
                    'id' => (int) $r['rid'],
                    'title' => $r['title'],
                    'polyline_shareable' => $shareable[$sid],
                    'bbox' => $r['min_lat'] !== null ? [
                        'min_lat' => (float) $r['min_lat'], 'max_lat' => (float) $r['max_lat'],
                        'min_lng' => (float) $r['min_lng'], 'max_lng' => (float) $r['max_lng'],
                    ] : null,
                    'shareable_distance_meters' => (int) $r['shareable_distance_meters'],
                    'web_url' => $r['route_visibility'] === 'public' ? absolute_url('/r/' . $r['slug']) : null,
                ],
                'companions' => $companions[$sid] ?? [],
                'moments' => $moments[$sid] ?? [],
                'vibe_tag' => MomentService::mainVibe($moments[$sid] ?? []),
                // The shared album of a co-walk post: its owner and confirmed companions add photos.
                'can_add_photos' => $viewerId > 0 && ($postRows[$sid]['post_type'] ?? null) === 'co_walk'
                    && ((int) $postRows[$sid]['user_id'] === $viewerId || isset($companionOf[$sid])),
                'album_limit' => self::ALBUM_PER_PERSON,
            ];
        }
        return $out;
    }

    // ------------------------------------------------------------------ internals

    /** @return array<int,list<array>> session id => confirmed companions the viewer may see */
    private static function companionCards(array $sessionIds, int $viewerId): array
    {
        if (!$sessionIds) {
            return [];
        }
        [$in, $params] = Database::in($sessionIds, 'cc');
        $rows = Database::fetchAll(
            "SELECT c.session_id, c.companion_user_id FROM walk_session_companions c
             JOIN users u ON u.id = c.companion_user_id AND u.status = 'active'
             WHERE c.session_id IN ({$in}) AND c.status = 'accepted'"
            . GraphService::notBlockedSql('c.companion_user_id', $viewerId) . ' ORDER BY c.responded_at, c.id',
            $params + GraphService::notBlockedParams($viewerId)
        );
        $cards = UserCards::load(array_map(static fn ($r) => (int) $r['companion_user_id'], $rows));
        $out = [];
        foreach ($rows as $r) {
            if (isset($cards[(int) $r['companion_user_id']])) {
                $out[(int) $r['session_id']][] = $cards[(int) $r['companion_user_id']];
            }
        }
        return $out;
    }

    private static function acceptedCount(int $sessionId): int
    {
        return (int) Database::fetchValue(
            "SELECT COUNT(*) FROM walk_session_companions c JOIN users u ON u.id = c.companion_user_id AND u.status = 'active'
             WHERE c.session_id = :s AND c.status = 'accepted'",
            ['s' => $sessionId]
        );
    }

    /** A co-walk post the user may add photos to (owner or confirmed companion). */
    private static function albumPost(int $userId, int $postId): array
    {
        $post = PostService::requireVisible($userId, $postId);
        if ($post['post_type'] !== 'co_walk' || $post['session_id'] === null) {
            throw new HttpException(403, 'ALBUM_NOT_ALLOWED', __('walks.album_not_allowed'));
        }
        $allowed = (int) $post['user_id'] === $userId || (bool) Database::fetchValue(
            "SELECT 1 FROM walk_session_companions WHERE session_id = :s AND companion_user_id = :u AND status = 'accepted'",
            ['s' => (int) $post['session_id'], 'u' => $userId]
        );
        if (!$allowed) {
            throw new HttpException(403, 'ALBUM_NOT_ALLOWED', __('walks.album_not_allowed'));
        }
        return $post;
    }

    private static function ownedRoute(int $userId, int $routeId): array
    {
        $route = Database::fetch('SELECT * FROM walking_routes WHERE id = :id', ['id' => $routeId]);
        if (!$route || (int) $route['user_id'] !== $userId) {
            throw HttpException::notFound();
        }
        return $route;
    }
}
