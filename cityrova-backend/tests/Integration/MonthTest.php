<?php

declare(strict_types=1);

/*
 * "My month": the person's own month (valid walks only, in their city's time zone, days walked, the
 * month before, badges, the ranking only when they are in it), the API (theirs only, no future months),
 * and the notification on the 1st: once per person per month, never to those who turned it off or did
 * not walk, with the numbers in the push text.
 */

use Cityrova\Core\Config;
use Cityrova\Core\Database;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Modules\Notification\NotificationService;
use Cityrova\Modules\User\UserService;
use Cityrova\Modules\Walk\MonthService as M;

require_once dirname(__DIR__) . '/Support/fixtures.php';
require_once dirname(__DIR__) . '/Support/http.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: integration tests run only with APP_ENV=development)\n";
    return;
}

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();
$mPush = config('push.driver');
Config::set('push.driver', 'log');

/** A finished walk at a local time in Athens ('Y-m-d H:i'), stored in UTC like the app does. */
function mt_walk(int $userId, int $metres, string $athens, string $validation = 'valid'): void
{
    $utc = (new DateTimeImmutable($athens, new DateTimeZone('Europe/Athens')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    Database::insert(
        "INSERT INTO walking_sessions (user_id, client_session_id, status, finish_reason, started_at, finished_at, last_activity_at,
            active_duration_seconds, distance_meters, visibility, validation_status, city_id, created_at, updated_at)
         VALUES (:u, :c, 'completed', 'user', :s, :s2, :s3, 1800, :d, 'private', :v, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        ['u' => $userId, 'c' => 'e2e-mt-' . bin2hex(random_bytes(6)), 's' => $utc, 's2' => $utc, 's3' => $utc, 'd' => $metres, 'v' => $validation]
    );
}

$athens = new DateTimeImmutable('now', new DateTimeZone('Europe/Athens'));
$last = $athens->modify('first day of last month')->format('Y-m');
$before = $athens->modify('first day of last month')->modify('-1 month')->format('Y-m');

try {
    T::test('my month: valid walks of that month in local time, days walked, best day, the month before', function () use ($last, $before) {
        Database::execute("UPDATE cities SET timezone = 'Europe/Athens' WHERE id = 1 AND timezone <> 'Europe/Athens'");
        $u = make_user('mta');
        mt_walk($u, 4000, $last . '-01 00:30');   // just after local midnight: this month, though UTC says the month before
        mt_walk($u, 6000, $last . '-03 09:00');
        mt_walk($u, 2500, $last . '-03 18:00');
        mt_walk($u, 9000, $last . '-10 08:00', 'suspicious'); // does not count
        mt_walk($u, 5000, $before . '-15 10:00');
        $r = M::recap($u, $last);
        check_same(3, $r['walks']);
        check_same(12.5, $r['km']);
        check_same(90, $r['active_minutes']);
        check_same([1, 3], $r['days_walked']);
        check_same(['day' => 3, 'km' => 8.5], $r['best_day']);
        check_same(6.0, $r['longest_km']);
        check_same(['walks' => 1, 'km' => 5.0], $r['before']);
        check_same(null, $r['ranking'], 'not in the ranking: no rank');
        check_same(false, $r['current']);
        check($r['next_month'] !== null, 'a later month to go to');
    });

    T::test('my month: the API is the signed-in person\'s own; no future or malformed month', function () use ($last) {
        $base = rtrim((string) (getenv('TEST_BASE_URL') ?: config('app.url')), '/') . '/api/v1';
        $u = make_user('mtb', 'public', 'E2e-month-pass-1');
        mt_walk($u, 3000, $last . '-05 12:00');
        $login = http('POST', $base . '/auth/login', ['email' => user_email($u), 'password' => 'E2e-month-pass-1', 'device_name' => 'test']);
        check_same(200, $login['status']);
        $h = ['Authorization' => 'Bearer ' . $login['json']['data']['tokens']['access_token']];
        $r = http('GET', $base . '/me/month?month=' . $last, null, $h);
        check_same(200, $r['status']);
        check_same(3.0, (float) $r['json']['data']['km']);
        check_same(422, http('GET', $base . '/me/month?month=2999-01', null, $h)['status'], 'future');
        check_same(422, http('GET', $base . '/me/month?month=13-2025', null, $h)['status'], 'malformed');
        check_same(401, http('GET', $base . '/me/month')['status'], 'signed in only');
        $threw = false;
        try {
            M::recap($u, '2023-12');
        } catch (ValidationException) {
            $threw = true;
        }
        check($threw, 'before CITYROVA');
    });

    T::test('monthly notification: walkers only, once per month, not when turned off, numbers in the push', function () use ($last) {
        $walker = make_user('mtc');
        mt_walk($walker, 4200, $last . '-12 10:00');
        mt_walk($walker, 3000, $last . '-13 10:00');
        $off = make_user('mtd');
        mt_walk($off, 5000, $last . '-12 10:00');
        UserService::updatePrivacy($off, ['monthly_recap' => false]);
        check_same(false, UserService::me($off)['privacy']['monthly_recap']);
        $idle = make_user('mte');
        $count = static fn (int $u): int => (int) Database::fetchValue(
            "SELECT COUNT(*) FROM notifications WHERE user_id = :u AND event_type = 'month_recap'", ['u' => $u]
        );
        M::sendMonth($last);
        M::sendMonth($last);
        check_same(1, $count($walker), 'once');
        check_same(0, $count($off), 'turned off');
        check_same(0, $count($idle), 'no walks, no notification');
        $n = Database::fetch("SELECT id, payload_json FROM notifications WHERE user_id = :u AND event_type = 'month_recap'", ['u' => $walker]);
        $payload = json_decode((string) $n['payload_json'], true);
        check_same([$last, 7.2, 2], [$payload['month'], (float) $payload['km'], (int) $payload['walks']]);

        Database::execute("UPDATE users SET locale = 'el' WHERE id = :u", ['u' => $walker]);
        NotificationService::registerDevice($walker, ['token' => 'e2e-month-token-' . bin2hex(random_bytes(8)), 'platform' => 'android']);
        $log = CITYROVA_ROOT . '/storage/push/push.log';
        clearstatcache();
        $size = is_file($log) ? filesize($log) : 0;
        NotificationService::deliverPush([(int) $n['id']]);
        $el = require CITYROVA_ROOT . '/lang/el.php';
        clearstatcache();
        $text = (string) file_get_contents($log, false, null, $size);
        check(str_contains($text, $el['month.' . (int) substr($last, 5)]) && str_contains($text, '7,2 km σε 2 βόλτες'), 'month name and numbers in Greek: ' . $text);
        check(str_contains($text, '"month":"' . $last . '"'), 'the month in the data, for the tap');
        check((bool) Database::fetchValue('SELECT pushed_at IS NOT NULL FROM notifications WHERE id = :id', ['id' => (int) $n['id']]), 'pushed');
    });
} finally {
    cleanup_test_users();
    Config::set('push.driver', $mPush);
}
