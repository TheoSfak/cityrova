<?php

declare(strict_types=1);

/*
 * The pure PHP H3 port against reference values from the official h3-js build
 * (tests/Support/h3_reference.json): point → cell at every resolution 0–15 (Greek cities, random
 * points worldwide, poles, around the 12 pentagons), cell centres, boundaries (hexagons, pentagons,
 * Class III edge crossings) and parents.
 */

use Cityrova\Support\H3;

$ref = json_decode((string) file_get_contents(dirname(__DIR__) . '/Support/h3_reference.json'), true);

T::test('h3: latLngToCell matches h3-js at every resolution', function () use ($ref) {
    $bad = [];
    foreach ($ref['cases'] as [$lat, $lng, $res, $cell]) {
        $mine = H3::toString(H3::latLngToCell((float) $lat, (float) $lng, (int) $res));
        if ($mine !== $cell) {
            $bad[] = "{$lat},{$lng} r{$res}: {$mine} ≠ {$cell}";
        }
    }
    check_same([], array_slice($bad, 0, 5), count($bad) . ' of ' . count($ref['cases']) . ' differ');
    check(count($ref['cases']) > 250, 'enough cases');
    // The H3 documentation's own example.
    check_same('87283472bffffff', H3::toString(H3::latLngToCell(37.3615593, -122.0553238, 7)));
});

T::test('h3: centres, boundaries and parents match h3-js', function () use ($ref) {
    $maxCentre = 0.0;
    $maxVertex = 0.0;
    $pentagons = 0;
    foreach ($ref['cells'] as [$cell, $centre, $boundary, $parent]) {
        $h = H3::fromString($cell);
        check(H3::isValidCell($h), "valid {$cell}");
        check_same($cell, H3::toString($h));
        [$lat, $lng] = H3::cellToLatLng($h);
        $maxCentre = max($maxCentre, abs($lat - $centre[0]), abs(fmod($lng - $centre[1] + 540, 360) - 180));
        $mine = H3::cellToBoundary($h);
        check_same(count($boundary), count($mine), "vertex count of {$cell}");
        foreach ($mine as $i => $v) {
            $maxVertex = max($maxVertex, abs($v[0] - $boundary[$i][0]), abs(fmod($v[1] - $boundary[$i][1] + 540, 360) - 180));
        }
        $pentagons += H3::isPentagon($h) ? 1 : 0;
        if ($parent !== null) {
            check_same($parent, H3::toString(H3::cellToParent($h, H3::getResolution($h) - 1)), "parent of {$cell}");
        }
    }
    check($maxCentre < 1e-9, "centres within 1e-9° (max {$maxCentre})");
    check($maxVertex < 1e-9, "vertices within 1e-9° (max {$maxVertex})");
    check($pentagons >= 12, 'pentagons covered');
});

T::test('h3: ids, resolution, validity and bad input', function () {
    $h = H3::latLngToCell(35.3387, 25.1442, 10);
    check_same(10, H3::getResolution($h));
    check($h > 0 && $h < PHP_INT_MAX, 'fits a positive 64-bit int (BIGINT UNSIGNED)');
    check_same(H3::latLngToCell(35.3387, 25.1442, 9), H3::cellToParent($h, 9), 'parent = cell of the same point one level up');
    check(!H3::isValidCell(0) && !H3::isValidCell(H3::fromString('8f2830828052d26') & ~(1 << 59)), 'mode bit required');
    check_throws(fn () => H3::latLngToCell(NAN, 1.0, 9), InvalidArgumentException::class);
    check_throws(fn () => H3::latLngToCell(1.0, 1.0, 16), InvalidArgumentException::class);
    check_throws(fn () => H3::fromString('not-a-cell'), InvalidArgumentException::class);
});
