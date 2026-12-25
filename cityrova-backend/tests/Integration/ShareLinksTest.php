<?php

declare(strict_types=1);

/*
 * Phase 7 against the development database, calling the services directly: deep links (App Link
 * paths and URLs, Play Install Referrer values) resolve to what the viewer may open and to a 404
 * for anything private, removed or blocked; Open Graph images are built from public data only,
 * drawn by the worker as 1200×630 PNGs, queued once, and deleted when the page stops being public.
 */

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Modules\Club\ClubService;
use Cityrova\Modules\Event\EventService;
use Cityrova\Modules\Link\DeepLinkService;
use Cityrova\Modules\Share\OgImageService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Walk\WalkPostService;
use Cityrova\Modules\Walk\WalkProcessor;
use Cityrova\Modules\Walk\WalkSessionService;

require_once dirname(__DIR__) . '/Support/fixtures.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: integration tests run only with APP_ENV=development)\n";
    return;
}

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();
$jobsBefore = (int) Database::fetchValue('SELECT COALESCE(MAX(id), 0) FROM jobs');

/** A 1.5 km walk east along the Heraklion harbour, finished and processed; returns its route id. */
function sl_walk(int $userId): int
{
    $t0 = time() - 3600;
    [$s] = WalkSessionService::start($userId, ['client_session_id' => 'e2e-sl-' . bin2hex(random_bytes(6)), 'started_at' => gmdate('Y-m-d\TH:i:s\Z', $t0 - 2)]);
    $points = [];
    foreach (range(0, 1500, 5) as $i => $m) {
        $points[] = [
            'client_point_id' => 'sl-' . $i, 'lat' => 35.3431, 'lng' => 25.1375 + $m / (111195.08 * cos(deg2rad(35.3431))),
            'recorded_at' => gmdate('Y-m-d\TH:i:s', $t0 + 4 * $i) . '.000Z', 'accuracy' => 4, 'sequence_number' => $i,
        ];
    }
    foreach (array_chunk($points, 200) as $chunk) {
        WalkSessionService::addPoints($userId, $s['id'], ['points' => $chunk]);
    }
    WalkSessionService::finish($userId, $s['id'], ['point_count' => count($points)]);
    WalkProcessor::process($s['id']);
    return (int) Database::fetchValue('SELECT id FROM walking_routes WHERE session_id = :s', ['s' => $s['id']]);
}

/** The HttpException status a call throws (0 if it does not). */
function sl_status(callable $fn): int
{
    try {
        $fn();
    } catch (HttpException $e) {
        return $e->status;
    }
    return 0;
}

$a = make_user('sla');
$b = make_user('slb');
$c = make_user('slc');
$private = make_user('slp', 'private');
GraphService::block($a, $c);
$route = sl_walk($a);
WalkPostService::publish($a, $route, ['visibility' => 'public']);
$slug = (string) Database::fetchValue('SELECT slug FROM walking_routes WHERE id = :id', ['id' => $route]);
$aName = (string) Database::fetchValue('SELECT username FROM user_profiles WHERE user_id = :u', ['u' => $a]);
$walkInput = static fn (string $visibility): array => [
    'title' => 'E2E βόλτα ' . $visibility, 'city_id' => 1, 'visibility' => $visibility, 'meeting_point_label' => 'Πλατεία Λιονταριών',
    'meeting_lat' => 35.3392, 'meeting_lng' => 25.1332, 'starts_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400),
    'expected_duration_minutes' => 60, 'public_place_confirmed' => true,
];
$walkPublic = EventService::create($a, $walkInput('public'));
$walkPrivate = EventService::create($a, $walkInput('private'));
$club = ClubService::create($a, ['name' => 'E2E Links ' . bin2hex(random_bytes(2)), 'city_id' => 1, 'visibility' => 'public']);

T::test('install referrer values: plain, URL-encoded, as a query; organic installs ignored', function () {
    check_same(['route', 12], DeepLinkService::referrer('route:12'));
    check_same(['walk', 7], DeepLinkService::referrer('walk%3A7'));
    check_same(['club', 3], DeepLinkService::referrer('referrer=club%3A3&utm_source=share'));
    check_same(['user', 9], DeepLinkService::referrer('utm_source=x&referrer=user%253A9'), 'double-encoded by a share sheet');
    check_same(['post', 4], DeepLinkService::referrer('post:4'));
    foreach (['utm_source=google-play&utm_medium=organic', 'route:0', 'route:-1', 'route:abc', 'comment:4', 'route:12;drop', ''] as $v) {
        check_same(null, DeepLinkService::referrer($v), $v);
    }
});

T::test('App Link paths: this site only, base path removed, anything else refused', function () {
    $base = rtrim((string) config('app.url'), '/');
    check_same('/r/abc12345', DeepLinkService::path($base . '/r/abc12345/'));
    check_same('/r/abc12345', DeepLinkService::path('/r/abc12345?utm=x'));
    check_same(null, DeepLinkService::path('https://evil.example/r/abc12345'), 'foreign host');
    check_same(null, DeepLinkService::path('javascript:alert(1)'));
    check_same(null, DeepLinkService::path('intent://r/abc#Intent;end'));
    check_throws(fn () => DeepLinkService::resolve(1, 'https://evil.example/r/abc12345'), ValidationException::class);
    check_throws(fn () => DeepLinkService::resolve(1, str_repeat('a', 501)), ValidationException::class, 'too long');
    check_same(404, sl_status(fn () => DeepLinkService::resolve(1, '/settings')), 'unknown path');
});

T::test('resolving: routes, walks, clubs, people and cities as the viewer may open them', function () use ($a, $b, $c, $private, $route, $slug, $aName, $walkPublic, $walkPrivate, $club) {
    $base = rtrim((string) config('app.url'), '/');
    $r = DeepLinkService::resolve($b, $base . '/r/' . $slug);
    check_same(['route', $route, false], [$r['type'], $r['id'], $r['curated']]);
    check_same($r['id'], DeepLinkService::resolve($b, 'route:' . $route)['id'], 'the referrer finds the same route');
    check(!str_contains(json_encode($r['route']), 'polyline_private'), 'only the shareable line');
    check_same(404, sl_status(fn () => DeepLinkService::resolve($c, '/r/' . $slug)), 'blocked viewer');

    check_same($walkPublic['id'], DeepLinkService::resolve($b, '/walks/' . $walkPublic['slug'])['id']);
    check_same('walk', DeepLinkService::resolve($b, 'walk:' . $walkPublic['id'])['type']);
    check_same(404, sl_status(fn () => DeepLinkService::resolve($b, 'walk:' . $walkPrivate['id'])), 'private walk by id');
    check_same(404, sl_status(fn () => DeepLinkService::resolve($b, '/walks/' . $walkPrivate['slug'])), 'private walk by slug');
    check_same($walkPrivate['id'], DeepLinkService::resolve($a, 'walk:' . $walkPrivate['id'])['id'], 'its organiser opens it');

    check_same($club['id'], DeepLinkService::resolve($b, '/clubs/' . $club['slug'])['id']);
    check_same($club['id'], DeepLinkService::resolve($b, 'club:' . $club['id'])['id']);

    $u = DeepLinkService::resolve($b, '/@' . $aName);
    check_same(['user', $a], [$u['type'], $u['id']]);
    check(str_ends_with((string) $u['web_url'], '/@' . $aName));
    check_same(404, sl_status(fn () => DeepLinkService::resolve($c, '/@' . $aName)), 'blocked: no profile');
    check_same(null, DeepLinkService::resolve($b, 'user:' . $private)['web_url'], 'a private profile has no web page to share');

    $city = DeepLinkService::resolve($b, '/explore/heraklion');
    check_same(['city', 'heraklion'], [$city['type'], $city['slug']]);
    check_same(404, sl_status(fn () => DeepLinkService::resolve($b, '/explore/no-such-city')));
    check_same(404, sl_status(fn () => DeepLinkService::resolve($b, 'route:999999999')), 'missing route');

    Database::execute("UPDATE walking_clubs SET status = 'removed' WHERE id = :c", ['c' => $club['id']]);
    check_same(404, sl_status(fn () => DeepLinkService::resolve($b, 'club:' . $club['id'])), 'removed club');
    Database::execute("UPDATE walking_clubs SET status = 'active' WHERE id = :c", ['c' => $club['id']]);
});

T::test('OG images: public data only, drawn once by the worker, 1200×630 PNG', function () use ($a, $private, $route, $walkPublic, $walkPrivate, $club) {
    $spec = OgImageService::specFor('route', $route);
    check($spec !== null && count($spec['pieces']) > 0, 'a public route has a line');
    $walk = OgImageService::specFor('walk', $walkPublic['id']);
    check($walk !== null && !str_contains(json_encode($walk), '35.339'), 'no meeting-point coordinates in the walk image');
    check_same(null, OgImageService::specFor('walk', $walkPrivate['id']), 'private walk');
    check_same(null, OgImageService::specFor('user', $private), 'private profile');
    check(OgImageService::specFor('user', $a) !== null && OgImageService::specFor('club', $club['id']) !== null);

    $count = static fn (): int => (int) Database::fetchValue(
        "SELECT COUNT(*) FROM jobs WHERE job = 'og.render' AND payload_json = :p AND reserved_at IS NULL",
        ['p' => json_encode(['type' => 'route', 'id' => $route, 'locale' => 'el'])]
    );
    $before = $count();
    $url = OgImageService::url($spec);
    OgImageService::url($spec);
    check_same($before + 1, $count(), 'queued once');
    check(str_contains($url, '/og/route/' . $route . '.png?v=' . OgImageService::hash($spec)), 'versioned URL');

    $file = OgImageService::render('route', $route);
    check($file !== null && is_file($file), 'the worker drew it');
    $info = getimagesize($file);
    check_same([1200, 630, 'image/png'], [$info[0], $info[1], $info['mime']]);
    check_same($file, OgImageService::file('route', $route, OgImageService::hash($spec)));

    // A changed title is a new hash; the old file goes when the new one is drawn.
    Database::execute("UPDATE walking_routes SET title = 'Νέος τίτλος' WHERE id = :id", ['id' => $route]);
    $newFile = OgImageService::render('route', $route);
    check($newFile !== $file && is_file($newFile) && !is_file($file), 'redrawn, old version deleted');

    WalkPostService::unpublish($a, $route);
    check_same(null, OgImageService::specFor('route', $route), 'unpublished: no image');
    check_same(null, OgImageService::render('route', $route));
    check(!is_file($newFile), 'its file is deleted');

    $png = OgImageService::draw(OgImageService::defaultSpec());
    check_same("\x89PNG", substr($png, 0, 4), 'the default card draws');
    foreach (['walk' => $walkPublic['id'], 'club' => $club['id'], 'user' => $a, 'city' => 1] as $type => $id) {
        $f = OgImageService::render($type, $id);
        check($f !== null && is_file($f), "$type drawn");
        @unlink($f);
    }
});

T::test('OG images: housekeeping removes images of pages that stopped being public; account deletion at once', function () use ($a, $b, $club) {
    $user = OgImageService::render('user', $a);
    $clubFile = OgImageService::render('club', $club['id']);
    $other = OgImageService::render('user', $b);
    $tmp = dirname($user) . '/user-' . $a . '-0000000000000000.png.abcd.tmp';
    file_put_contents($tmp, 'x');
    touch($tmp, time() - 7200);
    Database::execute("UPDATE user_profiles SET profile_visibility = 'private' WHERE user_id = :u", ['u' => $a]);
    Database::execute("UPDATE walking_clubs SET status = 'removed' WHERE id = :c", ['c' => $club['id']]);
    check(OgImageService::sweep() >= 3, 'swept');
    check(!is_file($user) && !is_file($clubFile) && !is_file($tmp), 'private profile, removed club, stale drawing');
    check(is_file($other), 'a public profile keeps its image');
    \Cityrova\Modules\Account\AccountDeletionService::purgeContent($b);
    check(!is_file($other), 'gone with the account');
});

Database::execute("DELETE FROM jobs WHERE id > :id AND job IN ('og.render','walk.process','walk.remask','heatmap.city','push.send')", ['id' => $jobsBefore]);
cleanup_test_users();
