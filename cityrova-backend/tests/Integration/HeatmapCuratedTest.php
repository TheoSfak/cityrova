<?php

declare(strict_types=1);

/*
 * Phase 6 against the development database, calling the services directly: real walks through the
 * GPS worker record personal heatmap cells (private, shareable flags around trims and privacy
 * zones); the city heatmap rebuild applies the 24h delay, k ≥ 5 distinct walkers, opt-out and
 * account deletion, and exposes levels only; curated routes (team GPX routes with photos,
 * featured community routes that drop out when made private), discovery by bounding box, export.
 */

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Modules\Account\AccountDeletionService;
use Cityrova\Modules\Admin\RoleService;
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\Export\ExportService;
use Cityrova\Modules\Heatmap\HeatmapService;
use Cityrova\Modules\Media\MediaService;
use Cityrova\Modules\User\UserService;
use Cityrova\Modules\Walk\CuratedRouteService;
use Cityrova\Modules\Walk\PrivacyZoneService;
use Cityrova\Modules\Walk\WalkPostService;
use Cityrova\Modules\Walk\WalkProcessor;
use Cityrova\Modules\Walk\WalkSessionService;
use Cityrova\Support\H3;

require_once dirname(__DIR__) . '/Support/fixtures.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: integration tests run only with APP_ENV=development)\n";
    return;
}

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();
$jobsBefore = (int) Database::fetchValue('SELECT COALESCE(MAX(id), 0) FROM jobs');
/*
 * A test city of its own out in the Libyan Sea, so the k ≥ 5 counts see only this file's walkers: a real
 * walk in the development database (say, one recorded on the Heraklion harbour front) would add one.
 */
Database::execute("DELETE FROM cities WHERE slug = 'e2e-heat-city'");
$cityId = Database::insert(
    "INSERT INTO cities (slug, name, name_en, country_code, timezone, center_lat, center_lng, population, is_active, created_at)
     VALUES ('e2e-heat-city', 'Θερμούπολη', 'Heatton', 'GR', 'Europe/Athens', 34.0, 25.6, 50000, 1, UTC_TIMESTAMP())"
);

/**
 * Near the test city's centre, walking east. The start sits where its resolution-9 cell ends 125 m along
 * (before the 200 m trim) and the walk never comes back into it, so "start cells are never counted" holds.
 */
const HC_LAT = 34.0;
const HC_LNG = 25.611;

function hc_east(float $meters, float $lat = HC_LAT): float
{
    return HC_LNG + $meters / (111195.08 * cos(deg2rad($lat)));
}

/** Records, finishes and processes a walk of 5 m steps every 4 s along $meters east (at $lat). */
function hc_walk(int $userId, array $meters, float $lat = HC_LAT): int
{
    $t0 = (float) (time() - 3600);
    [$s] = WalkSessionService::start($userId, ['client_session_id' => 'e2e-hc-' . bin2hex(random_bytes(6)), 'started_at' => gmdate('Y-m-d\TH:i:s\Z', (int) $t0 - 2)]);
    $points = [];
    foreach (array_values($meters) as $i => $m) {
        $points[] = [
            'client_point_id' => 'hc-' . $i, 'lat' => $lat, 'lng' => hc_east($m, $lat),
            'recorded_at' => gmdate('Y-m-d\TH:i:s', (int) ($t0 + 4 * $i)) . '.000Z', 'accuracy' => 4, 'sequence_number' => $i,
        ];
    }
    foreach (array_chunk($points, 200) as $chunk) {
        WalkSessionService::addPoints($userId, $s['id'], ['points' => $chunk]);
    }
    WalkSessionService::finish($userId, $s['id'], ['point_count' => count($points)]);
    WalkProcessor::process($s['id']);
    return $s['id'];
}

function hc_cell(float $meters, float $lat = HC_LAT): int
{
    return H3::latLngToCell($lat, hc_east($meters, $lat), 9);
}

function hc_agg(int $cityId, int $cell): ?array
{
    return Database::fetch(
        "SELECT * FROM city_heatmap_aggregates WHERE city_id = :c AND period_type = 'all' AND h3_cell_id = :h",
        ['c' => $cityId, 'h' => $cell]
    );
}

$u = [];
foreach (range(1, 7) as $n) {
    $u[$n] = make_user('hcw' . $n);
}
$path = range(0, 2000, 5);
$sessions = [];
$teamRoutes = [];

T::test('personal heatmap: a valid walk records its cells; only its owner reads them', function () use ($u, $path, &$sessions) {
    $sessions[1] = hc_walk($u[1], $path);
    $rows = Database::fetchAll('SELECT * FROM user_heatmap_visits WHERE session_id = :s', ['s' => $sessions[1]]);
    check(count($rows) >= 10, 'cells recorded: ' . count($rows));
    foreach ($rows as $r) {
        check_same(10, H3::getResolution((int) $r['h3_cell_id']));
        check_same(H3::cellToParent((int) $r['h3_cell_id'], 9), (int) $r['city_cell_id']);
    }
    $byCell = array_column($rows, 'is_shareable', 'h3_cell_id');
    check_same('0', (string) $byCell[H3::latLngToCell(HC_LAT, hc_east(0), 10)], 'the start of the walk never feeds the city heatmap');
    check_same('0', (string) $byCell[H3::latLngToCell(HC_LAT, hc_east(2000), 10)], 'nor the end');
    check_same('1', (string) $byCell[H3::latLngToCell(HC_LAT, hc_east(750), 10)], 'the middle does');
    check_same((new DateTimeImmutable('now', new DateTimeZone('Europe/Athens')))->modify('-1 hour')->format('Y-m-d'), $rows[0]['visit_date'], 'local date');

    // Periods around the walk's own local date, so the test also holds in the first hour of a week or a month.
    $day = $rows[0]['visit_date'];
    $mine = HeatmapService::personal($u[1], ['period' => 'month', 'date' => $day]);
    check_same(count($rows), count($mine['cells']));
    check_same([1, 1, 2000], [$mine['stats']['walks'], count($mine['routes']), (int) round($mine['stats']['distance_meters'] / 100) * 100]);
    check(count($mine['routes'][0]['polyline']) >= 1, 'the owner gets their full line');
    check_same(6, count($mine['cells'][0]['boundary']));
    check_same(1, $mine['max_walks']);
    $coarse = HeatmapService::personal($u[1], ['period' => 'week', 'res' => 9, 'date' => $day]);
    check(count($coarse['cells']) < count($mine['cells']), 'parents merge cells');
    check_same(9, H3::getResolution(H3::fromString($coarse['cells'][0]['id'])));
    check_same([], HeatmapService::personal($u[1], ['period' => 'day', 'date' => '2026-01-01'])['cells'], 'outside the period');
    check_same([], HeatmapService::personal($u[2], ['period' => 'all'])['cells'], 'another user sees nothing of it');
    check_throws(fn () => HeatmapService::personal($u[1], ['period' => 'decade']), ValidationException::class);
    check_throws(fn () => HeatmapService::personal($u[1], ['res' => 12]), ValidationException::class);
    check_throws(fn () => HeatmapService::personal($u[1], ['date' => '2026-02-30']), ValidationException::class);

    // Too short walks leave nothing.
    $short = hc_walk($u[7], range(0, 60, 5));
    check_same(0, (int) Database::fetchValue('SELECT COUNT(*) FROM user_heatmap_visits WHERE session_id = :s', ['s' => $short]));
});

T::test('privacy zones keep their cells out of the shareable set (and re-masking updates it)', function () use ($u, $path, &$sessions) {
    // Centred on the res-9 cell around 600 m and wider than it, so none of that city cell is hers.
    [$zLat, $zLng] = H3::cellToLatLng(hc_cell(600));
    PrivacyZoneService::create($u[5], ['zone_type' => 'home', 'center' => ['lat' => $zLat, 'lng' => $zLng], 'radius_meters' => 300]);
    $sessions[5] = hc_walk($u[5], $path);
    $cell = H3::latLngToCell(HC_LAT, hc_east(600), 10);
    $row = Database::fetch('SELECT * FROM user_heatmap_visits WHERE session_id = :s AND h3_cell_id = :c', ['s' => $sessions[5], 'c' => $cell]);
    check_same('0', (string) $row['is_shareable'], 'walked, but inside the home zone');
    check_same(1, (int) $row['visit_count'], 'still on the owner\'s own map');
    WalkProcessor::remaskUser($u[5]);
    check_same('0', (string) Database::fetchValue('SELECT is_shareable FROM user_heatmap_visits WHERE session_id = :s AND h3_cell_id = :c', ['s' => $sessions[5], 'c' => $cell]));
});

T::test('city heatmap: 24h delay, k ≥ 5 distinct walkers, levels only', function () use ($u, $path, $cityId, &$sessions) {
    foreach ([2, 3, 4, 6] as $n) {
        $sessions[$n] = hc_walk($u[$n], $path);
    }
    $sessions[7] = hc_walk($u[7], $path, HC_LAT + 0.02); // alone, 2 km north
    check_same(0, HeatmapService::rebuildCity($cityId), 'walks processed minutes ago are not published yet');

    [$in, $p] = Database::in(array_values($u), 'hu');
    Database::execute("UPDATE walking_sessions SET processed_at = processed_at - INTERVAL 25 HOUR WHERE user_id IN ({$in})", $p);
    check(HeatmapService::rebuildCity($cityId) > 0, 'published after 24 hours');

    $mid = hc_agg($cityId, hc_cell(1400));
    check_same([6, 6, '1'], [(int) $mid['distinct_user_count'], (int) $mid['session_count'], (string) $mid['is_publishable']]);
    $zone = hc_agg($cityId, hc_cell(600));
    check_same(5, (int) $zone['distinct_user_count'], 'the zone owner does not count there');
    check_same(null, hc_agg($cityId, hc_cell(0)), 'start cells are never counted');
    $alone = hc_agg($cityId, hc_cell(750, HC_LAT + 0.02));
    check_same([1, '0'], [(int) $alone['distinct_user_count'], (string) $alone['is_publishable']]);

    $public = HeatmapService::city(CityService::find($cityId), []);
    $ids = array_column($public['cells'], 'id');
    check(in_array(H3::toString(hc_cell(1400)), $ids, true) && !in_array(H3::toString(hc_cell(750, HC_LAT + 0.02)), $ids, true), 'only publishable cells');
    foreach ($public['cells'] as $c) {
        check_same(['id', 'level', 'boundary'], array_keys($c), 'no counts, no people');
        check($c['level'] >= 1 && $c['level'] <= 5, 'level 1–5');
    }
    check_same([5, 24, 9], [$public['k_anonymity'], $public['delay_hours'], $public['resolution']]);
    $json = json_encode($public);
    foreach ($u as $id) {
        check(!str_contains($json, '"user_id"') && !str_contains($json, 'e2e_hcw'), 'nothing personal in the output');
    }
    $month = HeatmapService::city(CityService::find($cityId), ['period' => 'month']);
    check_same(substr($month['period']['start'], 0, 7), $month['available_months'][0]);
    check(count($month['cells']) > 0, 'this month is published too');
    check_throws(fn () => HeatmapService::city(CityService::find($cityId), ['period' => 'month', 'month' => '2026-13']), ValidationException::class);
    check_throws(fn () => HeatmapService::cityBySlug('atlantis', []), HttpException::class);
});

T::test('city heatmap: opting out and deleting an account take people out of it', function () use ($u, $cityId) {
    $pendingRebuild = static fn (): bool => (bool) Database::fetchValue("SELECT 1 FROM jobs WHERE job = 'heatmap.city' AND reserved_at IS NULL AND failed_at IS NULL");
    Database::execute("DELETE FROM jobs WHERE job = 'heatmap.city' AND reserved_at IS NULL");
    UserService::updatePrivacy($u[2], ['contribute_city_heatmap' => false]);
    check_same(false, UserService::me($u[2])['privacy']['contribute_city_heatmap'] ?? null);
    check($pendingRebuild(), 'opting out queues a rebuild');
    HeatmapService::rebuild();
    check_same([4, '0'], [(int) hc_agg($cityId, hc_cell(600))['distinct_user_count'], (string) hc_agg($cityId, hc_cell(600))['is_publishable']], 'below k: unpublished');
    check_same([5, '1'], [(int) hc_agg($cityId, hc_cell(1400))['distinct_user_count'], (string) hc_agg($cityId, hc_cell(1400))['is_publishable']]);

    Database::execute("DELETE FROM jobs WHERE job = 'heatmap.city' AND reserved_at IS NULL");
    AccountDeletionService::purgeContent($u[3]);
    check_same(0, (int) Database::fetchValue('SELECT COUNT(*) FROM user_heatmap_visits WHERE user_id = :u', ['u' => $u[3]]));
    check($pendingRebuild(), 'deletion queues a rebuild');
    HeatmapService::rebuildCity($cityId);
    check_same([4, '0'], [(int) hc_agg($cityId, hc_cell(1400))['distinct_user_count'], (string) hc_agg($cityId, hc_cell(1400))['is_publishable']]);
    check_same([], HeatmapService::city(CityService::find($cityId), [])['cells'], 'nothing left with 5 walkers');
});

T::test('curated team routes: GPX → draft → published, photos through the media worker', function () use ($u, $cityId, &$teamRoutes) {
    $admin = make_user('hcadmin');
    RoleService::grant($admin, 'admin', null);
    $pts = '';
    foreach (range(0, 1200, 40) as $m) {
        $pts .= sprintf('<trkpt lat="%.6f" lon="%.6f"/>', HC_LAT + 0.0006 * sin($m / 300), hc_east($m));
    }
    $gpx = '<?xml version="1.0"?><gpx version="1.1" xmlns="http://www.topografix.com/GPX/1/1"><trk><trkseg>' . $pts . '</trkseg></trk></gpx>';
    $input = ['title' => 'Ενετικά τείχη e2e', 'description' => 'Δοκιμαστική διαδρομή', 'city_id' => $cityId, 'difficulty' => 'easy', 'status' => 'draft'];
    $id = CuratedRouteService::createTeam($admin, $input, $gpx);
    $teamRoutes[] = $id;
    check_same([], array_filter(CuratedRouteService::list($u[1], ['city' => 'e2e-heat-city']), static fn ($r) => $r['id'] === $id), 'drafts are hidden');
    $slug = (string) Database::fetchValue('SELECT slug FROM walking_routes WHERE id = :id', ['id' => $id]);
    check_same(null, CuratedRouteService::publicTeamBySlug($slug));

    CuratedRouteService::update($admin, $id, ['status' => 'published', 'sort_order' => -5] + $input);
    $listed = array_values(array_filter(CuratedRouteService::list($u[1], ['city' => (string) $cityId]), static fn ($r) => $r['id'] === $id))[0] ?? null;
    check($listed !== null, 'published');
    check_same(['team', null, 'easy'], [$listed['source'], $listed['author'], $listed['difficulty']]);
    check(abs($listed['distance_meters'] - 1200) < 60, 'distance from the GPX: ' . $listed['distance_meters']);
    check_same((int) round($listed['distance_meters'] / 1.2 / 60), $listed['estimated_minutes'], 'time at 4.3 km/h');
    check(abs($listed['start']['lat'] - HC_LAT) < 1e-4 && abs($listed['start']['lng'] - HC_LNG) < 1e-4, 'a team route starts where its GPX starts');
    check_same('Ενετικά τείχη e2e', CuratedRouteService::publicTeamBySlug($slug)['title']);

    $tmp = tempnam(sys_get_temp_dir(), 'cur');
    file_put_contents($tmp, jpeg_with_exif(160, 120));
    $media = MediaService::store($admin, $tmp, 'curated');
    @unlink($tmp);
    CuratedRouteService::attachPhoto($id, $media['id']);
    check_same([], CuratedRouteService::show($u[1], $id)['photos'], 'not shown before the worker strips it');
    MediaService::process($media['id']);
    $shown = CuratedRouteService::show($u[1], $id);
    check_same(1, count($shown['photos']));
    check($shown['cover'] !== null && $shown['cover']['url'] !== null, 'first photo is the cover');
    check_same(['public', '1'], array_map('strval', array_values(Database::fetch('SELECT visibility, exif_stripped FROM media_files WHERE id = :id', ['id' => $media['id']]))));
    check_throws(fn () => MediaService::upload($u[1], ['error' => UPLOAD_ERR_OK, 'tmp_name' => '/x', 'size' => 1], 'curated'), ValidationException::class);

    check_throws(fn () => CuratedRouteService::createTeam($admin, $input, '<gpx></gpx>'), ValidationException::class);
    check_throws(fn () => CuratedRouteService::createTeam($admin, $input, '<gpx><trk><trkseg><trkpt lat="35.34" lon="25.13"/><trkpt lat="35.3401" lon="25.1301"/></trkseg></trk></gpx>'), ValidationException::class);
    check_throws(fn () => CuratedRouteService::createTeam($admin, ['city_id' => 99999] + $input, $gpx), ValidationException::class);
    check_throws(fn () => CuratedRouteService::createTeam($admin, ['title' => ''] + $input, $gpx), ValidationException::class);
    check((bool) Database::fetchValue("SELECT 1 FROM audit_logs WHERE action = 'curated.create' AND target_id = :id", ['id' => $id]), 'audited');
    $GLOBALS['hc_admin'] = $admin;
});

T::test('community routes: featured as published, gone when made private; discovery by bounding box', function () use ($u, $cityId, &$sessions, &$teamRoutes) {
    $admin = $GLOBALS['hc_admin'];
    $routeId = (int) Database::fetchValue('SELECT id FROM walking_routes WHERE session_id = :s', ['s' => $sessions[6]]);
    check_throws(fn () => CuratedRouteService::feature($admin, 'https://example.test/r/' . Database::fetchValue('SELECT slug FROM walking_routes WHERE id = :id', ['id' => $routeId])), ValidationException::class, 'private routes cannot be featured');
    WalkPostService::publish($u[6], $routeId, ['visibility' => 'public']);
    $slug = (string) Database::fetchValue('SELECT slug FROM walking_routes WHERE id = :id', ['id' => $routeId]);
    check_same($routeId, CuratedRouteService::feature($admin, absolute_url('/r/' . $slug)));
    check_throws(fn () => CuratedRouteService::feature($admin, $slug), ValidationException::class, 'already curated');
    $find = static fn (int $viewer) => array_values(array_filter(CuratedRouteService::list($viewer, ['city' => 'e2e-heat-city']), static fn ($r) => $r['id'] === $routeId))[0] ?? null;
    $c = $find($u[1]);
    check_same(['community', $u[6]], [$c['source'], $c['author']['id']]);
    check($c['start']['lng'] > hc_east(150), 'the line starts after the masked start');
    check_same('easy', \Cityrova\Modules\Walk\RouteService::publicBySlug($slug)['curated']['difficulty'], 'the /r/ page knows it is curated');

    $box = sprintf('%f,%f,%f,%f', HC_LAT - 0.01, HC_LNG - 0.01, HC_LAT + 0.01, HC_LNG + 0.03);
    $found = CuratedRouteService::discover($u[1], ['bbox' => $box]);
    check(in_array($routeId, array_column($found['curated'], 'id'), true) && in_array($teamRoutes[0], array_column($found['curated'], 'id'), true), 'both curated kinds in view');
    check(!in_array($routeId, array_column($found['routes'], 'id'), true), 'curated routes are not repeated below');
    $far = CuratedRouteService::discover($u[1], ['bbox' => '37.9,23.7,38.0,23.8']);
    check(!in_array($routeId, array_column($far['curated'], 'id'), true), 'Athens view');
    check_throws(fn () => CuratedRouteService::discover($u[1], ['bbox' => '1,2,3']), ValidationException::class);
    check_throws(fn () => CuratedRouteService::discover($u[1], ['bbox' => '35,24,37,26']), ValidationException::class, 'at most 1° wide');

    Database::execute("UPDATE user_profiles SET profile_visibility = 'private' WHERE user_id = :u", ['u' => $u[6]]);
    check_same(null, $find($u[1]), 'private profile: gone');
    Database::execute("UPDATE user_profiles SET profile_visibility = 'public' WHERE user_id = :u", ['u' => $u[6]]);
    \Cityrova\Modules\Social\GraphService::block($u[6], $u[1]);
    check_same(null, $find($u[1]), 'blocked viewers do not see it');
    check($find($u[2]) !== null, 'others still do');
    WalkPostService::unpublish($u[6], $routeId);
    check_same(null, $find($u[2]), 'unpublished: gone');

    CuratedRouteService::remove($admin, $routeId);
    check_same([0, false], [(int) Database::fetchValue('SELECT is_curated FROM walking_routes WHERE id = :id', ['id' => $routeId]), (bool) Database::fetchValue('SELECT 1 FROM curated_routes WHERE route_id = :id', ['id' => $routeId])]);
    CuratedRouteService::remove($admin, $teamRoutes[0]);
    check_same(false, (bool) Database::fetchValue('SELECT 1 FROM walking_routes WHERE id = :id', ['id' => $teamRoutes[0]]), 'team routes are deleted');
    $teamRoutes = [];
});

T::test('GDPR export lists each walk\'s heatmap cells', function () use ($u, &$sessions) {
    $data = (new ReflectionMethod(ExportService::class, 'collect'))->invoke(null, $u[1]);
    $walk = array_values(array_filter($data['walks'], static fn ($w) => (int) $w['id'] === $sessions[1]))[0];
    check(count($walk['heatmap_cells']) >= 10, 'cells exported');
    check_same(['cell', 'date', 'passes', 'shareable'], array_keys($walk['heatmap_cells'][0]));
});

foreach ($teamRoutes as $id) {
    Database::execute('DELETE FROM walking_routes WHERE id = :id', ['id' => $id]);
}
Database::execute("DELETE FROM jobs WHERE id > :id AND job IN ('walk.process', 'walk.remask', 'heatmap.city', 'media.process')", ['id' => $jobsBefore]);
cleanup_test_users();
HeatmapService::rebuild(); // leave the derived data without the test walkers
Database::execute("DELETE FROM cities WHERE slug = 'e2e-heat-city'");
Database::execute('DELETE FROM rate_limits');
