<?php

declare(strict_types=1);

/*
 * Writes migrations/0017_seed_europe_cities.sql from the GeoNames "cities15000" dump.
 *
 *   php bin/geonames-cities.php path/to/cities15000.txt > migrations/0017_seed_europe_cities.sql
 *
 * Source: https://download.geonames.org/export/dump/cities15000.zip, GeoNames (geonames.org),
 * licensed CC BY 4.0. The site credits GeoNames on the Cities page.
 *
 * What is kept, for the countries in 0016_countries.sql:
 *   - places with 50,000 people or more (15,000 in Greece and Cyprus, the home market), and every capital;
 *   - not city districts (feature code PPLX), not London's boroughs (they are London);
 *   - a place within 8 km of a larger kept city is merged into it (Peristeri is Athens, Villeurbanne is Lyon).
 * The ten launch cities of 0003 keep their id, slug and names: they only get geoname_id and population.
 * Names: `name` is the Greek name GeoNames knows (the one closest to the usual spelling), else the
 * GeoNames name; `name_en` is the GeoNames name.
 */

if ($argc < 2 || !is_file($argv[1])) {
    fwrite(STDERR, "usage: php bin/geonames-cities.php cities15000.txt > migrations/0017_seed_europe_cities.sql\n");
    exit(1);
}

$countries = explode(' ', 'AT BE BG CH CY CZ DE DK EE ES FI FR GB GR HR HU IE IS IT LI LT LU LV MT NL NO PL PT RO SE SI SK');
$countries = array_flip($countries);

// The launch cities (0003): matched by distance to their centre, never renamed.
$launch = [
    'heraklion' => [35.3387, 25.1442], 'athens' => [37.9755, 23.7348], 'thessaloniki' => [40.6327, 22.9408],
    'patra' => [38.2466, 21.7346], 'chania' => [35.5138, 24.0180], 'rethymno' => [35.3693, 24.4737],
    'larisa' => [39.6390, 22.4191], 'volos' => [39.3622, 22.9420], 'ioannina' => [39.6650, 20.8537],
    'kalamata' => [37.0389, 22.1142],
];

// Names GeoNames lacks or spells unusually, by slug: [Greek name or null, English name or null].
$fixes = [
    'thivai' => ['Θήβα', 'Thebes'], 'milan' => ['Μιλάνο', null], 'palermo' => ['Παλέρμο', null],
    'genoa' => ['Γένοβα', null], 'bologna' => ['Μπολόνια', null], 'verona' => ['Βερόνα', null],
    'padua' => ['Πάδοβα', null], 'bari' => ['Μπάρι', null], 'catania' => ['Κατάνια', null],
    'palma' => ['Πάλμα', null], 'murcia' => ['Μούρθια', null], 'koeln' => [null, 'Cologne'],
    'sevilla' => [null, 'Seville'], 'nuernberg' => [null, 'Nuremberg'], 'muenchen' => [null, 'Munich'],
];

function km(float $lat1, float $lng1, float $lat2, float $lng2): float
{
    $a = sin(deg2rad($lat2 - $lat1) / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin(deg2rad($lng2 - $lng1) / 2) ** 2;
    return 6371 * 2 * asin(min(1, sqrt($a)));
}

function latin(string $greek): string
{
    static $map = [
        'α' => 'a', 'ά' => 'a', 'β' => 'v', 'γ' => 'g', 'δ' => 'd', 'ε' => 'e', 'έ' => 'e', 'ζ' => 'z', 'η' => 'i', 'ή' => 'i',
        'θ' => 'th', 'ι' => 'i', 'ί' => 'i', 'ϊ' => 'i', 'ΐ' => 'i', 'κ' => 'k', 'λ' => 'l', 'μ' => 'm', 'ν' => 'n', 'ξ' => 'x',
        'ο' => 'o', 'ό' => 'o', 'π' => 'p', 'ρ' => 'r', 'σ' => 's', 'ς' => 's', 'τ' => 't', 'υ' => 'y', 'ύ' => 'y', 'ϋ' => 'y',
        'ΰ' => 'y', 'φ' => 'f', 'χ' => 'ch', 'ψ' => 'ps', 'ω' => 'o', 'ώ' => 'o',
    ];
    return strtr(mb_strtolower($greek), $map);
}

/** The Greek name closest to the Latin one: modern spelling, one accent, no polytonic forms or "of Attica". */
function greekName(string $alternates, string $ascii): ?string
{
    $best = null;
    $bestScore = PHP_FLOAT_MAX;
    foreach (explode(',', $alternates) as $token) {
        if ($token === '' || !preg_match('/^[\p{Greek}\- ]+$/u', $token) || preg_match('/[\x{1F00}-\x{1FFF}]/u', $token)) {
            continue;
        }
        $score = levenshtein(substr(latin($token), 0, 255), substr(strtolower($ascii), 0, 255));
        $score += preg_match('/[άέήίόύώ]/u', $token) ? 0 : 1.5;   // unaccented forms are usually not the usual spelling
        $score += substr_count($token, ' ') * 2;                  // "Περιστέρι Αττικής"
        $score += mb_strtoupper($token) === $token ? 3 : 0;      // all capitals
        if ($score < $bestScore) {
            $best = $token;
            $bestScore = $score;
        }
    }
    return $best;
}

function slugify(string $ascii): string
{
    return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($ascii)), '-');
}

$rows = [];
foreach (file($argv[1]) as $line) {
    $f = explode("\t", rtrim($line, "\r\n"));
    if (count($f) < 18) {
        continue;
    }
    [$id, $name, $ascii, $alternates, $lat, $lng, , $code, $cc] = array_slice($f, 0, 9);
    $pop = (int) $f[14];
    if (!isset($countries[$cc]) || $code === 'PPLX') {
        continue;
    }
    if ($cc === 'GB' && $f[11] === 'GLA' && $name !== 'London') {
        continue; // a London borough
    }
    $min = in_array($cc, ['GR', 'CY'], true) ? 15000 : 50000;
    if ($pop < $min && $code !== 'PPLC') {
        continue;
    }
    $rows[] = [
        'id' => (int) $id, 'name' => $name, 'ascii' => $ascii, 'alt' => $alternates, 'cc' => $cc,
        'lat' => (float) $lat, 'lng' => (float) $lng, 'pop' => $pop, 'code' => $code, 'tz' => $f[17],
    ];
}
usort($rows, static fn (array $a, array $b): int => $b['pop'] <=> $a['pop'] ?: $a['id'] <=> $b['id']);

$kept = [];
foreach ($rows as $r) {
    foreach ($kept as $k) {
        if ($r['code'] !== 'PPLC' && km($r['lat'], $r['lng'], $k['lat'], $k['lng']) < 8) {
            continue 2;
        }
    }
    $kept[] = $r;
}

$q = static fn (string $s): string => "'" . str_replace(["\\", "'"], ["\\\\", "''"], $s) . "'";
$updates = [];
$inserts = [];
$slugs = array_fill_keys(array_keys($launch), true);
$matched = [];
foreach ($kept as $r) {
    foreach ($launch as $slug => [$la, $ln]) {
        if (!isset($matched[$slug]) && $r['cc'] === 'GR' && km($r['lat'], $r['lng'], $la, $ln) < 6) {
            $matched[$slug] = true;
            $updates[] = sprintf("UPDATE cities SET geoname_id = %d, population = %d WHERE slug = %s;", $r['id'], $r['pop'], $q($slug));
            continue 2;
        }
    }
    $slug = slugify($r['ascii']) ?: 'city-' . $r['id'];
    if (isset($slugs[$slug])) {
        $slug .= '-' . strtolower($r['cc']);
    }
    if (isset($slugs[$slug])) {
        $slug .= '-' . $r['id'];
    }
    $slugs[$slug] = true;
    $fix = $fixes[slugify($r['ascii'])] ?? [null, null];
    $inserts[] = sprintf(
        '(%d, %s, %s, %s, %s, %s, %.4F, %.4F, %d, 1, UTC_TIMESTAMP())',
        $r['id'], $q($slug), $q($fix[0] ?? greekName($r['alt'], $r['ascii']) ?? $fix[1] ?? $r['name']), $q($fix[1] ?? $r['name']), $q($r['cc']), $q($r['tz']),
        $r['lat'], $r['lng'], $r['pop']
    );
}
$missing = array_diff(array_keys($launch), array_keys($matched));

echo "-- Generated by bin/geonames-cities.php from GeoNames cities15000 (geonames.org, CC BY 4.0). Do not edit by hand.\n";
echo '-- ' . count($kept) . ' cities in ' . count(array_unique(array_column($kept, 'cc'))) . " countries. Reference data, not demo data.\n\n";
echo implode("\n", $updates), "\n";
if ($missing) {
    echo '-- Launch cities below the cut, kept as they are: ' . implode(', ', $missing) . "\n";
}
echo "\n";
foreach (array_chunk($inserts, 200) as $chunk) {
    echo "INSERT INTO cities (geoname_id, slug, name, name_en, country_code, timezone, center_lat, center_lng, population, is_active, created_at) VALUES\n";
    echo implode(",\n", $chunk), ";\n\n";
}
