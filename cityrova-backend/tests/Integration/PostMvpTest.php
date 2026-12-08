<?php

declare(strict_types=1);

/*
 * Phase 8 against the development database, calling the services directly: direct messages
 * (who may write, blocks, read state, clear, delete, push, report, export, account deletion),
 * live location (buddies only, rounding, privacy zones, stale, ends on finish/block/housekeeping),
 * challenges (metrics, validity and city filters, visibility per kind, leaderboard privacy,
 * completion notice, invitations, account deletion) and English (header, using, mail, push, OG).
 */

use Cityrova\Core\Config;
use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\Lang;
use Cityrova\Modules\Account\AccountDeletionService;
use Cityrova\Modules\Challenge\ChallengeService;
use Cityrova\Modules\Club\ClubService;
use Cityrova\Modules\Export\ExportService;
use Cityrova\Modules\Mail\Mailer;
use Cityrova\Modules\Media\MediaService;
use Cityrova\Modules\Message\DirectMessageService;
use Cityrova\Modules\Moderation\ReportService;
use Cityrova\Modules\Notification\NotificationService;
use Cityrova\Modules\Share\OgImageService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\User\UserService;
use Cityrova\Modules\Walk\LiveLocationService;
use Cityrova\Modules\Walk\PrivacyZoneService;
use Cityrova\Modules\Walk\RouteService;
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
$pushLog = CITYROVA_ROOT . '/storage/push/push.log';
$pushDriver = config('push.driver');
Config::set('push.driver', 'log');

const PM_LAT = 35.3387;
const PM_LNG = 25.1342;

function pm_east(float $meters): float
{
    return PM_LNG + $meters / (111195.08 * cos(deg2rad(PM_LAT)));
}

function pm_iso(float $ts): string
{
    return gmdate('Y-m-d\TH:i:s', (int) floor($ts)) . '.000Z';
}

/** A walk of $metres east starting at $t0; finished and processed unless $finish is false. */
function pm_walk(int $userId, int $metres, ?float $t0 = null, bool $finish = true): int
{
    $t0 ??= (float) (time() - 3000);
    [$s] = WalkSessionService::start($userId, ['client_session_id' => 'e2e-pm-' . bin2hex(random_bytes(6)), 'started_at' => pm_iso($t0 - 2)]);
    $points = [];
    foreach (range(0, intdiv($metres, 5)) as $i) {
        $points[] = [
            'client_point_id' => 'p' . $i, 'lat' => PM_LAT, 'lng' => pm_east($i * 5),
            'recorded_at' => pm_iso($t0 + 4 * $i), 'accuracy' => 5, 'sequence_number' => $i,
        ];
    }
    foreach (array_chunk($points, 400) as $chunk) {
        WalkSessionService::addPoints($userId, $s['id'], ['points' => $chunk]);
    }
    if ($finish) {
        WalkSessionService::finish($userId, $s['id'], ['point_count' => count($points), 'finished_at' => pm_iso($t0 + 4 * (count($points) - 1) + 1)]);
        WalkProcessor::process($s['id']);
    }
    return $s['id'];
}

function pm_throws(callable $fn, int $status, string $code): HttpException
{
    try {
        $fn();
    } catch (HttpException $e) {
        check_same([$status, $code], [$e->status, $e->errorCode]);
        return $e;
    }
    throw new RuntimeException("expected {$status} {$code}");
}

function pm_buddies(int $a, int $b): void
{
    GraphService::follow($a, $b);
    GraphService::follow($b, $a);
}

function pm_notes(int $userId, string $type): int
{
    return (int) Database::fetchValue('SELECT COUNT(*) FROM notifications WHERE user_id = :u AND event_type = :t', ['u' => $userId, 't' => $type]);
}

function pm_push_lines(string $path, int $offset): array
{
    clearstatcache();
    if (!is_file($path)) {
        return [];
    }
    $tail = substr((string) file_get_contents($path), $offset);
    return array_values(array_map(static fn ($l) => json_decode($l, true), array_filter(explode("\n", $tail))));
}

function pm_offset(string $path): int
{
    clearstatcache();
    return is_file($path) ? (int) filesize($path) : 0;
}

function pm_set_locale(int $userId, string $locale): void
{
    Database::execute('UPDATE users SET locale = :l WHERE id = :id', ['l' => $locale, 'id' => $userId]);
}

function pm_challenge(int $creator, array $over = []): array
{
    return ChallengeService::create($creator, array_merge([
        'kind' => 'buddies', 'title' => 'E2E 2 km', 'metric' => 'distance', 'goal_value' => 2000,
        'starts_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 7200), 'ends_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 7 * 86400),
    ], $over));
}

// ====================================================================== direct messages

T::test('messages: who may write (buddies by default, following, nobody), blocks, self', function () {
    $a = make_user('pma');
    $b = make_user('pmb');
    $f = make_user('pmf');
    pm_buddies($a, $b);
    GraphService::follow($f, $a); // f follows a; a does not follow f

    check(DirectMessageService::canMessage($b, $a), 'buddies may write by default');
    $e = pm_throws(fn () => DirectMessageService::open($f, ['user_id' => $a]), 403, 'MESSAGES_NOT_ALLOWED');
    check_same(__('messages.not_allowed_buddies_only'), $e->getMessage());

    UserService::updatePrivacy($a, ['allow_messages_from' => 'following']);
    check(!DirectMessageService::canMessage($f, $a), 'following = people a follows, not a\'s followers');
    GraphService::follow($a, $f);
    check(DirectMessageService::canMessage($f, $a), 'a follows f now');

    UserService::updatePrivacy($a, ['allow_messages_from' => 'nobody']);
    check(!DirectMessageService::canMessage($b, $a), 'nobody: not even buddies');
    pm_throws(fn () => DirectMessageService::open($b, ['user_id' => $a]), 403, 'MESSAGES_NOT_ALLOWED');
    check_throws(fn () => UserService::updatePrivacy($a, ['allow_messages_from' => 'everyone']), ValidationException::class);
    UserService::updatePrivacy($a, ['allow_messages_from' => 'buddies']);

    pm_throws(fn () => DirectMessageService::open($a, ['user_id' => $a]), 404, 'NOT_FOUND');
    pm_throws(fn () => DirectMessageService::open($a, ['user_id' => 999999999]), 404, 'NOT_FOUND');
    GraphService::block($b, $a);
    pm_throws(fn () => DirectMessageService::open($a, ['user_id' => $b]), 404, 'NOT_FOUND');
    check(!DirectMessageService::canMessage($a, $b) && !DirectMessageService::canMessage($b, $a), 'a block stops both ways');
});

T::test('messages: thread, polling meta, unread, read receipt, mute, clear, delete own only', function () {
    $a = make_user('pmta');
    $b = make_user('pmtb');
    pm_buddies($a, $b);
    $c = DirectMessageService::open($a, ['user_id' => $b]);
    check_same($c['id'], DirectMessageService::open($b, ['user_id' => $a])['id'], 'one conversation per pair');
    check_same([], DirectMessageService::inbox($a, null, null)[0], 'empty conversations stay out of the inbox');

    $m1 = DirectMessageService::post($a, $c['id'], ['body' => '  Πάμε βόλτα;  ']);
    check_same('Πάμε βόλτα;', $m1['body']);
    check($m1['is_mine'] && $m1['can_delete']);
    $m2 = DirectMessageService::post($a, $c['id'], ['body' => 'Στις 7']);
    check_throws(fn () => DirectMessageService::post($a, $c['id'], ['body' => '   ']), ValidationException::class);
    check_throws(fn () => DirectMessageService::post($a, $c['id'], ['body' => str_repeat('α', 2001)]), ValidationException::class);
    check((bool) Database::fetchValue("SELECT 1 FROM jobs WHERE job = 'dm.push' AND queue = 'push' AND payload_json LIKE :p", ['p' => '%"message_id":' . $m2['id'] . '%']), 'push job queued');

    check_same(2, DirectMessageService::unreadCount($b));
    [$inbox] = DirectMessageService::inbox($b, null, null);
    check_same([$c['id'], 2, 'Στις 7', false], [$inbox[0]['id'], $inbox[0]['unread_count'], $inbox[0]['last_message']['preview'], $inbox[0]['last_message']['is_mine']]);

    [$rows, $meta] = DirectMessageService::messages($b, $c['id'], []);
    check_same([$m1['id'], $m2['id']], array_column($rows, 'id'), 'oldest first');
    check_same([5000, $m2['id'], true], [$meta['poll_after_ms'], $meta['last_id'], $meta['can_send']]);
    check_same(0, DirectMessageService::unreadCount($b), 'reading marks read');
    [, $metaA] = DirectMessageService::messages($a, $c['id'], ['after_id' => $m2['id']]);
    check_same($m2['id'], $metaA['other_read_through_id'], 'read receipt');
    check_same($m2['id'], $metaA['last_id'], 'polling with nothing new keeps the cursor');

    $m3 = DirectMessageService::post($b, $c['id'], ['body' => 'Εντάξει']);
    [$new] = DirectMessageService::messages($a, $c['id'], ['after_id' => $m2['id']]);
    check_same([$m3['id']], array_column($new, 'id'), 'after_id returns only new messages');

    check_same(true, DirectMessageService::update($b, $c['id'], ['muted' => true])['muted']);
    pm_throws(fn () => DirectMessageService::delete($b, $c['id'], $m1['id']), 403, 'FORBIDDEN');
    DirectMessageService::delete($a, $c['id'], $m1['id']);
    [$rows] = DirectMessageService::messages($b, $c['id'], []);
    check_same([true, null, false], [$rows[0]['deleted'], $rows[0]['body'], $rows[0]['can_delete']], 'a tombstone for both');
    pm_throws(fn () => DirectMessageService::delete($a, $c['id'], $m1['id']), 404, 'NOT_FOUND');

    DirectMessageService::clear($b, $c['id']);
    check_same([], DirectMessageService::messages($b, $c['id'], [])[0], 'cleared for b');
    check_same(3, count(DirectMessageService::messages($a, $c['id'], [])[0]), 'a keeps the history');
    check_same([], DirectMessageService::inbox($b, null, null)[0], 'cleared conversation leaves the inbox');
    $m4 = DirectMessageService::post($a, $c['id'], ['body' => 'Ξανά']);
    [$back] = DirectMessageService::inbox($b, null, null);
    check_same([$c['id'], 1], [$back[0]['id'], $back[0]['unread_count']], 'a new message brings it back');
    check_same([$m4['id']], array_column(DirectMessageService::messages($b, $c['id'], [])[0], 'id'), 'with the new message only');

    GraphService::block($a, $b);
    pm_throws(fn () => DirectMessageService::messages($b, $c['id'], []), 404, 'NOT_FOUND');
    check_same([], DirectMessageService::inbox($b, null, null)[0], 'blocked: gone from the inbox');
    check_same(0, DirectMessageService::unreadCount($b));
    GraphService::unblock($a, $b);
    pm_buddies($a, $b);
    check_same(4, count(DirectMessageService::messages($a, $c['id'], [])[0]), 'unblocking brings the thread back');
});

T::test('messages: push only when not reading, not muted, latest only, in the recipient\'s language', function () use ($pushLog) {
    $a = make_user('pmpa');
    $b = make_user('pmpb');
    pm_buddies($a, $b);
    NotificationService::registerDevice($b, ['token' => 'e2e-token-' . $b . '-' . bin2hex(random_bytes(12)), 'platform' => 'android']);
    $c = DirectMessageService::open($a, ['user_id' => $b]);
    $m1 = DirectMessageService::post($a, $c['id'], ['body' => 'Μυστικό 35.3390']);
    $m2 = DirectMessageService::post($a, $c['id'], ['body' => 'Δεύτερο']);

    $offset = pm_offset($pushLog);
    DirectMessageService::deliverPush($c['id'], $m1['id']);
    check_same([], pm_push_lines($pushLog, $offset), 'an older message of a burst does not push');
    pm_set_locale($b, 'en');
    DirectMessageService::deliverPush($c['id'], $m2['id']);
    $lines = pm_push_lines($pushLog, $offset);
    check_same(1, count($lines));
    check_same([$b, 'dm_message', 'dm-' . $c['id']], [$lines[0]['user_id'], $lines[0]['data']['type'], $lines[0]['android']['collapse_key']]);
    check(str_ends_with($lines[0]['notification']['body'], 'sent you a message.'), 'English for an English reader: ' . $lines[0]['notification']['body']);
    check(!str_contains(json_encode($lines[0], JSON_UNESCAPED_UNICODE), 'Μυστικό'), 'no message text in the push');

    $m3 = DirectMessageService::post($a, $c['id'], ['body' => 'Τρίτο']);
    DirectMessageService::messages($b, $c['id'], []); // b has the thread open
    $offset = pm_offset($pushLog);
    DirectMessageService::deliverPush($c['id'], $m3['id']);
    check_same([], pm_push_lines($pushLog, $offset), 'no push while the thread is open');

    Database::execute('UPDATE dm_members SET last_polled_at = NULL WHERE conversation_id = :c', ['c' => $c['id']]);
    DirectMessageService::update($b, $c['id'], ['muted' => true]);
    $m4 = DirectMessageService::post($a, $c['id'], ['body' => 'Τέταρτο']);
    DirectMessageService::deliverPush($c['id'], $m4['id']);
    check_same([], pm_push_lines($pushLog, $offset), 'no push when muted');
});

T::test('messages: photo, report only by members, moderation, export, account deletion', function () {
    $a = make_user('pmra');
    $b = make_user('pmrb');
    $x = make_user('pmrx');
    $mod = make_user('pmrmod');
    pm_buddies($a, $b);
    $c = DirectMessageService::open($a, ['user_id' => $b]);
    $tmp = tempnam(sys_get_temp_dir(), 'pmd');
    file_put_contents($tmp, jpeg_with_exif(80, 60));
    $media = MediaService::store($a, $tmp, 'dm');
    @unlink($tmp);
    MediaService::process($media['id']);
    $photo = DirectMessageService::post($a, $c['id'], ['media_id' => $media['id']]);
    check($photo['media'] !== null && $photo['body'] === null, 'a photo on its own');
    check_throws(fn () => DirectMessageService::post($a, $c['id'], ['media_id' => $media['id']]), ValidationException::class, 'a photo is used once');
    check_throws(fn () => DirectMessageService::post($b, $c['id'], ['media_id' => $media['id']]), Throwable::class, 'only your own photo');
    $spam = DirectMessageService::post($b, $c['id'], ['body' => 'Αγόρασε φθηνά παπούτσια']);

    check_throws(fn () => ReportService::create($x, ['target_type' => 'dm_message', 'target_id' => $spam['id'], 'reason' => 'spam']), HttpException::class, 'outsiders cannot report (or probe) messages');
    ReportService::create($a, ['target_type' => 'dm_message', 'target_id' => $spam['id'], 'reason' => 'spam']);
    check_same('Αγόρασε φθηνά παπούτσια', ReportService::preview('dm_message', $spam['id'])['text']);
    ReportService::resolve($mod, 'dm_message', $spam['id'], 'remove_content', null, null);
    [$rows] = DirectMessageService::messages($a, $c['id'], []);
    check_same(true, end($rows)['deleted'], 'removed by moderation');

    $export = (new ReflectionMethod(ExportService::class, 'collect'))->invoke(null, $a);
    check_same(1, count($export['direct_messages']));
    check_same([true, null], [$export['direct_messages'][0]['my_messages'][0]['photo'], $export['direct_messages'][0]['my_messages'][0]['body']], 'own messages only');
    check(!str_contains(json_encode($export, JSON_UNESCAPED_UNICODE), 'παπούτσια'), 'not the other person\'s messages');

    AccountDeletionService::purgeContent($a);
    check_same(0, (int) Database::fetchValue('SELECT COUNT(*) FROM dm_conversations WHERE id = :c', ['c' => $c['id']]));
    check_same(0, (int) Database::fetchValue('SELECT COUNT(*) FROM dm_messages WHERE conversation_id = :c', ['c' => $c['id']]));
    check_same(0, (int) Database::fetchValue('SELECT COUNT(*) FROM media_files WHERE id = :m', ['m' => $media['id']]), 'the photo is purged');
});

T::test('reports: a public route can be reported in the app; private and own ones cannot; removal hides it', function () {
    $a = make_user('pmrta');
    $b = make_user('pmrtb');
    $mod = make_user('pmrtmod');
    $route = (int) Database::fetchValue('SELECT id FROM walking_routes WHERE session_id = :s', ['s' => pm_walk($a, 1200)]);
    check_throws(fn () => ReportService::create($b, ['target_type' => 'route', 'target_id' => $route, 'reason' => 'spam']), HttpException::class, 'a private route cannot be reported (or probed)');
    WalkPostService::publish($a, $route, ['visibility' => 'public']);
    Database::execute("UPDATE walking_routes SET title = 'Βόλτα [DEV] με διαφήμιση' WHERE id = :id", ['id' => $route]);
    check_throws(fn () => ReportService::create($a, ['target_type' => 'route', 'target_id' => $route, 'reason' => 'spam']), ValidationException::class, 'not your own route');
    $r = ReportService::create($b, ['target_type' => 'route', 'target_id' => $route, 'reason' => 'spam', 'details' => 'διαφήμιση']);
    check_same($r['id'], ReportService::create($b, ['target_type' => 'route', 'target_id' => $route, 'reason' => 'spam'])['id'], 'one open report per person');
    check_same($a, (int) Database::fetchValue("SELECT target_user_id FROM user_reports WHERE id = :id", ['id' => $r['id']]));
    $preview = ReportService::preview('route', $route);
    check(str_starts_with((string) $preview['text'], 'Βόλτα [DEV] με διαφήμιση'), 'the moderator sees the title');
    check_same($a, (int) $preview['owner']['id']);
    check(RouteService::publicById($route) !== null);
    ReportService::resolve($mod, 'route', $route, 'remove_content', null, null);
    check_same(null, RouteService::publicById($route), 'the public page is gone');
    check_same('removed', ReportService::preview('route', $route)['state']);
    ReportService::resolve($mod, 'route', $route, 'restore_content', null, null);
    check(RouteService::publicById($route) !== null, 'restored');
});

// ====================================================================== live location

T::test('live location: buddies only, rounded latest point, zone hidden, stale, 404 for others', function () {
    $w = make_user('pmlw');
    $v = make_user('pmlv');
    $f = make_user('pmlf');
    $s = make_user('pmls');
    pm_buddies($w, $v);
    GraphService::follow($f, $w);
    GraphService::follow($w, $s); // one way only

    $sid = pm_walk($w, 300, (float) (time() - 120), false);
    check_same(false, LiveLocationService::viewers($w, $sid)['active'], 'off by default');
    check_throws(fn () => LiveLocationService::share($w, $sid, ['viewer_ids' => [$f]]), ValidationException::class, 'a follower is not a buddy');
    check_throws(fn () => LiveLocationService::share($w, $sid, ['viewer_ids' => [$s]]), ValidationException::class);
    check_throws(fn () => LiveLocationService::share($w, $sid, ['viewer_ids' => [$w]]), ValidationException::class, 'not yourself');
    check_throws(fn () => LiveLocationService::share($w, $sid, ['viewer_ids' => range(1, 11)]), ValidationException::class, 'at most 10');
    check_throws(fn () => LiveLocationService::share($w, $sid, ['viewer_ids' => 'all']), ValidationException::class);
    pm_throws(fn () => LiveLocationService::share($v, $sid, ['viewer_ids' => [$w]]), 404, 'NOT_FOUND');

    $out = LiveLocationService::share($w, $sid, ['viewer_ids' => [$v, (string) $v]]);
    check_same([true, [$v]], [$out['active'], array_map(static fn ($x) => $x['user']['id'], $out['viewers'])]);
    check_same(1, pm_notes($v, 'live_location_shared'));
    LiveLocationService::share($w, $sid, ['viewer_ids' => [$v]]);
    check_same(1, pm_notes($v, 'live_location_shared'), 'no second notice for the same viewer');

    $seen = LiveLocationService::show($v, $sid);
    check_same([$w, 'walking', 'live', 20000], [$seen['walker']['id'], $seen['walk_state'], $seen['state'], $seen['poll_after_ms']]);
    check_same(round(pm_east(300), 4), $seen['position']['lng'], 'the latest point, rounded to 4 decimals');
    check_same(round(PM_LAT, 4), $seen['position']['lat']);
    $json = json_encode($seen);
    foreach (['polyline', 'points', 'accuracy', 'zone'] as $needle) {
        check(!str_contains($json, $needle), "no {$needle}");
    }
    check_same([$sid], array_column(LiveLocationService::index($v), 'session_id'));
    foreach ([$f, $s] as $other) {
        pm_throws(fn () => LiveLocationService::show($other, $sid), 404, 'NOT_FOUND');
        check_same([], LiveLocationService::index($other));
    }

    // Inside a privacy zone: no position at all.
    $zone = PrivacyZoneService::create($w, ['zone_type' => 'home', 'center' => ['lat' => PM_LAT, 'lng' => pm_east(300)], 'radius_meters' => 150]);
    $hidden = LiveLocationService::show($v, $sid);
    check_same(['hidden', null], [$hidden['state'], $hidden['position']]);
    PrivacyZoneService::delete($w, $zone['id']);

    // An inaccurate fix is skipped; an old one is "stale".
    WalkSessionService::addPoints($w, $sid, ['points' => [[
        'client_point_id' => 'far', 'lat' => PM_LAT + 0.01, 'lng' => PM_LNG, 'recorded_at' => pm_iso(time() - 5), 'accuracy' => 300, 'sequence_number' => 9000,
    ]]]);
    check_same(round(pm_east(300), 4), LiveLocationService::show($v, $sid)['position']['lng'], 'a 300 m fix is not shown');
    Database::execute('UPDATE walking_points SET recorded_at = recorded_at - INTERVAL 10 MINUTE WHERE session_id = :s', ['s' => $sid]);
    check_same('stale', LiveLocationService::show($v, $sid)['state']);

    LiveLocationService::dismiss($v, $sid);
    pm_throws(fn () => LiveLocationService::show($v, $sid), 404, 'NOT_FOUND');
    LiveLocationService::share($w, $sid, ['viewer_ids' => [$v]]);
    check_same('stale', LiveLocationService::show($v, $sid)['state'], 'shared again');
    LiveLocationService::share($w, $sid, ['viewer_ids' => []]);
    pm_throws(fn () => LiveLocationService::show($v, $sid), 404, 'NOT_FOUND');
    WalkSessionService::cancel($w, $sid);
});

T::test('live location: ends on finish, on a block, when no longer buddies, and when the walk goes quiet', function () {
    $w = make_user('pmew');
    $v = make_user('pmev');
    pm_buddies($w, $v);

    $sid = pm_walk($w, 200, (float) (time() - 100), false);
    LiveLocationService::share($w, $sid, ['viewer_ids' => [$v]]);
    $n = (int) Database::fetchValue('SELECT point_count FROM walking_sessions WHERE id = :s', ['s' => $sid]);
    WalkSessionService::finish($w, $sid, ['point_count' => $n]);
    pm_throws(fn () => LiveLocationService::show($v, $sid), 404, 'NOT_FOUND');
    check_same(0, (int) Database::fetchValue('SELECT COUNT(*) FROM live_location_shares WHERE session_id = :s AND ended_at IS NULL', ['s' => $sid]), 'finish ends it');
    pm_throws(fn () => LiveLocationService::share($w, $sid, ['viewer_ids' => [$v]]), 409, 'SESSION_CLOSED');

    $sid2 = pm_walk($w, 200, (float) (time() - 100), false);
    LiveLocationService::share($w, $sid2, ['viewer_ids' => [$v]]);
    GraphService::unfollow($v, $w);
    pm_throws(fn () => LiveLocationService::show($v, $sid2), 404, 'NOT_FOUND');
    GraphService::follow($v, $w);
    check_same('live', LiveLocationService::show($v, $sid2)['state'], 'buddies again');
    GraphService::block($v, $w);
    check_same(0, (int) Database::fetchValue('SELECT COUNT(*) FROM live_location_shares WHERE session_id = :s AND ended_at IS NULL', ['s' => $sid2]), 'a block ends it');
    GraphService::unblock($v, $w);
    pm_buddies($w, $v);
    pm_throws(fn () => LiveLocationService::show($v, $sid2), 404, 'NOT_FOUND');

    LiveLocationService::share($w, $sid2, ['viewer_ids' => [$v]]);
    Database::execute('UPDATE walking_sessions SET last_activity_at = UTC_TIMESTAMP() - INTERVAL 30 MINUTE WHERE id = :s', ['s' => $sid2]);
    pm_throws(fn () => LiveLocationService::show($v, $sid2), 404, 'NOT_FOUND');
    check(LiveLocationService::housekeeping() >= 1, 'housekeeping closes it');
    check_same(0, (int) Database::fetchValue('SELECT COUNT(*) FROM live_location_shares WHERE session_id = :s AND ended_at IS NULL', ['s' => $sid2]));
    WalkSessionService::cancel($w, $sid2);

    $sid3 = pm_walk($w, 200, (float) (time() - 100), false);
    LiveLocationService::share($w, $sid3, ['viewer_ids' => [$v]]);
    WalkSessionService::cancel($w, $sid3);
    check_same(0, (int) Database::fetchValue('SELECT COUNT(*) FROM live_location_shares WHERE session_id = :s AND ended_at IS NULL', ['s' => $sid3]), 'cancel ends it');
});

// ====================================================================== challenges

T::test('challenges: metrics, Athens days and streaks', function () {
    $walk = static fn (string $utc, int $m = 1000, int $sec = 900): array => ['started_at' => $utc, 'distance_meters' => $m, 'active_duration_seconds' => $sec];
    $walks = [
        $walk('2026-05-01 06:00:00', 1500, 1200), $walk('2026-05-01 18:00:00', 500, 600),
        $walk('2026-05-02 21:30:00'), // 00:30 on 3 May in Athens (UTC+3)
        $walk('2026-05-04 06:00:00'), $walk('2026-05-07 06:00:00'),
    ];
    check_same(5000, ChallengeService::measure('distance', $walks));
    check_same(5, ChallengeService::measure('walks', $walks));
    check_same(75, ChallengeService::measure('active_minutes', $walks));
    check_same(4, ChallengeService::measure('active_days', $walks), '1, 3, 4 and 7 May in Athens');
    check_same(2, ChallengeService::measure('streak_days', $walks), '3–4 May');
    check_same(0, ChallengeService::measure('streak_days', []));
    check_same(1, ChallengeService::measure('streak_days', [$walk('2026-05-01 06:00:00')]));
});

T::test('challenges: buddies challenge, invitations, validation, visibility, leaderboard, completion', function () {
    $a = make_user('pmca');
    $b = make_user('pmcb');
    $c = make_user('pmcc');
    $x = make_user('pmcx');
    pm_buddies($a, $b);
    pm_buddies($a, $c);

    check_throws(fn () => pm_challenge($a, ['invite_ids' => [$x]]), ValidationException::class, 'only buddies are invited');
    check_throws(fn () => pm_challenge($a, ['goal_value' => 10]), ValidationException::class, 'goal range');
    check_throws(fn () => pm_challenge($a, ['metric' => 'steps']), ValidationException::class);
    check_throws(fn () => pm_challenge($a, ['ends_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600)]), ValidationException::class, 'ends in the past');
    check_throws(fn () => pm_challenge($a, ['ends_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 400 * 86400)]), ValidationException::class, 'over a year');
    check_throws(fn () => pm_challenge($a, ['kind' => 'official']), ValidationException::class, 'official ones come from the admin');

    $ch = pm_challenge($a, ['invite_ids' => [$b, $c]]);
    check_same([1, 'joined', 'running'], [$ch['participant_count'], $ch['me']['status'], $ch['state']]);
    check_same(1, pm_notes($b, 'challenge_invite'));
    check_same('invited', ChallengeService::show($b, $ch['id'])['me']['status']);
    check_same(null, ChallengeService::show($b, $ch['id'])['leaderboard'], 'no leaderboard before joining');
    pm_throws(fn () => ChallengeService::show($x, $ch['id']), 404, 'NOT_FOUND');
    pm_throws(fn () => ChallengeService::join($x, $ch['id'], []), 404, 'NOT_FOUND');
    check_same([$ch['id']], array_column(ChallengeService::list($b, ['filter' => 'available']), 'id'), 'invitations are offered');
    check_same([], ChallengeService::list($x, ['filter' => 'available']), 'invisible to others');

    ChallengeService::join($b, $ch['id'], []);
    ChallengeService::join($c, $ch['id'], ['show_on_leaderboard' => false]);
    check_same(3, ChallengeService::show($a, $ch['id'])['participant_count']);
    check_same([$ch['id']], array_column(ChallengeService::list($b, ['filter' => 'mine']), 'id'));

    // Progress from real walks: valid walks count, too-short walks do not.
    pm_walk($b, 1500);
    pm_walk($b, 30);
    ChallengeService::recomputeForUser($b);
    $bv = ChallengeService::show($b, $ch['id']);
    check($bv['me']['progress_value'] >= 1400 && $bv['me']['progress_value'] <= 1600, 'one valid walk counted: ' . $bv['me']['progress_value']);
    check_same(false, $bv['me']['completed']);
    $board = $bv['leaderboard'];
    check_same([$b, $a], array_map(static fn ($e) => $e['user']['id'], $board['entries']), 'c chose not to appear');
    check_same(1, $board['my_rank']);
    $cBoard = ChallengeService::show($c, $ch['id'])['leaderboard'];
    check(in_array($c, array_map(static fn ($e) => $e['user']['id'], $cBoard['entries']), true), 'you always see yourself');
    check(!str_contains(json_encode($board), 'lat') && !str_contains(json_encode($board), 'polyline'), 'names and progress only');

    pm_walk($b, 800);
    ChallengeService::recomputeForUser($b);
    check_same(true, ChallengeService::show($b, $ch['id'])['me']['completed']);
    check_same(1, pm_notes($b, 'challenge_completed'));
    ChallengeService::recomputeChallenge($ch['id']);
    check_same(1, pm_notes($b, 'challenge_completed'), 'once');

    ChallengeService::updateParticipation($b, $ch['id'], ['show_on_leaderboard' => false]);
    check(!in_array($b, array_map(static fn ($e) => $e['user']['id'], ChallengeService::show($a, $ch['id'])['leaderboard']['entries']), true), 'hidden on request');
    pm_throws(fn () => ChallengeService::update($b, $ch['id'], ['title' => 'Δικό μου']), 403, 'FORBIDDEN');
    check_same('E2E Νέο', ChallengeService::update($a, $ch['id'], ['title' => 'E2E Νέο'])['title']);

    GraphService::block($c, $a);
    pm_throws(fn () => ChallengeService::show($c, $ch['id']), 404, 'NOT_FOUND');
    GraphService::unblock($c, $a);

    ChallengeService::leave($c, $ch['id']);
    check_same(2, ChallengeService::show($a, $ch['id'])['participant_count']);
    pm_throws(fn () => ChallengeService::show($c, $ch['id']), 404, 'NOT_FOUND');

    ChallengeService::cancel($a, $ch['id']);
    check_same('cancelled', ChallengeService::show($b, $ch['id'])['state']);
    pm_throws(fn () => ChallengeService::join($b, $ch['id'], []), 409, 'CHALLENGE_CLOSED');
    check_same([$ch['id']], array_column(ChallengeService::list($b, ['filter' => 'finished']), 'id'));

    $export = (new ReflectionMethod(ExportService::class, 'collect'))->invoke(null, $b);
    check_same('E2E Νέο', $export['challenges'][0]['title']);
    check_same(1, count(array_filter($export['challenges'], static fn ($r) => $r['progress_value'] > 0)));

    ChallengeService::purgeUser($a);
    check_same(null, ChallengeService::find($ch['id']), 'the creator\'s buddies challenge goes with the account');
});

T::test('challenges: official (city filter, hidden by default) and club challenges', function () {
    $admin = make_user('pmoad');
    $u = make_user('pmou');
    $v = make_user('pmov');
    $id = ChallengeService::createOfficial($admin, [
        'title' => 'E2E Ηράκλειο 5 βόλτες', 'metric' => 'walks', 'goal_value' => 5, 'city_id' => 1,
        'starts_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 7200), 'ends_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400),
    ]);
    check(in_array($id, array_column(ChallengeService::list($u, ['filter' => 'available']), 'id'), true), 'open to everyone');
    $joined = ChallengeService::join($u, $id, []);
    check_same([false, null], [$joined['me']['show_on_leaderboard'], $joined['creator']], 'hidden by default; no creator shown');
    ChallengeService::join($v, $id, ['show_on_leaderboard' => true]);
    $entries = ChallengeService::show($v, $id)['leaderboard']['entries'];
    check_same([$v], array_map(static fn ($e) => $e['user']['id'], $entries), 'u stays off the board');

    pm_walk($u, 600);
    ChallengeService::recomputeForUser($u);
    $city = (int) Database::fetchValue('SELECT city_id FROM walking_sessions WHERE user_id = :u ORDER BY id DESC LIMIT 1', ['u' => $u]);
    check_same($city === 1 ? 1 : 0, ChallengeService::show($u, $id)['me']['progress_value'], 'a walk in the city counts');
    Database::execute('UPDATE challenges SET city_id = 2 WHERE id = :id', ['id' => $id]);
    ChallengeService::recomputeForUser($u);
    check_same(0, ChallengeService::show($u, $id)['me']['progress_value'], 'another city\'s walks do not');
    pm_throws(fn () => ChallengeService::cancel($u, $id), 403, 'FORBIDDEN');

    ChallengeService::setStatus($id, 'removed');
    pm_throws(fn () => ChallengeService::show($u, $id), 404, 'NOT_FOUND');
    Database::execute('DELETE FROM challenges WHERE id = :id', ['id' => $id]);

    // Club: club admins create it, active members see it.
    $club = ClubService::create($admin, ['name' => 'E2E Club ' . bin2hex(random_bytes(2)), 'city_id' => 1, 'visibility' => 'public']);
    pm_throws(fn () => ChallengeService::create($u, ['kind' => 'club', 'club_id' => $club['id'], 'title' => 'E2E Club', 'metric' => 'active_days', 'goal_value' => 3,
        'starts_at' => gmdate('Y-m-d\TH:i:s\Z', time()), 'ends_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400 * 7)]), 403, 'FORBIDDEN');
    $cc = ChallengeService::create($admin, ['kind' => 'club', 'club_id' => $club['id'], 'title' => 'E2E Club', 'metric' => 'active_days', 'goal_value' => 3,
        'starts_at' => gmdate('Y-m-d\TH:i:s\Z', time()), 'ends_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400 * 7)]);
    pm_throws(fn () => ChallengeService::show($u, $cc['id']), 404, 'NOT_FOUND');
    ClubService::join($u, $club['id']);
    check_same('none', ChallengeService::show($u, $cc['id'])['me']['status'], 'members see it');
    check_same(true, ChallengeService::join($u, $cc['id'], [])['me']['show_on_leaderboard'], 'shown by default in a club');

    ReportService::create($u, ['target_type' => 'challenge', 'target_id' => $cc['id'], 'reason' => 'spam']);
    check_throws(fn () => ReportService::create($v, ['target_type' => 'challenge', 'target_id' => $cc['id'], 'reason' => 'spam']), HttpException::class, 'only people who can see it');
});

// ====================================================================== English

T::test('english: Accept-Language, using(), emails and share images per language', function () {
    check_same('en', Lang::fromHeader('en-GB,en;q=0.9,el;q=0.8'));
    check_same('el', Lang::fromHeader('el-GR,el;q=0.9,en;q=0.8'));
    check_same('el', Lang::fromHeader('de-DE,el;q=0.5,en;q=0.4'));
    check_same('en', Lang::fromHeader('fr, en'));
    check_same(null, Lang::fromHeader('de-DE,fr;q=0.8'));
    check_same(null, Lang::fromHeader(''));
    check_same('en', Lang::forHeader('de-DE,fr;q=0.8'), 'neither Greek nor English asked: English');
    check_same('el', Lang::forHeader('de-DE,el;q=0.5'));
    check_same('el', Lang::forHeader(null), 'nothing asked: the default');
    check_same('el', Lang::forHeader(''));
    check_same('en', Lang::fromHeader('el;q=0.5, en;q=0.5, en-US'), 'a tie goes to the earlier');

    $before = Lang::locale();
    check_same('Conversation not found.', Lang::using('en', fn () => __('messages.conversation_not_found')));
    check_same($before, Lang::locale(), 'restored');
    check_same(__('messages.conversation_not_found'), Lang::using('xx', fn () => __('messages.conversation_not_found')), 'unsupported: unchanged');
    try {
        Lang::using('en', static function (): void {
            throw new RuntimeException('x');
        });
    } catch (RuntimeException) {
    }
    check_same($before, Lang::locale(), 'restored after an exception');

    $last = (int) Database::fetchValue('SELECT COALESCE(MAX(id), 0) FROM jobs');
    Mailer::queue('e2e-mail@cityrova.test', 'mail.verify_subject', 'verify_email', ['name' => 'Alex', 'url' => 'https://example.test/v'], 'en');
    $job = json_decode((string) Database::fetchValue("SELECT payload_json FROM jobs WHERE id > :id AND job = 'mail.send' ORDER BY id DESC LIMIT 1", ['id' => $last]), true);
    check(!preg_match('/\p{Greek}{3,}/u', $job['subject'] . strip_tags($job['html'])), 'an English email has no Greek: ' . $job['subject']);
    check(str_contains($job['html'], 'lang="en"'));
    Database::execute("DELETE FROM jobs WHERE id > :id AND job = 'mail.send'", ['id' => $last]);

    check(str_ends_with(OgImageService::file('user', 7, 'abc', 'en'), 'user-7-en-abc.png'));
    check(str_ends_with(OgImageService::defaultFile('en'), 'og-default-en.png') && is_file(OgImageService::defaultFile('en')));
    check(str_ends_with(OgImageService::defaultFile('el'), 'og-default.png') && is_file(OgImageService::defaultFile('el')));

    $u = make_user('pmen');
    check_same('el', UserService::me($u)['locale']);
});

Config::set('push.driver', $pushDriver);
Database::execute("DELETE FROM jobs WHERE id > :id AND job IN ('walk.process', 'walk.remask', 'media.process', 'push.notifications', 'dm.push', 'heatmap.city', 'og.render', 'mail.send')", ['id' => $jobsBefore]);
cleanup_test_users();
Database::execute('DELETE FROM rate_limits');
