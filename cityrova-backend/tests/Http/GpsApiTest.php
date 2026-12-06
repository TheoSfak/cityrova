<?php

declare(strict_types=1);

/*
 * Phase 4 over HTTP against the running site: /api/v1/walk-sessions (start, points:batch, finish
 * 409/202), the served worker processing the gps queue, /routes/{id} and /safety/privacy-zones,
 * all owner only. Also checks that the public profile page carries no walk geometry.
 */

use Cityrova\Core\Database;
use Cityrova\Modules\Walk\Geo;

require_once dirname(__DIR__) . '/Support/fixtures.php';
require_once dirname(__DIR__) . '/Support/http.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: HTTP tests run only with APP_ENV=development)\n";
    return;
}

$base = rtrim((string) (getenv('TEST_BASE_URL') ?: config('app.url')), '/');
$serverRoot = rtrim((string) (getenv('TEST_SERVER_ROOT') ?: (is_dir('C:/xampp/htdocs/cityrova') ? 'C:/xampp/htdocs/cityrova' : CITYROVA_ROOT)), '/\\');
$runGps = static function () use ($serverRoot): void {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($serverRoot . '/bin/worker.php') . ' --queue=gps --once 2>&1', $out, $code);
    check_same(0, $code, 'worker exit code: ' . implode("\n", $out));
};

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();
$jobsBefore = (int) Database::fetchValue('SELECT COALESCE(MAX(id), 0) FROM jobs');
$password = 'Walk-the-city-' . bin2hex(random_bytes(3));
$who = ['ana' => make_user('gapiana', 'public', $password), 'bob' => make_user('gapibob', 'public', $password)];
$tok = [];
foreach ($who as $name => $id) {
    $r = http('POST', "$base/api/v1/auth/login", ['email' => user_email($id), 'password' => $password]);
    check_same(200, $r['status'], 'login');
    $tok[$name] = $r['json']['data']['tokens']['access_token'];
}
$as = static fn (string $name): array => ['Authorization' => 'Bearer ' . $tok[$name]];
$g = [];

/** 800 m east from the Venetian harbour in 5 m steps every 4 s. */
function gapi_points(float $t0): array
{
    $out = [];
    foreach (range(0, 160) as $i) {
        $ts = $t0 + 4 * $i;
        $out[] = [
            'client_point_id' => 'h-' . $i,
            'lat' => 35.3431,
            'lng' => 25.1375 + ($i * 5) / (111195.08 * cos(deg2rad(35.3431))),
            'recorded_at' => gmdate('Y-m-d\TH:i:s', (int) $ts) . '.250+00:00',
            'accuracy' => 4.5,
            'sequence_number' => $i,
        ];
    }
    return $out;
}

T::test('API walk sessions: start, idempotent batch upload, finish 409 then 202', function () use ($base, $as, &$g) {
    $t0 = (float) (time() - 1200);
    $start = ['client_session_id' => 'e2e-' . bin2hex(random_bytes(8)), 'started_at' => gmdate('Y-m-d\TH:i:s\Z', (int) $t0)];
    check_same(401, http('POST', "$base/api/v1/walk-sessions", $start)['status']);
    $r = http('POST', "$base/api/v1/walk-sessions", $start, $as('ana'));
    check_same(201, $r['status']);
    $id = $r['json']['data']['id'];
    check_same(['recording', 'private'], [$r['json']['data']['status'], $r['json']['data']['visibility']]);
    check_same(200, http('POST', "$base/api/v1/walk-sessions", $start, $as('ana'))['status'], 'replayed start');

    $points = gapi_points($t0);
    $batch = http('POST', "$base/api/v1/walk-sessions/$id/points:batch", ['points' => $points], $as('ana'));
    check_same(200, $batch['status']);
    check_same([161, 161, 0], [$batch['json']['data']['received'], $batch['json']['data']['stored'], $batch['json']['data']['duplicates']]);
    $again = http('POST', "$base/api/v1/walk-sessions/$id/points:batch", ['points' => array_slice($points, 0, 10)], $as('ana'));
    check_same([0, 10, 161], [$again['json']['data']['stored'], $again['json']['data']['duplicates'], $again['json']['data']['point_count']]);
    check_same(404, http('POST', "$base/api/v1/walk-sessions/$id/points:batch", ['points' => $points], $as('bob'))['status']);
    check_same(405, http('GET', "$base/api/v1/walk-sessions/$id/points:batch", null, $as('ana'))['status']);
    $bad = http('POST', "$base/api/v1/walk-sessions/$id/points:batch", ['points' => [['client_point_id' => 'x'] + $points[0], ['lat' => 'north'] + $points[1]]], $as('ana'));
    check_same(422, $bad['status']);
    check_same(['points.1.lat'], array_keys($bad['json']['error']['fields']));

    $missing = http('POST', "$base/api/v1/walk-sessions/$id/finish", ['point_count' => 200], $as('ana'));
    check_same(409, $missing['status']);
    check_same(['POINTS_MISSING', ['point_count' => 161]], [$missing['json']['error']['code'], $missing['json']['error']['fields']]);
    $fin = http('POST', "$base/api/v1/walk-sessions/$id/finish", ['point_count' => 161], $as('ana'));
    check_same(202, $fin['status']);
    check_same('processing', $fin['json']['data']['status']);
    $g['id'] = $id;
});

T::test('served worker processes the walk; route and zones are owner only', function () use ($base, $as, $runGps, &$g) {
    $runGps();
    $r = http('GET', "$base/api/v1/walk-sessions/{$g['id']}", null, $as('ana'));
    check_same(200, $r['status']);
    $s = $r['json']['data'];
    check_same(['completed', 'valid', 161], [$s['status'], $s['validation_status'], $s['accepted_point_count']]);
    check(abs($s['distance_meters'] - 800) <= 2, (string) $s['distance_meters']);
    check_same(640, $s['active_duration_seconds']);
    check_same(1, $s['city']['id']);
    $shareable = array_merge(...array_map([Geo::class, 'decode'], $s['route']['polyline_shareable']));
    check(count($shareable) >= 2, 'a shareable middle stretch');
    foreach ($shareable as [$lat, $lng]) {
        check(Geo::distance($lat, $lng, 35.3431, 25.1375) >= 199, 'start masked');
    }
    check_same(404, http('GET', "$base/api/v1/walk-sessions/{$g['id']}", null, $as('bob'))['status']);

    $routeId = $s['route']['id'];
    check_same(404, http('GET', "$base/api/v1/routes/$routeId", null, $as('bob'))['status']);
    $patch = http('PATCH', "$base/api/v1/routes/$routeId", ['title' => 'Ενετικό λιμάνι'], $as('ana'));
    check_same([200, 'Ενετικό λιμάνι'], [$patch['status'], $patch['json']['data']['title']]);
    $list = http('GET', "$base/api/v1/walk-sessions", null, $as('ana'));
    check_same([$g['id']], array_column($list['json']['data'], 'id'));
    check(!isset($list['json']['data'][0]['route']['polyline_private']), 'lists carry no geometry');

    $zone = http('POST', "$base/api/v1/safety/privacy-zones", ['zone_type' => 'home', 'center' => ['lat' => 35.3431, 'lng' => 25.1420], 'radius_meters' => 120], $as('ana'));
    check_same(201, $zone['status']);
    $zid = $zone['json']['data']['id'];
    check_same([$zid], array_column(http('GET', "$base/api/v1/safety/privacy-zones", null, $as('ana'))['json']['data'], 'id'));
    check_same([], http('GET', "$base/api/v1/safety/privacy-zones", null, $as('bob'))['json']['data']);
    check_same(404, http('DELETE', "$base/api/v1/safety/privacy-zones/$zid", null, $as('bob'))['status']);
    check_same(422, http('POST', "$base/api/v1/safety/privacy-zones", ['zone_type' => 'home', 'center' => ['lat' => 35.3, 'lng' => 25.1], 'radius_meters' => 20], $as('ana'))['status']);

    $runGps(); // the re-mask job
    $masked = http('GET', "$base/api/v1/routes/$routeId", null, $as('ana'))['json']['data'];
    foreach (array_merge(...array_map([Geo::class, 'decode'], $masked['polyline_shareable'])) as [$lat, $lng]) {
        check(Geo::distance($lat, $lng, 35.3431, 25.1420) >= 119, 'home zone masked');
    }
    check_same('Ενετικό λιμάνι', $masked['title']);
    check_same(200, http('DELETE', "$base/api/v1/safety/privacy-zones/$zid", null, $as('ana'))['status']);
    $runGps();

    // Nothing about walks or places on the public profile page.
    $username = Database::fetchValue('SELECT username FROM user_profiles WHERE user_id = (SELECT user_id FROM walking_sessions WHERE id = :id)', ['id' => $g['id']]);
    $page = http('GET', "$base/@$username");
    check_same(200, $page['status']);
    check(!str_contains($page['body'], '35.343') && !str_contains($page['body'], 'polyline'), 'no coordinates in HTML');

    check_same(200, http('DELETE', "$base/api/v1/walk-sessions/{$g['id']}", null, $as('ana'))['status']);
    check_same(404, http('GET', "$base/api/v1/walk-sessions/{$g['id']}", null, $as('ana'))['status']);
    check_same(404, http('GET', "$base/api/v1/routes/$routeId", null, $as('ana'))['status']);
});

Database::execute("DELETE FROM jobs WHERE id > :id AND job IN ('walk.process', 'walk.remask')", ['id' => $jobsBefore]);
cleanup_test_users();
Database::execute('DELETE FROM rate_limits');
