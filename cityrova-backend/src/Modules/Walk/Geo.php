<?php

declare(strict_types=1);

namespace Cityrova\Modules\Walk;

/**
 * Small geometry toolkit for walking routes: great-circle distance, Google Encoded Polyline
 * (precision 5) and Douglas–Peucker simplification. Points are [lat, lng] arrays.
 */
final class Geo
{
    private const EARTH_RADIUS_M = 6371008.8;

    public static function distance(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $p1 = deg2rad($lat1);
        $p2 = deg2rad($lat2);
        $dp = $p2 - $p1;
        $dl = deg2rad($lng2 - $lng1);
        $a = sin($dp / 2) ** 2 + cos($p1) * cos($p2) * sin($dl / 2) ** 2;
        return 2 * self::EARTH_RADIUS_M * asin(min(1.0, sqrt($a)));
    }

    /** @param list<array{0:float,1:float}> $points */
    public static function length(array $points): float
    {
        $total = 0.0;
        for ($i = 1, $n = count($points); $i < $n; $i++) {
            $total += self::distance($points[$i - 1][0], $points[$i - 1][1], $points[$i][0], $points[$i][1]);
        }
        return $total;
    }

    /** Google Encoded Polyline Algorithm Format. @param list<array{0:float,1:float}> $points */
    public static function encode(array $points): string
    {
        $out = '';
        $prevLat = 0;
        $prevLng = 0;
        foreach ($points as [$lat, $lng]) {
            $ilat = (int) round($lat * 1e5);
            $ilng = (int) round($lng * 1e5);
            $out .= self::encodeValue($ilat - $prevLat) . self::encodeValue($ilng - $prevLng);
            $prevLat = $ilat;
            $prevLng = $ilng;
        }
        return $out;
    }

    /** @return list<array{0:float,1:float}> */
    public static function decode(string $encoded): array
    {
        $points = [];
        $index = 0;
        $lat = 0;
        $lng = 0;
        $len = strlen($encoded);
        while ($index < $len) {
            foreach ([0, 1] as $axis) {
                $shift = 0;
                $result = 0;
                do {
                    $b = ord($encoded[$index++]) - 63;
                    $result |= ($b & 0x1f) << $shift;
                    $shift += 5;
                } while ($b >= 0x20 && $index < $len);
                $delta = ($result & 1) ? ~($result >> 1) : ($result >> 1);
                if ($axis === 0) {
                    $lat += $delta;
                } else {
                    $lng += $delta;
                }
            }
            $points[] = [$lat / 1e5, $lng / 1e5];
        }
        return $points;
    }

    /**
     * Douglas–Peucker on a local flat projection (fine at walking scale).
     * @param list<array{0:float,1:float}> $points
     * @return list<array{0:float,1:float}>
     */
    public static function simplify(array $points, float $toleranceMeters): array
    {
        $n = count($points);
        if ($n <= 2) {
            return $points;
        }
        $lat0 = deg2rad($points[0][0]);
        $xy = array_map(static fn (array $p): array => [
            deg2rad($p[1]) * cos($lat0) * self::EARTH_RADIUS_M,
            deg2rad($p[0]) * self::EARTH_RADIUS_M,
        ], $points);
        $keep = array_fill(0, $n, false);
        $keep[0] = $keep[$n - 1] = true;
        $stack = [[0, $n - 1]];
        while ($stack) {
            [$first, $last] = array_pop($stack);
            $maxDist = 0.0;
            $index = -1;
            for ($i = $first + 1; $i < $last; $i++) {
                $d = self::segmentDistance($xy[$i], $xy[$first], $xy[$last]);
                if ($d > $maxDist) {
                    $maxDist = $d;
                    $index = $i;
                }
            }
            if ($index !== -1 && $maxDist > $toleranceMeters) {
                $keep[$index] = true;
                $stack[] = [$first, $index];
                $stack[] = [$index, $last];
            }
        }
        $out = [];
        foreach ($points as $i => $p) {
            if ($keep[$i]) {
                $out[] = $p;
            }
        }
        return $out;
    }

    /**
     * The same line with a point at least every $stepMeters.
     * @param list<array{0:float,1:float}> $points
     * @return list<array{0:float,1:float}>
     */
    public static function densify(array $points, float $stepMeters): array
    {
        $out = [];
        foreach ($points as $i => $p) {
            if ($i > 0) {
                $a = $points[$i - 1];
                $parts = (int) ceil(self::distance($a[0], $a[1], $p[0], $p[1]) / $stepMeters);
                for ($s = 1; $s < $parts; $s++) {
                    $out[] = [$a[0] + ($p[0] - $a[0]) * $s / $parts, $a[1] + ($p[1] - $a[1]) * $s / $parts];
                }
            }
            $out[] = $p;
        }
        return $out;
    }

    /** @param list<list<array{0:float,1:float}>> $pieces @return null|array{min_lat:float,max_lat:float,min_lng:float,max_lng:float} */
    public static function bbox(array $pieces): ?array
    {
        $box = null;
        foreach ($pieces as $piece) {
            foreach ($piece as [$lat, $lng]) {
                if ($box === null) {
                    $box = ['min_lat' => $lat, 'max_lat' => $lat, 'min_lng' => $lng, 'max_lng' => $lng];
                    continue;
                }
                $box['min_lat'] = min($box['min_lat'], $lat);
                $box['max_lat'] = max($box['max_lat'], $lat);
                $box['min_lng'] = min($box['min_lng'], $lng);
                $box['max_lng'] = max($box['max_lng'], $lng);
            }
        }
        return $box;
    }

    /**
     * The closest point ON the given path to [lat, lng], or null when the path is farther than
     * $maxMeters. Used to place a moment pin on the shareable route: the result is always a point of
     * the shareable line itself, never the original position.
     * @param list<list<array{0:float,1:float}>> $pieces
     * @return null|array{0:float,1:float}
     */
    public static function snap(float $lat, float $lng, array $pieces, float $maxMeters): ?array
    {
        // Local equirectangular metres around the query point: exact enough over a few hundred metres.
        $mLat = 111_195.08;
        $mLng = 111_195.08 * cos(deg2rad($lat));
        $best = null;
        $bestD = INF;
        foreach ($pieces as $piece) {
            $n = count($piece);
            for ($i = 0; $i < $n; $i++) {
                $a = [($piece[$i][0] - $lat) * $mLat, ($piece[$i][1] - $lng) * $mLng];
                $b = $i + 1 < $n ? [($piece[$i + 1][0] - $lat) * $mLat, ($piece[$i + 1][1] - $lng) * $mLng] : $a;
                [$dx, $dy] = [$b[0] - $a[0], $b[1] - $a[1]];
                $len2 = $dx * $dx + $dy * $dy;
                $t = $len2 > 0 ? max(0.0, min(1.0, -($a[0] * $dx + $a[1] * $dy) / $len2)) : 0.0;
                [$x, $y] = [$a[0] + $t * $dx, $a[1] + $t * $dy];
                $d = hypot($x, $y);
                if ($d < $bestD) {
                    $bestD = $d;
                    $best = [round($lat + $x / $mLat, 5), round($lng + $y / $mLng, 5)];
                }
            }
        }
        return $bestD <= $maxMeters ? $best : null;
    }

    private static function encodeValue(int $value): string
    {
        $value = $value < 0 ? ~($value << 1) : ($value << 1);
        $out = '';
        while ($value >= 0x20) {
            $out .= chr((0x20 | ($value & 0x1f)) + 63);
            $value >>= 5;
        }
        return $out . chr($value + 63);
    }

    private static function segmentDistance(array $p, array $a, array $b): float
    {
        [$dx, $dy] = [$b[0] - $a[0], $b[1] - $a[1]];
        $len2 = $dx * $dx + $dy * $dy;
        $t = $len2 > 0 ? max(0.0, min(1.0, (($p[0] - $a[0]) * $dx + ($p[1] - $a[1]) * $dy) / $len2)) : 0.0;
        return hypot($p[0] - ($a[0] + $t * $dx), $p[1] - ($a[1] + $t * $dy));
    }
}
