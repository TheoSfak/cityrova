<?php

declare(strict_types=1);

/*
 * Stage C: routes drawn on the map. The line between tapped points (openrouteservice or straight lines),
 * saving and sharing a route, who can see it, "Walk it" and the time a walk gets on the route, the
 * leaderboard, challenges to buddies, shared links, the export and account deletion.
 */

use Cityrova\Core\Config;
use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Modules\Account\AccountDeletionService;
use Cityrova\Modules\Export\ExportService;
use Cityrova\Modules\Link\DeepLinkService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Walk\Geo;
use Cityrova\Modules\Walk\PlannedRouteService as PR;
use Cityrova\Modules\Walk\RoutingService;
use Cityrova\Modules\Walk\WalkProcessor;
use Cityrova\Modules\Walk\WalkSessionService;

require_once dirname(__DIR__) . '/Support/fixtures.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: integration tests run only with APP_ENV=development)\n";
    return;
}

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();
$prPushDriver = config('push.driver');
$prOrsKey = config('maps.ors_key');
Config::set('push.driver', 'log');
Config::set('maps.ors_key', '');
Database::execute("DELETE FROM app_settings WHERE name = 'routing.ors_key'");

const PR_LAT = 35.3387;
const PR_LNG = 25.1342;

function pr_east(float $meters): float
{
    return PR_LNG + $meters / (111195.08 * cos(deg2rad(PR_LAT)));
}

function pr_north(float $meters): float
{
    return PR_LAT + $meters / 111195.08;
}

/** A straight 600 m route east of the start, as the app would save it. */
function pr_route(array $extra = []): array
{
    $line = [[PR_LAT, PR_LNG], [PR_LAT, pr_east(300)], [PR_LAT, pr_east(600)]];
    return $extra + [
        'title' => 'Στο λιμάνι',
        'waypoints' => [[PR_LAT, PR_LNG], [PR_LAT, pr_east(600)]],
        'polyline' => Geo::encode($line),
    ];
}

function pr_buddies(int $a, int $b): void
{
    GraphService::follow($a, $b);
    GraphService::follow($b, $a);
}

function pr_status(callable $fn): HttpException
{
    try {
        $fn();
    } catch (HttpException $e) {
        return $e;
    }
    throw new RuntimeException('expected an HttpException');
}

function pr_notes(int $userId, string $type): array
{
    return array_map(
        static fn (array $r): array => json_decode((string) $r['payload_json'], true) ?? [],
        Database::fetchAll('SELECT payload_json FROM notifications WHERE user_id = :u AND event_type = :t ORDER BY id', ['u' => $userId, 't' => $type])
    );
}

/** Records a walk along $meters (east of the start, 5 m every 4 s), following $routeId, and processes it. */
function pr_walk(int $userId, ?int $routeId, array $meters, string $tag, bool $reverse = false): int
{
    $t0 = time() - 3000 + random_int(0, 60);
    $s = WalkSessionService::start($userId, ['client_session_id' => 'pr-' . $tag . '-' . bin2hex(random_bytes(4)), 'started_at' => gmdate('Y-m-d\TH:i:s\Z', $t0)])[0];
    if ($routeId !== null) {
        PR::follow($userId, $s['id'], ['route_id' => $routeId]);
    }
    $meters = $reverse ? array_reverse($meters) : $meters;
    $points = [];
    foreach (array_values($meters) as $i => $m) {
        $points[] = [
            'client_point_id' => $tag . '-' . $i, 'lat' => PR_LAT, 'lng' => pr_east((float) $m),
            'recorded_at' => gmdate('Y-m-d\TH:i:s', $t0 + 4 * $i) . '.000Z', 'accuracy' => 5, 'speed' => 1.25,
            'sequence_number' => $i, 'segment_number' => 1,
        ];
    }
    foreach (array_chunk($points, 400) as $chunk) {
        WalkSessionService::addPoints($userId, $s['id'], ['points' => $chunk]);
    }
    WalkSessionService::finish($userId, $s['id'], ['finished_at' => gmdate('Y-m-d\TH:i:s\Z', $t0 + 4 * count($points) + 2)]);
    WalkProcessor::process($s['id']);
    return $s['id'];
}

T::test('routing: straight lines without a key, streets with one, and what goes wrong', function () {
    $me = make_user('prplan');
    $pts = [[PR_LAT, PR_LNG], [PR_LAT, pr_east(400)], [pr_north(300), pr_east(400)]];

    $r = RoutingService::plan($me, ['points' => $pts]);
    check_same([false, 'no_routing', null], [$r['follows_streets'], $r['notice'], $r['ascent_meters']]);
    check(abs($r['distance_meters'] - 700) <= 2, 'straight distance: 400 + 300 m');
    check_same(RoutingService::estimate($r['distance_meters'], null), $r['estimated_seconds']);
    check_same(560, RoutingService::estimate(700, null), '700 m at 4.5 km/h');
    check_same(560 + 120, RoutingService::estimate(700, 20), 'a minute per 10 m up');
    check_same(3, count(Geo::decode($r['polyline'])));
    check_same(null, RoutingService::plan($me, ['points' => $pts, 'follow_streets' => false])['notice'], 'straight lines asked for: no notice');

    foreach ([[], [[PR_LAT, PR_LNG]], array_fill(0, 31, [PR_LAT, PR_LNG]), [[PR_LAT, PR_LNG], [95, 10]], [[PR_LAT, PR_LNG], ['a', 'b']], [[PR_LAT, PR_LNG], [PR_LAT, PR_LNG + 1]], 'x'] as $bad) {
        check_throws(fn () => RoutingService::plan($me, ['points' => $bad]), ValidationException::class);
    }

    // With a key: openrouteservice's foot-walking answer (a fake transport, [lng, lat, ele]).
    Config::set('maps.ors_key', 'test-key-0123456789abcdef');
    $sent = [];
    RoutingService::$transport = static function (string $url, array $headers, string $body) use (&$sent): array {
        $sent[] = [$url, $headers, json_decode($body, true)];
        return ['status' => 200, 'body' => json_encode(['features' => [[
            'geometry' => ['coordinates' => [[PR_LNG, PR_LAT, 10], [pr_east(200), PR_LAT + 0.0003, 14], [pr_east(400), PR_LAT, 22], [pr_east(400), pr_north(300), 30]]],
            'properties' => ['summary' => ['distance' => 735.4, 'duration' => 529], 'ascent' => 20.4, 'descent' => 2.1],
        ]]])];
    };
    $r = RoutingService::plan($me, ['points' => $pts]);
    check_same([true, null, 735, 20, 2], [$r['follows_streets'], $r['notice'], $r['distance_meters'], $r['ascent_meters'], $r['descent_meters']]);
    check_same(RoutingService::estimate(735.4, 20), $r['estimated_seconds']);
    // api.openrouteservice.org was switched off on 2026-11-24 (410 Gone); the same keys work here.
    check_same('https://api.heigit.org/openrouteservice/v2/directions/foot-walking/geojson', $sent[0][0]);
    check_same('Authorization: test-key-0123456789abcdef', $sent[0][1][0]);
    check_same([[PR_LNG, PR_LAT], [round(pr_east(400), 5), PR_LAT]], array_slice(array_map(static fn ($c) => [round($c[0], 5), round($c[1], 5)], $sent[0][2]['coordinates']), 0, 2), 'lng, lat order');
    check_same(true, $sent[0][2]['elevation']);
    check(!str_contains(json_encode($sent[0][2]), (string) $me), 'nothing about the user is sent');

    // No way on foot near a point: a clear 422, not a silent straight line.
    RoutingService::$transport = static fn (): array => ['status' => 404, 'body' => json_encode(['error' => ['code' => 2010, 'message' => 'Could not find routable point']])];
    check_same([422, 'ROUTE_NOT_FOUND'], (static fn ($e) => [$e->status, $e->errorCode])(pr_status(fn () => RoutingService::plan($me, ['points' => $pts]))));
    // The service down or over quota: straight lines, saying why.
    RoutingService::$transport = static fn (): array => ['status' => 503, 'body' => 'busy'];
    check_same([false, 'unavailable'], (static fn ($r) => [$r['follows_streets'], $r['notice']])(RoutingService::plan($me, ['points' => $pts])));
    RoutingService::$transport = static function (): array {
        throw new RuntimeException('timeout');
    };
    check_same('unavailable', RoutingService::plan($me, ['points' => $pts])['notice']);
    // The day's budget spent: no call at all.
    Config::set('maps.ors_daily_limit', 1);
    Database::execute('DELETE FROM rate_limits');
    $calls = 0;
    RoutingService::$transport = static function () use (&$calls): array {
        $calls++;
        return ['status' => 503, 'body' => ''];
    };
    RoutingService::plan($me, ['points' => $pts]);
    check_same('busy', RoutingService::plan($me, ['points' => $pts])['notice']);
    check_same(1, $calls, 'the second request never left');
    Config::set('maps.ors_daily_limit', 1900);
    Database::execute('DELETE FROM rate_limits');
    RoutingService::$transport = null;
    Config::set('maps.ors_key', '');
});

T::test('drawn routes: saving checks the line, private until shared, blocks, editing, links and the web', function () {
    $me = make_user('prowner');
    $friend = make_user('prfriend');
    $blocked = make_user('prblocked');
    pr_buddies($me, $friend);

    // The line saved must go through the tapped points.
    check_throws(fn () => PR::create($me, pr_route(['polyline' => Geo::encode([[pr_north(500), PR_LNG], [pr_north(500), pr_east(600)]])])), ValidationException::class);
    check_throws(fn () => PR::create($me, pr_route(['title' => ''])), ValidationException::class);
    check_throws(fn () => PR::create($me, pr_route(['polyline' => 'x'])), ValidationException::class);

    $r = PR::create($me, pr_route(['follows_streets' => false, 'ascent_meters' => 50]));
    check_same([false, null, true, false, null], [$r['shared'], $r['web_url'], $r['mine'], $r['follows_streets'], $r['ascent_meters']], 'straight lines have no climbs');
    check(abs($r['distance_meters'] - 600) <= 1, '600 m');
    check_same(RoutingService::estimate($r['distance_meters'], null), $r['estimated_seconds']);
    check_same([[PR_LAT, PR_LNG], [PR_LAT, round(pr_east(600), 5)]], $r['waypoints']);
    check_same([[], null], [$r['leaderboard'], $r['my_best']]);
    check(preg_match('/^[0-9a-f]{16}$/', $r['slug']) === 1);
    $streets = PR::create($me, pr_route(['title' => 'Με ανηφόρα', 'follows_streets' => true, 'ascent_meters' => 9000]));
    check_same(210, $streets['ascent_meters'], 'climbs capped at a 35% slope');

    // Private: nobody else, by id or link, in the app or on the web.
    check_same(404, pr_status(fn () => PR::show($friend, $r['id']))->status);
    check_same(null, PR::forLink($friend, $r['slug']));
    check_same(null, PR::publicBySlug($r['slug']));
    check_same(404, pr_status(fn () => DeepLinkService::resolve($friend, '/r/' . $r['slug']))->status);
    check_same(404, pr_status(fn () => PR::update($friend, $r['id'], ['title' => 'x']))->status);
    check_same(404, pr_status(fn () => PR::delete($friend, $r['id']))->status);
    check_same('plan', DeepLinkService::resolve($me, '/r/' . $r['slug'])['type'], 'the author opens their own link');

    // Shared: anyone with the link, the author's card, no tapped points for others.
    $shared = PR::update($me, $r['id'], ['shared' => true, 'title' => 'Στο λιμάνι, μέσα από την αγορά']);
    check_same([true, absolute_url('/r/' . $r['slug'])], [$shared['shared'], $shared['web_url']]);
    $seen = PR::show($friend, $r['id']);
    check_same([false, $me, 'Στο λιμάνι, μέσα από την αγορά'], [$seen['mine'], $seen['author']['id'], $seen['title']]);
    check(!array_key_exists('waypoints', $seen), 'only the author gets the tapped points');
    check_same(['plan', $r['id']], (static fn ($l) => [$l['type'], $l['id']])(DeepLinkService::resolve($friend, 'https://' . DeepLinkService::hosts()[0] . '/r/' . $r['slug'])));
    check_same(['plan', $r['id']], (static fn ($l) => [$l['type'], $l['id']])(DeepLinkService::resolve($friend, 'plan:' . $r['id'])));
    check_same($r['id'], PR::publicBySlug($r['slug'])['id']);
    check_same('plan', \Cityrova\Modules\Share\OgImageService::specFor('plan', $r['id'])['type']);
    check(str_contains(\Cityrova\Support\PlayStore::url('plan', $r['id']), 'referrer=plan%3A' . $r['id']));

    // Blocks hide it both ways; the author's account must be active.
    GraphService::block($me, $blocked);
    check_same(404, pr_status(fn () => PR::show($blocked, $r['id']))->status);
    check_same(null, PR::forLink($blocked, $r['slug']));
    Database::execute("UPDATE users SET status = 'suspended' WHERE id = :u", ['u' => $me]);
    check_same(404, pr_status(fn () => PR::show($friend, $r['id']))->status);
    check_same(null, PR::publicBySlug($r['slug']));
    Database::execute("UPDATE users SET status = 'active' WHERE id = :u", ['u' => $me]);

    // Unsharing closes it again; a new drawing replaces the line.
    PR::update($me, $r['id'], ['shared' => false]);
    check_same(404, pr_status(fn () => PR::show($friend, $r['id']))->status);
    $redrawn = PR::update($me, $r['id'], [
        'waypoints' => [[PR_LAT, PR_LNG], [pr_north(400), PR_LNG]],
        'polyline' => Geo::encode([[PR_LAT, PR_LNG], [pr_north(400), PR_LNG]]),
    ]);
    check(abs($redrawn['distance_meters'] - 400) <= 1, 'the new line');
    check_throws(fn () => PR::update($me, $r['id'], ['title' => '']), ValidationException::class);

    [$list] = PR::mine($me, null, null);
    check_same([$streets['id'], $r['id']], array_column($list, 'id'), 'newest first');
    check_same([], PR::mine($friend, null, null)[0]);

    PR::delete($me, $streets['id']);
    check_same(404, pr_status(fn () => PR::show($me, $streets['id']))->status);
});

T::test('walk it: a walk that covers the route gets a time, either way, on the leaderboard', function () {
    // Pure matching first: a loop, a half walk, and the time from leaving the start to reaching the end.
    $line = [[PR_LAT, PR_LNG], [PR_LAT, pr_east(600)]];
    $walk = static fn (array $meters, float $t0 = 1000.0): array => array_map(
        static fn ($m, $i) => [PR_LAT, pr_east((float) $m), $t0 + 4 * $i], $meters, array_keys($meters)
    );
    check_same(428, PR::match($line, $walk(range(-28, 632, 5))), 'from 35 m after the start to 35 m before the end');
    check_same(null, PR::match($line, $walk(range(0, 300, 5))), 'half the route is not the route');
    check_same(428, PR::match($line, $walk(array_reverse(range(-28, 632, 5)))), 'the other way round');
    $loop = [[PR_LAT, PR_LNG], [PR_LAT, pr_east(300)], [pr_north(300), pr_east(300)], [pr_north(300), PR_LNG], [PR_LAT, PR_LNG]];
    $around = [];
    foreach (PR::samples($loop, 5.0) as $i => $p) {
        $around[] = [$p[0], $p[1], 2000.0 + 4 * $i];
    }
    $loopTime = PR::match($loop, $around);
    check($loopTime !== null && $loopTime > 800 && $loopTime < 960, "a 1.2 km loop at 1.25 m/s: {$loopTime}");
    check_same(31, count(PR::samples($line, 20.0)), 'a point every 20 m, both ends included');

    $owner = make_user('prwalkowner');
    $walker = make_user('prwalker');
    $other = make_user('prwalkother');
    pr_buddies($owner, $walker);
    $route = PR::create($owner, pr_route());

    // An unshared route cannot be followed by others.
    $s = WalkSessionService::start($walker, ['client_session_id' => 'pr-unshared-' . bin2hex(random_bytes(4))])[0];
    check_same(404, pr_status(fn () => PR::follow($walker, $s['id'], ['route_id' => $route['id']]))->status);
    check_same(404, pr_status(fn () => PR::follow($other, $s['id'], ['route_id' => $route['id']]))->status, 'nor someone else\'s walk');
    WalkSessionService::cancel($walker, $s['id']);
    PR::update($owner, $route['id'], ['shared' => true]);

    $first = pr_walk($walker, $route['id'], range(-28, 632, 5), 'w1');
    $attempt = Database::fetch('SELECT * FROM planned_route_attempts WHERE session_id = :s', ['s' => $first]);
    check_same([$route['id'], $walker, 428], [(int) $attempt['route_id'], (int) $attempt['user_id'], (int) $attempt['seconds']]);
    check_same([['route_id' => $route['id'], 'title' => 'Στο λιμάνι', 'seconds' => 428]], pr_notes($owner, 'route_walked'));
    $mine = WalkSessionService::show($walker, $first);
    check_same([$route['id'], 428, 1], [$mine['planned_route']['id'], $mine['planned_route']['attempt']['seconds'], $mine['planned_route']['attempt']['rank']]);
    check_same($route['id'], $mine['planned_route_id']);

    // Processing the same walk again does not repeat the notification.
    WalkProcessor::process($first);
    Database::execute("UPDATE walking_sessions SET status = 'processing' WHERE id = :s", ['s' => $first]);
    WalkProcessor::process($first);
    check_same(1, count(pr_notes($owner, 'route_walked')));

    // The other way round, faster (3 s a step): it counts. Half the route: no time.
    $t0 = time() - 2000;
    $fast = WalkSessionService::start($walker, ['client_session_id' => 'pr-fast-' . bin2hex(random_bytes(4)), 'started_at' => gmdate('Y-m-d\TH:i:s\Z', $t0)])[0];
    PR::follow($walker, $fast['id'], ['route_id' => $route['id']]);
    $pts = [];
    foreach (array_reverse(range(-28, 632, 5)) as $i => $m) {
        $pts[] = ['client_point_id' => 'f-' . $i, 'lat' => PR_LAT, 'lng' => pr_east((float) $m), 'recorded_at' => gmdate('Y-m-d\TH:i:s', $t0 + 3 * $i) . '.000Z', 'accuracy' => 5, 'sequence_number' => $i];
    }
    WalkSessionService::addPoints($walker, $fast['id'], ['points' => $pts]);
    WalkSessionService::finish($walker, $fast['id'], ['finished_at' => gmdate('Y-m-d\TH:i:s\Z', $t0 + 3 * count($pts) + 1)]);
    WalkProcessor::process($fast['id']);
    $half = pr_walk($walker, $route['id'], range(0, 300, 5), 'w3');
    check_same(false, (bool) Database::fetchValue('SELECT 1 FROM planned_route_attempts WHERE session_id = :s', ['s' => $half]));
    $noRoute = pr_walk($walker, null, range(-28, 632, 5), 'w4');
    check_same(false, (bool) Database::fetchValue('SELECT 1 FROM planned_route_attempts WHERE session_id = :s', ['s' => $noRoute]), 'only walks that follow it');

    // The owner walks it too; the leaderboard has each walker's best, fastest first.
    pr_walk($owner, $route['id'], range(-28, 632, 5), 'w5');
    $board = PR::show($other, $route['id'])['leaderboard'];
    check_same([[$walker, 321], [$owner, 428]], array_map(static fn ($e) => [$e['user']['id'], $e['seconds']], $board));
    check_same(321, PR::show($walker, $route['id'])['my_best']['seconds']);
    check_same([$route['id']], array_column(PR::walked($walker), 'id'), 'routes walked from others');
    check_same([], PR::walked($owner), 'not your own');

    // Walkers take their own times off; nobody else can.
    $best = PR::show($walker, $route['id'])['my_best']['id'];
    check_same(404, pr_status(fn () => PR::removeAttempt($owner, $best))->status);
    PR::removeAttempt($walker, $best);
    check_same([[$walker, 428], [$owner, 428]], array_map(static fn ($e) => [$e['user']['id'], $e['seconds']], PR::show($other, $route['id'])['leaderboard']));

    // A block hides the walker's time from the blocker, and a new drawing clears the times.
    GraphService::block($other, $walker);
    check_same([$owner], array_map(static fn ($e) => $e['user']['id'], PR::show($other, $route['id'])['leaderboard']));
    PR::update($owner, $route['id'], ['waypoints' => [[PR_LAT, PR_LNG], [pr_north(400), PR_LNG]], 'polyline' => Geo::encode([[PR_LAT, PR_LNG], [pr_north(400), PR_LNG]])]);
    check_same([], PR::show($owner, $route['id'])['leaderboard']);
});

T::test('challenges, export and account deletion', function () {
    $me = make_user('prchal');
    $buddy = make_user('prchalbuddy');
    $fan = make_user('prchalfan');
    pr_buddies($me, $buddy);
    GraphService::follow($fan, $me);
    $route = PR::create($me, pr_route());

    foreach ([[], [$fan], [$me], array_fill(0, 11, $buddy), 'x'] as $bad) {
        check_throws(fn () => PR::challenge($me, $route['id'], ['user_ids' => $bad]), ValidationException::class);
    }
    check_same(false, PR::show($me, $route['id'])['shared'], 'a refused challenge shares nothing');
    check_same(['sent' => 1, 'shared' => true], PR::challenge($me, $route['id'], ['user_ids' => [$buddy]]));
    check_same(true, PR::show($me, $route['id'])['shared'], 'challenging shares the route');
    check_same([['route_id' => $route['id'], 'title' => 'Στο λιμάνι']], pr_notes($buddy, 'route_challenge'), 'no time yet: none sent');
    pr_walk($me, $route['id'], range(-28, 632, 5), 'c1');
    PR::challenge($me, $route['id'], ['user_ids' => [(string) $buddy]]);
    check_same(428, pr_notes($buddy, 'route_challenge')[1]['seconds'], 'with the sender\'s best time');
    // Someone else's shared route can be passed on to one's own buddies.
    $buddy2 = make_user('prchalbuddy2');
    pr_buddies($buddy, $buddy2);
    PR::challenge($buddy, $route['id'], ['user_ids' => [$buddy2]]);
    check_same(1, count(pr_notes($buddy2, 'route_challenge')));
    PR::update($me, $route['id'], ['shared' => false]);
    check_same(404, pr_status(fn () => PR::challenge($buddy, $route['id'], ['user_ids' => [$buddy2]]))->status);

    // Export: the routes with their points, and the times.
    $req = ExportService::request($me);
    ExportService::build($req['id']);
    $row = Database::fetch('SELECT * FROM data_exports WHERE id = :id', ['id' => $req['id']]);
    $json = json_decode((string) file_get_contents(CITYROVA_ROOT . '/storage/exports/' . $row['file_key'] . '.json'), true);
    check_same(['Στο λιμάνι'], array_column($json['planned_routes']['routes'], 'title'));
    check_same([428], array_column($json['planned_routes']['times'], 'seconds'));
    ExportService::purge($me);
    Database::execute("DELETE FROM jobs WHERE job = 'mail.send' AND payload_json LIKE :p", ['p' => '%' . user_email($me) . '%']);

    // Deleting the account removes the routes and every time on them.
    $walker = make_user('prchalwalker');
    PR::update($me, $route['id'], ['shared' => true]);
    pr_walk($walker, $route['id'], range(-28, 632, 5), 'c2');
    check_same(2, (int) Database::fetchValue('SELECT COUNT(*) FROM planned_route_attempts WHERE route_id = :r', ['r' => $route['id']]));
    AccountDeletionService::purgeContent($me);
    check_same(0, (int) Database::fetchValue('SELECT COUNT(*) FROM planned_routes WHERE user_id = :u', ['u' => $me]));
    check_same(0, (int) Database::fetchValue('SELECT COUNT(*) FROM planned_route_attempts WHERE route_id = :r', ['r' => $route['id']]));
});

Config::set('push.driver', $prPushDriver);
Config::set('maps.ors_key', $prOrsKey);
RoutingService::$transport = null;
cleanup_test_users();
