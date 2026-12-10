<?php

declare(strict_types=1);

/*
 * Fog of war and neighbourhood turf: a city's neighbourhoods (made once, by distance from the centre, named
 * after OpenStreetMap's labels, sea and empty land dropped); the person's own fog and how much they explored;
 * points for a walk that clears new streets; who holds a neighbourhood (city ranking only, by pseudonym, the
 * masked path only, at least MIN_SCORE, a tie keeps the holder), its notices; a deleted walk and leaving the
 * ranking; closing a month pays once; achievements; export and deletion. Over HTTP: signed in only.
 */

use Cityrova\Core\Database;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\Lang;
use Cityrova\Modules\Explore\ExploreService as E;
use Cityrova\Modules\Points\AchievementService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Support\H3;

require_once dirname(__DIR__) . '/Support/fixtures.php';
require_once dirname(__DIR__) . '/Support/http.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: integration tests run only with APP_ENV=development)\n";
    return;
}

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();

/** A test city out in the Libyan Sea, far from any real data, with 50,000 people (a 3 km radius). */
function fog_city(): array
{
    Database::execute("DELETE FROM cities WHERE slug = 'e2e-fog-city'");
    $id = Database::insert(
        "INSERT INTO cities (slug, name, name_en, country_code, timezone, center_lat, center_lng, population, is_active, created_at)
         VALUES ('e2e-fog-city', 'Ομιχλούπολη', 'Fogton', 'GR', 'Europe/Athens', 34.2, 24.4, 50000, 1, UTC_TIMESTAMP())"
    );
    return \Cityrova\Modules\City\CityService::find($id);
}

/** Overpass stand-in: every neighbourhood has streets except the one at $emptyAt, and one place label. */
function fog_overpass(?array $place, int $emptyAt = -1): void
{
    E::$transport = static function (string $url, string $body) use ($place, $emptyAt): array {
        $n = substr_count(urldecode($body), 'out count;');
        $elements = $place ? [['type' => 'node', 'lat' => $place[0], 'lon' => $place[1], 'tags' => ['place' => 'suburb', 'name' => 'Δοκιμή', 'name:en' => 'Testville']]] : [];
        for ($i = 0; $i < $n; $i++) {
            $elements[] = ['type' => 'count', 'tags' => ['ways' => (string) ($i === $emptyAt ? 2 : 120)]];
        }
        return ['status' => 200, 'body' => json_encode(['elements' => $elements])];
    };
}

/** $n distinct resolution-10 cells in a square patch about a kilometre wide centred on a point. */
function fog_cells(float $lat, float $lng, int $n): array
{
    $cells = [];
    for ($row = -6; $row < 6 && count($cells) < $n; $row++) {
        for ($col = -6; $col < 6 && count($cells) < $n; $col++) {
            $cells[H3::latLngToCell($lat + $row * 0.00081, $lng + $col * 0.00098, 10)] = true;
        }
    }
    check_same($n, count($cells), 'enough cells in the patch');
    return array_keys($cells);
}

/** A finished, validated walk in the test city with its cells, on a local date. */
function fog_walk(int $userId, int $cityId, array $cells, string $date, int $shareable = 1): int
{
    $at = $date . ' 08:00:00';
    $s = Database::insert(
        "INSERT INTO walking_sessions (user_id, client_session_id, status, finish_reason, started_at, finished_at, last_activity_at,
            active_duration_seconds, distance_meters, visibility, validation_status, city_id, created_at, updated_at)
         VALUES (:u, :c, 'completed', 'user', :s, :s2, :s3, 1800, 2500, 'private', 'valid', :city, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        ['u' => $userId, 'c' => 'e2e-fog-' . bin2hex(random_bytes(6)), 's' => $at, 's2' => $at, 's3' => $at, 'city' => $cityId]
    );
    foreach ($cells as $cell) {
        $parent = H3::cellToParent($cell, 9);
        Database::execute(
            'INSERT INTO user_heatmap_visits (user_id, session_id, h3_cell_id, city_cell_id, area_cell_id, visit_date, visit_count, is_shareable)
             VALUES (:u, :s, :h, :p, :a, :d, 1, :x)',
            ['u' => $userId, 's' => $s, 'h' => $cell, 'p' => $parent, 'a' => E::areaOf($cell), 'd' => $date, 'x' => $shareable]
        );
    }
    return $s;
}

/** Joins the city ranking (and so neighbourhood turf) under a pseudonym. */
function fog_rank(int $userId, ?string $pseudonym): void
{
    Database::execute(
        'UPDATE user_privacy_settings SET leaderboard_opt_in = :o, leaderboard_name = :n WHERE user_id = :u',
        ['o' => $pseudonym === null ? 0 : 1, 'n' => $pseudonym, 'u' => $userId]
    );
}

$notes = static fn (int $u, string $type): int => (int) Database::fetchValue(
    'SELECT COUNT(*) FROM notifications WHERE user_id = :u AND event_type = :t', ['u' => $u, 't' => $type]
);
$points = static fn (int $u, string $reason): int => (int) Database::fetchValue(
    'SELECT COALESCE(SUM(points_delta), 0) FROM points_ledger WHERE user_id = :u AND reason_code = :r', ['u' => $u, 'r' => $reason]
);

$city = fog_city();
$today = (new DateTimeImmutable('now', new DateTimeZone('Europe/Athens')))->format('Y-m-d');
$month = substr($today, 0, 7);

try {
    T::test('neighbourhoods: made once around the centre, named from OpenStreetMap, sea and empty land dropped', function () use ($city) {
        $districts = E::districts($city);
        check(count($districts) >= 3, 'a 3 km city has a few neighbourhoods: ' . count($districts));
        check_same('c', $districts[0]['label'], 'the nearest is the centre');
        check_same(count($districts), count(E::districts($city)), 'made once');
        foreach ($districts as $d) {
            check((int) $d['distance_m'] <= 3000 || $d['label'] === 'c', 'within the radius');
        }
        check_same('Κέντρο', Lang::using('el', fn () => E::name($districts[0])));
        check(in_array(explode(':', $districts[1]['label'])[0], ['n', 'ne', 'e', 'se', 's', 'sw', 'w', 'nw'], true), 'named by direction');

        // A suburb label inside the second neighbourhood names it; the third has hardly any streets.
        fog_overpass([(float) $districts[1]['center_lat'], (float) $districts[1]['center_lng']], 2);
        E::fetchNames((int) $city['id']);
        $after = E::districts($city);
        check_same(count($districts) - 1, count($after), 'the empty one dropped');
        check(!in_array($districts[2]['area_cell_id'], array_column($after, 'area_cell_id'), false), 'the third is gone');
        $named = array_values(array_filter($after, fn ($d) => $d['area_cell_id'] === $districts[1]['area_cell_id']))[0];
        check_same('Δοκιμή', Lang::using('el', fn () => E::name($named)));
        check_same('Testville', Lang::using('en', fn () => E::name($named)));
        check_same('Centre', Lang::using('en', fn () => E::name($after[0])), 'the centre keeps its name');

        // A failed call is retried by the queue: it throws and changes nothing.
        E::$transport = fn () => ['status' => 504, 'body' => ''];
        check_throws(fn () => E::fetchNames((int) $city['id']), RuntimeException::class);
        check_same(count($after), count(E::districts($city)));
        E::$transport = null;
    });

    T::test('the fog: only the person\'s own cells, explored share, new this month, and points for new streets', function () use ($city, $today, $month, $points) {
        $a = make_user('foga');
        $b = make_user('fogb');
        $d = E::districts($city)[0];
        $patch = fog_cells((float) $d['center_lat'], (float) $d['center_lng'], 60);
        [$old, $new] = [array_slice($patch, 0, 30), array_slice($patch, 30)];
        $before = (new DateTimeImmutable($month . '-01'))->modify('-10 days')->format('Y-m-d');
        $w1 = fog_walk($a, (int) $city['id'], $old, $before);
        E::walkProcessed($w1);
        check_same(5, $points($a, 'explore_new'), '30 new cells pay');
        $w2 = fog_walk($a, (int) $city['id'], array_merge($old, $new), $today);
        E::walkProcessed($w2);
        check_same(10, $points($a, 'explore_new'), 'the 30 new ones pay too');
        $w3 = fog_walk($a, (int) $city['id'], $old, $today);
        E::walkProcessed($w3);
        E::walkProcessed($w3);
        check_same(10, $points($a, 'explore_new'), 'streets already walked pay nothing');
        fog_walk($b, (int) $city['id'], fog_cells((float) $d['center_lat'] + 0.01, (float) $d['center_lng'], 12), $today);

        $map = E::show($a, 'e2e-fog-city');
        $areas = count(E::districts($city));
        check_same(60, $map['explored']['cells']);
        check_same($areas * 343, $map['explored']['total']);
        check_same(round(60 * 100 / ($areas * 343), 1), $map['explored']['pct']);
        check_same(30, $map['month_new_cells'], 'walked this month and never before');
        check_same(60, count($map['cells']), 'the holes are A\'s own cells only');
        check_same(6, count($map['cells'][0]), 'each an outline');
        check_same('e2e-fog-city', $map['city']['slug']);
        check_same(60, array_sum(array_column($map['districts'], 'explored_cells')));
        check_same(false, $map['turf']['opted_in']);
        check_same('Ηράκλειο', E::brief($a)['city']['name'], 'without ?city, the profile city');
        Database::execute('UPDATE user_profiles SET city_id = :c WHERE user_id = :u', ['c' => $city['id'], 'u' => $a]);
        $brief = E::brief($a);
        check_same('e2e-fog-city', $brief['city']['slug']);
        check_same([60, 0, 30, $areas], [$brief['cells'], $brief['held'], $brief['month_new_cells'], $brief['neighbourhoods']]);
        check_throws(fn () => E::show($a, 'no-such-city'), ValidationException::class);
    });

    T::test('turf: the ranking\'s walkers only, by pseudonym, the masked path, a minimum, ties keep the holder, notices', function () use ($city, $today, $month, $notes) {
        $a = make_user('fogc');
        $b = make_user('fogd');
        $c = make_user('foge');
        $v = make_user('fogf');
        fog_rank($a, 'Ομίχλη Α' . random_int(100, 999));
        fog_rank($b, 'Ομίχλη Β' . random_int(100, 999));
        $d = E::districts($city)[0];
        $area = (int) $d['area_cell_id'];
        [$lat, $lng] = [(float) $d['center_lat'], (float) $d['center_lng']];
        $cells = fog_cells($lat, $lng, 40);

        // C walks most but is not in the ranking; A's 14 are below the minimum, B's walk is all masked.
        E::walkProcessed(fog_walk($c, (int) $city['id'], $cells, $today));
        E::walkProcessed(fog_walk($a, (int) $city['id'], array_slice($cells, 0, 14), $today));
        E::walkProcessed(fog_walk($b, (int) $city['id'], $cells, $today, 0));
        check_same(false, Database::fetchValue('SELECT user_id FROM turf_holds WHERE area_cell_id = :a AND month = :m', ['a' => $area, 'm' => $month]) ?? false);

        // A walks 6 more there: 20, the holder.
        E::walkProcessed(fog_walk($a, (int) $city['id'], array_slice($cells, 14, 6), $today));
        check_same($a, (int) Database::fetchValue('SELECT user_id FROM turf_holds WHERE area_cell_id = :a AND month = :m', ['a' => $area, 'm' => $month]));
        check_same(1, $notes($a, 'turf_taken'));
        $note = json_decode((string) Database::fetchValue("SELECT payload_json FROM notifications WHERE user_id = :u AND event_type = 'turf_taken'", ['u' => $a]), true);
        check_same(['area' => H3::toString($area), 'city' => 'e2e-fog-city', 'area_name' => 'Κέντρο', 'count' => 1], $note);

        // B ties at 20 (unmasked this time): A keeps it. One more and B takes it; A hears once.
        $wb = fog_walk($b, (int) $city['id'], array_slice($cells, 0, 20), $today);
        E::walkProcessed($wb);
        check_same($a, (int) Database::fetchValue('SELECT user_id FROM turf_holds WHERE area_cell_id = :a AND month = :m', ['a' => $area, 'm' => $month]), 'a tie keeps the holder');
        $wb2 = fog_walk($b, (int) $city['id'], array_slice($cells, 0, 1), $today);
        E::walkProcessed($wb2);
        check_same($b, (int) Database::fetchValue('SELECT user_id FROM turf_holds WHERE area_cell_id = :a AND month = :m', ['a' => $area, 'm' => $month]));
        check_same([1, 1], [$notes($b, 'turf_taken'), $notes($a, 'turf_lost')]);

        // What each sees: B is "me"; A sees B's pseudonym and score, a viewer B blocked sees nobody named.
        $forB = array_values(array_filter(E::show($b, 'e2e-fog-city')['districts'], fn ($x) => $x['id'] === H3::toString($area)))[0];
        check_same(['is_me' => true, 'name' => null, 'score' => 21], $forB['holder']);
        check_same(1, E::show($b, 'e2e-fog-city')['turf']['held']);
        $pseudonymB = Database::fetchValue('SELECT leaderboard_name FROM user_privacy_settings WHERE user_id = :u', ['u' => $b]);
        $forA = array_values(array_filter(E::show($a, 'e2e-fog-city')['districts'], fn ($x) => $x['id'] === H3::toString($area)))[0];
        check_same(['is_me' => false, 'name' => $pseudonymB, 'score' => 21], $forA['holder']);
        check_same(20, $forA['my_score']);
        check(!str_contains(json_encode(E::show($a, 'e2e-fog-city')), 'E2E Fogd'), 'never the name');
        GraphService::block($b, $v);
        $forV = array_values(array_filter(E::show($v, 'e2e-fog-city')['districts'], fn ($x) => $x['id'] === H3::toString($area)))[0];
        check_same(null, $forV['holder']['name'], 'blocked: nobody named');

        // B deletes the 20-cell walk: down to 1, so A has it back, quietly.
        \Cityrova\Modules\Walk\WalkSessionService::delete($b, $wb);
        check_same($a, (int) Database::fetchValue('SELECT user_id FROM turf_holds WHERE area_cell_id = :a AND month = :m', ['a' => $area, 'm' => $month]));
        check_same(1, $notes($a, 'turf_taken'), 'no notice for that');

        // A leaves the ranking: nobody else has enough, so nobody holds it.
        \Cityrova\Modules\User\UserService::updatePrivacy($a, ['leaderboard_opt_in' => false]);
        check_same(false, Database::fetchValue('SELECT user_id FROM turf_holds WHERE area_cell_id = :a AND month = :m', ['a' => $area, 'm' => $month]) ?? false);
        check_same(false, E::show($a, 'e2e-fog-city')['turf']['opted_in']);

        // Back in the ranking, A holds it again at once and quietly; then B overtakes it, but A was told it
        // lost one already today, so this one stays quiet.
        \Cityrova\Modules\User\UserService::updatePrivacy($a, ['leaderboard_opt_in' => true]);
        check_same($a, (int) Database::fetchValue('SELECT user_id FROM turf_holds WHERE area_cell_id = :a AND month = :m', ['a' => $area, 'm' => $month]));
        check_same(1, $notes($a, 'turf_taken'));
        E::walkProcessed(fog_walk($b, (int) $city['id'], array_slice($cells, 0, 30), $today));
        check_same($b, (int) Database::fetchValue('SELECT user_id FROM turf_holds WHERE area_cell_id = :a AND month = :m', ['a' => $area, 'm' => $month]));
        check_same(1, $notes($a, 'turf_lost'), 'one a day');
    });

    T::test('closing a month: holders worked out with late walks, points and a notice once, achievements', function () use ($city, $notes, $points) {
        $a = make_user('fogg');
        $b = make_user('fogh');
        fog_rank($a, 'Κλείσιμο Α' . random_int(100, 999));
        fog_rank($b, 'Κλείσιμο Β' . random_int(100, 999));
        $districts = E::districts($city);
        $last = (new DateTimeImmutable('first day of last month', new DateTimeZone('Europe/Athens')));
        $prev = $last->format('Y-m');
        $day = $last->modify('+3 days')->format('Y-m-d');
        $one = fog_cells((float) $districts[0]['center_lat'], (float) $districts[0]['center_lng'], 30);
        $two = fog_cells((float) $districts[1]['center_lat'], (float) $districts[1]['center_lng'], 30);
        // Recorded straight in, as late walks would be: nothing worked out yet.
        fog_walk($a, (int) $city['id'], $one, $day);
        fog_walk($a, (int) $city['id'], $two, $day);
        fog_walk($b, (int) $city['id'], array_slice($two, 0, 25), $day);
        E::closeMonth($prev);
        check_same(40, $points($a, 'turf_month'), 'two neighbourhoods');
        check_same(0, $points($b, 'turf_month'));
        check_same(2, (int) Database::fetchValue('SELECT COUNT(*) FROM turf_holds WHERE user_id = :u AND month = :m AND closed_at IS NOT NULL', ['u' => $a, 'm' => $prev]));
        check_same(1, $notes($a, 'turf_month'));
        $payload = json_decode((string) Database::fetchValue("SELECT payload_json FROM notifications WHERE user_id = :u AND event_type = 'turf_month'", ['u' => $a]), true);
        check_same([2, $prev], [$payload['count'], $payload['month']]);
        check(isset(array_flip(array_column(Database::fetchAll('SELECT code FROM user_achievements WHERE user_id = :u', ['u' => $a]), 'code'))['turf_first']), 'first crown');
        E::closeMonth($prev);
        check_same(40, $points($a, 'turf_month'), 'paid once');
        check_same(1, $notes($a, 'turf_month'));

        // 60 cells of a small city is past 5%: the explorer badge (stats counts the cities walked in).
        $stats = E::stats($a);
        check_same(2, $stats['turf_months']);
        $areas = count($districts);
        check_same((int) floor(60 * 100 / ($areas * 343)), $stats['explored_pct']);
        $codes = AchievementService::check($a, false);
        check_same($stats['explored_pct'] >= 5, in_array('explore_5', array_merge($codes, array_column(Database::fetchAll('SELECT code FROM user_achievements WHERE user_id = :u', ['u' => $a]), 'code')), true));

        // Export, and account deletion takes the holds away.
        check_same(2, count(array_filter(E::export($a), fn ($h) => $h['month'] === $prev && $h['settled'])));
        E::purgeUser($a);
        check_same(0, (int) Database::fetchValue('SELECT COUNT(*) FROM turf_holds WHERE user_id = :u', ['u' => $a]));
    });

    T::test('fog over HTTP: the person\'s own map and the Feed line, signed in only', function () use ($city) {
        $base = rtrim((string) (getenv('TEST_BASE_URL') ?: config('app.url')), '/') . '/api/v1';
        $a = make_user('fogi', 'public', 'E2e-fog-pass-1');
        $r = http('POST', $base . '/auth/login', ['email' => user_email($a), 'password' => 'E2e-fog-pass-1', 'device_name' => 'test']);
        check_same(200, $r['status']);
        $h = ['Authorization' => 'Bearer ' . $r['json']['data']['tokens']['access_token']];
        $d = E::districts($city)[0];
        fog_walk($a, (int) $city['id'], fog_cells((float) $d['center_lat'], (float) $d['center_lng'], 12), (new DateTimeImmutable('now'))->format('Y-m-d'));
        $map = http('GET', $base . '/explore?city=e2e-fog-city', null, $h);
        check_same(200, $map['status'], $map['body']);
        check_same(12, $map['json']['data']['explored']['cells']);
        check_same(12, count($map['json']['data']['cells']));
        $brief = http('GET', $base . '/explore/brief', null, $h);
        check_same(200, $brief['status']);
        check_same('heraklion', $brief['json']['data']['city']['slug']);
        check_same(422, http('GET', $base . '/explore?city=nowhere-at-all', null, $h)['status']);
        check_same(401, http('GET', $base . '/explore')['status']);
        check_same(401, http('GET', $base . '/explore/brief')['status']);
    });
} finally {
    E::$transport = null;
    cleanup_test_users();
    Database::execute("DELETE FROM jobs WHERE job = 'explore.names' AND payload_json LIKE :p", ['p' => '%"city_id":' . (int) $city['id'] . '}%']);
    Database::execute("DELETE FROM cities WHERE slug = 'e2e-fog-city'");
}
