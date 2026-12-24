<?php

declare(strict_types=1);

/*
 * Phase 8 against the running site: English pages (?lang=, cookie, browser, hreflang,
 * Content-Language), the API in the app's language, the direct-message, live-location and
 * challenge APIs end to end, and the admin challenges page (permission, CSRF, Athens time, km).
 */

use Cityrova\Core\Database;
use Cityrova\Modules\Admin\RoleService;
use Cityrova\Modules\Link\DeepLinkService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Walk\WalkSessionService;

require_once dirname(__DIR__) . '/Support/fixtures.php';
require_once dirname(__DIR__) . '/Support/http.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: HTTP tests run only with APP_ENV=development)\n";
    return;
}

$base = rtrim((string) (getenv('TEST_BASE_URL') ?: config('app.url')), '/');
Database::execute('DELETE FROM rate_limits');
cleanup_test_users();
$jobsBefore = (int) Database::fetchValue('SELECT COALESCE(MAX(id), 0) FROM jobs');
$password = 'Pmapi-' . bin2hex(random_bytes(4));

function pa_login(string $base, int $userId, string $password, string $lang = 'el'): string
{
    $r = http('POST', "$base/api/v1/auth/login", ['email' => user_email($userId), 'password' => $password], ['Accept-Language' => $lang]);
    check_same(200, $r['status'], 'login');
    return $r['json']['data']['tokens']['access_token'];
}

function pa_auth(string $token, string $lang = 'el'): array
{
    return ['Authorization' => 'Bearer ' . $token, 'Accept-Language' => $lang];
}

T::test('english site: ?lang=en is remembered, hreflang, Content-Language, browser language', function () use ($base) {
    $el = http('GET', "$base/", null, ['Accept' => 'text/html', 'Accept-Language' => 'el-GR']);
    check_same(200, $el['status']);
    check_same('el', $el['headers']['content-language'] ?? null);
    check(str_contains($el['body'], '<html lang="el"'), 'Greek page');
    check(str_contains($el['body'], 'hreflang="en"') && str_contains($el['body'], 'hreflang="x-default"'), 'alternates');
    check(str_contains($el['body'], 'og:locale" content="el_GR"'));
    check(str_contains($el['headers']['vary'] ?? '', 'Accept-Language'), 'Vary');

    $browser = http('GET', "$base/", null, ['Accept' => 'text/html', 'Accept-Language' => 'en-US,en;q=0.9']);
    check_same('en', $browser['headers']['content-language'] ?? null, 'an English browser gets English');
    check(str_contains($browser['body'], '<html lang="en"') && str_contains($browser['body'], 'og:locale" content="en_GB"'));
    check(!preg_match('/\p{Greek}{4,}/u', strip_tags(preg_replace('#<(script|style)\b.*?</\1>#s', '', preg_replace('#<a[^>]*lang="el"[^>]*>.*?</a>#s', '', $browser['body'])))), 'no Greek text on the English home page');

    $jar = tempnam(sys_get_temp_dir(), 'pal');
    $asked = http('GET', "$base/?lang=en", null, ['Accept' => 'text/html', 'Accept-Language' => 'el'], null, $jar);
    check_same('en', $asked['headers']['content-language'] ?? null, '?lang=en wins over the browser');
    $next = http('GET', "$base/privacy", null, ['Accept' => 'text/html', 'Accept-Language' => 'el'], null, $jar);
    check_same('en', $next['headers']['content-language'] ?? null, 'remembered in a cookie');
    check(str_contains($next['body'], 'Privacy'), 'English privacy policy');
    check(str_contains($next['body'], 'hreflang="el"'), 'switch back offered');
    $back = http('GET', "$base/terms?lang=el", null, ['Accept' => 'text/html'], null, $jar);
    check_same('el', $back['headers']['content-language'] ?? null);
    check_same('el', http('GET', "$base/safety", null, ['Accept' => 'text/html', 'Accept-Language' => 'en'], null, $jar)['headers']['content-language'] ?? null, 'the cookie beats the browser');
    @unlink($jar);
    check_same('el', http('GET', "$base/?lang=xx", null, ['Accept' => 'text/html', 'Accept-Language' => 'el'])['headers']['content-language'] ?? null, 'unknown language ignored');
    check_same('el', http('GET', "$base/admin/login?lang=en", null, ['Accept' => 'text/html', 'Accept-Language' => 'en'])['headers']['content-language'] ?? 'el', 'admin stays Greek');
});

T::test('iOS: /.well-known/apple-app-site-association is JSON with no redirect', function () use ($base) {
    $r = http('GET', "$base/.well-known/apple-app-site-association");
    check_same(200, $r['status'], 'served directly (Apple does not follow redirects)');
    check(str_starts_with($r['headers']['content-type'] ?? '', 'application/json'), 'application/json');
    check_same(DeepLinkService::appleAssociation((array) config('app.ios_app_ids', [])), $r['json']);
});

T::test('english API: errors in the app\'s language; the account remembers it', function () use ($base, $password) {
    $u = make_user('paen', 'public', $password);
    $tok = pa_login($base, $u, $password, 'en-GB');
    $r = http('GET', "$base/api/v1/challenges/999999999", null, pa_auth($tok, 'en-GB'));
    check_same([404, 'Challenge not found.'], [$r['status'], $r['json']['error']['message'] ?? null]);
    check_same('en', Database::fetchValue('SELECT locale FROM users WHERE id = :id', ['id' => $u]), 'pushes and emails will follow it');
    check_same('en', http('GET', "$base/api/v1/profile/me", null, pa_auth($tok, 'en'))['json']['data']['locale'] ?? null);
    $el = http('GET', "$base/api/v1/challenges/999999999", null, pa_auth($tok, 'el'));
    check_same('Η πρόκληση δεν βρέθηκε.', $el['json']['error']['message'] ?? null);
    check_same('el', Database::fetchValue('SELECT locale FROM users WHERE id = :id', ['id' => $u]));
});

T::test('API direct messages: profile button, open, send, poll, read, unread badge, mute, delete, clear', function () use ($base, $password) {
    $a = make_user('pama', 'public', $password);
    $b = make_user('pamb', 'public', $password);
    $s = make_user('pams', 'public', $password);
    GraphService::follow($a, $b);
    GraphService::follow($b, $a);
    [$ta, $tb, $ts] = [pa_login($base, $a, $password), pa_login($base, $b, $password), pa_login($base, $s, $password)];

    check_same(true, http('GET', "$base/api/v1/users/$b", null, pa_auth($ta))['json']['data']['can_message'] ?? null, 'buddies see Message');
    check_same(false, http('GET', "$base/api/v1/users/$b", null, pa_auth($ts))['json']['data']['can_message'] ?? null);
    $no = http('POST', "$base/api/v1/conversations", ['user_id' => $b], pa_auth($ts));
    check_same([403, 'MESSAGES_NOT_ALLOWED'], [$no['status'], $no['json']['error']['code'] ?? null]);

    $open = http('POST', "$base/api/v1/conversations", ['user_id' => $b], pa_auth($ta));
    check_same(201, $open['status']);
    $cid = $open['json']['data']['id'];
    check_same($b, $open['json']['data']['with']['id']);
    $m1 = http('POST', "$base/api/v1/conversations/$cid/messages", ['body' => 'Βόλτα στις 7;'], pa_auth($ta));
    check_same(201, $m1['status']);
    check_same(422, http('POST', "$base/api/v1/conversations/$cid/messages", ['body' => ''], pa_auth($ta))['status']);

    $badge = http('GET', "$base/api/v1/conversations/unread-count", null, pa_auth($tb));
    check_same(1, $badge['json']['data']['unread_count']);
    $inbox = http('GET', "$base/api/v1/conversations", null, pa_auth($tb));
    check_same([$cid, 1, 1], [$inbox['json']['data'][0]['id'], $inbox['json']['data'][0]['unread_count'], $inbox['json']['meta']['unread_count']]);

    $thread = http('GET', "$base/api/v1/conversations/$cid/messages", null, pa_auth($tb));
    check_same(['Βόλτα στις 7;', 2000, true], [$thread['json']['data'][0]['body'], $thread['json']['meta']['poll_after_ms'], $thread['json']['meta']['can_send']]);
    $last = $thread['json']['meta']['last_id'];
    check_same(0, http('GET', "$base/api/v1/conversations/unread-count", null, pa_auth($tb))['json']['data']['unread_count']);
    $poll = http('GET', "$base/api/v1/conversations/$cid/messages?after_id=$last", null, pa_auth($ta));
    check_same([[], $last], [$poll['json']['data'], $poll['json']['meta']['other_read_through_id']], 'nothing new; b has read it');

    check_same(404, http('GET', "$base/api/v1/conversations/$cid/messages", null, pa_auth($ts))['status'], 'a stranger cannot read it');
    check_same(403, http('DELETE', "$base/api/v1/conversations/$cid/messages/{$m1['json']['data']['id']}", null, pa_auth($tb))['status'], 'only the sender deletes');
    check_same(true, http('PATCH', "$base/api/v1/conversations/$cid", ['muted' => true], pa_auth($tb))['json']['data']['muted']);
    check_same(200, http('DELETE', "$base/api/v1/conversations/$cid/messages/{$m1['json']['data']['id']}", null, pa_auth($ta))['status']);
    check_same(true, http('GET', "$base/api/v1/conversations/$cid/messages", null, pa_auth($tb))['json']['data'][0]['deleted']);
    check_same(200, http('DELETE', "$base/api/v1/conversations/$cid", null, pa_auth($tb))['status']);
    check_same([], http('GET', "$base/api/v1/conversations", null, pa_auth($tb))['json']['data'], 'cleared');

    $report = http('POST', "$base/api/v1/reports", ['target_type' => 'dm_message', 'target_id' => $m1['json']['data']['id'], 'reason' => 'spam'], pa_auth($ts));
    check_same(404, $report['status'], 'outsiders cannot report a message');
});

T::test('API live location: share with a buddy, follow on the map, stop', function () use ($base, $password) {
    $w = make_user('palw', 'public', $password);
    $v = make_user('palv', 'public', $password);
    $s = make_user('pals', 'public', $password);
    GraphService::follow($w, $v);
    GraphService::follow($v, $w);
    [$tw, $tv, $ts] = [pa_login($base, $w, $password), pa_login($base, $v, $password), pa_login($base, $s, $password)];

    $start = http('POST', "$base/api/v1/walk-sessions", ['client_session_id' => 'e2e-pal-' . bin2hex(random_bytes(4)), 'started_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 60)], pa_auth($tw));
    check_same(201, $start['status']);
    $sid = $start['json']['data']['id'];
    $batch = http('POST', "$base/api/v1/walk-sessions/$sid/points:batch", ['points' => [[
        'client_point_id' => 'x1', 'lat' => 35.338712, 'lng' => 25.134249, 'recorded_at' => gmdate('Y-m-d\TH:i:s', time() - 10) . '.000Z', 'accuracy' => 6, 'sequence_number' => 0,
    ]]], pa_auth($tw));
    check(in_array($batch['status'], [200, 201, 202], true), 'points uploaded: ' . $batch['status']);

    check_same(422, http('PUT', "$base/api/v1/walk-sessions/$sid/live-location", ['viewer_ids' => [$s]], pa_auth($tw))['status'], 'buddies only');
    $share = http('PUT', "$base/api/v1/walk-sessions/$sid/live-location", ['viewer_ids' => [$v]], pa_auth($tw));
    check_same([200, true, []], [$share['status'], $share['json']['data']['active'], $share['json']['data']['skipped_ids']]);
    // One person who is not a buddy (any more) does not keep the others from seeing the walk.
    $mixed = http('PUT', "$base/api/v1/walk-sessions/$sid/live-location", ['viewer_ids' => [$s, $v]], pa_auth($tw));
    check_same([200, [$s], [$v]], [$mixed['status'], $mixed['json']['data']['skipped_ids'],
        array_map(static fn ($x) => $x['user']['id'], $mixed['json']['data']['viewers'])], 'the buddy sees it, the other is named');
    check_same([], http('GET', "$base/api/v1/live-locations", null, pa_auth($ts))['json']['data'], 'the one left out sees nothing');
    $list = http('GET', "$base/api/v1/live-locations", null, pa_auth($tv));
    check_same([$sid, 20000], [$list['json']['data'][0]['session_id'] ?? null, $list['json']['meta']['poll_after_ms'] ?? null]);
    $seen = http('GET', "$base/api/v1/live-locations/$sid", null, pa_auth($tv));
    check_same(['live', 35.3387, 25.1342], [$seen['json']['data']['state'], $seen['json']['data']['position']['lat'], $seen['json']['data']['position']['lng']], 'rounded');
    check(!str_contains($seen['body'], '35.338712'), 'never the raw point');
    check_same(404, http('GET', "$base/api/v1/live-locations/$sid", null, pa_auth($ts))['status']);
    check_same(1, (int) Database::fetchValue("SELECT COUNT(*) FROM notifications WHERE user_id = :u AND event_type = 'live_location_shared'", ['u' => $v]));

    check_same(200, http('DELETE', "$base/api/v1/live-locations/$sid", null, pa_auth($tv))['status']);
    check_same(404, http('GET', "$base/api/v1/live-locations/$sid", null, pa_auth($tv))['status'], 'the viewer stopped following');
    http('PUT', "$base/api/v1/walk-sessions/$sid/live-location", ['viewer_ids' => [$v]], pa_auth($tw));
    check_same(200, http('GET', "$base/api/v1/live-locations/$sid", null, pa_auth($tv))['status']);
    check_same(200, http('POST', "$base/api/v1/walk-sessions/$sid/cancel", null, pa_auth($tw))['status']);
    check_same(404, http('GET', "$base/api/v1/live-locations/$sid", null, pa_auth($tv))['status'], 'the walk ended');
    check_same([], http('GET', "$base/api/v1/live-locations", null, pa_auth($tv))['json']['data']);
});

T::test('API challenges: create with invitations, join, leaderboard, leave', function () use ($base, $password) {
    $a = make_user('paca', 'public', $password);
    $b = make_user('pacb', 'public', $password);
    $s = make_user('pacs', 'public', $password);
    GraphService::follow($a, $b);
    GraphService::follow($b, $a);
    [$ta, $tb, $ts] = [pa_login($base, $a, $password), pa_login($base, $b, $password), pa_login($base, $s, $password)];
    $input = ['kind' => 'buddies', 'title' => 'E2E 10 βόλτες', 'metric' => 'walks', 'goal_value' => 10,
        'starts_at' => gmdate('Y-m-d\TH:i:s\Z', time()), 'ends_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 14 * 86400)];
    check_same(422, http('POST', "$base/api/v1/challenges", $input + ['invite_ids' => [$s]], pa_auth($ta))['status']);
    $created = http('POST', "$base/api/v1/challenges", $input + ['invite_ids' => [$b]], pa_auth($ta));
    check_same(201, $created['status']);
    $id = $created['json']['data']['id'];
    check_same([$id], array_column(http('GET', "$base/api/v1/challenges?filter=available", null, pa_auth($tb))['json']['data'], 'id'));
    check_same(404, http('GET', "$base/api/v1/challenges/$id", null, pa_auth($ts))['status']);
    check_same(404, http('POST', "$base/api/v1/challenges/$id/join", null, pa_auth($ts))['status']);
    $join = http('POST', "$base/api/v1/challenges/$id/join", ['show_on_leaderboard' => true], pa_auth($tb));
    check_same([200, 'joined', 2], [$join['status'], $join['json']['data']['me']['status'], $join['json']['data']['participant_count']]);
    check_same(2, count($join['json']['data']['leaderboard']['entries']));
    check_same(false, http('PATCH', "$base/api/v1/challenges/$id/participation", ['show_on_leaderboard' => false], pa_auth($tb))['json']['data']['me']['show_on_leaderboard']);
    check_same(403, http('POST', "$base/api/v1/challenges/$id/cancel", null, pa_auth($tb))['status']);
    check_same(200, http('DELETE', "$base/api/v1/challenges/$id/participation", null, pa_auth($tb))['status']);
    check_same(404, http('GET', "$base/api/v1/challenges/$id", null, pa_auth($tb))['status'], 'gone once you leave a buddies challenge');
    check_same('cancelled', http('POST', "$base/api/v1/challenges/$id/cancel", null, pa_auth($ta))['json']['data']['state']);
});

T::test('admin challenges: permission, CSRF, Athens time and km, status changes', function () use ($base, $password) {
    $admin = make_user('paadm', 'private', $password);
    RoleService::grant($admin, 'admin', null);
    $mod = make_user('pamod', 'private', $password);
    RoleService::grant($mod, 'moderator', null);
    $login = static function (int $userId) use ($base, $password): string {
        $jar = tempnam(sys_get_temp_dir(), 'pac');
        $form = http('GET', "$base/admin/login", null, [], null, $jar);
        preg_match('/name="_csrf" value="([^"]+)"/', $form['body'], $m);
        check_same(303, http('POST', "$base/admin/login", null, [], ['email' => user_email($userId), 'password' => $password, '_csrf' => $m[1]], $jar)['status']);
        return $jar;
    };
    $modJar = $login($mod);
    check_same(403, http('GET', "$base/admin/challenges", null, ['Accept' => 'text/html'], null, $modJar)['status'], 'moderators cannot');
    @unlink($modJar);

    $jar = $login($admin);
    $page = http('GET', "$base/admin/challenges", null, ['Accept' => 'text/html'], null, $jar);
    check_same(200, $page['status']);
    preg_match('/name="_csrf" value="([^"]+)"/', $page['body'], $m);
    $title = 'E2E Επίσημη ' . bin2hex(random_bytes(2));
    $fields = ['title' => $title, 'description' => 'Δέκα χιλιόμετρα τον Ιούνιο.', 'metric' => 'distance', 'goal_value' => '10.5',
        'starts_at' => date('Y') + 1 . '-06-01T00:00', 'ends_at' => date('Y') + 1 . '-06-30T23:59', 'city_id' => ''];
    check_same(403, http('POST', "$base/admin/challenges", null, ['Accept' => 'text/html'], $fields + ['_csrf' => 'nope'], $jar)['status'], 'CSRF');
    check_same(303, http('POST', "$base/admin/challenges", null, ['Accept' => 'text/html'], $fields + ['_csrf' => $m[1]], $jar)['status']);
    $row = Database::fetch('SELECT * FROM challenges WHERE title = :t', ['t' => $title]);
    check_same(['official', 10500, (date('Y') + 1) . '-05-31 21:00:00'], [$row['kind'], (int) $row['goal_value'], $row['starts_at']], 'Athens midnight is 21:00 UTC in summer; km to metres');
    check((bool) Database::fetchValue("SELECT 1 FROM audit_logs WHERE action = 'challenge.create' AND target_id = :id", ['id' => $row['id']]), 'audited');

    $bad = http('POST', "$base/admin/challenges", null, ['Accept' => 'text/html'], ['_csrf' => $m[1], 'title' => 'x'] + $fields, $jar);
    check_same(303, $bad['status']);
    check(str_contains(http('GET', "$base/admin/challenges", null, ['Accept' => 'text/html'], null, $jar)['body'], 'class="error"'), 'field errors shown');

    check_same(303, http('POST', "$base/admin/challenges/{$row['id']}/status", null, ['Accept' => 'text/html'], ['_csrf' => $m[1], 'status' => 'removed'], $jar)['status']);
    check_same('removed', Database::fetchValue('SELECT status FROM challenges WHERE id = :id', ['id' => $row['id']]));
    check_same(404, http('POST', "$base/admin/challenges/999999999/status", null, ['Accept' => 'text/html'], ['_csrf' => $m[1], 'status' => 'removed'], $jar)['status']);
    Database::execute('DELETE FROM challenges WHERE id = :id', ['id' => $row['id']]);
    Database::execute("DELETE FROM audit_logs WHERE target_type = 'challenge' AND target_id = :id", ['id' => $row['id']]);
    @unlink($jar);
});

Database::execute("DELETE FROM jobs WHERE id > :id AND job IN ('walk.process', 'walk.remask', 'push.notifications', 'dm.push', 'og.render', 'mail.send')", ['id' => $jobsBefore]);
cleanup_test_users();
Database::execute('DELETE FROM rate_limits');
