<?php

declare(strict_types=1);

/*
 * Fewer pushes: many about the same thing are one, comments and cheers ring at most every half hour, reactions wait
 * for one push in the evening, and the game's own news stays in the app. The list groups them when the app asks.
 */

use Cityrova\Core\Config;
use Cityrova\Core\Database;
use Cityrova\Modules\Notification\NotificationService as N;
use Cityrova\Modules\Post\PostService;
use Cityrova\Modules\Social\GraphService;

require_once dirname(__DIR__) . '/Support/fixtures.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: integration tests run only with APP_ENV=development)\n";
    return;
}

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();
$driverBefore = config('push.driver');
Config::set('push.driver', 'log');
$log = CITYROVA_ROOT . '/storage/push/push.log';
$logBefore = is_file($log) ? (string) file_get_contents($log) : null;

/** What was pushed to this person since the last call: [text, data]. */
$pushed = static function (int $userId) use ($log): array {
    static $at = [];
    $lines = is_file($log) ? array_slice(file($log, FILE_IGNORE_NEW_LINES) ?: [], $at[$userId] ?? 0) : [];
    $at[$userId] = ($at[$userId] ?? 0) + count($lines);
    $out = [];
    foreach ($lines as $line) {
        $m = json_decode((string) strstr($line, '{'), true) ?: [];
        if (($m['user_id'] ?? null) === $userId) {
            $out[] = [$m['notification']['body'] ?? $m['data']['body'] ?? json_encode($m), $m['data'] ?? []];
        }
    }
    return $out;
};

/** @return array<int,int> notification id => delay in seconds of its push job */
$queued = static function (int $userId): array {
    $out = [];
    foreach (Database::fetchAll("SELECT payload_json, TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), available_at) AS wait FROM jobs WHERE job = 'push.notifications' AND reserved_at IS NULL ORDER BY id") as $j) {
        foreach (json_decode((string) $j['payload_json'], true)['ids'] as $id) {
            if ((int) Database::fetchValue('SELECT user_id FROM notifications WHERE id = :id', ['id' => $id]) === $userId) {
                $out[(int) $id] = (int) $j['wait'];
            }
        }
    }
    return $out;
};
$device = static fn (int $u) => N::registerDevice($u, ['token' => 'e2e-token-' . $u . '-' . bin2hex(random_bytes(12)), 'platform' => 'android']);
$name = static fn (int $u): string => (string) Database::fetchValue('SELECT display_name FROM user_profiles WHERE user_id = :u', ['u' => $u]);

T::test('comments on one post: the first at once, the next together, half an hour later', function () use ($pushed, $queued, $device, $name) {
    $a = make_user('cna');
    [$b, $c, $d] = [make_user('cnb'), make_user('cnc'), make_user('cnd')];
    $device($a);
    $p = PostService::create($a, ['text' => 'x', 'visibility' => 'public'])['id'];
    PostService::comment($b, $p, ['body' => '1']);
    $first = $queued($a);
    check_same([1, true], [count($first), array_values($first)[0] <= 1], 'at once');
    N::deliverPush(array_keys($first));
    $sent = $pushed($a);
    check_same(1, count($sent));
    check(str_contains($sent[0][0], $name($b)) && !str_contains($sent[0][0], 'ακόμη'), $sent[0][0]);
    foreach ([$b, $c, $d, $c] as $u) {
        PostService::comment($u, $p, ['body' => '2']);
    }
    $later = array_diff_key($queued($a), $first);
    check(count($later) === 4 && min($later) > 1700 && max($later) <= 1800, 'the rest wait: ' . json_encode($later));
    // A comment on another post is its own matter.
    $q = PostService::create($a, ['text' => 'y', 'visibility' => 'public'])['id'];
    PostService::comment($b, $q, ['body' => '3']);
    check(min(array_diff_key($queued($a), $first, $later)) <= 1);
    N::deliverPush(array_keys($later));
    $sent = $pushed($a);
    check_same(1, count($sent), 'one push for all of them');
    check(str_contains($sent[0][0], 'και 2 ακόμη') && str_contains($sent[0][0], 'σχολίασαν'), $sent[0][0]);
    // Read in the app meanwhile, or from someone since blocked: nothing.
    PostService::comment($d, $q, ['body' => '4']);
    GraphService::block($a, $d);
    N::deliverPush(array_keys(array_diff_key($queued($a), $first, $later)));
    $sent = $pushed($a);
    check(count($sent) === 1 && str_contains($sent[0][0], $name($b)) && !str_contains($sent[0][0], $name($d)), json_encode($sent, JSON_UNESCAPED_UNICODE));
});

T::test('reactions: no push of their own, one in the evening, not twice a day nor right after another push', function () use ($pushed, $queued, $device, $name) {
    $a = make_user('cra');
    [$b, $c] = [make_user('crb'), make_user('crc')];
    Database::execute('UPDATE user_profiles SET city_id = NULL WHERE user_id = :u', ['u' => $a]); // Greek time
    $device($a);
    $p = PostService::create($a, ['text' => 'x', 'visibility' => 'public'])['id'];
    PostService::react($b, $p, 'like', true);
    PostService::react($c, $p, 'like', true);
    check_same([], $queued($a));
    $local = static fn (string $t): int => (new DateTimeImmutable('today ' . $t, new DateTimeZone('Europe/Athens')))->getTimestamp();
    Database::execute('UPDATE notifications SET created_at = :t WHERE user_id = :u', ['t' => gmdate('Y-m-d H:i:s', $local('12:00')), 'u' => $a]);
    N::eveningDigest($local('18:59'));
    N::eveningDigest($local('21:00'));
    check_same([], $pushed($a), 'only between seven and nine');
    // Something else rang two hours before: wait.
    $other = Database::insert("INSERT INTO notifications (user_id, event_type, actor_user_id, created_at, pushed_at) VALUES (:u, 'mention', :b, :t, :t2)",
        ['u' => $a, 'b' => $b, 't' => gmdate('Y-m-d H:i:s', $local('17:30')), 't2' => gmdate('Y-m-d H:i:s', $local('17:30'))]);
    N::eveningDigest($local('19:05'));
    check_same([], $pushed($a), 'not right after another push');
    N::eveningDigest($local('20:40'));
    $sent = $pushed($a);
    check(count($sent) === 1 && str_contains($sent[0][0], 'και άλλος ένας') && ($sent[0][1]['type'] ?? '') === 'digest', json_encode($sent, JSON_UNESCAPED_UNICODE));
    PostService::unreact($b, $p);
    PostService::react($b, PostService::create($a, ['text' => 'y', 'visibility' => 'public'])['id'], 'like', true);
    Database::execute('UPDATE notifications SET created_at = :t WHERE user_id = :u AND pushed_at IS NULL', ['t' => gmdate('Y-m-d H:i:s', $local('20:45')), 'u' => $a]);
    N::eveningDigest($local('20:55'));
    check_same([], $pushed($a), 'once a day');
    N::eveningDigest($local('19:30') + 86400);
    $sent = $pushed($a);
    check(count($sent) === 1 && str_contains($sent[0][0], $name($b)), 'the next evening');
    // Nobody without a phone registered, and nothing already read.
    PostService::react($c, PostService::create($a, ['text' => 'z', 'visibility' => 'public'])['id'], 'like', true);
    N::markRead($a, null);
    N::eveningDigest($local('19:30') + 2 * 86400);
    check_same([], $pushed($a));
});

T::test('someone blocked is not counted: in a push, in the evening one, in the number on the bell', function () use ($pushed, $device, $name) {
    $a = make_user('cba');
    [$b, $c, $d] = [make_user('cbb'), make_user('cbc'), make_user('cbd')];
    $device($a);
    $p = PostService::create($a, ['text' => 'x', 'visibility' => 'public'])['id'];
    PostService::comment($d, $p, ['body' => '1']);
    PostService::comment($b, $p, ['body' => '2']);
    GraphService::block($a, $d);
    check_same([1, 1], [N::unreadCount($a), N::unreadCount($a, true)]);
    N::deliverPush([(int) Database::fetchValue('SELECT id FROM notifications WHERE user_id = :u AND actor_user_id = :b', ['u' => $a, 'b' => $b])]);
    $sent = $pushed($a);
    check(count($sent) === 1 && str_contains($sent[0][0], $name($b)) && !str_contains($sent[0][0], 'άλλ'), json_encode($sent, JSON_UNESCAPED_UNICODE));
    // Nor does someone who has left ring the phone.
    $gone = make_user('cbg');
    $q = PostService::create($a, ['text' => 'q', 'visibility' => 'public'])['id'];
    PostService::comment($gone, $q, ['body' => '3']);
    Database::execute("UPDATE users SET status = 'suspended' WHERE id = :u", ['u' => $gone]);
    N::deliverPush([(int) Database::fetchValue('SELECT id FROM notifications WHERE user_id = :u AND actor_user_id = :g', ['u' => $a, 'g' => $gone])]);
    check_same([], $pushed($a));
    Database::execute('DELETE FROM notifications WHERE user_id = :u AND actor_user_id = :g', ['u' => $a, 'g' => $gone]);
    // The one who reacted last is blocked before the evening: the others are still heard.
    $local = static fn (string $t, string $zone = 'Europe/Athens'): int => (new DateTimeImmutable('today ' . $t, new DateTimeZone($zone)))->getTimestamp();
    Database::execute('UPDATE user_profiles SET city_id = NULL WHERE user_id = :u', ['u' => $a]);
    PostService::react($b, $p, 'like', true);
    PostService::react($c, $p, 'like', true);
    GraphService::block($c, $a);
    Database::execute('UPDATE notifications SET created_at = :t, pushed_at = IF(pushed_at IS NULL, NULL, :t2) WHERE user_id = :u', ['t' => gmdate('Y-m-d H:i:s', $local('12:00')), 't2' => gmdate('Y-m-d H:i:s', $local('12:00')), 'u' => $a]);
    N::eveningDigest($local('19:30'));
    $sent = $pushed($a);
    check(count($sent) === 1 && str_contains($sent[0][0], $name($b)) && !str_contains($sent[0][0], 'άλλ'), json_encode($sent, JSON_UNESCAPED_UNICODE));
    // Evening is the reader's own: at 19:30 in London it is past nine in Greece.
    $e = make_user('cbe');
    $device($e);
    $london = (int) Database::fetchValue("SELECT id FROM cities WHERE timezone = 'Europe/London' LIMIT 1");
    check($london > 0);
    Database::execute('UPDATE user_profiles SET city_id = :c WHERE user_id = :u', ['c' => $london, 'u' => $e]);
    PostService::react($b, PostService::create($e, ['text' => 'z', 'visibility' => 'public'])['id'], 'like', true);
    Database::execute('UPDATE notifications SET created_at = :t WHERE user_id = :u', ['t' => gmdate('Y-m-d H:i:s', $local('12:00')), 'u' => $e]);
    N::eveningDigest($local('19:30'));
    check_same([], $pushed($e), 'half past five in London');
    N::eveningDigest($local('19:30', 'Europe/London'));
    check_same(1, count($pushed($e)));
});

T::test('the game\'s own news waits in the app; people are still heard at once', function () use ($queued) {
    $u = make_user('cga');
    foreach (['place_cards', 'turf_taken', 'turf_lost', 'mission_done', 'bingo_full', 'achievement_unlocked', 'city_close', 'walk_recap', 'event_again'] as $type) {
        N::notify($u, $type, null, ['event_id' => 1]);
    }
    check_same([], $queued($u));
    foreach (['mention', 'comment_reply', 'event_invite', 'walk_ping', 'follow_request', 'coupon_won'] as $type) {
        N::notify($u, $type, null, []);
    }
    check_same(6, count($queued($u)));
    foreach (N::PUSH_TYPES as $type) {
        foreach (['el', 'en'] as $l) {
            check(\Cityrova\Core\Lang::using($l, static fn () => __('push.' . $type)) !== 'push.' . $type, "$type has a text in $l");
        }
    }
});

T::test('the list: grouped for the new app, one by one for the older one', function () {
    $a = make_user('cla');
    [$b, $c, $d] = [make_user('clb'), make_user('clc'), make_user('cld')];
    $p = PostService::create($a, ['text' => 'x', 'visibility' => 'public'])['id'];
    foreach ([$b, $c, $d] as $u) {
        PostService::react($u, $p, 'like', true);
    }
    PostService::comment($b, $p, ['body' => 'Γεια']);
    GraphService::follow($c, $a);
    [$flat] = N::list($a, null, null);
    check_same([5, 5], [count($flat), N::unreadCount($a)]);
    check(!isset($flat[0]['count']), 'the old shape is the old shape');
    [$items] = N::list($a, null, null, true);
    check_same(['new_follower', 'post_comment', 'post_reaction'], array_column($items, 'type'));
    check_same([1, 1, 3], array_column($items, 'count'));
    check_same([$d, $c], [$items[2]['actor']['id'], $items[2]['others'][0]['id']], 'the newest first');
    check_same(3, N::unreadCount($a, true));
    N::markRead($a, [$items[2]['id']]);
    check_same([2, 2], [N::unreadCount($a), N::unreadCount($a, true)], 'reading one reads what it stands for');
    GraphService::block($a, $d);
    [$items] = N::list($a, null, null, true);
    $reaction = array_values(array_filter($items, static fn ($i) => $i['type'] === 'post_reaction'))[0];
    check_same([$c, 2], [$reaction['actor']['id'], $reaction['count']], 'a blocked person leaves the group, not the whole group');
    // Pages follow on without repeating a group.
    [$one, $next] = N::list($a, null, 1, true);
    [$two] = N::list($a, $next, 5, true);
    check_same(array_column($items, 'id'), array_merge(array_column($one, 'id'), array_column($two, 'id')));
});

if ($logBefore !== null) {
    file_put_contents($log, $logBefore);
} elseif (is_file($log)) {
    unlink($log);
}
Config::set('push.driver', $driverBefore);
drop_orphan_push_jobs();
cleanup_test_users();
