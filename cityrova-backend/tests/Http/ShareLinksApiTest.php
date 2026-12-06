<?php

declare(strict_types=1);

/*
 * Phase 7 over HTTP against the running site: the app's /links/resolve endpoint (auth, visibility,
 * foreign links), the public pages' Open Graph tags pointing at /og/{type}/{id}.png, and that
 * endpoint itself: the site-wide image with a short cache until the worker has drawn the real one,
 * then the 1200×630 PNG cached as immutable for its version; 404 for anything without a public page.
 */

use Cityrova\Core\Database;
use Cityrova\Modules\Club\ClubService;
use Cityrova\Modules\Event\EventService;

require_once dirname(__DIR__) . '/Support/fixtures.php';
require_once dirname(__DIR__) . '/Support/http.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: HTTP tests run only with APP_ENV=development)\n";
    return;
}

$base = rtrim((string) (getenv('TEST_BASE_URL') ?: config('app.url')), '/');
$serverRoot = rtrim((string) (getenv('TEST_SERVER_ROOT') ?: (is_dir('C:/xampp/htdocs/cityrova') ? 'C:/xampp/htdocs/cityrova' : CITYROVA_ROOT)), '/\\');
Database::execute('DELETE FROM rate_limits');
cleanup_test_users();
$password = 'Share-a-walk-' . bin2hex(random_bytes(3));
$sa = make_user('shapi', 'public', $password);
$sp = make_user('shapip', 'private');
$login = http('POST', "$base/api/v1/auth/login", ['email' => user_email($sa), 'password' => $password]);
check_same(200, $login['status'], 'login');
$auth = ['Authorization' => 'Bearer ' . $login['json']['data']['tokens']['access_token']];
$club = ClubService::create($sa, ['name' => 'E2E Share ' . bin2hex(random_bytes(2)), 'city_id' => 1, 'visibility' => 'public']);
$privateWalk = EventService::create($sp, [
    'title' => 'E2E ιδιωτική', 'city_id' => 1, 'visibility' => 'private', 'meeting_point_label' => 'Πλατεία Λιονταριών',
    'meeting_lat' => 35.3392, 'meeting_lng' => 25.1332, 'starts_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400),
    'expected_duration_minutes' => 60, 'public_place_confirmed' => true,
]);

T::test('links/resolve: signed-in only; resolves this site\'s links, 404s private ones, refuses others', function () use ($base, $auth, $club, $privateWalk) {
    $q = static fn (string $t): string => "$base/api/v1/links/resolve?target=" . rawurlencode($t);
    check_same(401, http('GET', $q('club:' . $club['id']))['status']);
    $r = http('GET', $q($base . '/clubs/' . $club['slug']), null, $auth);
    check_same(200, $r['status'], $r['body']);
    check_same(['club', $club['id']], [$r['json']['data']['type'], $r['json']['data']['id']]);
    check_same($club['id'], http('GET', $q('referrer=club%3A' . $club['id']), null, $auth)['json']['data']['id'], 'Play referrer');
    check_same(404, http('GET', $q('walk:' . $privateWalk['id']), null, $auth)['status']);
    check_same(422, http('GET', $q('https://evil.example/clubs/' . $club['slug']), null, $auth)['status']);
    check_same(422, http('GET', "$base/api/v1/links/resolve", null, $auth)['status'], 'no target');
});

T::test('OG image: the page points at it; default until the worker draws it, then immutable', function () use ($base, $serverRoot, $club) {
    $page = http('GET', "$base/clubs/{$club['slug']}", null, ['Accept' => 'text/html']);
    check_same(200, $page['status']);
    check((bool) preg_match('#<meta property="og:image" content="([^"]+/og/club/' . $club['id'] . '\.png\?v=([0-9a-f]{16}))">#', $page['body'], $m), 'og:image tag');
    check(str_contains($page['body'], '<meta property="og:image:width" content="1200">'));
    check(str_contains($page['body'], '<meta name="twitter:card" content="summary_large_image">'));
    check((bool) preg_match('#class="app-banner__cta" href="[^"]*referrer=club%3A' . $club['id'] . '"#', $page['body']), 'the app banner carries the Play referrer of the page');
    $url = html_entity_decode($m[1]);

    $default = (string) file_get_contents($serverRoot . '/public/assets/img/og-default.png');
    $before = http('GET', $url, null, ['Accept' => 'image/png']);
    check_same([200, 'image/png', 'public, max-age=300'], [$before['status'], $before['headers']['content-type'], $before['headers']['cache-control']]);
    check_same($default, $before['body'], 'the site-wide image while it is drawn');

    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($serverRoot . '/bin/worker.php') . ' --queue=default --once 2>&1', $out, $code);
    check_same(0, $code, implode("\n", $out));
    $after = http('GET', $url, null, ['Accept' => 'image/png']);
    check_same([200, 'public, max-age=2592000, immutable'], [$after['status'], $after['headers']['cache-control']]);
    check($after['body'] !== $default, 'its own image');
    $info = getimagesizefromstring($after['body']);
    check_same([1200, 630, 'image/png'], [$info[0], $info[1], $info['mime']]);
    check_same('public, max-age=3600', http('GET', "$base/og/club/{$club['id']}.png", null, ['Accept' => 'image/png'])['headers']['cache-control'], 'an old or missing version is cached briefly');
});

T::test('OG image: 404 without a public page', function () use ($base, $sp, $privateWalk) {
    check_same(404, http('GET', "$base/og/walk/{$privateWalk['id']}.png")['status'], 'private walk');
    check_same(404, http('GET', "$base/og/user/{$sp}.png")['status'], 'private profile');
    check_same(404, http('GET', "$base/og/route/999999999.png")['status'], 'missing route');
    check_same(404, http('GET', "$base/og/post/1.png")['status'], 'not a shareable type');
});

foreach (glob($serverRoot . '/storage/og/club-' . $club['id'] . '-*.png') ?: [] as $f) {
    @unlink($f);
}
Database::execute("DELETE FROM jobs WHERE job = 'og.render' AND failed_at IS NULL AND reserved_at IS NULL AND payload_json LIKE :p", ['p' => '%"club","id":' . $club['id'] . ',%']);
cleanup_test_users();
