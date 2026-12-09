<?php

declare(strict_types=1);

/*
 * Stage B: "Show where I am" outside a walk. Sharing with friends for a while, the meet-up inside a
 * walk invite (ending when the two meet), the position the phone sends, and every way a share ends.
 */

use Cityrova\Core\Config;
use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Modules\Account\AccountDeletionService;
use Cityrova\Modules\Export\ExportService;
use Cityrova\Modules\Ping\PingService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Walk\LocationShareService as LS;
use Cityrova\Modules\Walk\PrivacyZoneService;
use Cityrova\Modules\Walk\WalkSessionService;
use Cityrova\Workers\Worker;

require_once dirname(__DIR__) . '/Support/fixtures.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: integration tests run only with APP_ENV=development)\n";
    return;
}

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();
$lsPushDriver = config('push.driver');
Config::set('push.driver', 'log');

const LS_LAT = 35.3387;
const LS_LNG = 25.1342;

function ls_east(float $meters): float
{
    return LS_LNG + $meters / (111195.08 * cos(deg2rad(LS_LAT)));
}

function ls_buddies(int $a, int $b): void
{
    GraphService::follow($a, $b);
    GraphService::follow($b, $a);
}

function ls_notes(int $userId, string $type): int
{
    return (int) Database::fetchValue('SELECT COUNT(*) FROM notifications WHERE user_id = :u AND event_type = :t', ['u' => $userId, 't' => $type]);
}

function ls_open(int $ownerId): int
{
    return (int) Database::fetchValue('SELECT COUNT(*) FROM location_shares WHERE owner_user_id = :o AND ended_at IS NULL', ['o' => $ownerId]);
}

function ls_stored(int $userId): bool
{
    return (bool) Database::fetchValue('SELECT 1 FROM user_positions WHERE user_id = :u', ['u' => $userId]);
}

function ls_status(callable $fn): HttpException
{
    try {
        $fn();
    } catch (HttpException $e) {
        return $e;
    }
    throw new RuntimeException('expected an HttpException');
}

T::test('location shares with friends: buddies only, a time limit, rounded, nothing stored unless sharing', function () {
    $me = make_user('lsme');
    $friend = make_user('lsfriend');
    $fan = make_user('lsfan');
    $stranger = make_user('lsstranger');
    ls_buddies($me, $friend);
    GraphService::follow($fan, $me);

    $mine = LS::mine($me);
    check_same([false, null, []], [$mine['sharing'], $mine['friends'], $mine['pings']], 'off by default');
    $off = LS::report($me, ['lat' => LS_LAT, 'lng' => LS_LNG, 'accuracy' => 8]);
    check_same(false, $off['sharing'], 'the phone is told to stop');
    check_same(false, ls_stored($me), 'a position is not kept while sharing with nobody');

    check_throws(fn () => LS::shareWithFriends($me, ['viewer_ids' => [$fan], 'minutes' => 60]), ValidationException::class, 'a follower is not a buddy');
    check_throws(fn () => LS::shareWithFriends($me, ['viewer_ids' => [$stranger], 'minutes' => 60]), ValidationException::class);
    check_throws(fn () => LS::shareWithFriends($me, ['viewer_ids' => [$me], 'minutes' => 60]), ValidationException::class, 'not yourself');
    check_throws(fn () => LS::shareWithFriends($me, ['viewer_ids' => range(1, 11), 'minutes' => 60]), ValidationException::class, 'at most 10');
    foreach ([5, 721, '60', 1.5] as $bad) {
        check_throws(fn () => LS::shareWithFriends($me, ['viewer_ids' => [$friend], 'minutes' => $bad]), ValidationException::class, 'minutes ' . var_export($bad, true));
    }

    $out = LS::shareWithFriends($me, ['viewer_ids' => [$friend, (string) $friend], 'minutes' => 60]);
    check_same([true, [$friend]], [$out['sharing'], array_map(static fn ($v) => $v['user']['id'], $out['friends']['viewers'])]);
    $left = strtotime($out['friends']['expires_at']) - time();
    check($left > 3500 && $left <= 3600, 'for an hour');
    check_same(1, ls_notes($friend, 'location_shared'), 'the friend is told');
    LS::shareWithFriends($me, ['viewer_ids' => [$friend], 'minutes' => 180]);
    check_same(1, ls_notes($friend, 'location_shared'), 'no second notice when only the time changes');
    check_same(1, ls_open($me), 'still one share');

    $waiting = LS::index($friend);
    check_same([1, $me, 'waiting', null], [count($waiting), $waiting[0]['user']['id'], $waiting[0]['state'], $waiting[0]['position']], 'nothing sent yet');
    $sent = LS::report($me, ['lat' => LS_LAT, 'lng' => ls_east(123), 'accuracy' => 8]);
    check_same([true, 10000], [$sent['sharing'], $sent['upload_every_ms']]);
    $seen = LS::index($friend)[0];
    check_same(['live', round(LS_LAT, 4), round(ls_east(123), 4)], [$seen['state'], $seen['position']['lat'], $seen['position']['lng']], 'rounded to 4 decimals');
    $json = json_encode($seen);
    foreach (['accuracy', 'zone', 'polyline'] as $needle) {
        check(!str_contains($json, $needle), "no {$needle}");
    }
    foreach ([$fan, $stranger] as $other) {
        check_same([], LS::index($other), 'nobody else sees it');
    }

    // An inaccurate fix is not shown; inside a privacy zone nothing is.
    LS::report($me, ['lat' => LS_LAT, 'lng' => ls_east(500), 'accuracy' => 300]);
    check_same('waiting', LS::index($friend)[0]['state'], 'a 300 m fix is not shown');
    LS::report($me, ['lat' => LS_LAT, 'lng' => ls_east(123), 'accuracy' => 8]);
    $zone = PrivacyZoneService::create($me, ['zone_type' => 'home', 'center' => ['lat' => LS_LAT, 'lng' => ls_east(123)], 'radius_meters' => 150]);
    check_same(['hidden', null], [LS::index($friend)[0]['state'], LS::index($friend)[0]['position']], 'hidden inside a zone');
    PrivacyZoneService::delete($me, (int) $zone['id']);
    Database::execute('UPDATE user_positions SET recorded_at = UTC_TIMESTAMP() - INTERVAL 5 MINUTE WHERE user_id = :u', ['u' => $me]);
    check_same('stale', LS::index($friend)[0]['state'], 'an old fix is "last seen"');

    check_throws(fn () => LS::report($me, ['lat' => 91, 'lng' => 0]), ValidationException::class);
    check_throws(fn () => LS::report($me, ['lat' => 'x', 'lng' => 0]), ValidationException::class);

    // The viewer hides it; the owner's position goes once nobody is left.
    LS::dismiss($friend, $me);
    check_same([], LS::index($friend), 'hidden by the viewer');
    check_same([false, false], [LS::mine($me)['sharing'], ls_stored($me)], 'and the position is forgotten');

    // The time runs out.
    LS::shareWithFriends($me, ['viewer_ids' => [$friend], 'minutes' => 15]);
    LS::report($me, ['lat' => LS_LAT, 'lng' => LS_LNG, 'accuracy' => 8]);
    Database::execute('UPDATE location_shares SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE owner_user_id = :o', ['o' => $me]);
    check_same([], LS::index($friend), 'over when the time is up');
    check_same(false, LS::report($me, ['lat' => LS_LAT, 'lng' => LS_LNG])['sharing'], 'the phone stops');
    Worker::housekeeping();
    check_same(['expired', false], [
        Database::fetchValue('SELECT ended_reason FROM location_shares WHERE owner_user_id = :o ORDER BY id DESC LIMIT 1', ['o' => $me]),
        ls_stored($me),
    ], 'housekeeping closes it and forgets the position');

    // [] stops sharing with friends; DELETE stops everything.
    LS::shareWithFriends($me, ['viewer_ids' => [$friend], 'minutes' => 60]);
    check_same(false, LS::shareWithFriends($me, ['viewer_ids' => []])['sharing'], 'an empty list stops it');
    LS::shareWithFriends($me, ['viewer_ids' => [$friend], 'minutes' => 60]);
    check_same(false, LS::stopAll($me)['sharing'], 'stop all');
});

T::test('location shares: a recorded walk keeps the position fresh; blocks and unfollows end them', function () {
    $me = make_user('lswalk');
    $friend = make_user('lswfriend');
    ls_buddies($me, $friend);
    LS::shareWithFriends($me, ['viewer_ids' => [$friend], 'minutes' => 60]);
    LS::report($me, ['lat' => LS_LAT, 'lng' => LS_LNG, 'accuracy' => 8]);
    Database::execute('UPDATE user_positions SET recorded_at = UTC_TIMESTAMP() - INTERVAL 10 MINUTE WHERE user_id = :u', ['u' => $me]);

    [$s] = WalkSessionService::start($me, ['client_session_id' => 'e2e-ls-' . bin2hex(random_bytes(6)), 'started_at' => gmdate('Y-m-d\TH:i:s', time() - 60) . '.000Z']);
    WalkSessionService::addPoints($me, $s['id'], ['points' => [[
        'client_point_id' => 'p0', 'lat' => LS_LAT, 'lng' => ls_east(250),
        'recorded_at' => gmdate('Y-m-d\TH:i:s', time() - 5) . '.000Z', 'accuracy' => 6, 'sequence_number' => 0,
    ]]]);
    $seen = LS::index($friend)[0];
    check_same(['live', round(ls_east(250), 4), true], [$seen['state'], $seen['position']['lng'], $seen['walking']], 'the walk\'s newer point is used');
    WalkSessionService::cancel($me, $s['id']);

    GraphService::unfollow($friend, $me);
    check_same([], LS::index($friend), 'no longer buddies: nothing shown');
    GraphService::follow($friend, $me);
    check_same(1, count(LS::index($friend)), 'buddies again, the share is still on');
    GraphService::block($friend, $me);
    check_same([0, false], [ls_open($me), ls_stored($me)], 'a block ends it and forgets the position');
});

T::test('meet-up in a walk invite: the two see each other until they are within 40 m', function () {
    $host = make_user('lsmhost');
    $friend = make_user('lsmfriend');
    $other = make_user('lsmother');
    ls_buddies($host, $friend);
    ls_buddies($host, $other);
    $invite = PingService::create($host, ['message' => 'Στο λιμάνι;', 'invitee_user_id' => $friend]);
    $pid = (int) $invite['id'];

    $view = LS::meet($friend, $pid);
    check_same([true, true, false, []], [$view['open'], $view['can_share'], $view['sharing'], $view['people']], 'nobody shares yet');
    $e = ls_status(fn () => LS::meet($other, $pid));
    check(in_array($e->status, [403, 404], true), 'a buddy outside the invite cannot see it');

    $view = LS::startMeet($host, $pid);
    check_same(true, $view['sharing'], 'the host shares');
    $left = strtotime($view['expires_at']) - time();
    check($left > 3500 && $left <= 3600, 'for an hour');
    check_same(1, ls_notes($friend, 'location_shared'), 'the friend is told');
    check_same([], LS::index($friend), 'a meet-up is not a friends share');
    LS::report($host, ['lat' => LS_LAT, 'lng' => LS_LNG, 'accuracy' => 8]);
    $seen = LS::meet($friend, $pid);
    check_same([1, $host, 'live'], [count($seen['people']), $seen['people'][0]['user']['id'], $seen['people'][0]['state']], 'the friend sees the host');
    check_same([], LS::meet($host, $pid)['people'], 'the host sees nobody until the friend shares');
    check_same($pid, LS::mine($host)['pings'][0]['ping_id']);

    LS::startMeet($friend, $pid);
    LS::report($friend, ['lat' => LS_LAT, 'lng' => ls_east(300), 'accuracy' => 8]);
    check_same(1, count(LS::meet($host, $pid)['people']), 'now both ways');
    $far = LS::report($host, ['lat' => LS_LAT, 'lng' => ls_east(100), 'accuracy' => 8]);
    check_same([], $far['met_with'], '200 m apart: not met');
    $near = LS::report($friend, ['lat' => LS_LAT, 'lng' => ls_east(120), 'accuracy' => 8]);
    check_same([$host], array_column($near['met_with'], 'id'), '20 m apart: met');
    check_same([0, 0], [ls_open($host), ls_open($friend)], 'both meet-up shares end');
    check_same([false, false], [ls_stored($host), ls_stored($friend)], 'positions forgotten');
    $after = LS::meet($host, $pid);
    check_same([false, [$friend]], [$after['sharing'], array_column($after['met_with'], 'id')], 'the invite shows they met');

    // Cancelling the invite ends what is left.
    LS::startMeet($host, $pid);
    PingService::cancel($host, $pid);
    check_same(0, ls_open($host), 'cancel ends meet-up shares');
    $e = ls_status(fn () => LS::startMeet($host, $pid));
    check_same([409, 'PING_CLOSED'], [$e->status, $e->errorCode]);

    // A broadcast: nobody to meet until someone answers; people who answer later are added.
    $ping = PingService::create($host, ['message' => 'Ποιος έρχεται;']);
    $e = ls_status(fn () => LS::startMeet($host, (int) $ping['id']));
    check_same([409, 'MEET_NOBODY'], [$e->status, $e->errorCode]);
    PingService::respond($other, (int) $ping['id'], 'in');
    LS::startMeet($host, (int) $ping['id']);
    PingService::respond($friend, (int) $ping['id'], 'maybe');
    LS::meet($host, (int) $ping['id']);
    check_same(2, ls_open($host), 'the later answer is added');
    PingService::respond($friend, (int) $ping['id'], 'none');
    check_same(1, ls_open($host), 'taking the answer back ends their share');
    LS::stopMeet($host, (int) $ping['id']);
    check_same(0, ls_open($host), 'stopped');
});

T::test('location shares: export lists them without positions; account deletion removes them', function () {
    $me = make_user('lsexp');
    $friend = make_user('lsexpf');
    ls_buddies($me, $friend);
    LS::shareWithFriends($me, ['viewer_ids' => [$friend], 'minutes' => 30]);
    LS::report($me, ['lat' => LS_LAT, 'lng' => LS_LNG, 'accuracy' => 8]);
    $req = ExportService::request($me);
    ExportService::build($req['id']);
    $row = Database::fetch('SELECT * FROM data_exports WHERE id = :id', ['id' => $req['id']]);
    $export = json_decode((string) file_get_contents(CITYROVA_ROOT . '/storage/exports/' . $row['file_key'] . '.json'), true);
    check_same(1, count($export['location_shares'] ?? []), 'the export lists the share');
    check(!str_contains(json_encode($export['location_shares']), (string) round(LS_LNG, 3)), 'with no position');
    ExportService::purge($me);
    Database::execute("DELETE FROM jobs WHERE job = 'mail.send' AND payload_json LIKE :to", ['to' => '%' . user_email($me) . '%']);

    AccountDeletionService::purgeContent($me);
    check_same([0, false], [(int) Database::fetchValue('SELECT COUNT(*) FROM location_shares WHERE owner_user_id = :o OR viewer_user_id = :v', ['o' => $me, 'v' => $me]), ls_stored($me)]);
});

Config::set('push.driver', $lsPushDriver);
drop_orphan_push_jobs();
cleanup_test_users();
