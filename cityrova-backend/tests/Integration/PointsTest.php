<?php

declare(strict_types=1);

/*
 * Phase 9 step 9 against the development database, calling the services directly: the points
 * ledger (walks, co-walks, group walks, challenges; once per event; daily caps; append-only),
 * achievements (unlock once with a notice, never taken back, progress, backfill), who sees them on
 * a profile, Achievement posts, export and account deletion.
 */

use Cityrova\Core\Config;
use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Modules\Account\AccountDeletionService;
use Cityrova\Modules\Challenge\ChallengeService;
use Cityrova\Modules\Event\EventService;
use Cityrova\Modules\Notification\NotificationService;
use Cityrova\Modules\Points\AchievementService;
use Cityrova\Modules\Points\PointsService;
use Cityrova\Modules\Post\PostService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Social\ProfileViewService;
use Cityrova\Modules\User\UserService;
use Cityrova\Modules\Walk\CompanionService;
use Cityrova\Modules\Walk\WalkProcessor;
use Cityrova\Modules\Walk\WalkSessionService;

require_once dirname(__DIR__) . '/Support/fixtures.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: integration tests run only with APP_ENV=development)\n";
    return;
}

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();
$pushLog = CITYROVA_ROOT . '/storage/push/push.log';
$pushDriver = config('push.driver');
Config::set('push.driver', 'log');

/** A finished walk written straight into the table (no GPS points): $startsAgo seconds ago, 40 minutes long. */
function pa_walk(int $userId, int $metres, int $startsAgo = 7200, string $validation = 'valid', string $status = 'completed'): int
{
    $start = gmdate('Y-m-d H:i:s', time() - $startsAgo);
    $end = gmdate('Y-m-d H:i:s', time() - $startsAgo + 2400);
    return Database::insert(
        "INSERT INTO walking_sessions (user_id, client_session_id, status, finish_reason, started_at, finished_at, last_activity_at,
            active_duration_seconds, distance_meters, visibility, validation_status, created_at, updated_at)
         VALUES (:u, :c, :st, 'user', :s, :e, :e2, 2400, :d, 'private', :v, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        ['u' => $userId, 'c' => 'e2e-pa-' . bin2hex(random_bytes(6)), 'st' => $status, 's' => $start, 'e' => $end, 'e2' => $end, 'd' => $metres, 'v' => $validation]
    );
}

/** @return list<array{reason_code:string,points_delta:int}> */
function pa_ledger(int $userId, ?string $reason = null): array
{
    $sql = 'SELECT reason_code, points_delta, source_type, source_id FROM points_ledger WHERE user_id = :u';
    $params = ['u' => $userId];
    if ($reason !== null) {
        $sql .= ' AND reason_code = :r';
        $params['r'] = $reason;
    }
    return array_map(static fn ($r) => ['reason_code' => $r['reason_code'], 'points_delta' => (int) $r['points_delta']] + $r,
        Database::fetchAll($sql . ' ORDER BY id', $params));
}

function pa_sum(int $userId, ?string $reason = null): int
{
    return (int) array_sum(array_column(pa_ledger($userId, $reason), 'points_delta'));
}

function pa_buddies(int $a, int $b): void
{
    GraphService::follow($a, $b);
    GraphService::follow($b, $a);
}

/** Unlocked codes, without the hour-of-day ones (these walks start at whatever hour the test runs). */
function pa_codes(int $userId): array
{
    return pa_untimed(array_column(Database::fetchAll('SELECT code FROM user_achievements WHERE user_id = :u ORDER BY code', ['u' => $userId]), 'code'));
}

function pa_untimed(array $codes): array
{
    return array_values(array_diff($codes, ['early_bird', 'night_owl', 'new_year']));
}

T::test('points: walk points, once per walk, daily cap written as 0, too short earns nothing, history', function () {
    check_same([10, 10, 12, 14, 40], [PointsService::walkPoints(0), PointsService::walkPoints(999), PointsService::walkPoints(1000), PointsService::walkPoints(2999), PointsService::walkPoints(25000)]);
    $u = make_user('pawalk');

    // A real recorded walk through the GPS worker earns its points.
    $t0 = (float) (time() - 3000);
    [$s] = WalkSessionService::start($u, ['client_session_id' => 'e2e-pa-' . bin2hex(random_bytes(6)), 'started_at' => gmdate('Y-m-d\TH:i:s', (int) $t0 - 2) . '.000Z']);
    $points = [];
    foreach (range(0, 520) as $i) {
        $points[] = ['client_point_id' => 'p' . $i, 'lat' => 35.3387, 'lng' => 25.1342 + $i * 5 / (111195.08 * cos(deg2rad(35.3387))),
            'recorded_at' => gmdate('Y-m-d\TH:i:s', (int) $t0 + 4 * $i) . '.000Z', 'accuracy' => 5, 'sequence_number' => $i];
    }
    foreach (array_chunk($points, 400) as $chunk) {
        WalkSessionService::addPoints($u, $s['id'], ['points' => $chunk]);
    }
    WalkSessionService::finish($u, $s['id'], ['point_count' => count($points), 'finished_at' => gmdate('Y-m-d\TH:i:s', (int) $t0 + 4 * 520 + 1) . '.000Z']);
    WalkProcessor::process($s['id']);
    $walk = WalkSessionService::find($s['id']);
    check_same('valid', $walk['validation_status']);
    check_same([['walk_completed', PointsService::walkPoints((int) $walk['distance_meters'])]],
        array_map(static fn ($r) => [$r['reason_code'], $r['points_delta']], pa_ledger($u)), 'the processed walk');
    check_same(14, pa_sum($u), '2.6 km: 10 + 2 x 2');
    PointsService::walkProcessed($s['id']);
    WalkProcessor::remaskUser($u);
    check_same(1, count(pa_ledger($u)), 'processing again or re-masking does not pay twice');

    // The daily cap of 80: 14 + 40 + 26, then a row of 0.
    PointsService::walkProcessed(pa_walk($u, 25000));
    PointsService::walkProcessed(pa_walk($u, 25000));
    $capped = pa_walk($u, 25000);
    PointsService::walkProcessed($capped);
    check_same([14, 40, 26, 0], array_column(pa_ledger($u), 'points_delta'));
    PointsService::walkProcessed($capped);
    check_same(4, count(pa_ledger($u)), 'a capped walk is written once too');

    // Too short or suspicious walks, and walks still processing, earn nothing.
    PointsService::walkProcessed(pa_walk($u, 80, 7200, 'too_short'));
    PointsService::walkProcessed(pa_walk($u, 9000, 7200, 'suspicious'));
    PointsService::walkProcessed(pa_walk($u, 3000, 7200, 'pending', 'processing'));
    check_same(4, count(pa_ledger($u)));

    $sum = PointsService::summary($u, null, 2);
    check_same([80, 80], [$sum['total'], $sum['today']]);
    check_same([0, 26], array_column($sum['items'], 'points'), 'newest first');
    check_same('walk_completed', $sum['items'][0]['reason']);
    check_same(['walk_session', $capped], [$sum['items'][0]['source_type'], $sum['items'][0]['source_id']]);
    $more = PointsService::summary($u, $sum['next_cursor'], 2);
    check_same([40, 14], array_column($more['items'], 'points'));
    check_same(null, $more['next_cursor']);
    // The ledger is append-only: the service has no way to change or remove a single row.
    check_same([], array_values(array_filter(get_class_methods(PointsService::class), static fn ($m) => preg_match('/^(update|remove|delete|revoke|undo|change)/i', $m))));
});

T::test('points: a co-walk pays the walker and each buddy once per walk, whenever the tag is confirmed', function () {
    $a = make_user('pacoa');
    $b = make_user('pacob');
    $c = make_user('pacoc');
    pa_buddies($a, $b);
    pa_buddies($a, $c);
    $s = pa_walk($a, 3000);
    CompanionService::tag($a, $s, ['user_ids' => [$b, $c]]);
    CompanionService::respond($b, $s, ['decision' => 'accept']);
    check_same([10, 10], [pa_sum($a, 'co_walk'), pa_sum($b, 'co_walk')]);
    CompanionService::respond($c, $s, ['decision' => 'accept']);
    check_same([10, 10], [pa_sum($a, 'co_walk'), pa_sum($c, 'co_walk')], 'the walker is paid once per walk');
    CompanionService::respond($b, $s, ['decision' => 'decline']);
    CompanionService::respond($b, $s, ['decision' => 'accept']);
    check_same(1, count(pa_ledger($b, 'co_walk')), 'declining and accepting again does not pay twice');

    // Confirmed while the walk is still processing: paid when the worker finishes it.
    $p = pa_walk($a, 3000, 3600, 'pending', 'processing');
    CompanionService::tag($a, $p, ['user_ids' => [$b]]);
    CompanionService::respond($b, $p, ['decision' => 'accept']);
    check_same(1, count(pa_ledger($b, 'co_walk')), 'nothing before processing');
    Database::execute("UPDATE walking_sessions SET status = 'completed', validation_status = 'valid' WHERE id = :id", ['id' => $p]);
    PointsService::walkProcessed($p);
    check_same([20, 20], [pa_sum($a, 'co_walk'), pa_sum($b, 'co_walk')]);

    // Daily cap 20: a third co-walk today is written with 0.
    $q = pa_walk($a, 3000, 1800);
    CompanionService::tag($a, $q, ['user_ids' => [$b]]);
    CompanionService::respond($b, $q, ['decision' => 'accept']);
    check_same([0, 0], [pa_ledger($a, 'co_walk')[2]['points_delta'], pa_ledger($b, 'co_walk')[2]['points_delta']]);
});

T::test('points: a group walk pays only people who walked during it; the organizer bonus once', function () {
    $org = make_user('pagorg');
    $p1 = make_user('pagp1');
    $p2 = make_user('pagp2');
    $p3 = make_user('pagp3');
    $ev = EventService::create($org, [
        'title' => 'E2E Πόντοι', 'city_id' => 1, 'visibility' => 'public',
        'meeting_point_label' => 'Λιοντάρια', 'meeting_lat' => 35.339, 'meeting_lng' => 25.1335,
        'starts_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 2 * 86400), 'expected_duration_minutes' => 60, 'pace' => 'moderate',
        'public_place_confirmed' => true,
    ]);
    foreach ([$p1, $p2, $p3] as $p) {
        EventService::join($p, $ev['id'], ['safety_ack' => true]);
    }
    EventService::leave($p3, $ev['id']);
    // It ran from 2 hours ago to 1 hour ago.
    Database::execute(
        'UPDATE walk_events SET starts_at = UTC_TIMESTAMP() - INTERVAL 120 MINUTE, ends_at = UTC_TIMESTAMP() - INTERVAL 60 MINUTE WHERE id = :id',
        ['id' => $ev['id']]
    );
    pa_walk($p1, 4000, 6900);              // during it
    pa_walk($org, 4000, 2 * 86400);        // two days earlier: does not count
    pa_walk($p3, 4000, 6900);              // left the walk: does not count
    EventService::housekeeping();
    check_same('completed', EventService::find($ev['id'])['status']);
    check_same([20, 0, 0, 15, 0], [pa_sum($p1, 'group_walk'), pa_sum($p2, 'group_walk'), pa_sum($org, 'group_walk'), pa_sum($org, 'group_walk_host'), pa_sum($p3, 'group_walk')]);
    check_same(['walk_event', $ev['id']], [pa_ledger($p1, 'group_walk')[0]['source_type'], (int) pa_ledger($p1, 'group_walk')[0]['source_id']]);

    // p2's walk is processed after the walk ended: paid then; the organizer's bonus is not paid again.
    PointsService::walkProcessed(pa_walk($p2, 3000, 6600));
    check_same([20, 15], [pa_sum($p2, 'group_walk'), pa_sum($org, 'group_walk_host')]);
    check_same(1, count(pa_ledger($org, 'group_walk_host')));
    PointsService::groupWalkCompleted($ev['id']);
    check_same(1, count(pa_ledger($p1, 'group_walk')), 'running completion again does not pay twice');

    // The organizer's own walk during it pays group_walk, not another bonus.
    PointsService::walkProcessed(pa_walk($org, 3000, 7000));
    check_same([20, 15], [pa_sum($org, 'group_walk'), pa_sum($org, 'group_walk_host')]);
});

T::test('points: a completed challenge pays once, even when it is reached again', function () {
    $u = make_user('pach');
    $c = ChallengeService::create($u, [
        'kind' => 'buddies', 'title' => 'E2E 2 km', 'metric' => 'distance', 'goal_value' => 2000,
        'starts_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 86400), 'ends_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 7 * 86400),
    ]);
    $w = pa_walk($u, 2500, 3600);
    ChallengeService::recomputeForUser($u);
    check_same(25, pa_sum($u, 'challenge_completed'));
    check_same(['challenge', $c['id']], [pa_ledger($u, 'challenge_completed')[0]['source_type'], (int) pa_ledger($u, 'challenge_completed')[0]['source_id']]);
    WalkSessionService::delete($u, $w);
    check_same(null, Database::fetchValue('SELECT completed_at FROM challenge_participants WHERE challenge_id = :c AND user_id = :u', ['c' => $c['id'], 'u' => $u]));
    pa_walk($u, 2600, 3000);
    ChallengeService::recomputeForUser($u);
    check_same(1, count(pa_ledger($u, 'challenge_completed')), 'reached again: no second payment');
    check(in_array('first_challenge', pa_codes($u), true));
});

T::test('achievements: unlock once with a notice and push in the reader\'s language, progress, never taken back', function () use ($pushLog) {
    $u = make_user('paach');
    Database::execute("UPDATE users SET locale = 'en' WHERE id = :id", ['id' => $u]);
    NotificationService::registerDevice($u, ['token' => 'e2e-token-' . $u . '-' . bin2hex(random_bytes(12)), 'platform' => 'android']);
    $first = pa_walk($u, 1200, 30 * 86400);
    PointsService::walkProcessed($first);
    check_same(['first_walk'], pa_codes($u));
    $note = Database::fetch("SELECT * FROM notifications WHERE user_id = :u AND event_type = 'achievement_unlocked'", ['u' => $u]);
    check_same(['achievement' => 'first_walk'], json_decode($note['payload_json'], true));
    clearstatcache();
    $offset = is_file($pushLog) ? (int) filesize($pushLog) : 0;
    NotificationService::deliverPush([(int) $note['id']]);
    clearstatcache();
    $lines = array_values(array_map(static fn ($l) => json_decode($l, true), array_filter(explode("\n", substr((string) file_get_contents($pushLog), $offset)))));
    check_same(1, count($lines));
    check_same('New achievement: "First walk"!', $lines[0]['notification']['body']);
    check_same(['achievement_unlocked', 'first_walk'], [$lines[0]['data']['type'], $lines[0]['data']['achievement']]);

    // Ten walks on ten days in a row, 1.1 km each: 11 walks with the first, 12.2 km, a 10-day streak.
    for ($d = 10; $d >= 1; $d--) {
        pa_walk($u, 1100, $d * 86400);
    }
    check_same(['walks_10', 'km_10', 'streak_3', 'streak_7'], pa_untimed(AchievementService::check($u)), 'in catalogue order');
    check_same(['first_walk', 'km_10', 'streak_3', 'streak_7', 'walks_10'], pa_codes($u));
    check_same([], AchievementService::check($u), 'once');
    check_same(5, count(pa_untimed(array_map(
        static fn ($r) => json_decode($r['payload_json'], true)['achievement'],
        Database::fetchAll("SELECT payload_json FROM notifications WHERE user_id = :u AND event_type = 'achievement_unlocked'", ['u' => $u])
    ))));

    $list = AchievementService::list($u);
    check_same(array_keys(AchievementService::CATALOG), array_column($list['items'], 'code'));
    $by = array_column($list['items'], null, 'code');
    check_same([10000, 10000], [$by['km_10']['goal'], $by['km_10']['progress']]);
    check_same([50000, 12200, null], [$by['km_50']['goal'], $by['km_50']['progress'], $by['km_50']['unlocked_at']]);
    check_same([7, 7], [$by['streak_7']['progress'], $by['streak_7']['goal']]);
    check($by['first_walk']['unlocked_at'] !== null);
    check_same(false, $list['show_on_profile']);

    // Deleting every walk takes nothing back.
    foreach (Database::fetchAll('SELECT id FROM walking_sessions WHERE user_id = :u', ['u' => $u]) as $w) {
        WalkSessionService::delete($u, (int) $w['id']);
    }
    $by = array_column(AchievementService::list($u)['items'], null, 'code');
    check_same(['first_walk', 'km_10', 'streak_3', 'streak_7', 'walks_10'], pa_codes($u));
    check_same([10, 10, 0], [$by['walks_10']['progress'], $by['walks_10']['goal'], $by['walks_50']['progress']]);

    // Walks from before achievements existed count when the list is opened, without a notice.
    $v = make_user('paold');
    pa_walk($v, 1500);
    AchievementService::list($v);
    check_same(['first_walk'], pa_codes($v));
    check_same(0, (int) Database::fetchValue("SELECT COUNT(*) FROM notifications WHERE user_id = :u AND event_type = 'achievement_unlocked'", ['u' => $v]));
});

T::test('achievements on a profile: the owner always; others only when shown and allowed; points never', function () {
    $o = make_user('paown');
    $x = make_user('pastr');
    PointsService::walkProcessed(pa_walk($o, 1500));
    check_same([['first_walk']], [pa_untimed(array_column(ProfileViewService::byId($o, $o)['achievements'], 'code'))]);
    check_same(null, ProfileViewService::byId($x, $o)['achievements'], 'hidden by default');
    UserService::updatePrivacy($o, ['show_achievements' => true]);
    check_same(true, UserService::me($o)['privacy']['show_achievements']);
    check_same(['first_walk'], pa_untimed(array_column(ProfileViewService::byId($x, $o)['achievements'], 'code')));
    check(!str_contains(json_encode(ProfileViewService::byId($x, $o)), 'points'), 'no points on a profile');

    // A private profile shows them only to approved followers.
    Database::execute("UPDATE user_profiles SET profile_visibility = 'private' WHERE user_id = :u", ['u' => $o]);
    check_same(null, ProfileViewService::byId($x, $o)['achievements']);
    GraphService::follow($x, $o);
    GraphService::acceptRequest($o, $x);
    check_same(['first_walk'], pa_untimed(array_column(ProfileViewService::byId($x, $o)['achievements'], 'code')));
    UserService::updatePrivacy($o, ['show_achievements' => false]);
    check_same(null, ProfileViewService::byId($x, $o)['achievements']);
});

T::test('achievement posts: share once while the post exists, visibility, shape, locked or unknown 404', function () {
    $o = make_user('papost');
    $x = make_user('paview');
    PointsService::walkProcessed(pa_walk($o, 1500));
    $post = AchievementService::share($o, 'first_walk', ['visibility' => 'public', 'text' => '  Πρώτη!  ']);
    check_same(['achievement', 'first_walk', 'Πρώτη!', 'public'], [$post['type'], $post['achievement'], $post['text'], $post['visibility']]);
    check_same('first_walk', PostService::show($x, $post['id'])['achievement'], 'others see the public post');
    $e = check_throws(fn () => AchievementService::share($o, 'first_walk', []), HttpException::class);
    check_same([409, 'ALREADY_SHARED'], [$e->status, $e->errorCode]);
    check_same(404, check_throws(fn () => AchievementService::share($o, 'km_100', []), HttpException::class)->status, 'not unlocked');
    check_same(404, check_throws(fn () => AchievementService::share($o, 'nope', []), HttpException::class)->status, 'unknown');
    check_same(404, check_throws(fn () => AchievementService::share($x, 'first_walk', []), HttpException::class)->status, 'someone else\'s');
    check_throws(fn () => AchievementService::share($o, 'first_walk', ['visibility' => 'club']), HttpException::class);
    check_same($post['id'], array_column(AchievementService::list($o)['items'], null, 'code')['first_walk']['post_id']);

    PostService::delete($o, $post['id']);
    check_same(null, array_column(AchievementService::list($o)['items'], null, 'code')['first_walk']['post_id']);
    check_throws(fn () => AchievementService::share($o, 'first_walk', ['visibility' => 'everyone']), ValidationException::class);
    $again = AchievementService::share($o, 'first_walk', []);
    check_same('followers', $again['visibility'], 'the person\'s default visibility');
    check_same(null, $again['text']);
    check_throws(fn () => PostService::show($x, $again['id']), HttpException::class, 'a followers post is hidden from a stranger');
});

T::test('points and achievements: export, and erased with the account', function () {
    $u = make_user('padel');
    PointsService::walkProcessed(pa_walk($u, 2000));
    check_same([['reason' => 'walk_completed', 'points' => 14]], array_map(static fn ($r) => ['reason' => $r['reason'], 'points' => $r['points']], PointsService::export($u)));
    check_same(['first_walk'], pa_untimed(array_column(AchievementService::export($u), 'code')));
    check(str_contains((string) file_get_contents(CITYROVA_ROOT . '/src/Modules/Export/ExportService.php'), "'points' => \\Cityrova\\Modules\\Points\\PointsService::export"));
    AccountDeletionService::purgeContent($u);
    check_same([0, 0], [
        (int) Database::fetchValue('SELECT COUNT(*) FROM points_ledger WHERE user_id = :u', ['u' => $u]),
        (int) Database::fetchValue('SELECT COUNT(*) FROM user_achievements WHERE user_id = :u', ['u' => $u]),
    ]);
    // A suspended or deleted account earns nothing.
    $s = make_user('pasus');
    Database::execute("UPDATE users SET status = 'suspended' WHERE id = :id", ['id' => $s]);
    PointsService::walkProcessed(pa_walk($s, 2000));
    check_same(0, count(pa_ledger($s)));
});

Config::set('push.driver', $pushDriver);
cleanup_test_users();
