<?php

declare(strict_types=1);

namespace Cityrova\Modules\Walk;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\Queue;
use Cityrova\Core\RateLimiter;
use Cityrova\Core\Validator;

/**
 * Home / work circles (Safety Center, spec §4.8). Points inside an active zone never appear in a
 * shareable route. Zones are visible to their owner only; changing them re-masks the owner's routes.
 */
final class PrivacyZoneService
{
    public const MAX_ZONES = 5;
    public const MIN_RADIUS = 100;
    public const MAX_RADIUS = 1000;

    public static function list(int $userId): array
    {
        return array_map([self::class, 'toApi'], Database::fetchAll(
            'SELECT * FROM user_privacy_zones WHERE user_id = :u ORDER BY id',
            ['u' => $userId]
        ));
    }

    public static function create(int $userId, array $input): array
    {
        $data = Validator::validate($input, [
            'zone_type' => 'required|in:home,work,other',
            'label' => 'nullable|string|max:60',
            'radius_meters' => 'nullable|int',
        ]);
        [$lat, $lng] = self::coordinates($input);
        $radius = $data['radius_meters'] ?? 200;
        if ($radius < self::MIN_RADIUS || $radius > self::MAX_RADIUS) {
            throw new ValidationException(['radius_meters' => __('walks.zone_radius', ['min' => self::MIN_RADIUS, 'max' => self::MAX_RADIUS])]);
        }
        RateLimiter::enforce('privacy-zone:' . $userId, 30, 86400);
        $count = (int) Database::fetchValue('SELECT COUNT(*) FROM user_privacy_zones WHERE user_id = :u', ['u' => $userId]);
        if ($count >= self::MAX_ZONES) {
            throw new HttpException(409, 'ZONE_LIMIT', __('walks.zone_limit', ['max' => self::MAX_ZONES]));
        }
        $id = Database::insert(
            'INSERT INTO user_privacy_zones (user_id, zone_type, label, center_lat, center_lng, radius_meters, is_active, created_at, updated_at)
             VALUES (:u, :t, :l, :la, :lo, :r, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
            ['u' => $userId, 't' => $data['zone_type'], 'l' => $data['label'] ?? null, 'la' => $lat, 'lo' => $lng, 'r' => $radius]
        );
        self::remask($userId);
        return self::toApi(Database::fetch('SELECT * FROM user_privacy_zones WHERE id = :id', ['id' => $id]));
    }

    public static function delete(int $userId, int $zoneId): void
    {
        $deleted = Database::execute(
            'DELETE FROM user_privacy_zones WHERE id = :id AND user_id = :u',
            ['id' => $zoneId, 'u' => $userId]
        );
        if ($deleted === 0) {
            throw HttpException::notFound();
        }
        self::remask($userId);
    }

    /** @return list<array{lat:float,lng:float,radius:float}> */
    public static function activeCircles(int $userId): array
    {
        return array_map(static fn (array $z): array => [
            'lat' => (float) $z['center_lat'], 'lng' => (float) $z['center_lng'], 'radius' => (float) $z['radius_meters'],
        ], Database::fetchAll(
            'SELECT center_lat, center_lng, radius_meters FROM user_privacy_zones WHERE user_id = :u AND is_active = 1',
            ['u' => $userId]
        ));
    }

    public static function toApi(array $z): array
    {
        return [
            'id' => (int) $z['id'],
            'zone_type' => $z['zone_type'],
            'label' => $z['label'],
            'center' => ['lat' => (float) $z['center_lat'], 'lng' => (float) $z['center_lng']],
            'radius_meters' => (int) $z['radius_meters'],
            'is_active' => (bool) $z['is_active'],
            'created_at' => iso8601($z['created_at']),
        ];
    }

    /** Recomputes every shareable route of the user in the worker (zones changed). */
    private static function remask(int $userId): void
    {
        if (Database::fetchValue('SELECT 1 FROM walking_routes WHERE user_id = :u AND session_id IS NOT NULL LIMIT 1', ['u' => $userId])) {
            Queue::push('walk.remask', ['user_id' => $userId], WalkSessionService::QUEUE);
        }
    }

    /** @return array{0:float,1:float} */
    private static function coordinates(array $input): array
    {
        $lat = $input['center']['lat'] ?? $input['lat'] ?? null;
        $lng = $input['center']['lng'] ?? $input['lng'] ?? null;
        $errors = [];
        if ((!is_int($lat) && !is_float($lat)) || $lat < -90 || $lat > 90) {
            $errors['lat'] = __('validation.format');
        }
        if ((!is_int($lng) && !is_float($lng)) || $lng < -180 || $lng > 180) {
            $errors['lng'] = __('validation.format');
        }
        if ($errors) {
            throw new ValidationException($errors);
        }
        return [(float) $lat, (float) $lng];
    }
}
