<?php

declare(strict_types=1);

/*
 * Achievements 2.0: the bigger catalogue (tiers, groups, secret ones), the new measures (the longest
 * walk, cities, hours of the day, seasons, people walked with, cheers, drawn routes), pinning up to
 * three to the profile, and the "new" ones the app celebrates once.
 */

use Cityrova\Core\Config;
use Cityrova\Core\Database;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Modules\Points\AchievementService as A;
use Cityrova\Modules\Social\ProfileViewService;
use Cityrova\Modules\User\UserService;
use Cityrova\Modules\Walk\Geo;
use Cityrova\Modules\Walk\PlannedRouteService;

require_once dirname(__DIR__) . '/Support/fixtures.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: integration tests run only with APP_ENV=development)\n";
    return;
}

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();
$avPush = config('push.driver');
Config::set('push.driver', 'log');

/** A finished, valid walk written straight into the table, starting at $startUtc ('Y-m-d H:i:s', UTC). */
function av_walk(int $userId, int $metres, string $startUtc, ?int $cityId = null): int
{
    $end = gmdate('Y-m-d H:i:s', strtotime($startUtc . ' UTC') + 2400);
    return Database::insert(
        "INSERT INTO walking_sessions (user_id, client_session_id, status, finish_reason, started_at, finished_at, last_activity_at,
            active_duration_seconds, distance_meters, visibility, validation_status, city_id, created_at, updated_at)
         VALUES (:u, :c, 'completed', 'user', :s, :e, :e2, 2400, :d, 'private', 'valid', :city, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        ['u' => $userId, 'c' => 'e2e-av-' . bin2hex(random_bytes(6)), 's' => $startUtc, 'e' => $end, 'e2' => $end, 'd' => $metres, 'city' => $cityId]
    );
}

function av_codes(int $userId): array
{
    return array_column(Database::fetchAll('SELECT code FROM user_achievements WHERE user_id = :u ORDER BY code', ['u' => $userId]), 'code');
}

T::test('the catalogue: tiers, groups, a name in both languages, secret ones hidden until unlocked', function () {
    $tiers = ['bronze', 'silver', 'gold', 'platinum'];
    $groups = ['walking', 'distance', 'streaks', 'company', 'groups', 'challenges', 'squads', 'bingo', 'fog', 'cards', 'routes', 'explorer', 'tours', 'secret'];
    $el = require CITYROVA_ROOT . '/lang/el.php';
    $en = require CITYROVA_ROOT . '/lang/en.php';
    foreach (A::CATALOG as $code => [$metric, $goal, $tier, $group, $secret]) {
        check(strlen($code) <= 30 && preg_match('/^[a-z0-9_]+$/', $code) === 1, $code);
        check(in_array($tier, $tiers, true) && in_array($group, $groups, true) && $goal > 0, $code);
        check(isset($el['achievement.' . $code], $en['achievement.' . $code]), "names for {$code}");
        check_same($group === 'secret', $secret, $code);
    }
    check_same(55, count(A::CATALOG));

    $u = make_user('avcat');
    $by = array_column(A::list($u)['items'], null, 'code');
    check_same(['gold', 'distance', false, 'longest', 21097, 0], [
        $by['half_marathon']['tier'], $by['half_marathon']['group'], $by['half_marathon']['secret'],
        $by['half_marathon']['metric'], $by['half_marathon']['goal'], $by['half_marathon']['progress'],
    ]);
    check_same([true, null, null, null], [$by['early_bird']['secret'], $by['early_bird']['metric'], $by['early_bird']['goal'], $by['early_bird']['progress']], 'nothing about a locked secret one');
});

T::test('hours, days and seasons in the city\'s time zone', function () {
    $tz = new DateTimeZone('Europe/Athens');
    $w = static fn (string $local, int $m = 1500): array => [
        'started_at' => (new DateTimeImmutable($local, $tz))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        'distance_meters' => $m,
    ];
    check_same(['early_bird' => 1, 'night_owl' => 0, 'new_year' => 0, 'seasons' => 1], A::timed([$w('2026-07-03 06:10')], $tz));
    check_same(0, A::timed([$w('2026-07-03 06:10', 900)], $tz)['early_bird'], 'under 1 km does not count');
    check_same(0, A::timed([$w('2026-07-03 07:00')], $tz)['early_bird']);
    check_same(2, A::timed([$w('2026-07-03 23:30'), $w('2026-07-04 01:15'), $w('2026-07-04 02:00')], $tz)['night_owl']);
    check_same(1, A::timed([$w('2027-01-01 17:00', 300)], $tz)['new_year'], 'any walk on 1 January');
    check_same(0, A::timed([$w('2026-12-31 23:30')], $tz)['new_year'], 'New Year\'s Eve is not New Year');
    check_same(4, A::timed([$w('2026-01-10 12:00'), $w('2026-04-10 12:00'), $w('2026-07-10 12:00'), $w('2026-10-10 12:00')], $tz)['seasons']);
    check_same(1, A::timed([$w('2026-12-10 12:00'), $w('2027-02-10 12:00')], $tz)['seasons'], 'December and February are both winter');

    // In a real account: a dawn walk unlocks the secret one, with the person's city zone.
    $u = make_user('avdawn');
    Database::execute('UPDATE user_profiles SET city_id = 1 WHERE user_id = :u', ['u' => $u]);
    av_walk($u, 2000, $w('2026-06-01 05:40')['started_at'], 1);
    check(in_array('early_bird', A::check($u), true));
    check(!in_array('night_owl', av_codes($u), true));
});

T::test('the new measures: the longest walk, cities, people walked with, cheers, drawn routes', function () {
    $u = make_user('avmeasure');
    av_walk($u, 9000, '2026-03-02 09:00:00', 1);
    av_walk($u, 10500, '2026-03-03 09:00:00', 2);
    check(in_array('long_10', A::check($u), true), 'one walk of 10 km');
    check(!in_array('cities_3', av_codes($u), true));
    av_walk($u, 1200, '2026-03-04 09:00:00', 3);
    check(in_array('cities_3', A::check($u), true));
    check(in_array('km_10', av_codes($u), true) && !in_array('half_marathon', av_codes($u), true));

    // Five different people walked with: tags I made that they confirmed, and theirs that I confirmed; a declined one does not count.
    $people = [];
    for ($i = 0; $i < 6; $i++) {
        $people[] = make_user('avpal' . $i);
    }
    $mine = av_walk($u, 1500, '2026-03-05 09:00:00');
    foreach (array_slice($people, 0, 3) as $p) {
        Database::insert("INSERT INTO walk_session_companions (session_id, companion_user_id, status, created_at) VALUES (:s, :p, 'accepted', UTC_TIMESTAMP())", ['s' => $mine, 'p' => $p]);
    }
    Database::insert("INSERT INTO walk_session_companions (session_id, companion_user_id, status, created_at) VALUES (:s, :p, 'declined', UTC_TIMESTAMP())", ['s' => $mine, 'p' => $people[5]]);
    $theirs = av_walk($people[3], 1500, '2026-03-05 09:00:00');
    Database::insert("INSERT INTO walk_session_companions (session_id, companion_user_id, status, created_at) VALUES (:s, :p, 'accepted', UTC_TIMESTAMP())", ['s' => $theirs, 'p' => $u]);
    check(!in_array('buddies_5', A::check($u), true), 'four so far');
    $again = av_walk($people[0], 1500, '2026-03-06 09:00:00');
    Database::insert("INSERT INTO walk_session_companions (session_id, companion_user_id, status, created_at) VALUES (:s, :p, 'accepted', UTC_TIMESTAMP())", ['s' => $again, 'p' => $u]);
    check(!in_array('buddies_5', A::check($u), true), 'the same person twice is still four');
    $fifth = av_walk($people[4], 1500, '2026-03-06 09:00:00');
    Database::insert("INSERT INTO walk_session_companions (session_id, companion_user_id, status, created_at) VALUES (:s, :p, 'accepted', UTC_TIMESTAMP())", ['s' => $fifth, 'p' => $u]);
    check(in_array('buddies_5', A::check($u), true));

    // Cheers: ten sent, twenty-five received.
    for ($i = 0; $i < 10; $i++) {
        Database::insert("INSERT INTO walk_cheers (session_id, sender_user_id, cheer_type, created_at) VALUES (:s, :u, 'clap', UTC_TIMESTAMP())", ['s' => $theirs, 'u' => $u]);
    }
    for ($i = 0; $i < 25; $i++) {
        Database::insert("INSERT INTO walk_cheers (session_id, sender_user_id, cheer_type, created_at) VALUES (:s, :u, 'fire', UTC_TIMESTAMP())", ['s' => $mine, 'u' => $people[$i % 5]]);
    }
    check_same(['cheers_given_10', 'cheers_got_25'], array_values(array_intersect(A::check($u), ['cheers_given_10', 'cheers_got_25'])));

    // Drawn routes: drawing one unlocks at once; following one, five, and the top of a leaderboard of three.
    $lat = 35.3387;
    $line = [[$lat, 25.1342], [$lat, 25.1386]];
    $route = PlannedRouteService::create($u, ['title' => 'Γύρος', 'waypoints' => $line, 'polyline' => Geo::encode($line)]);
    check(in_array('first_plan', av_codes($u), true), 'unlocked on saving');
    $author = make_user('avauthor');
    $theirRoutes = [];
    for ($i = 0; $i < 5; $i++) {
        $theirRoutes[] = PlannedRouteService::create($author, ['title' => 'R' . $i, 'waypoints' => $line, 'polyline' => Geo::encode($line), 'shared' => true])['id'];
    }
    $attempt = static function (int $routeId, int $userId, int $seconds): void {
        $s = av_walk($userId, 600, '2026-03-07 09:00:00');
        Database::insert('INSERT INTO planned_route_attempts (route_id, user_id, session_id, seconds, walked_at, created_at) VALUES (:r, :u, :s, :sec, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
            ['r' => $routeId, 'u' => $userId, 's' => $s, 'sec' => $seconds]);
    };
    $attempt($theirRoutes[0], $u, 400);
    check(in_array('first_route_done', A::check($u), true));
    $attempt($theirRoutes[0], $people[0], 450);
    check(!in_array('route_first', A::check($u), true), 'fastest of two is not enough');
    $attempt($theirRoutes[0], $people[1], 390);
    check(!in_array('route_first', A::check($u), true), 'three walkers, but someone is faster');
    $attempt($theirRoutes[1], $u, 300);
    $attempt($theirRoutes[1], $people[0], 350);
    $attempt($theirRoutes[1], $people[1], 360);
    $attempt($route['id'], $people[2], 100);
    check(in_array('route_first', A::check($u), true), 'fastest of three on someone else\'s route');
    foreach (array_slice($theirRoutes, 2) as $id) {
        $attempt($id, $u, 500);
    }
    check(!in_array('routes_done_5', av_codes($u), true));
    $attempt($route['id'], $u, 500);
    check(in_array('routes_done_5', A::check($u), true), 'five different routes, one of them my own');
});

T::test('pins: up to three unlocked ones, in order, first on the profile; new ones until seen', function () {
    $u = make_user('avpin');
    $x = make_user('avpinview');
    for ($d = 0; $d < 3; $d++) {
        av_walk($u, 4000, gmdate('Y-m-d 10:00:00', strtotime("-{$d} days")));
    }
    A::check($u, false);
    check_same(['first_walk', 'km_10', 'streak_3'], array_values(array_intersect(av_codes($u), ['first_walk', 'km_10', 'streak_3'])));

    // New until seen: the list says so, /new lists them in catalogue order.
    check_same(['first_walk', 'km_10', 'streak_3'], array_values(array_intersect(array_column(A::fresh($u), 'code'), ['first_walk', 'km_10', 'long_10', 'streak_3'])));
    check_same([true, 'bronze'], [array_column(A::list($u)['items'], null, 'code')['km_10']['new'], A::fresh($u)[0]['tier']]);
    check_same(['seen' => 1], A::markSeen($u, ['codes' => ['km_10', 'km_100', 'nope']]), 'only unlocked, unseen ones');
    check(!in_array('km_10', array_column(A::fresh($u), 'code'), true));
    A::markSeen($u, []);
    check_same([], A::fresh($u));
    check_same(false, array_column(A::list($u)['items'], null, 'code')['first_walk']['new']);
    check_throws(fn () => A::markSeen($u, ['codes' => 'x']), ValidationException::class);

    // Pins.
    foreach ([['codes' => ['first_walk', 'km_10', 'streak_3', 'long_10']], ['codes' => ['km_100']], ['codes' => ['first_walk', 'first_walk']], ['codes' => 'first_walk'], ['codes' => ['nope']], []] as $bad) {
        check_throws(fn () => A::pin($u, $bad), ValidationException::class);
    }
    check_same(['pinned' => ['streak_3', 'first_walk']], A::pin($u, ['codes' => ['streak_3', 'first_walk']]));
    UserService::updatePrivacy($u, ['show_achievements' => true]);
    $shown = ProfileViewService::byId($x, $u)['achievements'];
    check_same([['streak_3', true, 'bronze'], ['first_walk', true, 'bronze']], array_map(static fn ($a) => [$a['code'], $a['pinned'], $a['tier']], array_slice($shown, 0, 2)), 'pinned first, in order');
    check_same(false, $shown[2]['pinned']);
    $by = array_column(A::list($u)['items'], null, 'code');
    check_same([1, 2, null], [$by['streak_3']['pinned'], $by['first_walk']['pinned'], $by['km_10']['pinned']]);
    check_same(['pinned' => []], A::pin($u, ['codes' => []]));
    check_same([], array_values(array_filter(array_column(ProfileViewService::byId($x, $u)['achievements'], 'pinned'))));
    check(in_array(true, array_column(A::export($u), 'pinned'), true) === false);
});

Config::set('push.driver', $avPush);
cleanup_test_users();
