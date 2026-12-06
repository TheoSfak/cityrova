<?php

declare(strict_types=1);

namespace Cityrova\Modules\Walk;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Validator;
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\Social\UserCards;

/**
 * Routes produced by the GPS worker. The owner reads both polylines; everyone else (feed posts,
 * the public /r/{slug} page, later discovery) only ever gets polyline_shareable and its bounding
 * box, never polyline_private. Publishing lives in WalkPostService.
 */
final class RouteService
{
    public static function show(int $userId, int $routeId): array
    {
        return self::toOwnerApi(self::owned($userId, $routeId));
    }

    public static function update(int $userId, int $routeId, array $input): array
    {
        self::owned($userId, $routeId);
        $data = Validator::validate($input, [
            'title' => 'nullable|string|max:120',
            'description' => 'nullable|string|max:2000',
        ]);
        $sets = [];
        $params = ['id' => $routeId];
        foreach (['title', 'description'] as $field) {
            if (array_key_exists($field, $data)) {
                $sets[] = "{$field} = :{$field}";
                $params[$field] = $data[$field];
            }
        }
        if ($sets) {
            Database::execute('UPDATE walking_routes SET ' . implode(', ', $sets) . ', updated_at = UTC_TIMESTAMP() WHERE id = :id', $params);
        }
        return self::show($userId, $routeId);
    }

    /** The owner's view: both polylines, each a list of encoded pieces. */
    public static function toOwnerApi(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'session_id' => $r['session_id'] !== null ? (int) $r['session_id'] : null,
            'slug' => $r['slug'],
            'title' => $r['title'],
            'description' => $r['description'],
            'polyline_private' => self::pieces($r['polyline_private']),
            'polyline_shareable' => self::pieces($r['polyline_shareable']),
            'bbox' => $r['min_lat'] !== null ? [
                'min_lat' => (float) $r['min_lat'], 'max_lat' => (float) $r['max_lat'],
                'min_lng' => (float) $r['min_lng'], 'max_lng' => (float) $r['max_lng'],
            ] : null,
            'distance_meters' => (int) $r['distance_meters'],
            'shareable_distance_meters' => (int) $r['shareable_distance_meters'],
            'duration_seconds' => (int) $r['duration_seconds'],
            'city' => $r['city_id'] !== null && ($c = CityService::find((int) $r['city_id'])) ? CityService::toApi($c) : null,
            'visibility' => $r['visibility'],
            // The public page link, only while the route is public (the page itself re-checks every rule).
            'web_url' => $r['visibility'] === 'public' ? absolute_url('/r/' . $r['slug']) : null,
            'moderation_status' => $r['moderation_status'],
            'published_at' => iso8601($r['published_at']),
            'created_at' => iso8601($r['created_at']),
        ];
    }

    /**
     * The public /r/{slug} view, for anonymous visitors: only a route its owner made public, from a
     * valid walk, of an active user with a public profile, and not removed by moderation. It holds
     * the shareable polyline and moments with snapped pins; never the private line or raw points.
     */
    public static function publicBySlug(string $slug): ?array
    {
        return self::publicWhere('r.slug = :k', $slug);
    }

    /** The same public route by id (deep links from the Play Install Referrer carry "route:{id}"). */
    public static function publicById(int $routeId): ?array
    {
        return self::publicWhere('r.id = :k', $routeId);
    }

    private static function publicWhere(string $where, int|string $key): ?array
    {
        $r = Database::fetch(
            "SELECT r.*, s.started_at, s.active_duration_seconds, s.average_pace_sec_per_km, s.cheer_count
             FROM walking_routes r
             JOIN walking_sessions s ON s.id = r.session_id AND s.status = 'completed' AND s.validation_status = 'valid'
             JOIN users u ON u.id = r.user_id AND u.status = 'active'
             JOIN user_profiles p ON p.user_id = r.user_id AND p.profile_visibility = 'public'
             WHERE {$where} AND r.visibility = 'public' AND r.moderation_status <> 'removed'",
            ['k' => $key]
        );
        if (!$r) {
            return null;
        }
        $pieces = self::pieces($r['polyline_shareable']);
        if (!$pieces) {
            return null;
        }
        $moments = MomentService::publicFor([(int) $r['session_id'] => $pieces])[(int) $r['session_id']] ?? [];
        return [
            'id' => (int) $r['id'],
            'slug' => $r['slug'],
            'title' => $r['title'],
            'description' => $r['description'],
            'author' => UserCards::one((int) $r['user_id']),
            'started_at' => iso8601($r['started_at']),
            'distance_meters' => (int) $r['distance_meters'],
            'duration_seconds' => (int) $r['active_duration_seconds'],
            'average_pace_sec_per_km' => $r['average_pace_sec_per_km'] !== null ? (int) $r['average_pace_sec_per_km'] : null,
            'cheer_count' => (int) $r['cheer_count'],
            'polyline_shareable' => $pieces,
            'city' => $r['city_id'] !== null && ($c = CityService::find((int) $r['city_id'])) ? CityService::toApi($c) : null,
            'moments' => $moments,
            'vibe_tag' => MomentService::mainVibe($moments),
            'curated' => CuratedRouteService::details((int) $r['id']),
            'web_url' => absolute_url('/r/' . $r['slug']),
        ];
    }

    /** @return list<string> */
    public static function pieces(?string $json): array
    {
        $list = $json !== null ? json_decode($json, true) : null;
        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }

    private static function owned(int $userId, int $routeId): array
    {
        $route = Database::fetch('SELECT * FROM walking_routes WHERE id = :id', ['id' => $routeId]);
        if (!$route || (int) $route['user_id'] !== $userId) {
            throw HttpException::notFound();
        }
        return $route;
    }
}
