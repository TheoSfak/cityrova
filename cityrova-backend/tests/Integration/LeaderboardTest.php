<?php

declare(strict_types=1);

/*
 * The city ranking against the development database: only opted-in walkers with a pseudonym, only
 * validated walks in that city and month, nothing published under 5 walkers, a suspended account drops
 * out, pseudonyms are checked; the city page shows it; the month's top 3 are recorded once and unlock
 * "City ambassador"; the city's month numbers stay hidden under 5 walkers.
 */

use Cityrova\Core\Config;
use Cityrova\Core\Database;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\City\LeaderboardService as L;
use Cityrova\Modules\User\UserService;

require_once dirname(__DIR__) . '/Support/fixtures.php';
require_once dirname(__DIR__) . '/Support/http.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: integration tests run only with APP_ENV=development)\n";
    return;
}

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();
$lbPush = config('push.driver');
Config::set('push.driver', 'log');

// A city of its own, so real walks on the development database never mix in.
$lbCityId = (int) Database::insert(
    "INSERT INTO cities (country_code, name, name_en, slug, center_lat, center_lng, timezone, is_active, created_at)
     SELECT country_code, 'E2E Ranking City', 'E2E Ranking City', :slug, center_lat, center_lng, timezone, 1, UTC_TIMESTAMP() FROM cities WHERE id = 1",
    ['slug' => 'e2e-ranking-' . bin2hex(random_bytes(3))]
);
$lbCity = CityService::find($lbCityId);

/** A finished walk, in the test city unless another is given. */
function lb_walk(int $userId, int $metres, string $startUtc, string $validation = 'valid', ?int $cityId = null): void
{
    Database::insert(
        "INSERT INTO walking_sessions (user_id, client_session_id, status, finish_reason, started_at, finished_at, last_activity_at,
            active_duration_seconds, distance_meters, visibility, validation_status, city_id, created_at, updated_at)
         VALUES (:u, :c, 'completed', 'user', :s, :s2, :s3, 1800, :d, 'private', :v, :city, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        ['u' => $userId, 'c' => 'e2e-lb-' . bin2hex(random_bytes(6)), 's' => $startUtc, 's2' => $startUtc, 's3' => $startUtc,
         'd' => $metres, 'v' => $validation, 'city' => $cityId ?? $GLOBALS['lbCityId']]
    );
}

function lb_join(int $userId, string $name): void
{
    UserService::updatePrivacy($userId, ['leaderboard_name' => $name, 'leaderboard_opt_in' => true]);
}

[$monthStart] = L::monthRange($lbCity);
$inMonth = gmdate('Y-m-d H:i:s', strtotime($monthStart . ' UTC') + 3600 * 13);
$lastMonth = gmdate('Y-m-d H:i:s', strtotime($monthStart . ' UTC') - 86400 * 3);

try {
    T::test('ranking: pseudonyms are checked; joining needs one; clearing it leaves the ranking', function () {
        $a = make_user('lba');
        $b = make_user('lbb');
        foreach (['ab', str_repeat('x', 21), ' -lead', 'bad<name>', 'trail_'] as $bad) {
            $threw = false;
            try {
                UserService::updatePrivacy($a, ['leaderboard_name' => $bad]);
            } catch (ValidationException $e) {
                $threw = isset($e->fields['leaderboard_name']);
            }
            check($threw, 'refused: ' . $bad);
        }
        $threw = false;
        try {
            UserService::updatePrivacy($a, ['leaderboard_opt_in' => true]);
        } catch (ValidationException $e) {
            $threw = isset($e->fields['leaderboard_name']);
        }
        check($threw, 'joining without a pseudonym is refused');
        lb_join($a, 'Γάτα των στενών');
        check_same(['opted_in' => true, 'name' => 'Γάτα των στενών'], L::settings($a));
        $threw = false;
        try {
            lb_join($b, 'γάτα των στενών');
        } catch (ValidationException $e) {
            $threw = isset($e->fields['leaderboard_name']);
        }
        check($threw, 'a pseudonym someone else has (any case) is refused');
        $username = (string) Database::fetchValue('SELECT username FROM user_profiles WHERE user_id = :u', ['u' => $a]);
        $threw = false;
        try {
            lb_join($b, $username);
        } catch (ValidationException $e) {
            $threw = true;
        }
        check($threw, "someone else's username is refused");
        UserService::updatePrivacy($a, ['leaderboard_name' => '']);
        check_same(['opted_in' => false, 'name' => null], L::settings($a));
        $me = UserService::me($a);
        check_same(false, $me['privacy']['leaderboard_opt_in']);
    });

    T::test('ranking: hidden under 5 walkers; then opted-in walkers only, valid walks of this city and month', function () use ($lbCity, $inMonth, $lastMonth) {
        $walkers = [];
        foreach ([9000, 7000, 7000, 3000] as $i => $m) {
            $u = make_user('lbw' . $i);
            lb_join($u, 'Walker ' . $i . bin2hex(random_bytes(2)));
            lb_walk($u, $m, $inMonth);
            $walkers[] = $u;
        }
        $month = L::city($lbCity);
        check_same(false, $month['published'], 'four walkers: nothing shown');
        check_same([], $month['top']);

        $fifth = make_user('lbw4');
        lb_join($fifth, 'Fifth ' . bin2hex(random_bytes(2)));
        lb_walk($fifth, 1000, $inMonth);
        lb_walk($fifth, 50000, $lastMonth);          // last month: not this month's
        lb_walk($fifth, 50000, $inMonth, 'suspicious'); // not validated
        lb_walk($fifth, 50000, $inMonth, 'valid', 1); // another city
        $quiet = make_user('lbquiet');                 // walked a lot, never joined
        lb_walk($quiet, 99000, $inMonth);

        $month = L::city($lbCity);
        check_same(true, $month['published']);
        check_same([1, 2, 2, 4, 5], array_column($month['top'], 'rank'), 'equal distances share a rank');
        check_same([9.0, 7.0, 7.0, 3.0, 1.0], array_column($month['top'], 'km'));
        check(!in_array(99.0, array_column($month['top'], 'km'), true), 'someone who did not join never shows');
        $all = L::city($lbCity, 'all');
        check_same(51.0, $all['top'][0]['km'], 'all time counts last month too');

        $me = L::forUser($walkers[1], $lbCity['id']);
        check_same(2, $me['me']['rank']);
        check_same(7.0, $me['me']['km']);
        check(str_ends_with((string) $me['web_url'], '/explore/' . $lbCity['slug'] . '#ranking'), 'links to the city page');
        $quietMe = L::forUser($quiet, $lbCity['id']);
        check_same(null, $quietMe['me']['rank']);
        check_same(99.0, $quietMe['me']['km'], 'own kilometres shown to oneself');

        Database::execute("UPDATE users SET status = 'suspended' WHERE id = :u", ['u' => $walkers[0]]);
        check_same(false, L::city($lbCity)['published'], 'a suspended account drops out (back under 5)');
        Database::execute("UPDATE users SET status = 'active' WHERE id = :u", ['u' => $walkers[0]]);

        $numbers = L::cityMonth($lbCity);
        check_same(6, $numbers['walkers'], 'every walker counts in the totals, joined or not');
        check_same(126, $numbers['km']);
    });

    T::test('ranking: the city page shows the table, the month and the pseudonyms', function () use ($lbCity) {
        $base = rtrim((string) (getenv('TEST_BASE_URL') ?: config('app.url')), '/');
        $page = http('GET', $base . '/explore/' . $lbCity['slug'], null, ['Accept' => 'text/html']);
        check_same(200, $page['status']);
        check(str_contains($page['body'], 'id="ranking"'), 'ranking section');
        check(str_contains($page['body'], '<td>Walker 0'), 'a pseudonym in the table');
        check(str_contains($page['body'], 'id="city-month-h"'), 'this month');
        check(!str_contains($page['body'], 'e2e_lbw'), 'no usernames on the page');
    });

    T::test('ranking: the month just ended records its top 3 once and unlocks City ambassador', function () use ($lbCity, $lastMonth) {
        $month = substr(L::monthRange($lbCity, null)[2], 0, 7);
        $prev = (new DateTimeImmutable($month . '-01'))->modify('-1 month')->format('Y-m');
        $users = [];
        foreach ([80000, 70000, 60000, 4000, 2000] as $i => $m) { // ahead of the 50 km walked last month above
            $u = make_user('lbp' . $i);
            lb_join($u, 'Podium ' . $i . bin2hex(random_bytes(2)));
            lb_walk($u, $m, $lastMonth);
            $users[] = $u;
        }
        $winners = L::recordMonth($prev);
        foreach (array_slice($users, 0, 3) as $u) {
            check(in_array($u, $winners, true), 'top 3 recorded');
            check((bool) Database::fetchValue("SELECT 1 FROM user_achievements WHERE user_id = :u AND code = 'city_ambassador'", ['u' => $u]), 'badge unlocked');
        }
        check(!in_array($users[3], $winners, true), 'fourth is not');
        L::recordMonth($prev);
        check_same(3, (int) Database::fetchValue(
            'SELECT COUNT(*) FROM city_leaderboard_winners WHERE city_id = :c AND month = :m',
            ['c' => $lbCity['id'], 'm' => $prev]
        ), 'recorded once');
    });
} finally {
    cleanup_test_users();
    Database::execute('DELETE FROM city_leaderboard_winners WHERE city_id = :c', ['c' => $lbCityId]);
    Database::execute('DELETE FROM cities WHERE id = :c', ['c' => $lbCityId]);
    Config::set('push.driver', $lbPush);
}
