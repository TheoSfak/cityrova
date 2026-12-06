<?php

declare(strict_types=1);

/*
 * Phase 5 over HTTP against the running site: live cheers between buddies while a walk records,
 * the served worker processing it, co-walk tag → accept → shared post in the buddy's feed,
 * a moment with an uploaded photo, publish → public /r/{slug} page (no coordinates, Open Graph,
 * Play referrer), and CORS on signed photo URLs for the app origin only.
 */

use Cityrova\Core\Database;

require_once dirname(__DIR__) . '/Support/fixtures.php';
require_once dirname(__DIR__) . '/Support/http.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: HTTP tests run only with APP_ENV=development)\n";
    return;
}

$base = rtrim((string) (getenv('TEST_BASE_URL') ?: config('app.url')), '/');
$serverRoot = rtrim((string) (getenv('TEST_SERVER_ROOT') ?: (is_dir('C:/xampp/htdocs/cityrova') ? 'C:/xampp/htdocs/cityrova' : CITYROVA_ROOT)), '/\\');
$work = static function (string $queues) use ($serverRoot): void {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($serverRoot . '/bin/worker.php') . ' --queue=' . escapeshellarg($queues) . ' --once 2>&1', $out, $code);
    check_same(0, $code, 'worker exit code: ' . implode("\n", $out));
};

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();
$jobsBefore = (int) Database::fetchValue('SELECT COALESCE(MAX(id), 0) FROM jobs');
$password = 'Walk-together-' . bin2hex(random_bytes(3));
$who = ['ana' => make_user('swapiana', 'public', $password), 'bob' => make_user('swapibob', 'public', $password), 'eve' => make_user('swapieve', 'public', $password)];
$tok = [];
foreach ($who as $name => $id) {
    $r = http('POST', "$base/api/v1/auth/login", ['email' => user_email($id), 'password' => $password]);
    check_same(200, $r['status'], 'login');
    $tok[$name] = $r['json']['data']['tokens']['access_token'];
}
$as = static fn (string $name): array => ['Authorization' => 'Bearer ' . $tok[$name]];
$x = [];

/** 1000 m east along the harbour front, 5 m every 4 s. */
function swapi_points(float $t0): array
{
    $out = [];
    foreach (range(0, 200) as $i) {
        $out[] = [
            'client_point_id' => 'sw-' . $i, 'lat' => 35.3431,
            'lng' => 25.1375 + ($i * 5) / (111195.08 * cos(deg2rad(35.3431))),
            'recorded_at' => gmdate('Y-m-d\TH:i:s', (int) ($t0 + 4 * $i)) . '.000Z', 'accuracy' => 4, 'sequence_number' => $i,
        ];
    }
    return $out;
}

T::test('API live cheers: buddies see the walk without a place and cheer it', function () use ($base, $as, $who, &$x) {
    check_same(200, http('POST', "$base/api/v1/users/{$who['bob']}/follow", null, $as('ana'))['status']);
    check_same(200, http('POST', "$base/api/v1/users/{$who['ana']}/follow", null, $as('bob'))['status']);
    $t0 = (float) (time() - 900);
    $r = http('POST', "$base/api/v1/walk-sessions", ['client_session_id' => 'e2e-' . bin2hex(random_bytes(8)), 'started_at' => gmdate('Y-m-d\TH:i:s\Z', (int) $t0 - 1), 'live_cheers_enabled' => true], $as('ana'));
    check_same([201, true], [$r['status'], $r['json']['data']['live_cheers_enabled']]);
    $id = $r['json']['data']['id'];
    $points = swapi_points($t0);
    check_same(200, http('POST', "$base/api/v1/walk-sessions/$id/points:batch", ['points' => $points, 'live_distance_meters' => 1012], $as('ana'))['status']);

    $live = http('GET', "$base/api/v1/live-walks", null, $as('bob'));
    check_same(200, $live['status']);
    check_same([[$id, 1000]], array_map(static fn ($l) => [$l['session_id'], $l['distance_meters']], $live['json']['data']));
    check(!str_contains($live['body'], '35.34') && !str_contains($live['body'], 'city'), 'no coordinates, no place');
    check_same([], http('GET', "$base/api/v1/live-walks", null, $as('eve'))['json']['data'], 'not a buddy');
    check_same(404, http('POST', "$base/api/v1/walk-sessions/$id/cheers", ['type' => 'bravo'], $as('eve'))['status']);
    check_same(201, http('POST', "$base/api/v1/walk-sessions/$id/cheers", ['type' => 'fire'], $as('bob'))['status']);
    $again = http('POST', "$base/api/v1/walk-sessions/$id/cheers", [], $as('bob'));
    check_same([429, 'CHEER_TOO_SOON'], [$again['status'], $again['json']['error']['code']]);
    $mine = http('GET', "$base/api/v1/walk-sessions/$id", null, $as('ana'))['json']['data'];
    check_same([1, 'fire'], [$mine['cheer_count'], $mine['cheers'][0]['type']]);
    $off = http('PATCH', "$base/api/v1/walk-sessions/$id", ['live_cheers_enabled' => false], $as('ana'));
    check_same([200, false], [$off['status'], $off['json']['data']['live_cheers_enabled']]);
    check_same([], http('GET', "$base/api/v1/live-walks", null, $as('bob'))['json']['data']);

    check_same(202, http('POST', "$base/api/v1/walk-sessions/$id/finish", ['point_count' => count($points)], $as('ana'))['status']);
    $x['id'] = $id;
});

T::test('API co-walking: tag, accept, one shared post in the buddy\'s feed with the shareable line only', function () use ($base, $as, $who, $work, &$x) {
    $work('gps');
    check_same(422, http('POST', "$base/api/v1/walk-sessions/{$x['id']}/companions", ['user_ids' => [$who['eve']]], $as('ana'))['status'], 'not a buddy');
    $tag = http('POST', "$base/api/v1/walk-sessions/{$x['id']}/companions", ['user_ids' => [$who['bob']]], $as('ana'));
    check_same([201, 'invited'], [$tag['status'], $tag['json']['data'][0]['status']]);
    $tags = http('GET', "$base/api/v1/me/cowalk-tags", null, $as('bob'));
    check_same([$x['id']], array_column($tags['json']['data'], 'session_id'));
    check_same(404, http('PUT', "$base/api/v1/walk-sessions/{$x['id']}/companions/me", ['decision' => 'accept'], $as('eve'))['status']);
    $ok = http('PUT', "$base/api/v1/walk-sessions/{$x['id']}/companions/me", ['decision' => 'accept'], $as('bob'));
    check_same([200, 'accepted'], [$ok['status'], $ok['json']['data']['status']]);
    $x['post'] = $ok['json']['data']['post_id'];

    $feed = http('GET', "$base/api/v1/feed", null, $as('bob'));
    $post = array_values(array_filter($feed['json']['data'], static fn ($p) => $p['id'] === $x['post']))[0] ?? null;
    check($post !== null, 'the co-walk post is in the buddy\'s feed');
    check_same(['co_walk', [$who['bob']]], [$post['type'], array_column($post['walk']['companions'], 'id')]);
    check(count($post['walk']['route']['polyline_shareable']) >= 1, 'shareable line');
    check(!str_contains($feed['body'], 'polyline_private') && !str_contains($feed['body'], 'approx_'), 'no private geometry in the feed');
});

T::test('API moment with a photo; publish; public /r/{slug} page without coordinates', function () use ($base, $as, $tok, $work, &$x) {
    $up = curl_init("$base/api/v1/media");
    $tmp = tempnam(sys_get_temp_dir(), 'swm');
    file_put_contents($tmp, jpeg_with_exif(120, 90));
    curl_setopt_array($up, [
        CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer ' . $tok['ana']],
        CURLOPT_POSTFIELDS => ['purpose' => 'moment', 'file' => new CURLFile($tmp, 'application/octet-stream', 'moment.jpg')],
    ]);
    $media = json_decode((string) curl_exec($up), true);
    curl_close($up);
    @unlink($tmp);
    $mediaId = $media['data']['id'];
    $work('media');

    // 500 m along the walk, a few metres off the line: inside the shareable stretch.
    $m = http('POST', "$base/api/v1/walk-sessions/{$x['id']}/moments", [
        'media_id' => $mediaId, 'vibe_tag' => 'sea_breeze', 'caption' => 'Αύρα στο λιμάνι',
        'lat' => 35.34313, 'lng' => 25.1375 + 500 / (111195.08 * cos(deg2rad(35.3431))),
    ], $as('ana'));
    check_same(201, $m['status']);
    check_same(['lat' => 35.3431, 'lng' => 25.1430], $m['json']['data']['position'], 'rounded for the owner');
    check_same(404, http('GET', "$base/api/v1/walk-sessions/{$x['id']}/moments", null, $as('bob'))['status']);

    $routeId = (int) Database::fetchValue('SELECT id FROM walking_routes WHERE session_id = :s', ['s' => $x['id']]);
    check_same(404, http('POST', "$base/api/v1/routes/$routeId/publish", ['visibility' => 'public'], $as('bob'))['status']);
    $pub = http('POST', "$base/api/v1/routes/$routeId/publish", ['visibility' => 'public', 'text' => 'Λιμάνι με παρέα'], $as('ana'));
    check_same([200, $x['post']], [$pub['status'], $pub['json']['data']['post_id']]);
    $url = $pub['json']['data']['web_url'];
    $slug = substr($url, strrpos($url, '/') + 1);
    check_same($url, http('GET', "$base/api/v1/walk-sessions/{$x['id']}", null, $as('ana'))['json']['data']['route']['web_url'], 'the owner sees the public link (Story Card share text)');

    $page = http('GET', "$base/r/$slug");
    check_same(200, $page['status']);
    check(str_contains($page['body'], 'class="route-map__line"') && str_contains($page['body'], 'route-map__pin'), 'route line and the moment pin');
    check(str_contains($page['body'], 'Αύρα στο λιμάνι') && str_contains($page['body'], 'property="og:title"'), 'moment and Open Graph');
    check(str_contains($page['body'], 'referrer=route%3A' . $routeId) || str_contains($page['body'], 'referrer%3Droute%3A' . $routeId), 'Play referrer');
    foreach (['35.34', '25.13', '25.14', 'polyline'] as $needle) {
        check(!str_contains($page['body'], $needle), "no {$needle} in the page");
    }
    check_same(404, http('GET', "$base/r/" . bin2hex(random_bytes(8)))['status']);

    $unpub = http('POST', "$base/api/v1/routes/$routeId/unpublish", null, $as('ana'));
    check_same([200, 'private'], [$unpub['status'], $unpub['json']['data']['visibility']]);
    check_same(null, http('GET', "$base/api/v1/walk-sessions/{$x['id']}", null, $as('ana'))['json']['data']['route']['web_url']);
    check_same(404, http('GET', "$base/r/$slug")['status']);

    // CORS on signed photo URLs: only the app origin gets the header (the Story Card canvas needs it).
    $photo = http('GET', "$base/api/v1/walk-sessions/{$x['id']}", null, $as('ana'));
    check_same(200, $photo['status']);
    $momentPhoto = http('GET', "$base/api/v1/walk-sessions/{$x['id']}/moments", null, $as('ana'))['json']['data'][0]['photo']['url'];
    $app = http('GET', $momentPhoto, null, ['Origin' => 'http://localhost']);
    check_same([200, 'http://localhost'], [$app['status'], $app['headers']['access-control-allow-origin'] ?? null]);
    $evil = http('GET', $momentPhoto, null, ['Origin' => 'https://evil.example']);
    check_same([200, null], [$evil['status'], $evil['headers']['access-control-allow-origin'] ?? null]);
});

Database::execute("DELETE FROM jobs WHERE id > :id AND job IN ('walk.process', 'walk.remask')", ['id' => $jobsBefore]);
cleanup_test_users();
Database::execute('DELETE FROM rate_limits');
