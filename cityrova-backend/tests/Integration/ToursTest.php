<?php

declare(strict_types=1);

/*
 * Walking tours against the development database: guides only, stops on the route, publishing,
 * who sees a tour; stops that open only on the spot during a recorded walk, questions, completion,
 * points, achievements and ratings; links, the web page, reports, export and account deletion.
 */

use Cityrova\Core\Config;
use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Modules\Account\AccountDeletionService;
use Cityrova\Modules\Export\ExportService;
use Cityrova\Modules\Link\DeepLinkService;
use Cityrova\Modules\Moderation\ReportService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Social\ProfileViewService;
use Cityrova\Modules\User\UserService;
use Cityrova\Modules\Walk\Geo;
use Cityrova\Modules\Walk\PlannedRouteService;
use Cityrova\Modules\Walk\TourService as T2;

require_once dirname(__DIR__) . '/Support/fixtures.php';
require_once dirname(__DIR__) . '/Support/http.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: integration tests run only with APP_ENV=development)\n";
    return;
}

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();
$tuPush = config('push.driver');
Config::set('push.driver', 'log');

const TU_LAT = 35.3387;

/** A guide with a drawn route of ~400 m going east along one latitude. */
function tu_guide(string $tag): array
{
    $g = make_user($tag);
    T2::setGuide($g, true);
    $line = [[TU_LAT, 25.1342], [TU_LAT, 25.1386]];
    $route = PlannedRouteService::create($g, ['title' => 'Γραμμή ' . $tag, 'waypoints' => $line, 'polyline' => Geo::encode($line)]);
    return [$g, $route];
}

/** Stops at these longitudes, each with a story; the second has a question (answer: index 1). */
function tu_stops(int $guide, int $tourId, array $lngs): array
{
    $tour = null;
    foreach ($lngs as $i => $lng) {
        $tour = T2::addStop($guide, $tourId, [
            'lat' => TU_LAT, 'lng' => $lng, 'title' => 'Στάση ' . ($i + 1), 'story' => 'Ιστορία ' . ($i + 1),
            'quiz' => $i === 1 ? ['question' => 'Πότε χτίστηκε;', 'options' => ['1500', '1628', '1900'], 'answer' => 1] : null,
        ]);
    }
    return $tour;
}

function tu_status(callable $fn): HttpException
{
    try {
        $fn();
    } catch (HttpException $e) {
        return $e;
    }
    throw new RuntimeException('expected an HttpException');
}

/** A walk being recorded right now. */
function tu_recording(int $userId): int
{
    return Database::insert(
        "INSERT INTO walking_sessions (user_id, client_session_id, status, started_at, last_activity_at, active_duration_seconds, distance_meters, visibility, validation_status, created_at, updated_at)
         VALUES (:u, :c, 'recording', UTC_TIMESTAMP(), UTC_TIMESTAMP(), 0, 0, 'private', 'pending', UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        ['u' => $userId, 'c' => 'e2e-tu-' . bin2hex(random_bytes(6))]
    );
}

T::test('writing a tour: guides only, their own route, stops on the line, questions, order, publishing', function () {
    [$g, $route] = tu_guide('tuguide');
    $other = make_user('tunotguide');
    check_same(403, tu_status(fn () => T2::create($other, ['route_id' => $route['id'], 'title' => 'X']))->status, 'not a guide');
    $hisLine = [[TU_LAT, 25.1342], [TU_LAT, 25.1386]];
    $his = PlannedRouteService::create($other, ['title' => 'Δική του', 'waypoints' => $hisLine, 'polyline' => Geo::encode($hisLine)]);
    check_throws(fn () => T2::create($g, ['route_id' => $his['id'], 'title' => 'Ξένη']), ValidationException::class, 'someone else\'s route');

    $tour = T2::create($g, ['route_id' => $route['id'], 'title' => '  Ενετικό Ηράκλειο ', 'intro' => 'Μια βόλτα στα τείχη.']);
    check_same(['Ενετικό Ηράκλειο', 'draft', 0, true], [$tour['title'], $tour['status'], $tour['stop_count'], $tour['author']['guide']]);
    check_throws(fn () => T2::create($g, ['route_id' => $route['id'], 'title' => 'Ξανά']), ValidationException::class, 'one tour per route');

    // Stops: on the line (80 m), a title and a story, a valid question.
    check_throws(fn () => T2::addStop($g, $tour['id'], ['lat' => TU_LAT + 0.002, 'lng' => 25.1360, 'title' => 'Μακριά', 'story' => 'x']), ValidationException::class, '220 m off the line');
    check_throws(fn () => T2::addStop($g, $tour['id'], ['lat' => TU_LAT, 'lng' => 25.1360, 'title' => '', 'story' => 'x']), ValidationException::class);
    foreach ([['question' => 'Q', 'options' => ['a'], 'answer' => 0], ['question' => 'Q', 'options' => ['a', 'a'], 'answer' => 0],
        ['question' => 'Q', 'options' => ['a', 'b'], 'answer' => 2], ['question' => '', 'options' => ['a', 'b'], 'answer' => 0], 'x'] as $bad) {
        check_throws(fn () => T2::addStop($g, $tour['id'], ['lat' => TU_LAT, 'lng' => 25.1360, 'title' => 'Τ', 'story' => 'x', 'quiz' => $bad]), ValidationException::class);
    }
    check_same(422, tu_status(fn () => T2::update($g, $tour['id'], ['published' => true]))->status, 'no stops yet');
    $tour = tu_stops($g, $tour['id'], [25.1350, 25.1365]);
    check_throws(fn () => T2::update($g, $tour['id'], ['published' => true]), ValidationException::class, 'two stops are too few');
    $tour = tu_stops($g, $tour['id'], [25.1380]);
    check_same(['Στάση 1', 'Στάση 2', 'Στάση 1'], array_column($tour['stops'], 'title'));
    // Reorder, rename and remove.
    $ids = array_column($tour['stops'], 'id');
    check_throws(fn () => T2::reorder($g, $tour['id'], ['ids' => [$ids[0], $ids[1]]]), ValidationException::class);
    $tour = T2::reorder($g, $tour['id'], ['ids' => [$ids[2], $ids[0], $ids[1]]]);
    check_same([[$ids[2], 1], [$ids[0], 2], [$ids[1], 3]], array_map(static fn ($s) => [$s['id'], $s['position']], $tour['stops']));
    $tour = T2::updateStop($g, $tour['id'], $ids[2], ['title' => 'Λιοντάρια']);
    check_same(['Λιοντάρια', 'Ιστορία 1'], [$tour['stops'][0]['title'], $tour['stops'][0]['story']], 'the guide sees every story');
    check_same(1, $tour['stops'][2]['quiz']['answer'], 'and the right answers');

    // Drafts are the guide's own; publishing shares the route.
    check_same(404, tu_status(fn () => T2::show($other, $tour['id']))->status);
    Database::execute('UPDATE planned_routes SET shared_at = NULL WHERE id = :r', ['r' => $route['id']]);
    $tour = T2::update($g, $tour['id'], ['published' => true]);
    check_same(['published', true], [$tour['status'], $tour['web_url'] !== null]);
    check(Database::fetchValue('SELECT shared_at FROM planned_routes WHERE id = :r', ['r' => $route['id']]) !== null, 'the route is shared');
    check(in_array('tour_guide', array_column(Database::fetchAll('SELECT code FROM user_achievements WHERE user_id = :u', ['u' => $g]), 'code'), true));
    check_throws(fn () => PlannedRouteService::update($g, $route['id'], ['shared' => false]), ValidationException::class, 'a published tour keeps its route shared');
    check_same(422, tu_status(fn () => T2::deleteStop($g, $tour['id'], $ids[0]))->status, 'a published tour keeps three stops');
    check_same(true, ProfileViewService::byId($other, $g)['guide']);
    check_same(true, UserService::me($g)['profile']['guide']);
});

T::test('who sees a tour: the city list, blocks, suspended guides, reports', function () {
    [$g, $route] = tu_guide('tulist');
    $tour = T2::create($g, ['route_id' => $route['id'], 'title' => 'Λίστα']);
    tu_stops($g, $tour['id'], [25.1350, 25.1365, 25.1380]);
    $viewer = make_user('tuviewer');
    $city = (int) $route['city']['id'];
    check(!in_array($tour['id'], array_column(T2::list($viewer, ['city' => (string) $city]), 'id'), true), 'a draft is not listed');
    T2::update($g, $tour['id'], ['published' => true]);
    $listed = array_column(T2::list($viewer, ['city' => (string) $city]), null, 'id');
    check(isset($listed[$tour['id']]));
    check(!isset($listed[$tour['id']]['stops']), 'the list has no stops');
    check(!in_array($tour['id'], array_column(T2::list($viewer, ['city' => '99999']), 'id'), true), 'another city');
    check(in_array($tour['id'], array_column(T2::mine($g), 'id'), true));

    $blocked = make_user('tublocked');
    GraphService::block($g, $blocked);
    check(!in_array($tour['id'], array_column(T2::list($blocked, ['city' => (string) $city]), 'id'), true));
    check_same(404, tu_status(fn () => T2::show($blocked, $tour['id']))->status);

    // A guide's profile: ?user= lists only their published tours, in every city.
    [$g2, $route2] = tu_guide('tulist2');
    $other = T2::create($g2, ['route_id' => $route2['id'], 'title' => 'Άλλου']);
    tu_stops($g2, $other['id'], [25.1350, 25.1365, 25.1380]);
    T2::update($g2, $other['id'], ['published' => true]);
    $draft = T2::create($g, ['route_id' => PlannedRouteService::create($g, ['title' => 'Δεύτερη', 'waypoints' => [[TU_LAT, 25.1342], [TU_LAT, 25.1386]],
        'polyline' => Geo::encode([[TU_LAT, 25.1342], [TU_LAT, 25.1386]])])['id'], 'title' => 'Πρόχειρη']);
    check_same([$tour['id']], array_column(T2::list($viewer, ['user' => (string) $g, 'city' => '99999']), 'id'), 'only the guide’s published tours, any city');
    check_same([$other['id']], array_column(T2::list($viewer, ['user' => (string) $g2]), 'id'));
    check(in_array($draft['id'], array_column(T2::mine($g), 'id'), true), 'the draft stays in mine');
    check_same([], T2::list($blocked, ['user' => (string) $g]), 'blocked: none');

    // A report, then a moderator removes the tour and restores it.
    check_same('open', ReportService::create($viewer, ['target_type' => 'tour', 'target_id' => $tour['id'], 'reason' => 'spam'])['status']);
    ReportService::resolve($g, 'tour', $tour['id'], 'remove_content', null, null);
    check_same(404, tu_status(fn () => T2::show($viewer, $tour['id']))->status);
    check_same(true, T2::show($g, $tour['id'])['removed'], 'the guide still sees it, marked removed');
    ReportService::resolve($g, 'tour', $tour['id'], 'restore_content', null, null);
    check_same('Λίστα', T2::show($viewer, $tour['id'])['title']);

    UserService::setStatus($g, 'suspended');
    check_same(404, tu_status(fn () => T2::show($viewer, $tour['id']))->status);
    check(!in_array($tour['id'], array_column(T2::list($viewer, ['city' => (string) $city]), 'id'), true));
    UserService::setStatus($g, 'active');
});

T::test('walking a tour: stops open on the spot during a recorded walk, questions, completion, points, rating', function () {
    [$g, $route] = tu_guide('tuwalkguide');
    $tour = T2::create($g, ['route_id' => $route['id'], 'title' => 'Περίπατος']);
    $tour = tu_stops($g, $tour['id'], [25.1350, 25.1365, 25.1380]);
    T2::update($g, $tour['id'], ['published' => true]);
    [$s1, $s2, $s3] = array_column($tour['stops'], 'id');
    $w = make_user('tuwalker');

    $seen = T2::show($w, $tour['id']);
    check_same([false, 'Στάση 1', true], [$seen['stops'][0]['unlocked'], $seen['stops'][0]['title'], $seen['stops'][1]['has_quiz']]);
    check(!array_key_exists('story', $seen['stops'][0]) && !array_key_exists('quiz', $seen['stops'][1]), 'locked: no story, no question');
    check_same(422, tu_status(fn () => T2::answer($w, $tour['id'], $s2, ['choice' => 1]))->status, 'answer before reaching');
    check_same(422, tu_status(fn () => T2::rate($w, $tour['id'], ['stars' => 5]))->status, 'rate before finishing');

    // Only while recording, and only near the stop.
    check_same('NOT_WALKING', tu_status(fn () => T2::unlock($w, $tour['id'], $s1, ['lat' => TU_LAT, 'lng' => 25.1350]))->errorCode);
    $session = tu_recording($w);
    $other = tu_recording($g);
    check_same('NOT_WALKING', tu_status(fn () => T2::unlock($w, $tour['id'], $s1, ['lat' => TU_LAT, 'lng' => 25.1350, 'session_id' => $other]))->errorCode, 'someone else\'s walk');
    check_same('TOO_FAR', tu_status(fn () => T2::unlock($w, $tour['id'], $s1, ['lat' => TU_LAT, 'lng' => 25.1356, 'session_id' => $session]))->errorCode, '54 m away');
    $r = T2::unlock($w, $tour['id'], $s1, ['lat' => TU_LAT + 0.0002, 'lng' => 25.1351, 'session_id' => $session]);
    check_same([true, 'Ιστορία 1', false, 0], [$r['stop']['unlocked'], $r['stop']['story'], $r['completed'], $r['points']], '25 m away opens it');
    check_same(1, T2::show($w, $tour['id'])['progress']['reached']);

    // The question: once; the right answer only afterwards.
    $r = T2::unlock($w, $tour['id'], $s2, ['lat' => TU_LAT, 'lng' => 25.1365, 'session_id' => $session]);
    check_same(['Πότε χτίστηκε;', ['1500', '1628', '1900'], null, null], [$r['stop']['quiz']['question'], $r['stop']['quiz']['options'], $r['stop']['quiz']['choice'], $r['stop']['quiz']['answer']]);
    check_throws(fn () => T2::answer($w, $tour['id'], $s2, ['choice' => 3]), ValidationException::class);
    check_same(['correct' => true, 'answer' => 1, 'points' => 5], T2::answer($w, $tour['id'], $s2, ['choice' => 1]));
    check_same(409, tu_status(fn () => T2::answer($w, $tour['id'], $s2, ['choice' => 0]))->status);
    check_same([1, 1], [T2::show($w, $tour['id'])['stops'][1]['quiz']['choice'], T2::show($w, $tour['id'])['stops'][1]['quiz']['answer']]);
    check_same(404, tu_status(fn () => T2::answer($w, $tour['id'], $s1, ['choice' => 0]))->status, 'a stop without a question');

    // The last stop completes the tour: points once, the guide hears, an achievement.
    $r = T2::unlock($w, $tour['id'], $s3, ['lat' => TU_LAT, 'lng' => 25.1380, 'session_id' => $session]);
    check_same([true, 30], [$r['completed'], $r['points']]);
    $again = T2::unlock($w, $tour['id'], $s3, ['lat' => TU_LAT, 'lng' => 25.1380, 'session_id' => $session]);
    check_same([false, 0], [$again['completed'], $again['points']], 'once');
    check_same([30, 5], [
        (int) Database::fetchValue("SELECT SUM(points_delta) FROM points_ledger WHERE user_id = :u AND reason_code = 'tour_completed'", ['u' => $w]),
        (int) Database::fetchValue("SELECT SUM(points_delta) FROM points_ledger WHERE user_id = :u AND reason_code = 'tour_quiz'", ['u' => $w]),
    ]);
    check_same(1, (int) Database::fetchValue("SELECT COUNT(*) FROM notifications WHERE user_id = :u AND event_type = 'tour_completed' AND actor_user_id = :a", ['u' => $g, 'a' => $w]));
    check(in_array('first_tour', array_column(Database::fetchAll('SELECT code FROM user_achievements WHERE user_id = :u', ['u' => $w]), 'code'), true));
    $shown = T2::show($w, $tour['id']);
    check_same([3, 1], [$shown['progress']['reached'], $shown['walkers']]);
    check($shown['progress']['completed_at'] !== null);

    // Ratings after finishing; the average.
    check_throws(fn () => T2::rate($w, $tour['id'], ['stars' => 6]), ValidationException::class);
    check_same(['average' => 4.0, 'count' => 1], T2::rate($w, $tour['id'], ['stars' => 4]));
    check_same(['average' => 5.0, 'count' => 1], T2::rate($w, $tour['id'], ['stars' => 5]), 'changed, not added');

    // A changed question starts again; the guide's own unlock records nothing.
    T2::updateStop($g, $tour['id'], $s2, ['quiz' => ['question' => 'Νέα;', 'options' => ['ναι', 'όχι'], 'answer' => 0]]);
    check_same(null, T2::show($w, $tour['id'])['stops'][1]['quiz']['choice']);
    check_same(false, T2::unlock($g, $tour['id'], $s1, [])['completed']);
    check_same(0, (int) Database::fetchValue('SELECT COUNT(*) FROM tour_progress WHERE user_id = :u', ['u' => $g]));
});

T::test('links, the web page, export and deletion', function () {
    [$g, $route] = tu_guide('tulinkguide');
    $tour = T2::create($g, ['route_id' => $route['id'], 'title' => 'Με link', 'intro' => 'Εισαγωγή']);
    tu_stops($g, $tour['id'], [25.1350, 25.1365, 25.1380]);
    $friend = make_user('tulinkfriend');
    PlannedRouteService::update($g, $route['id'], ['shared' => true]);
    check_same('plan', DeepLinkService::resolve($friend, '/r/' . $route['slug'])['type'], 'a draft tour: the link is the route');
    T2::update($g, $tour['id'], ['published' => true]);
    check_same(['tour', $tour['id']], (static fn ($l) => [$l['type'], $l['id']])(DeepLinkService::resolve($friend, '/r/' . $route['slug'])));
    check_same(['tour', $tour['id']], (static fn ($l) => [$l['type'], $l['id']])(DeepLinkService::resolve($friend, 'tour:' . $tour['id'])));
    check_same(['tour', 7], DeepLinkService::referrer('referrer=tour%3A7'));

    $web = T2::publicForRoute($route['id']);
    check_same(['Με link', 'Εισαγωγή', [['position' => 1, 'title' => 'Στάση 1'], ['position' => 2, 'title' => 'Στάση 2'], ['position' => 3, 'title' => 'Στάση 3']]],
        [$web['title'], $web['intro'], $web['stops']]);
    check(!str_contains(json_encode($web, JSON_UNESCAPED_UNICODE), 'Ιστορία'), 'no stories on the web');

    // The guide's public web profile lists the published tour, linking to its page.
    $base = rtrim((string) (getenv('TEST_BASE_URL') ?: config('app.url')), '/');
    $page = http('GET', $base . '/@' . Database::fetchValue('SELECT username FROM user_profiles WHERE user_id = :u', ['u' => $g]), null, ['Accept' => 'text/html']);
    check_same(200, $page['status']);
    check(str_contains($page['body'], 'profile-tours') && str_contains($page['body'], 'Με link') && str_contains($page['body'], '/r/' . $route['slug']), 'the tour on the profile page');

    // Export: the tours written and walked.
    $session = tu_recording($friend);
    $stops = T2::show($friend, $tour['id'])['stops'];
    T2::unlock($friend, $tour['id'], $stops[0]['id'], ['lat' => $stops[0]['lat'], 'lng' => $stops[0]['lng'], 'session_id' => $session]);
    $req = ExportService::request($g);
    ExportService::build($req['id']);
    $row = Database::fetch('SELECT * FROM data_exports WHERE id = :id', ['id' => $req['id']]);
    $json = json_decode((string) file_get_contents(CITYROVA_ROOT . '/storage/exports/' . $row['file_key'] . '.json'), true);
    check_same(['Με link'], array_column($json['tours']['written'], 'title'));
    check_same(3, count($json['tours']['written'][0]['stops']));
    ExportService::purge($g);
    $req = ExportService::request($friend);
    ExportService::build($req['id']);
    $row = Database::fetch('SELECT * FROM data_exports WHERE id = :id', ['id' => $req['id']]);
    $json = json_decode((string) file_get_contents(CITYROVA_ROOT . '/storage/exports/' . $row['file_key'] . '.json'), true);
    check_same([['Με link', 1]], array_map(static fn ($p) => [$p['tour'], $p['stops_reached']], $json['tours']['walked']));
    ExportService::purge($friend);
    Database::execute("DELETE FROM jobs WHERE job = 'mail.send' AND (payload_json LIKE :p OR payload_json LIKE :q)", ['p' => '%' . user_email($g) . '%', 'q' => '%' . user_email($friend) . '%']);

    // Deleting the walker's account removes their progress; the guide's removes the tour.
    AccountDeletionService::purgeContent($friend);
    check_same(0, (int) Database::fetchValue('SELECT COUNT(*) FROM tour_stop_unlocks WHERE user_id = :u', ['u' => $friend]));
    AccountDeletionService::purgeContent($g);
    check_same(0, (int) Database::fetchValue('SELECT COUNT(*) FROM tours WHERE user_id = :u', ['u' => $g]));
});

T::test('QR codes: a printable sheet for a published tour, and a stop’s code says where you are', function () {
    [$g, $route] = tu_guide('tuqrguide');
    $tour = T2::create($g, ['route_id' => $route['id'], 'title' => 'Με QR', 'intro' => 'Εισαγωγή']);
    tu_stops($g, $tour['id'], [25.1350, 25.1365, 25.1380]);
    PlannedRouteService::update($g, $route['id'], ['shared' => true]);
    $base = rtrim((string) (getenv('TEST_BASE_URL') ?: config('app.url')), '/');
    $page = $base . '/r/' . $route['slug'];
    check_same(404, http('GET', $page . '/qr', null, ['Accept' => 'text/html'])['status'], 'a draft tour has no QR sheet');

    T2::update($g, $tour['id'], ['published' => true]);
    $sheet = http('GET', $page . '/qr', null, ['Accept' => 'text/html']);
    check_same(200, $sheet['status']);
    check_same(4, substr_count($sheet['body'], '<article class="qr-card'), 'the start and three stops');
    check_same(4, substr_count($sheet['body'], '<div class="qr-card__code"><svg'), 'a code on each card');
    check(str_contains($sheet['body'], 'noindex') && str_contains(strtolower(json_encode($sheet['headers'])), 'noindex'), 'not indexed');
    check(!str_contains($sheet['body'], 'Ιστορία'), 'no stories on the sheet');
    check(!str_contains($sheet['body'], 'analytics.js'), 'no analytics on the sheet');

    $at2 = http('GET', $page . '?stop=2', null, ['Accept' => 'text/html']);
    check_same(200, $at2['status']);
    check(str_contains($at2['body'], 'class="tour-here"') && str_contains($at2['body'], 'aria-current="location"'), 'stop 2 is marked');
    foreach (['?stop=9', '?stop=abc', '?stop=0', ''] as $q) {
        check(!str_contains(http('GET', $page . $q, null, ['Accept' => 'text/html'])['body'], 'class="tour-here"'), 'no notice for ' . ($q ?: 'the plain page'));
    }
    check_same(404, http('GET', $base . '/r/nosuchslug123/qr', null, ['Accept' => 'text/html'])['status']);
    T2::update($g, $tour['id'], ['published' => false]);
    check_same(404, http('GET', $page . '/qr', null, ['Accept' => 'text/html'])['status'], 'unpublished again: gone');
});

Config::set('push.driver', $tuPush);
cleanup_test_users();
