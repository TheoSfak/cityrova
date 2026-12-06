<?php

declare(strict_types=1);

/* Phase 6 pure functions: the cells a path covers, period windows, public levels, GPX parsing. */

use Cityrova\Core\Http\ValidationException;
use Cityrova\Modules\Heatmap\HeatmapService;
use Cityrova\Modules\Walk\Geo;
use Cityrova\Support\Gpx;
use Cityrova\Support\H3;

T::test('heatmap cells: a path covers a contiguous chain of cells, passes counted per entry', function () {
    $lat = 35.3387;
    $east = static fn (float $m): float => 25.1342 + $m / (111195.08 * cos(deg2rad($lat)));
    // 1 km east with points 60 m apart: densified, every cell along the way is found.
    $path = array_map(static fn ($m) => [$lat, $east($m)], range(0, 1000, 60));
    $cells = HeatmapService::cellsForPieces([$path]);
    check(count($cells) >= 6 && count($cells) <= 20, 'about one cell per 75–150 m: ' . count($cells));
    foreach (array_keys($cells) as $c) {
        check_same(10, H3::getResolution($c));
    }
    // Every densified sample's cell is in the set (nothing skipped between the GPS points).
    for ($m = 0; $m <= 1000; $m += 7) {
        check(isset($cells[H3::latLngToCell($lat, $east(min($m, 1000)), 10)]), "sample at {$m} m covered");
    }
    check_same(1, max($cells), 'one pass each on a straight line');
    // There and back: each cell is entered twice (the turn-around cell once, as the walk never leaves it).
    $back = [...$path, ...array_reverse($path)];
    $twice = HeatmapService::cellsForPieces([$back]);
    check_same(array_keys($cells), array_keys($twice));
    check(count(array_filter($twice, static fn ($n) => $n === 2)) >= count($cells) - 1, 'cells passed twice');
    check_same([], HeatmapService::cellsForPieces([]));
    // Pieces are not joined: a gap between two pieces adds no cells in between.
    $gap = HeatmapService::cellsForPieces([[[$lat, $east(0)], [$lat, $east(50)]], [[$lat, $east(950)], [$lat, $east(1000)]]]);
    check(count($gap) <= 4, 'no cells across the gap');
});

T::test('heatmap periods: day, Monday weeks, months, years, all; levels 1–5', function () {
    check_same(['2026-12-06', '2026-12-07'], HeatmapService::periodRange('day', '2026-12-06'));
    check_same(['2026-11-30', '2026-12-07'], HeatmapService::periodRange('week', '2026-12-06'), 'Sunday belongs to the week from Monday');
    check_same(['2026-11-30', '2026-12-07'], HeatmapService::periodRange('week', '2026-11-30'));
    check_same(['2026-12-01', '2027-01-01'], HeatmapService::periodRange('month', '2026-12-06'));
    check_same(['2024-02-01', '2024-03-01'], HeatmapService::periodRange('month', '2024-02-29'));
    check_same(['2026-01-01', '2027-01-01'], HeatmapService::periodRange('year', '2026-12-06'));
    check_same('1970-01-01', HeatmapService::periodRange('all', '2026-12-06')[0]);
    check_same([1, 1, 2, 3, 5, 5], array_map([HeatmapService::class, 'level'], [0.0, 0.2, 0.4, 0.5, 0.81, 1.0]));
});

T::test('gpx: tracks and routes read; DOCTYPE/entities, bad coordinates and empty files refused', function () {
    $trk = '<?xml version="1.0"?><gpx version="1.1" xmlns="http://www.topografix.com/GPX/1/1"><trk><trkseg>'
        . '<trkpt lat="35.3401" lon="25.1360"/><trkpt lat="35.3405" lon="25.1371"/><trkpt lat="35.3410" lon="25.1382"/>'
        . '</trkseg><trkseg><trkpt lat="35.3420" lon="25.1390"/><trkpt lat="35.3425" lon="25.1400"/></trkseg></trk></gpx>';
    $pieces = Gpx::parse($trk);
    check_same(2, count($pieces));
    check_same([35.3401, 25.136], $pieces[0][0]);
    $rte = '<gpx><rte><rtept lat="37.97" lon="23.72"/><rtept lat="37.971" lon="23.725"/></rte></gpx>';
    check_same([[[37.97, 23.72], [37.971, 23.725]]], Gpx::parse($rte), 'routes when there is no track');
    $xxe = '<?xml version="1.0"?><!DOCTYPE gpx [<!ENTITY x SYSTEM "file:///etc/passwd">]><gpx><trk><trkseg><trkpt lat="1" lon="1"><name>&x;</name></trkpt><trkpt lat="1.1" lon="1"/></trkseg></trk></gpx>';
    check_throws(fn () => Gpx::parse($xxe), ValidationException::class);
    check_throws(fn () => Gpx::parse('<gpx><trk><trkseg><trkpt lat="95" lon="1"/><trkpt lat="1" lon="1"/></trkseg></trk></gpx>'), ValidationException::class);
    check_throws(fn () => Gpx::parse('<gpx><trk><trkseg><trkpt lat="1" lon="1"/></trkseg></trk></gpx>'), ValidationException::class);
    check_throws(fn () => Gpx::parse('<kml><Document/></kml>'), ValidationException::class);
    check_throws(fn () => Gpx::parse('not xml at all'), ValidationException::class);
    check(Geo::length($pieces[0]) > 100, 'sanity: the sample track is a real distance');
});
