<?php

declare(strict_types=1);

namespace Cityrova\Support;

/**
 * Draws a route as SVG path data in a fixed viewBox (no map tiles, no third-party requests).
 * Input is decoded [lat, lng] pieces of the SHAREABLE polyline; the output keeps the route's
 * proportions (longitude scaled by cos(latitude)) and centres it with a margin.
 */
final class RouteSvg
{
    /**
     * @param list<list<array{0:float,1:float}>> $pieces
     * @param list<array{lat:float,lng:float}> $pins
     * @return array{paths:list<string>,pins:list<array{x:float,y:float}>,start:?array{x:float,y:float},end:?array{x:float,y:float}}
     */
    public static function project(array $pieces, float $width, float $height, float $margin = 24.0, array $pins = []): array
    {
        $all = array_merge(...array_values($pieces ?: [[]]));
        if (count($all) < 2) {
            return ['paths' => [], 'pins' => [], 'start' => null, 'end' => null];
        }
        $lats = array_column($all, 0);
        $lngs = array_column($all, 1);
        $midLat = (min($lats) + max($lats)) / 2;
        $kx = cos(deg2rad($midLat));
        $minX = min($lngs) * $kx;
        $maxX = max($lngs) * $kx;
        $minY = min($lats);
        $maxY = max($lats);
        $spanX = max($maxX - $minX, 1e-9);
        $spanY = max($maxY - $minY, 1e-9);
        $scale = min(($width - 2 * $margin) / $spanX, ($height - 2 * $margin) / $spanY);
        $offX = ($width - $spanX * $scale) / 2;
        $offY = ($height - $spanY * $scale) / 2;
        $xy = static fn (float $lat, float $lng): array => [
            'x' => round($offX + ($lng * $kx - $minX) * $scale, 1),
            'y' => round($offY + ($maxY - $lat) * $scale, 1), // north up
        ];

        $paths = [];
        foreach ($pieces as $piece) {
            if (count($piece) < 2) {
                continue;
            }
            $d = '';
            foreach ($piece as $i => [$lat, $lng]) {
                $p = $xy($lat, $lng);
                $d .= ($i === 0 ? 'M' : 'L') . $p['x'] . ' ' . $p['y'];
            }
            $paths[] = $d;
        }
        $first = $pieces[array_key_first($pieces)];
        $lastPiece = $pieces[array_key_last($pieces)];
        $last = $lastPiece[count($lastPiece) - 1];
        return [
            'paths' => $paths,
            'pins' => array_map(static fn (array $pin): array => $xy((float) $pin['lat'], (float) $pin['lng']), $pins),
            'start' => $xy($first[0][0], $first[0][1]),
            'end' => $xy($last[0], $last[1]),
        ];
    }
}
