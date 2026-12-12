<?php

declare(strict_types=1);

/* Phase 4 pure functions: distance, Encoded Polyline, Douglas–Peucker, GPS filtering and privacy masking. */

use Cityrova\Modules\Walk\Geo;
use Cityrova\Modules\Walk\WalkProcessor;

/** Metres east → degrees of longitude at the given latitude (inverse of the haversine at walking scale). */
function gps_east(float $lat, float $meters): float
{
    return $meters / (111194.93 * cos(deg2rad($lat)));
}

/**
 * Synthetic fixes walking east: $n points, $step metres apart, $dt seconds apart.
 * @return list<array{id:int,segment:int,lat:float,lng:float,ts:float,accuracy:?float}>
 */
function gps_line(float $lat, float $lng, int $n, float $step, float $dt, float $t0, int $segment = 1, int $id0 = 1): array
{
    $out = [];
    for ($i = 0; $i < $n; $i++) {
        $out[] = ['id' => $id0 + $i, 'segment' => $segment, 'lat' => $lat, 'lng' => $lng + gps_east($lat, $step * $i), 'ts' => $t0 + $dt * $i, 'accuracy' => 5.0];
    }
    return $out;
}

T::test('geo: haversine distance', function () {
    check(abs(Geo::distance(0, 0, 1, 0) - 111195) < 5, 'one degree of latitude ≈ 111.2 km');
    // Heraklion centre → Athens centre is about 318 km.
    $d = Geo::distance(35.3387, 25.1442, 37.9838, 23.7275);
    check($d > 310000 && $d < 325000, (string) $d);
    check(abs(Geo::distance(35.34, 25.13, 35.34, 25.13 + gps_east(35.34, 100)) - 100) < 0.01, '100 m east');
});

T::test('polyline: Google reference vector and round trip', function () {
    $pts = [[38.5, -120.2], [40.7, -120.95], [43.252, -126.453]];
    check_same('_p~iF~ps|U_ulLnnqC_mqNvxq`@', Geo::encode($pts));
    check_same($pts, Geo::decode('_p~iF~ps|U_ulLnnqC_mqNvxq`@'));
    $walk = array_map(static fn (array $p): array => [$p['lat'], $p['lng']], gps_line(35.3387, 25.1442, 50, 7, 5, 0));
    $back = Geo::decode(Geo::encode($walk));
    check_same(count($walk), count($back));
    foreach ($walk as $i => $p) {
        check(abs($p[0] - $back[$i][0]) < 1e-5 && abs($p[1] - $back[$i][1]) < 1e-5, "point {$i} within 1e-5°");
    }
    check_same('', Geo::encode([]));
    check_same([], Geo::decode(''));
});

T::test('simplify: straight runs collapse, corners stay', function () {
    $line = array_map(static fn (array $p): array => [$p['lat'], $p['lng']], gps_line(35.34, 25.13, 20, 10, 1, 0));
    check_same([$line[0], $line[19]], Geo::simplify($line, 3));
    // An L: 100 m east, then 100 m north.
    $north = array_map(static fn (int $i): array => [35.34 + $i * 10 / 111194.93, $line[10][1]], range(1, 10));
    $l = [...array_slice($line, 0, 11), ...$north];
    $s = Geo::simplify($l, 3);
    check_same(3, count($s), 'start, corner, end');
    check_same($line[10], $s[1]);
    check_same([[1.0, 2.0]], Geo::simplify([[1.0, 2.0]], 3));
});

T::test('filter: accuracy, jumps, duplicates and jitter are dropped; distance stays within segments', function () {
    $t0 = 1_800_000_000.0;
    $pts = gps_line(35.34, 25.13, 21, 6, 5, $t0); // 120 m at 1.2 m/s
    $pts[5]['accuracy'] = 80.0;                                 // low accuracy
    $pts[8]['lat'] += 500 / 111194.93;                          // 500 m jump north
    $pts[] = ['id' => 100, 'segment' => 1, 'lat' => $pts[20]['lat'], 'lng' => $pts[20]['lng'], 'ts' => $pts[20]['ts'], 'accuracy' => 5.0]; // duplicate time
    $pts[] = ['id' => 101, 'segment' => 1, 'lat' => $pts[20]['lat'], 'lng' => $pts[20]['lng'] + gps_east(35.34, 1), 'ts' => $pts[20]['ts'] + 5, 'accuracy' => 5.0]; // 1 m jitter
    $pts[] = ['id' => 102, 'segment' => 1, 'lat' => 35.34, 'lng' => 25.13, 'ts' => $t0 + 99999, 'accuracy' => 5.0]; // after the walk
    // Segment 2 starts 300 m further east after a pause: no distance across the gap.
    $seg2 = gps_line(35.34, 25.13 + gps_east(35.34, 420), 11, 6, 5, $t0 + 400, 2, 200);
    $r = WalkProcessor::filter([...$pts, ...$seg2], (int) $t0, (int) $t0 + 600);

    check_same('low_accuracy', $r['decisions'][6]);
    check_same('jump', $r['decisions'][9]);
    check_same('duplicate', $r['decisions'][100]);
    check_same('jitter', $r['decisions'][101]);
    check_same('out_of_range', $r['decisions'][102]);
    check_same(null, $r['decisions'][1]);
    check_same(19 + 11, $r['accepted']);
    check(abs($r['distance'] - (120 + 60)) < 0.5, 'distance 120 m + 60 m, not across the pause: ' . $r['distance']);
    check_same(2, count($r['pieces']));
    check_same(105 + 50, $r['duration'], 'active time per segment, standing still included');
});

T::test('filter: a bad first fix is outvoted by the next consistent ones', function () {
    $t0 = 1_800_000_000.0;
    $pts = gps_line(35.34, 25.13, 10, 6, 5, $t0);
    $pts[0]['lng'] -= gps_east(35.34, 2000); // the first fix is 2 km off
    $r = WalkProcessor::filter($pts, (int) $t0, (int) $t0 + 100);
    check_same(null, $r['decisions'][2], 're-anchored after three agreeing fixes');
    check_same(9, $r['accepted'], 'the nine real fixes are accepted');
    check_same('jump', $r['decisions'][1], 'the outvoted first fix is rejected');
    check(abs($r['distance'] - 48) < 0.5, 'no distance from the bad fix: ' . $r['distance']);
    check_same(1, count($r['pieces']), 'the lone bad fix is not a polyline piece');
});

T::test('filter: a stretch in a car is cut out, the walking around it still counts', function () {
    $t0 = 1_800_000_000.0;
    $walk1 = gps_line(35.34, 25.13, 61, 4, 3, $t0);                                     // 240 m in 180 s (4.8 km/h)
    $lng1 = $walk1[60]['lng'];
    $car = gps_line(35.34, $lng1 + gps_east(35.34, 20), 40, 20, 3, $t0 + 183, 1, 100); // 780 m at 24 km/h: under the jump limit
    $lng2 = $car[39]['lng'];
    $walk2 = gps_line(35.34, $lng2 + gps_east(35.34, 4), 61, 4, 3, $t0 + 303, 1, 200); // 240 m more on foot
    $r = WalkProcessor::filter([...$walk1, ...$car, ...$walk2], (int) $t0, (int) $t0 + 500);

    check_same('vehicle', $r['decisions'][120], 'the drive is flagged');
    check_same(null, $r['decisions'][1], 'the first walk counts');
    check_same(null, $r['decisions'][260], 'the walk after it counts');
    check($r['vehicle_meters'] >= 780 && $r['vehicle_meters'] <= 1100, 'the drive is cut: ' . $r['vehicle_meters']);
    check($r['distance'] < 480, 'less than both walks together, nothing of the drive: ' . $r['distance']);
    check($r['distance'] > 150, 'some walking still counts: ' . $r['distance']);
    check_same(2, count($r['pieces']), 'no line across the drive');
    check($r['duration'] < 480, 'the time of the drive is cut too: ' . $r['duration']);

    $brisk = WalkProcessor::filter(gps_line(35.34, 25.13, 101, 5, 3, $t0), (int) $t0, (int) $t0 + 400); // 6 km/h
    check_same(0, $brisk['vehicle_meters'], 'a brisk walk loses nothing');
    $sprint = gps_line(35.34, 25.13, 61, 4, 3, $t0);
    for ($i = 30; $i < 61; $i++) { // 15 s of running (5 m/s) in the middle of a walk
        $sprint[$i]['lng'] += gps_east(35.34, min($i - 30, 5) * 11);
    }
    check_same(0, WalkProcessor::filter($sprint, (int) $t0, (int) $t0 + 400)['vehicle_meters'], 'a quick dash across a road is not a vehicle');
});

T::test('filter: a fast drive (its fixes all rejected as jumps) is still caught, red light and all', function () {
    $t0 = 1_800_000_000.0;
    $walk1 = gps_line(35.34, 25.13, 61, 4, 3, $t0);                                       // 240 m on foot
    $at = $walk1[60]['lng'];
    $car1 = gps_line(35.34, $at + gps_east(35.34, 42), 50, 42, 3, $t0 + 183, 1, 100);    // 50 km/h for 2.5 min
    $at = $car1[49]['lng'];
    $light = gps_line(35.34, $at, 10, 0.5, 3, $t0 + 333, 1, 200);                        // 30 s at a red light
    $at = $light[9]['lng'];
    $car2 = gps_line(35.34, $at + gps_east(35.34, 42), 50, 42, 3, $t0 + 363, 1, 300);    // and on again
    $at = $car2[49]['lng'];
    $walk2 = gps_line(35.34, $at + gps_east(35.34, 4), 61, 4, 3, $t0 + 513, 1, 400);     // 240 m on foot
    $r = WalkProcessor::filter([...$walk1, ...$car1, ...$light, ...$car2, ...$walk2], (int) $t0, (int) $t0 + 700);

    check_same('vehicle', $r['decisions'][120], 'a fix of the drive is marked as the drive, not just a jump');
    check_same('vehicle', $r['decisions'][205], 'the red light inside the drive too');
    check($r['vehicle_meters'] > 4000 && $r['vehicle_meters'] < 4800, 'the whole drive is reported: ' . $r['vehicle_meters']);
    check($r['distance'] > 400 && $r['distance'] <= 481, 'the walking counts, right up to the car, and none of the drive: ' . $r['distance']);
    check($r['duration'] > 330 && $r['duration'] < 400, 'and only walking time: ' . $r['duration']);
    check_same(null, $r['decisions'][1], 'the walk before counts');
    check_same(null, $r['decisions'][460], 'the walk after counts');

    $only = WalkProcessor::filter([...$car1, ...$light, ...$car2], (int) $t0 + 183, (int) $t0 + 520);
    check($only['distance'] < 100, 'a "walk" that was all driving is left with nothing: ' . $only['distance']);
    check($only['vehicle_meters'] > 4000, 'and says how much was driven');
});

T::test('filter: stale first fixes far away are not a drive', function () {
    $t0 = 1_800_000_000.0;
    $pts = gps_line(35.34, 25.13, 80, 4, 3, $t0);
    for ($i = 0; $i < 5; $i++) {
        $pts[$i]['lng'] -= gps_east(35.34, 3000); // the phone's last known place, 3 km away
    }
    $r = WalkProcessor::filter($pts, (int) $t0, (int) $t0 + 300);
    check_same(0, $r['vehicle_meters'], 'no drive from a teleport: ' . $r['vehicle_meters']);
});

T::test('filter: standing still for five minutes or more is not walking time, nor its GPS jitter distance', function () {
    $t0 = 1_800_000_000.0;
    $walk1 = gps_line(35.34, 25.13, 61, 4, 3, $t0);                       // 240 m in 180 s
    $home = $walk1[60];
    $jitter = [];
    for ($i = 1; $i <= 2880; $i++) {                                     // 8 hours indoors, a fix every 10 s
        $jitter[] = ['id' => 1000 + $i, 'segment' => 1, 'lat' => $home['lat'] + 18 * sin($i * 1.7) / 111194.93,
            'lng' => $home['lng'] + gps_east(35.34, 18 * cos($i * 2.3)), 'ts' => $home['ts'] + 10 * $i, 'accuracy' => 20.0];
    }
    $back = $home['ts'] + 28810;
    $walk2 = gps_line(35.34, $home['lng'] + gps_east(35.34, 4), 61, 4, 3, $back, 1, 5000); // 240 m more
    $r = WalkProcessor::filter([...$walk1, ...$jitter, ...$walk2], (int) $t0, (int) $back + 200);
    check($r['duration'] < 420, 'eight hours at home do not count: ' . $r['duration']);
    check($r['distance'] > 380 && $r['distance'] < 520, 'nor the jitter there: ' . $r['distance']);
    check_same('still', $r['decisions'][1500], 'the jitter is dropped as standing still');
    check_same(null, $r['decisions'][5060], 'the walk after counts');
    check_same(0, $r['vehicle_meters']);

    // A three-minute stop (a red light, a quick look in a window) still counts as part of the walk.
    $stop = gps_line(35.34, $home['lng'], 60, 0.4, 3, $home['ts'] + 3, 1, 9000);
    $walk3 = gps_line(35.34, $home['lng'] + gps_east(35.34, 28), 61, 4, 3, $home['ts'] + 183, 1, 9500);
    $r = WalkProcessor::filter([...$walk1, ...$stop, ...$walk3], (int) $t0, (int) $t0 + 600);
    check($r['duration'] > 500, 'a short stop is kept: ' . $r['duration']);
});

T::test('steps: fast with almost no steps is a bike; slow without steps is never flagged', function () {
    check(WalkProcessor::rolling(3000, 1200, 200), '9 km/h, 200 steps for 3 km: on wheels');
    check(!WalkProcessor::rolling(3000, 1200, 4000), '9 km/h with 4000 steps: a fast walker or a jogger');
    check(!WalkProcessor::rolling(3000, 1200, null), 'no step count: no judgement');
    check(!WalkProcessor::rolling(3000, 2400, 0), '4.5 km/h and no steps: a wheelchair or a pushchair, never flagged');
});

T::test('masking: start and end trimmed, privacy zones cut out with a split', function () {
    // 1 km east in 5 m steps.
    $walk = array_map(static fn (array $p): array => [$p['lat'], $p['lng']], gps_line(35.34, 25.13, 201, 5, 4, 0));
    $none = WalkProcessor::shareable([$walk], []);
    check_same(1, count($none));
    $first = $none[0][0];
    $last = $none[0][count($none[0]) - 1];
    check(Geo::distance(35.34, 25.13, $first[0], $first[1]) >= WalkProcessor::TRIM_M, 'nothing within 200 m of the start');
    check(Geo::distance($walk[200][0], $walk[200][1], $last[0], $last[1]) >= WalkProcessor::TRIM_M, 'nothing within 200 m of the end');
    check(abs(Geo::length($none[0]) - 600) <= 10, 'about 600 m remain: ' . Geo::length($none[0]));

    $zone = ['lat' => 35.34, 'lng' => 25.13 + gps_east(35.34, 500), 'radius' => 100.0];
    $cut = WalkProcessor::shareable([$walk], [$zone]);
    check_same(2, count($cut), 'split around the zone');
    foreach ($cut as $piece) {
        foreach ($piece as $p) {
            check(Geo::distance($p[0], $p[1], $zone['lat'], $zone['lng']) >= 100, 'no point inside the zone');
        }
    }
    check_same([], WalkProcessor::shareable([array_slice($walk, 0, 60)], []), 'a 300 m walk has nothing shareable');
    check_same([], WalkProcessor::shareable([], []));
});

T::test('masking: a straight line between sparse fixes may not cross a zone', function () {
    // Fixes 150 m apart: none lands inside a 100 m zone sitting between two of them.
    $walk = array_map(static fn (array $p): array => [$p['lat'], $p['lng']], gps_line(35.34, 25.13, 9, 150, 60, 0));
    $zone = ['lat' => 35.34, 'lng' => 25.13 + gps_east(35.34, 525), 'radius' => 60.0];
    $cut = WalkProcessor::shareable([$walk], [$zone]);
    check_same(2, count($cut), 'split where the line would cross');
    foreach ($cut as $piece) {
        for ($i = 1; $i < count($piece); $i++) {
            $mid = [($piece[$i - 1][0] + $piece[$i][0]) / 2, ($piece[$i - 1][1] + $piece[$i][1]) / 2];
            check(Geo::distance($mid[0], $mid[1], $zone['lat'], $zone['lng']) >= 60, 'no segment through the zone');
        }
    }
});

T::test('bbox: computed from the given pieces only', function () {
    check_same(null, Geo::bbox([]));
    check_same(['min_lat' => 1.0, 'max_lat' => 3.0, 'min_lng' => -2.0, 'max_lng' => 5.0], Geo::bbox([[[1.0, 5.0], [2.0, -2.0]], [[3.0, 0.0]]]));
});
