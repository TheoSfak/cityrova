<?php

declare(strict_types=1);

namespace Cityrova\Modules\Walk;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\Validator;
use Cityrova\Modules\Admin\AuditLog;
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\Media\MediaService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Social\UserCards;
use Cityrova\Support\Gpx;

/**
 * Curated Community Routes (spec §4.6, cold start, CR-010). Two kinds:
 *  - team: drawn by admins from a GPX file through public places; a walking_routes row with no walk
 *    and no author, whose path is public as a whole;
 *  - community: a walker's own route that is already public, featured as it stands (its shareable
 *    line, the author's title and words). It drops out of every list as soon as the walker
 *    unpublishes it, makes their profile private, or deletes it or their account.
 * Admins add a difficulty, an estimated time, photos and the order they appear in.
 */
final class CuratedRouteService
{
    public const DIFFICULTIES = ['easy', 'moderate', 'hard'];
    public const MAX_PHOTOS = 12;
    /** Leisurely walking pace for the estimated time of a team route: 4.3 km/h. */
    private const PACE_MPS = 1.2;

    // ------------------------------------------------------------------ public reads

    /** GET /routes/curated?city= — published curated routes, the city's own order. */
    public static function list(int $viewerId, array $input): array
    {
        $cityId = self::cityFilter($input);
        return self::visible($viewerId, $cityId !== null ? ' AND r.city_id = :city' : '', $cityId !== null ? ['city' => $cityId] : []);
    }

    /** The web City Explorer's list (anonymous visitor). */
    public static function forCity(int $cityId): array
    {
        return self::visible(0, ' AND r.city_id = :city', ['city' => $cityId]);
    }

    /** GET /routes/curated/{id} */
    public static function show(int $viewerId, int $routeId): array
    {
        $list = self::visible($viewerId, ' AND r.id = :rid', ['rid' => $routeId], true);
        if (!$list) {
            throw HttpException::notFound();
        }
        return $list[0];
    }

    /**
     * GET /routes/discover?bbox=minLat,minLng,maxLat,maxLng — public routes whose (shareable) bounding
     * box meets the map view: curated first, then walkers' public routes. Numeric BETWEEN-style
     * overlap on the four indexed bbox columns (spec §6.1).
     */
    public static function discover(int $viewerId, array $input): array
    {
        $parts = array_map('trim', explode(',', (string) ($input['bbox'] ?? '')));
        $nums = array_map(static fn ($v) => filter_var($v, FILTER_VALIDATE_FLOAT), $parts);
        if (count($nums) !== 4 || in_array(false, $nums, true)) {
            throw new ValidationException(['bbox' => __('validation.bbox')]);
        }
        [$minLat, $minLng, $maxLat, $maxLng] = array_map('floatval', $nums);
        if ($minLat > $maxLat || $minLng > $maxLng || $minLat < -90 || $maxLat > 90 || $minLng < -180 || $maxLng > 180
            || $maxLat - $minLat > 1.0 || $maxLng - $minLng > 1.0) {
            throw new ValidationException(['bbox' => __('validation.bbox')]);
        }
        $box = ' AND r.max_lat >= :b1 AND r.min_lat <= :b2 AND r.max_lng >= :b3 AND r.min_lng <= :b4';
        $boxParams = ['b1' => $minLat, 'b2' => $maxLat, 'b3' => $minLng, 'b4' => $maxLng];
        $curated = self::visible($viewerId, $box, $boxParams);

        $rows = Database::fetchAll(
            "SELECT r.* FROM walking_routes r
             JOIN walking_sessions s ON s.id = r.session_id AND s.status = 'completed' AND s.validation_status = 'valid'
             JOIN users u ON u.id = r.user_id AND u.status = 'active'
             JOIN user_profiles p ON p.user_id = r.user_id AND p.profile_visibility = 'public'
             WHERE r.visibility = 'public' AND r.moderation_status <> 'removed' AND r.is_curated = 0
               AND r.min_lat IS NOT NULL{$box}" . GraphService::notBlockedSql('r.user_id', $viewerId) .
            ' ORDER BY r.published_at DESC LIMIT 50',
            $boxParams + GraphService::notBlockedParams($viewerId)
        );
        $cards = UserCards::load(array_map(static fn ($r) => (int) $r['user_id'], $rows));
        $community = array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'slug' => $r['slug'],
            'title' => $r['title'],
            'is_curated' => false,
            'author' => $cards[(int) $r['user_id']] ?? null,
            'distance_meters' => (int) $r['distance_meters'],
            'polyline' => RouteService::pieces($r['polyline_shareable']),
            'bbox' => self::bbox($r),
            'web_url' => absolute_url('/r/' . $r['slug']),
        ], $rows);
        return ['curated' => $curated, 'routes' => $community];
    }

    /**
     * The /r/{slug} page of a published team route (no walk, no author). Community routes use
     * RouteService::publicBySlug and add curated details via details().
     */
    public static function publicTeamBySlug(string $slug): ?array
    {
        $id = Database::fetchValue(
            "SELECT r.id FROM walking_routes r JOIN curated_routes c ON c.route_id = r.id AND c.source = 'team'
             WHERE r.slug = :slug",
            ['slug' => $slug]
        );
        if (!$id) {
            return null;
        }
        $list = self::visible(0, ' AND r.id = :rid', ['rid' => (int) $id], true);
        return $list[0] ?? null;
    }

    /** Curated details of a published curated route (difficulty, time, photos), or null. */
    public static function details(int $routeId): ?array
    {
        $c = Database::fetch("SELECT * FROM curated_routes WHERE route_id = :r AND status = 'published'", ['r' => $routeId]);
        if (!$c) {
            return null;
        }
        return [
            'source' => $c['source'],
            'difficulty' => $c['difficulty'],
            'estimated_minutes' => $c['estimated_minutes'] !== null ? (int) $c['estimated_minutes'] : null,
            'cover' => self::media($c['cover_media_id'] !== null ? (int) $c['cover_media_id'] : null),
            'photos' => self::photos([$routeId])[$routeId] ?? [],
        ];
    }

    // ------------------------------------------------------------------ admin

    public static function adminList(?int $cityId = null): array
    {
        return Database::fetchAll(
            'SELECT c.*, r.slug, r.title, r.visibility, r.distance_meters, r.city_id, r.user_id, ci.name AS city_name, p.username,
                    (SELECT COUNT(*) FROM curated_route_photos ph WHERE ph.route_id = c.route_id) AS photo_count
             FROM curated_routes c JOIN walking_routes r ON r.id = c.route_id
             LEFT JOIN cities ci ON ci.id = r.city_id
             LEFT JOIN user_profiles p ON p.user_id = r.user_id'
            . ($cityId !== null ? ' WHERE r.city_id = :c' : '') .
            ' ORDER BY ci.name, c.sort_order, c.route_id DESC',
            $cityId !== null ? ['c' => $cityId] : []
        );
    }

    public static function adminFind(int $routeId): array
    {
        $row = Database::fetch(
            'SELECT c.*, r.slug, r.title, r.description, r.visibility, r.distance_meters, r.duration_seconds, r.city_id,
                    r.user_id, r.polyline_shareable, r.min_lat, r.max_lat, r.min_lng, r.max_lng, p.username
             FROM curated_routes c JOIN walking_routes r ON r.id = c.route_id
             LEFT JOIN user_profiles p ON p.user_id = r.user_id WHERE c.route_id = :r',
            ['r' => $routeId]
        );
        if (!$row) {
            throw HttpException::notFound();
        }
        $row['photos'] = Database::fetchAll(
            'SELECT ph.id, ph.media_id, ph.caption, m.status FROM curated_route_photos ph JOIN media_files m ON m.id = ph.media_id
             WHERE ph.route_id = :r ORDER BY ph.sort_order, ph.id',
            ['r' => $routeId]
        );
        return $row;
    }

    /** A team route from a GPX file. */
    public static function createTeam(int $adminId, array $input, string $gpx, ?string $ip = null): int
    {
        $data = self::validateTeam($input);
        $pieces = array_map(static fn (array $p): array => Geo::simplify($p, WalkProcessor::SIMPLIFY_M), Gpx::parse($gpx));
        $geometry = self::geometry($pieces);
        $published = $data['status'] === 'published';
        $minutes = $data['estimated_minutes'] ?? (int) max(5, round($geometry['distance'] / self::PACE_MPS / 60));
        $routeId = Database::transaction(static function () use ($adminId, $data, $geometry, $published, $minutes): int {
            $id = Database::insert(
                'INSERT INTO walking_routes (session_id, user_id, slug, title, description, polyline_private, polyline_shareable,
                    min_lat, max_lat, min_lng, max_lng, distance_meters, shareable_distance_meters, duration_seconds, city_id,
                    is_curated, visibility, published_at, created_at, updated_at)
                 VALUES (NULL, NULL, :slug, :t, :d, :pp, :ps, :a1, :a2, :o1, :o2, :dist, :sd, :dur, :c, 1, :v, :pub, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
                [
                    'slug' => bin2hex(random_bytes(8)), 't' => $data['title'], 'd' => $data['description'] ?? null,
                    'pp' => $geometry['json'], 'ps' => $geometry['json'],
                    'a1' => $geometry['bbox']['min_lat'], 'a2' => $geometry['bbox']['max_lat'],
                    'o1' => $geometry['bbox']['min_lng'], 'o2' => $geometry['bbox']['max_lng'],
                    'dist' => $geometry['distance'], 'sd' => $geometry['distance'], 'dur' => $minutes * 60,
                    'c' => $data['city_id'], 'v' => $published ? 'public' : 'private', 'pub' => $published ? gmdate('Y-m-d H:i:s') : null,
                ]
            );
            Database::execute(
                "INSERT INTO curated_routes (route_id, source, difficulty, estimated_minutes, status, sort_order, created_by, published_at, created_at, updated_at)
                 VALUES (:r, 'team', :df, :m, :st, :so, :by, :pub, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
                [
                    'r' => $id, 'df' => $data['difficulty'], 'm' => $minutes, 'st' => $data['status'], 'so' => $data['sort_order'] ?? 0,
                    'by' => $adminId, 'pub' => $published ? gmdate('Y-m-d H:i:s') : null,
                ]
            );
            return $id;
        });
        AuditLog::record($adminId, 'curated.create', 'route', $routeId, ['source' => 'team', 'points' => $geometry['points']], $ip);
        return $routeId;
    }

    /** Features a walker's public route (its /r/ link or slug). */
    public static function feature(int $adminId, string $linkOrSlug, ?string $ip = null): int
    {
        $slug = preg_match('~(?:/r/)?([a-z0-9]{8,40})/?$~', trim($linkOrSlug), $m) ? $m[1] : '';
        $route = $slug !== '' ? RouteService::publicBySlug($slug) : null;
        if ($route === null) {
            throw new ValidationException(['link' => __('curated.not_public')]);
        }
        if (Database::fetchValue('SELECT 1 FROM curated_routes WHERE route_id = :r', ['r' => $route['id']])) {
            throw new ValidationException(['link' => __('curated.already')]);
        }
        Database::transaction(static function () use ($route, $adminId): void {
            Database::execute('UPDATE walking_routes SET is_curated = 1, updated_at = UTC_TIMESTAMP() WHERE id = :id', ['id' => $route['id']]);
            Database::execute(
                "INSERT INTO curated_routes (route_id, source, difficulty, estimated_minutes, status, created_by, published_at, created_at, updated_at)
                 VALUES (:r, 'community', 'easy', :m, 'published', :by, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())",
                ['r' => $route['id'], 'm' => max(1, (int) round($route['duration_seconds'] / 60)), 'by' => $adminId]
            );
        });
        AuditLog::record($adminId, 'curated.feature', 'route', $route['id'], ['author_id' => $route['author']['id'] ?? null], $ip);
        return $route['id'];
    }

    /** Edits curated details; for team routes also title, description, city and (new GPX) path. */
    public static function update(int $adminId, int $routeId, array $input, ?string $gpx = null, ?string $ip = null): void
    {
        $current = self::adminFind($routeId);
        $team = $current['source'] === 'team';
        $data = $team ? self::validateTeam($input) : Validator::validate($input, [
            'difficulty' => 'required|in:' . implode(',', self::DIFFICULTIES),
            'estimated_minutes' => 'nullable|int|min:1|max:1440',
            'status' => 'required|in:draft,published',
            'sort_order' => 'nullable|int|min:-999|max:999',
        ]);
        $published = $data['status'] === 'published';
        $geometry = $team && $gpx !== null && $gpx !== ''
            ? self::geometry(array_map(static fn (array $p): array => Geo::simplify($p, WalkProcessor::SIMPLIFY_M), Gpx::parse($gpx)))
            : null;
        Database::transaction(static function () use ($routeId, $current, $team, $data, $published, $geometry): void {
            $wasPublished = $current['status'] === 'published';
            Database::execute(
                'UPDATE curated_routes SET difficulty = :df, estimated_minutes = :m, status = :st, sort_order = :so,
                    published_at = :pub, updated_at = UTC_TIMESTAMP() WHERE route_id = :r',
                [
                    'df' => $data['difficulty'], 'm' => $data['estimated_minutes'] ?? $current['estimated_minutes'], 'st' => $data['status'],
                    'so' => $data['sort_order'] ?? 0, 'r' => $routeId,
                    'pub' => $published ? ($wasPublished ? $current['published_at'] : gmdate('Y-m-d H:i:s')) : null,
                ]
            );
            if (!$team) {
                return;
            }
            $sets = 'title = :t, description = :d, city_id = :c, visibility = :v, published_at = :pub, updated_at = UTC_TIMESTAMP()';
            $params = [
                't' => $data['title'], 'd' => $data['description'] ?? null, 'c' => $data['city_id'], 'r' => $routeId,
                'v' => $published ? 'public' : 'private', 'pub' => $published ? ($wasPublished ? $current['published_at'] : gmdate('Y-m-d H:i:s')) : null,
            ];
            if ($geometry !== null) {
                $sets .= ', polyline_private = :pp, polyline_shareable = :ps, min_lat = :a1, max_lat = :a2, min_lng = :o1, max_lng = :o2,
                    distance_meters = :dist, shareable_distance_meters = :sd';
                $params += [
                    'pp' => $geometry['json'], 'ps' => $geometry['json'],
                    'a1' => $geometry['bbox']['min_lat'], 'a2' => $geometry['bbox']['max_lat'],
                    'o1' => $geometry['bbox']['min_lng'], 'o2' => $geometry['bbox']['max_lng'],
                    'dist' => $geometry['distance'], 'sd' => $geometry['distance'],
                ];
            }
            if (isset($data['estimated_minutes'])) {
                $sets .= ', duration_seconds = :dur';
                $params['dur'] = $data['estimated_minutes'] * 60;
            }
            Database::execute("UPDATE walking_routes SET {$sets} WHERE id = :r", $params);
        });
        AuditLog::record($adminId, 'curated.update', 'route', $routeId, ['status' => $data['status'], 'new_path' => $geometry !== null], $ip);
    }

    /** Team routes are deleted; community routes go back to being only their author's. */
    public static function remove(int $adminId, int $routeId, ?string $ip = null): void
    {
        $current = self::adminFind($routeId);
        $media = array_map('intval', array_column($current['photos'], 'media_id'));
        Database::transaction(static function () use ($routeId, $current): void {
            if ($current['source'] === 'team') {
                Database::execute('DELETE FROM walking_routes WHERE id = :r', ['r' => $routeId]);
                return;
            }
            Database::execute('DELETE FROM curated_routes WHERE route_id = :r', ['r' => $routeId]);
            Database::execute('UPDATE walking_routes SET is_curated = 0, updated_at = UTC_TIMESTAMP() WHERE id = :r', ['r' => $routeId]);
        });
        MediaService::purge($media);
        AuditLog::record($adminId, 'curated.remove', 'route', $routeId, ['source' => $current['source']], $ip);
    }

    /**
     * Photos uploaded in the admin panel (each goes through the media worker: re-encoded, EXIF
     * stripped). The first photo becomes the cover when there is none.
     * @param list<array> $files entries of $_FILES
     */
    public static function addPhotos(int $adminId, int $routeId, array $files, ?string $ip = null): int
    {
        $current = self::adminFind($routeId);
        $room = self::MAX_PHOTOS - count($current['photos']);
        if (count($files) > $room) {
            throw new ValidationException(['photos' => __('curated.too_many_photos', ['n' => self::MAX_PHOTOS])]);
        }
        $added = [];
        foreach ($files as $file) {
            if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
                throw new ValidationException(['photos' => __('media.upload_failed')]);
            }
            $added[] = self::attachPhoto($routeId, MediaService::store($adminId, (string) $file['tmp_name'], 'curated', true)['id']);
        }
        if ($added) {
            AuditLog::record($adminId, 'curated.photos_add', 'route', $routeId, ['media_ids' => $added], $ip);
        }
        return count($added);
    }

    /** Links an already stored 'curated' media file (also used by tests and imports). */
    public static function attachPhoto(int $routeId, int $mediaId): int
    {
        $sort = (int) Database::fetchValue('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM curated_route_photos WHERE route_id = :r', ['r' => $routeId]);
        Database::execute(
            'INSERT INTO curated_route_photos (route_id, media_id, sort_order, created_at) VALUES (:r, :m, :s, UTC_TIMESTAMP())',
            ['r' => $routeId, 'm' => $mediaId, 's' => $sort]
        );
        Database::execute('UPDATE curated_routes SET cover_media_id = COALESCE(cover_media_id, :m), updated_at = UTC_TIMESTAMP() WHERE route_id = :r', ['m' => $mediaId, 'r' => $routeId]);
        return $mediaId;
    }

    public static function removePhoto(int $adminId, int $routeId, int $photoId, ?string $ip = null): void
    {
        $photo = Database::fetch('SELECT * FROM curated_route_photos WHERE id = :id AND route_id = :r', ['id' => $photoId, 'r' => $routeId]);
        if (!$photo) {
            throw HttpException::notFound();
        }
        Database::execute('DELETE FROM curated_route_photos WHERE id = :id', ['id' => $photoId]);
        Database::execute(
            'UPDATE curated_routes SET cover_media_id = (SELECT media_id FROM curated_route_photos WHERE route_id = :r1 ORDER BY sort_order, id LIMIT 1)
             WHERE route_id = :r2 AND (cover_media_id IS NULL OR cover_media_id = :m)',
            ['r1' => $routeId, 'r2' => $routeId, 'm' => (int) $photo['media_id']]
        );
        MediaService::purge([(int) $photo['media_id']]);
        AuditLog::record($adminId, 'curated.photo_remove', 'route', $routeId, ['media_id' => (int) $photo['media_id']], $ip);
    }

    public static function setCover(int $adminId, int $routeId, int $photoId): void
    {
        $mediaId = Database::fetchValue('SELECT media_id FROM curated_route_photos WHERE id = :id AND route_id = :r', ['id' => $photoId, 'r' => $routeId]);
        if (!$mediaId) {
            throw HttpException::notFound();
        }
        Database::execute('UPDATE curated_routes SET cover_media_id = :m, updated_at = UTC_TIMESTAMP() WHERE route_id = :r', ['m' => (int) $mediaId, 'r' => $routeId]);
    }

    // ------------------------------------------------------------------ internals

    /** The visibility rules every public read shares. */
    private static function visible(int $viewerId, string $extraWhere, array $params, bool $withPhotos = false): array
    {
        $rows = Database::fetchAll(
            "SELECT r.*, c.source, c.difficulty, c.estimated_minutes, c.cover_media_id, c.sort_order, c.published_at AS curated_at
             FROM curated_routes c
             JOIN walking_routes r ON r.id = c.route_id
             LEFT JOIN users u ON u.id = r.user_id
             LEFT JOIN user_profiles p ON p.user_id = r.user_id
             LEFT JOIN walking_sessions s ON s.id = r.session_id
             WHERE c.status = 'published' AND r.is_curated = 1 AND r.visibility = 'public' AND r.moderation_status <> 'removed'
               AND r.polyline_shareable IS NOT NULL
               AND (c.source = 'team' OR (u.status = 'active' AND p.profile_visibility = 'public'
                    AND s.status = 'completed' AND s.validation_status = 'valid'))"
            . $extraWhere . GraphService::notBlockedSql('r.user_id', $viewerId) .
            ' ORDER BY c.sort_order, c.published_at DESC, r.id DESC LIMIT 100',
            $params + GraphService::notBlockedParams($viewerId)
        );
        if (!$rows) {
            return [];
        }
        $ids = array_map(static fn ($r) => (int) $r['id'], $rows);
        $photos = self::photos($ids);
        $authors = UserCards::load(array_values(array_filter(array_map(static fn ($r) => $r['user_id'] !== null ? (int) $r['user_id'] : null, $rows))));
        $covers = [];
        foreach ($rows as $r) {
            if ($r['cover_media_id'] !== null) {
                $covers[(int) $r['id']] = self::media((int) $r['cover_media_id']);
            }
        }
        return array_map(static function (array $r) use ($photos, $authors, $covers, $withPhotos): array {
            $id = (int) $r['id'];
            $pieces = RouteService::pieces($r['polyline_shareable']);
            $first = $pieces ? (Geo::decode($pieces[0])[0] ?? null) : null;
            $out = [
                'id' => $id,
                'slug' => $r['slug'],
                'title' => $r['title'],
                'description' => $r['description'],
                'source' => $r['source'],
                'author' => $r['user_id'] !== null ? ($authors[(int) $r['user_id']] ?? null) : null,
                'city' => $r['city_id'] !== null && ($c = CityService::find((int) $r['city_id'])) ? CityService::toApi($c) : null,
                'difficulty' => $r['difficulty'],
                'estimated_minutes' => $r['estimated_minutes'] !== null ? (int) $r['estimated_minutes'] : null,
                'distance_meters' => (int) ($r['source'] === 'team' ? $r['distance_meters'] : $r['shareable_distance_meters']),
                'cover' => $covers[$id] ?? null,
                'photo_count' => count($photos[$id] ?? []),
                'polyline' => $pieces,
                // The start of the drawn line: a public place for team routes, the masked start otherwise.
                'start' => $first ? ['lat' => $first[0], 'lng' => $first[1]] : null,
                'bbox' => self::bbox($r),
                'web_url' => absolute_url('/r/' . $r['slug']),
                'published_at' => iso8601($r['curated_at']),
            ];
            if ($withPhotos) {
                $out['photos'] = $photos[$id] ?? [];
            }
            return $out;
        }, $rows);
    }

    /** @return array<int,list<array>> ready photos per route */
    private static function photos(array $routeIds): array
    {
        if (!$routeIds) {
            return [];
        }
        [$in, $params] = Database::in($routeIds, 'cp');
        $out = [];
        foreach (Database::fetchAll(
            "SELECT ph.route_id, ph.caption, m.* FROM curated_route_photos ph JOIN media_files m ON m.id = ph.media_id
             WHERE ph.route_id IN ({$in}) AND m.status = 'ready' AND m.deleted_at IS NULL ORDER BY ph.sort_order, ph.id",
            $params
        ) as $m) {
            $out[(int) $m['route_id']][] = ['caption' => $m['caption']] + MediaService::toApi($m);
        }
        return $out;
    }

    private static function media(?int $mediaId): ?array
    {
        if ($mediaId === null) {
            return null;
        }
        $m = MediaService::find($mediaId);
        return $m && $m['status'] === 'ready' ? MediaService::toApi($m) : null;
    }

    private static function bbox(array $r): ?array
    {
        return $r['min_lat'] !== null ? [
            'min_lat' => (float) $r['min_lat'], 'max_lat' => (float) $r['max_lat'],
            'min_lng' => (float) $r['min_lng'], 'max_lng' => (float) $r['max_lng'],
        ] : null;
    }

    private static function cityFilter(array $input): ?int
    {
        $city = $input['city'] ?? null;
        if ($city === null || $city === '') {
            return null;
        }
        if (ctype_digit((string) $city)) {
            return CityService::isActive((int) $city) ? (int) $city : throw new ValidationException(['city' => __('validation.in')]);
        }
        $row = CityService::findActiveBySlug((string) $city);
        if (!$row) {
            throw new ValidationException(['city' => __('validation.in')]);
        }
        return (int) $row['id'];
    }

    private static function validateTeam(array $input): array
    {
        $data = Validator::validate($input, [
            'title' => 'required|string|min:3|max:120',
            'description' => 'nullable|string|max:2000',
            'city_id' => 'required|int',
            'difficulty' => 'required|in:' . implode(',', self::DIFFICULTIES),
            'estimated_minutes' => 'nullable|int|min:1|max:1440',
            'status' => 'required|in:draft,published',
            'sort_order' => 'nullable|int|min:-999|max:999',
        ]);
        if (!CityService::isActive((int) $data['city_id'])) {
            throw new ValidationException(['city_id' => __('validation.in')]);
        }
        return $data;
    }

    /** @param list<list<array{0:float,1:float}>> $pieces */
    private static function geometry(array $pieces): array
    {
        $distance = 0.0;
        $points = 0;
        foreach ($pieces as $p) {
            $distance += Geo::length($p);
            $points += count($p);
        }
        if ($distance < WalkProcessor::MIN_DISTANCE_M) {
            throw new ValidationException(['gpx' => __('curated.gpx_too_short')]);
        }
        return [
            'json' => json_encode(array_map([Geo::class, 'encode'], $pieces)),
            'bbox' => Geo::bbox($pieces),
            'distance' => (int) round($distance),
            'points' => $points,
        ];
    }
}
