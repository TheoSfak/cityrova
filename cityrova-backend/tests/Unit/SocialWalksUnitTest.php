<?php

declare(strict_types=1);

/* Phase 5 pure functions: snapping moment pins onto the shareable line, the route SVG projection, the main vibe. */

use Cityrova\Modules\Walk\Geo;
use Cityrova\Modules\Walk\MomentService;
use Cityrova\Support\RouteSvg;

T::test('snap: a nearby point lands ON the line; far points get nothing', function () {
    $lat = 35.34;
    $east = static fn (float $m): float => 25.13 + $m / (111195.08 * cos(deg2rad($lat)));
    $north = static fn (float $m): float => $lat + $m / 111195.08;
    $pieces = [[[$lat, $east(0)], [$lat, $east(300)]], [[$lat, $east(500)], [$lat, $east(800)]]];

    $pin = Geo::snap($north(12), $east(150), $pieces, 40);
    check($pin !== null, 'within 40 m');
    check(abs($pin[0] - round($lat, 5)) < 1e-9, 'moved onto the line (same latitude as the path)');
    check(Geo::distance($pin[0], $pin[1], $lat, $east(150)) < 1.5, 'the foot of the perpendicular');

    check_same(null, Geo::snap($north(60), $east(150), $pieces, 40), '60 m away');
    // In the gap between the two pieces (a privacy zone was cut there), 100 m from either end.
    check_same(null, Geo::snap($lat, $east(400), $pieces, 40));
    // Past the end: snaps to the last vertex when close enough.
    $end = Geo::snap($lat, $east(820), $pieces, 40);
    check(Geo::distance($end[0], $end[1], $lat, $east(800)) < 1, 'clamped to the end of the piece');
    check_same(null, Geo::snap($lat, $east(100), [], 40), 'no line, no pin');
});

T::test('route svg: fits the box with margins, north up, proportions kept, pins projected', function () {
    $pieces = [[[35.0, 25.0], [35.0, 25.01]], [[35.002, 25.01], [35.004, 25.012]]];
    $svg = RouteSvg::project($pieces, 640, 440, 36, [['lat' => 35.0, 'lng' => 25.005]]);
    check_same(2, count($svg['paths']));
    check(str_starts_with($svg['paths'][0], 'M') && str_contains($svg['paths'][0], 'L'), 'path data');
    preg_match_all('/[ML]([\d.]+) ([\d.]+)/', implode('', $svg['paths']), $m);
    foreach ($m[1] as $x) {
        check($x >= 35.9 && $x <= 604.1, "x inside the margins: {$x}");
    }
    foreach ($m[2] as $y) {
        check($y >= 35.9 && $y <= 404.1, "y inside the margins: {$y}");
    }
    check($svg['end']['y'] < $svg['start']['y'], 'north is up: the northern end is higher');
    check(abs($svg['pins'][0]['y'] - $svg['start']['y']) < 0.2, 'the pin on the first stretch shares its y');
    check($svg['pins'][0]['x'] > $svg['start']['x'], 'and lies east of the start');
    check_same(['paths' => [], 'pins' => [], 'start' => null, 'end' => null], RouteSvg::project([[[35.0, 25.0]]], 640, 440));
});

T::test('moments: the most frequent vibe tag names the walk', function () {
    check_same('sunset', MomentService::mainVibe([['vibe_tag' => 'sunset'], ['vibe_tag' => null], ['vibe_tag' => 'dog_walk'], ['vibe_tag' => 'sunset']]));
    check_same(null, MomentService::mainVibe([['vibe_tag' => null]]));
    check_same(null, MomentService::mainVibe([]));
});
