<?php

declare(strict_types=1);

namespace Cityrova\Modules\Walk;

use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\Logger;
use Cityrova\Core\RateLimiter;
use Cityrova\Modules\Settings\SettingsStore;

/**
 * Stage C: the line between the points someone taps on the map, for walking. With an openrouteservice
 * key it follows streets and footpaths (foot-walking profile) and reports the climbs; without one, or
 * when the service is down or the day's budget is spent, it joins the points with straight lines and
 * says so. Only the tapped points go to the service: never who asked.
 */
final class RoutingService
{
    public const MAX_POINTS = 30;
    /** Straight-line length of the whole route, so one request cannot ask for a city-to-city trip. */
    public const MAX_SPAN_M = 60000.0;
    /** Leisurely walking pace: 4.5 km/h. */
    public const PACE_MPS = 1.25;
    /** Climbing adds a minute for every 10 metres up (Naismith's rule). */
    public const SECONDS_PER_ASCENT_M = 6;
    public const SETTING = 'routing.ors_key';

    /** @var (callable(string,array,string):array{status:int,body:string})|null for tests */
    public static $transport = null;

    /**
     * POST /routes/plan {points:[[lat,lng],...], follow_streets?}
     * @return array{polyline:string, distance_meters:int, ascent_meters:?int, descent_meters:?int,
     *               estimated_seconds:int, follows_streets:bool, notice:?string}
     */
    public static function plan(int $userId, array $input): array
    {
        $points = self::points($input['points'] ?? null);
        $follow = !array_key_exists('follow_streets', $input) || in_array($input['follow_streets'], [true, 1, '1', 'true'], true);
        RateLimiter::enforce('route-plan:' . $userId, 600, 3600);

        $notice = null;
        if ($follow) {
            if (self::key() === '') {
                $notice = 'no_routing';
            } elseif (RateLimiter::hit('ors-day', max(1, (int) config('maps.ors_daily_limit', 1900)), 86400) > 0) {
                $notice = 'busy';
            } else {
                $routed = self::viaService($points);
                if ($routed !== null) {
                    return $routed;
                }
                $notice = 'unavailable';
            }
        }
        return self::straight($points) + ['notice' => $notice];
    }

    /** Whether drawn routes follow streets right now (a key is set). */
    public static function enabled(): bool
    {
        return self::key() !== '';
    }

    /** The key saved in Admin → Settings, else ORS_API_KEY. */
    public static function key(): string
    {
        $stored = SettingsStore::all(self::SETTING)[self::SETTING] ?? null;
        if ($stored !== null) {
            return (string) SettingsStore::decrypt((string) $stored);
        }
        return trim((string) config('maps.ors_key', ''));
    }

    /** What Admin → Settings shows: where the key comes from, never the key itself. */
    public static function status(): array
    {
        $stored = SettingsStore::all(self::SETTING)[self::SETTING] ?? null;
        $unreadable = $stored !== null && SettingsStore::decrypt((string) $stored) === null;
        return [
            'enabled' => self::enabled(),
            'source' => $stored !== null ? 'saved' : (trim((string) config('maps.ors_key', '')) !== '' ? 'env' : 'none'),
            'unreadable' => $unreadable,
            'daily_limit' => (int) config('maps.ors_daily_limit', 1900),
        ];
    }

    /** Admin → Settings → Routing: a new key replaces the saved one; clear removes it (.env applies again). */
    public static function saveKey(array $input, int $adminId): string
    {
        $key = trim((string) ($input['ors_key'] ?? ''));
        if (!empty($input['clear_key'])) {
            SettingsStore::put([self::SETTING => null], $adminId);
            return 'cleared';
        }
        if ($key === '') {
            return 'kept';
        }
        if (strlen($key) > 200 || !preg_match('/^[A-Za-z0-9=_-]{20,200}$/', $key)) {
            throw new ValidationException(['ors_key' => 'Ένα κλειδί openrouteservice: γράμματα, αριθμοί και = (συνήθως 56 χαρακτήρες)']);
        }
        SettingsStore::put([self::SETTING => SettingsStore::encrypt($key)], $adminId);
        return 'changed';
    }

    /** Walking time for a distance and its climbs. */
    public static function estimate(float $meters, ?int $ascent): int
    {
        return (int) round($meters / self::PACE_MPS + max(0, (int) $ascent) * self::SECONDS_PER_ASCENT_M);
    }

    /**
     * The tapped points, checked: 2 to 30 pairs of real coordinates, 5 decimals.
     * @return list<array{0:float,1:float}>
     */
    public static function points(mixed $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw) || count($raw) < 2 || count($raw) > self::MAX_POINTS) {
            throw new ValidationException(['points' => __('routes.points_invalid', ['max' => self::MAX_POINTS])]);
        }
        $out = [];
        foreach ($raw as $p) {
            if (!is_array($p) || count($p) !== 2 || !is_numeric($p[0] ?? null) || !is_numeric($p[1] ?? null)) {
                throw new ValidationException(['points' => __('routes.points_invalid', ['max' => self::MAX_POINTS])]);
            }
            $lat = (float) $p[0];
            $lng = (float) $p[1];
            if ($lat < -85 || $lat > 85 || $lng < -180 || $lng > 180) {
                throw new ValidationException(['points' => __('routes.points_invalid', ['max' => self::MAX_POINTS])]);
            }
            $out[] = [round($lat, 5), round($lng, 5)];
        }
        if (Geo::length($out) > self::MAX_SPAN_M) {
            throw new ValidationException(['points' => __('routes.too_long', ['km' => (int) (self::MAX_SPAN_M / 1000)])]);
        }
        return $out;
    }

    /** @param list<array{0:float,1:float}> $points */
    public static function straight(array $points): array
    {
        $distance = Geo::length($points);
        return [
            'polyline' => Geo::encode($points),
            'distance_meters' => (int) round($distance),
            'ascent_meters' => null,
            'descent_meters' => null,
            'estimated_seconds' => self::estimate($distance, null),
            'follows_streets' => false,
        ];
    }

    /** openrouteservice, or null when it failed for a reason other than the points themselves. */
    private static function viaService(array $points): ?array
    {
        $body = json_encode([
            'coordinates' => array_map(static fn (array $p): array => [$p[1], $p[0]], $points),
            'elevation' => true,
            'instructions' => false,
            'preference' => 'recommended',
            // Tapped points need not sit exactly on a path: look up to 350 m around each.
            'radiuses' => array_fill(0, count($points), 350),
        ]);
        $headers = ['Authorization: ' . self::key(), 'Content-Type: application/json', 'Accept: application/geo+json'];
        try {
            $res = self::send((string) config('maps.ors_url'), $headers, (string) $body);
        } catch (\Throwable $e) {
            Logger::warning('Routing failed', ['error' => $e->getMessage()]);
            return null;
        }
        $json = json_decode($res['body'], true);
        if ($res['status'] === 404 || ($res['status'] === 400 && in_array((int) ($json['error']['code'] ?? 0), [2004, 2009, 2010], true))) {
            // 2010: no walkable way near a point; 2004/2009: too far or no path between them.
            throw new HttpException(422, 'ROUTE_NOT_FOUND', __('routes.not_found'));
        }
        $feature = $json['features'][0] ?? null;
        $coords = $feature['geometry']['coordinates'] ?? null;
        if ($res['status'] !== 200 || !is_array($coords) || count($coords) < 2) {
            Logger::warning('Routing answered without a route', ['status' => $res['status'], 'code' => $json['error']['code'] ?? null]);
            return null;
        }
        $line = [];
        foreach ($coords as $c) {
            if (is_array($c) && isset($c[0], $c[1])) {
                $line[] = [round((float) $c[1], 5), round((float) $c[0], 5)];
            }
        }
        $line = Geo::simplify($line, 2.0);
        $props = $feature['properties'] ?? [];
        $distance = (float) ($props['summary']['distance'] ?? Geo::length($line));
        $ascent = isset($props['ascent']) ? (int) round((float) $props['ascent']) : null;
        $descent = isset($props['descent']) ? (int) round((float) $props['descent']) : null;
        return [
            'polyline' => Geo::encode($line),
            'distance_meters' => (int) round($distance),
            'ascent_meters' => $ascent,
            'descent_meters' => $descent,
            'estimated_seconds' => self::estimate($distance, $ascent),
            'follows_streets' => true,
            'notice' => null,
        ];
    }

    /** @return array{status:int, body:string} */
    private static function send(string $url, array $headers, string $body): array
    {
        if (self::$transport !== null) {
            return (self::$transport)($url, $headers, $body);
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 10,
        ]);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($response === false) {
            throw new \RuntimeException($error ?: 'no response');
        }
        return ['status' => $status, 'body' => (string) $response];
    }
}
