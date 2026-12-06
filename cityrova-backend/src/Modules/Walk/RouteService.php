<?php

declare(strict_types=1);

namespace Cityrova\Modules\Walk;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Validator;
use Cityrova\Modules\City\CityService;

/**
 * Routes produced by the GPS worker. In Phase 4 a route is the owner's own record: only they can
 * read or rename it. Publishing, discovery and curated routes build on it in later phases, and
 * those will expose polyline_shareable and its bounding box only, never polyline_private.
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
            'moderation_status' => $r['moderation_status'],
            'published_at' => iso8601($r['published_at']),
            'created_at' => iso8601($r['created_at']),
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
