<?php

declare(strict_types=1);

/*
 * City vs city against the development database: a city takes part only with 5 walkers in the month;
 * only validated walks of that month by active accounts count, from every walker (joined to the people
 * ranking or not); total km and km per walker give different orders; equal scores share a rank; one
 * country can be kept; last month's winner; GET /leaderboard says where my city stands; the page, the
 * explore teaser, the city page line, the sitemap and the public API show it.
 *
 * The development database may hold other walks, so the checks compare the test cities with each other.
 */

use Cityrova\Core\Database;
use Cityrova\Modules\City\CityRankingService as CR;
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\City\LeaderboardService;

require_once dirname(__DIR__) . '/Support/fixtures.php';
require_once dirname(__DIR__) . '/Support/http.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: integration tests run only with APP_ENV=development)\n";
    return;
}

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();

/** A test city copied from an existing one (same country and time zone), with a unique name and slug. */
function cr_city(int $fromId, string $tag): array
{
    $tag .= ' ' . bin2hex(random_bytes(3));
    $id = (int) Database::insert(
        "INSERT INTO cities (country_code, name, name_en, slug, center_lat, center_lng, timezone, is_active, created_at)
         SELECT country_code, :n, :n2, :slug, center_lat, center_lng, timezone, 1, UTC_TIMESTAMP() FROM cities WHERE id = :from",
        ['n' => 'E2E ' . $tag, 'n2' => 'E2E ' . $tag, 'slug' => 'e2e-cr-' . strtolower(str_replace(' ', '-', $tag)), 'from' => $fromId]
    );
    $GLOBALS['crCityIds'][] = $id;
    return CityService::find($id);
}

/** A finished walk of $metres in $city, $offsetHours after the start of the month (negative: last month). */
function cr_walk(int $userId, array $city, int $metres, float $offsetHours = 13, string $validation = 'valid'): void
{
    [$start] = LeaderboardService::monthRange($city, CR::currentMonth());
    $at = gmdate('Y-m-d H:i:s', (int) (strtotime($start . ' UTC') + $offsetHours * 3600));
    Database::insert(
        "INSERT INTO walking_sessions (user_id, client_session_id, status, finish_reason, started_at, finished_at, last_activity_at,
            active_duration_seconds, distance_meters, visibility, validation_status, city_id, created_at, updated_at)
         VALUES (:u, :c, 'completed', 'user', :s, :s2, :s3, 1800, :d, 'private', :v, :city, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        ['u' => $userId, 'c' => 'e2e-cr-' . bin2hex(random_bytes(6)), 's' => $at, 's2' => $at, 's3' => $at,
         'd' => $metres, 'v' => $validation, 'city' => $city['id']]
    );
}

/** $n new walkers in $city, each walking $metres this month. Returns their ids. */
function cr_walkers(array $city, int $n, int $metres): array
{
    $ids = [];
    for ($i = 0; $i < $n; $i++) {
        $u = make_user('cr' . $i);
        cr_walk($u, $city, $metres);
        $ids[] = $u;
    }
    return $ids;
}

/** The test cities in a ranking, in order: [city id => rank]. */
function cr_ours(array $ranking): array
{
    $out = [];
    foreach ($ranking['cities'] as $r) {
        if (in_array((int) $r['city']['id'], $GLOBALS['crCityIds'], true)) {
            $out[(int) $r['city']['id']] = $r['rank'];
        }
    }
    return $out;
}

$crCityIds = [];
$home = (int) Database::fetchValue('SELECT id FROM cities WHERE id = 1');
$abroad = (int) Database::fetchValue('SELECT id FROM cities WHERE country_code <> (SELECT country_code FROM cities WHERE id = 1) AND is_active = 1 ORDER BY id LIMIT 1');
$cityA = cr_city($home, 'Alpha');   // 5 walkers × 10 km: 50 km, 10 per walker
$cityB = cr_city($home, 'Beta');    // 8 walkers × 8 km: 64 km, 8 per walker
$cityC = cr_city($home, 'Gamma');   // 4 walkers: never in
$cityD = cr_city($abroad, 'Delta'); // abroad, 5 × 10 km: ties with Alpha
$cityE = cr_city($home, 'Epsilon'); // last month's giant

try {
    T::test('city ranking: 5 walkers to take part; total km and km per walker; ties share a rank', function () use ($cityA, $cityB, $cityC, $cityD) {
        $alpha = cr_walkers($cityA, 4, 10000);
        CR::forget();
        check(!isset(cr_ours(CR::ranking())[$cityA['id']]), 'four walkers: not in');
        check_same(null, CR::positionOf((int) $cityA['id']));

        $alpha[] = make_user('cr4');
        cr_walk($alpha[4], $cityA, 10000);
        cr_walk($alpha[0], $cityA, 100000, -72);                 // last month
        cr_walk($alpha[1], $cityA, 100000, 14, 'suspicious');    // not validated
        $suspended = make_user('crsus');
        cr_walk($suspended, $cityA, 100000);                     // a suspended account drops out
        Database::execute("UPDATE users SET status = 'suspended' WHERE id = :u", ['u' => $suspended]);
        cr_walkers($cityB, 8, 8000);
        cr_walkers($cityC, 4, 50000);
        cr_walkers($cityD, 5, 10000);
        CR::forget();

        $km = CR::ranking();
        $ours = cr_ours($km);
        check(isset($ours[$cityA['id']], $ours[$cityB['id']], $ours[$cityD['id']]), 'A, B and D are in');
        check(!isset($ours[$cityC['id']]), 'C (4 walkers) is not');
        check($ours[$cityB['id']] < $ours[$cityA['id']], 'by total km, B (64) is ahead of A (50)');
        check_same($ours[$cityA['id']], $ours[$cityD['id']], 'A and D tie on 50 km and share a rank');
        $rowA = array_values(array_filter($km['cities'], static fn (array $r): bool => (int) $r['city']['id'] === (int) $cityA['id']))[0];
        check_same(50.0, $rowA['km'], 'only this month, valid, active');
        check_same(5, $rowA['walkers']);
        check_same(10.0, $rowA['km_per_walker']);

        $avg = cr_ours(CR::ranking(null, 'avg'));
        check($avg[$cityA['id']] < $avg[$cityB['id']], 'by km per walker, A (10) is ahead of B (8)');

        $pos = CR::positionOf((int) $cityB['id']);
        check_same($ours[$cityB['id']], $pos['rank']);
        check_same(count($km['cities']), $pos['of']);

        $abroadCode = (string) $cityD['country_code'];
        $only = CR::ranking(null, 'km', strtolower($abroadCode));
        check_same($abroadCode, $only['country']);
        check(isset(cr_ours($only)[$cityD['id']]) && !isset(cr_ours($only)[$cityA['id']]), 'one country kept');
        check(in_array($abroadCode, $km['countries'], true) && in_array((string) $cityA['country_code'], $km['countries'], true), 'countries listed');
        check_same('km', CR::ranking(null, 'nonsense')['sort'], 'an unknown order falls back to km');
    });

    T::test('city ranking: last month\'s winner; GET /leaderboard says where my city stands', function () use ($cityA, $cityE) {
        foreach (cr_walkers($cityE, 5, 1000) as $u) {
            cr_walk($u, $cityE, 2000000, -48); // 2,000 km each, last month
        }
        CR::forget();
        $winner = CR::lastWinner();
        check($winner !== null && (int) $winner['city']['id'] === (int) $cityE['id'], "E won last month");
        check_same(CR::previousMonth(), $winner['month']);
        check_same(10000.0, $winner['km']);

        $me = make_user('crme');
        cr_walk($me, $cityA, 1000);
        CR::forget();
        $lb = LeaderboardService::forUser($me, (int) $cityA['id']);
        check($lb['city_rank'] !== null && $lb['city_rank']['walkers'] === 6, 'my city\'s place, with my walk');
        check(str_ends_with((string) $lb['cities_url'], '/explore/ranking'), 'link to the page');
    });

    T::test('city ranking: the page, its orders and countries, the explore teaser, the city page and the API', function () use ($cityA, $cityC, $cityD) {
        $base = rtrim((string) (getenv('TEST_BASE_URL') ?: config('app.url')), '/');
        $page = http('GET', $base . '/explore/ranking', null, ['Accept' => 'text/html']);
        check_same(200, $page['status']);
        check(str_contains($page['body'], 'id="ranking"') && str_contains($page['body'], (string) $cityA['name']), 'table with city A');
        check(!str_contains($page['body'], (string) $cityC['name']), 'no city under 5 walkers');
        check(!str_contains($page['body'], 'e2e_cr'), 'no usernames');
        $avg = http('GET', $base . '/explore/ranking?sort=avg', null, ['Accept' => 'text/html']);
        check(str_contains($avg['body'], 'aria-sort="descending"'), 'sorted column marked');
        $country = strtolower((string) $cityD['country_code']);
        $one = http('GET', $base . '/explore/ranking?country=' . $country, null, ['Accept' => 'text/html']);
        check(str_contains($one['body'], (string) $cityD['name']) && !str_contains($one['body'], (string) $cityA['name']), 'one country');

        $index = http('GET', $base . '/explore', null, ['Accept' => 'text/html']);
        check(str_contains($index['body'], 'id="battle-h"'), 'teaser on /explore');
        $cityPage = http('GET', $base . '/explore/' . $cityA['slug'], null, ['Accept' => 'text/html']);
        check(str_contains($cityPage['body'], '/explore/ranking') && preg_match('/#\d+ (από|of) \d+/u', $cityPage['body']) === 1, 'city page: its place');
        $quiet = http('GET', $base . '/explore/' . $cityC['slug'], null, ['Accept' => 'text/html']);
        check(preg_match('/#\d+ (από|of) \d+/u', $quiet['body']) === 0, 'a city under 5 walkers has no place');
        $sitemap = http('GET', $base . '/sitemap.xml');
        check(str_contains($sitemap['body'], '/explore/ranking'), 'in the sitemap');

        $api = http('GET', $base . '/api/v1/cities/ranking?sort=avg');
        check_same(200, $api['status']);
        $data = json_decode($api['body'], true)['data'];
        check_same('avg', $data['sort']);
        $ids = array_map(static fn (array $r): int => (int) $r['city']['id'], $data['cities']);
        check(in_array((int) $cityA['id'], $ids, true), 'A in the API');
        check(!array_key_exists('is_active', $data['cities'][0]['city']) && isset($data['cities'][0]['city']['slug'], $data['cities'][0]['km_per_walker']), 'API shape');
        check(str_contains((string) $data['web_url'], '/explore/ranking?sort=avg'), 'web link keeps the order');
        check_same(422, http('GET', $base . '/api/v1/cities/ranking?country=xyz')['status'], 'bad country refused');
    });
} finally {
    cleanup_test_users();
    CR::forget();
    foreach ($crCityIds as $id) {
        Database::execute('DELETE FROM cities WHERE id = :c', ['c' => $id]);
    }
}
