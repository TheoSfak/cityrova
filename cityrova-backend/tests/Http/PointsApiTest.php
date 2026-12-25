<?php

declare(strict_types=1);

/*
 * Phase 9 step 9 against the running site: GET /points, GET /achievements and
 * POST /achievements/{code}/post end to end, the privacy setting, the profile field and the
 * notice in the person's language.
 */

use Cityrova\Core\Database;
use Cityrova\Modules\Points\PointsService;

require_once dirname(__DIR__) . '/Support/fixtures.php';
require_once dirname(__DIR__) . '/Support/http.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: HTTP tests run only with APP_ENV=development)\n";
    return;
}

$base = rtrim((string) (getenv('TEST_BASE_URL') ?: config('app.url')), '/');
Database::execute('DELETE FROM rate_limits');
cleanup_test_users();
$password = 'Ptapi-' . bin2hex(random_bytes(4));

function pt_token(string $base, int $userId, string $password): string
{
    $r = http('POST', "$base/api/v1/auth/login", ['email' => user_email($userId), 'password' => $password]);
    check_same(200, $r['status'], 'login');
    return $r['json']['data']['tokens']['access_token'];
}

function pt_walk(int $userId, int $metres): int
{
    $start = gmdate('Y-m-d H:i:s', time() - 7200);
    $end = gmdate('Y-m-d H:i:s', time() - 4800);
    return Database::insert(
        "INSERT INTO walking_sessions (user_id, client_session_id, status, finish_reason, started_at, finished_at, last_activity_at,
            active_duration_seconds, distance_meters, visibility, validation_status, created_at, updated_at)
         VALUES (:u, :c, 'completed', 'user', :s, :e, :e2, 2400, :d, 'private', 'valid', UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        ['u' => $userId, 'c' => 'e2e-pt-' . bin2hex(random_bytes(6)), 's' => $start, 'e' => $end, 'e2' => $end, 'd' => $metres]
    );
}

T::test('points API: the owner\'s total, today and history; nobody else\'s; sign-in required', function () use ($base, $password) {
    $u = make_user('ptown', 'public', $password);
    $t = pt_token($base, $u, $password);
    $h = ['Authorization' => 'Bearer ' . $t];
    $empty = http('GET', "$base/api/v1/points", null, $h);
    check_same(200, $empty['status']);
    check_same([0, 0, []], [$empty['json']['data']['total'], $empty['json']['data']['today'], $empty['json']['data']['items']]);

    PointsService::walkProcessed(pt_walk($u, 3200));
    PointsService::walkProcessed(pt_walk($u, 1000));
    $r = http('GET', "$base/api/v1/points?limit=1", null, $h);
    check_same([28, 28], [$r['json']['data']['total'], $r['json']['data']['today']]);
    check_same([['walk_completed', 12]], array_map(static fn ($i) => [$i['reason'], $i['points']], $r['json']['data']['items']));
    $next = $r['json']['meta']['next_cursor'] ?? null;
    check($next !== null, 'a next page');
    $r2 = http('GET', "$base/api/v1/points?limit=1&cursor=" . urlencode((string) $next), null, $h);
    check_same([16], array_column($r2['json']['data']['items'], 'points'));

    check_same(401, http('GET', "$base/api/v1/points")['status']);
    check_same(401, http('GET', "$base/api/v1/achievements")['status']);
    check_same(401, http('POST', "$base/api/v1/achievements/first_walk/post", [])['status']);
    // There is no way to ask for someone else's points.
    check_same(404, http('GET', "$base/api/v1/users/{$u}/points", null, $h)['status']);
});

T::test('achievements API: list with progress, setting, profile field, share once, English notice', function () use ($base, $password) {
    $u = make_user('ptach', 'public', $password);
    $x = make_user('ptviewer', 'public', $password);
    $t = pt_token($base, $u, $password);
    $tx = pt_token($base, $x, $password);
    $h = ['Authorization' => 'Bearer ' . $t, 'Accept-Language' => 'en'];
    $hx = ['Authorization' => 'Bearer ' . $tx];

    // The app's language at its last call is the one notices are written in.
    check_same(200, http('GET', "$base/api/v1/profile/me", null, $h)['status']);
    PointsService::walkProcessed(pt_walk($u, 1500));
    $list = http('GET', "$base/api/v1/achievements", null, $h);
    check_same(200, $list['status']);
    $by = array_column($list['json']['data']['items'], null, 'code');
    check($by['first_walk']['unlocked_at'] !== null);
    check_same([1500, 10000], [$by['km_10']['progress'], $by['km_10']['goal']]);
    check_same(false, $list['json']['data']['show_on_profile']);

    $notes = http('GET', "$base/api/v1/notifications", null, $h);
    $unlocked = array_values(array_filter(
        array_map(static fn ($n) => ($n['type'] ?? '') === 'achievement_unlocked' ? ($n['data']['achievement'] ?? null) : null, $notes['json']['data'] ?? [])
    ));
    check(in_array('first_walk', $unlocked, true), 'first_walk notification sent');

    check_same(null, http('GET', "$base/api/v1/users/{$u}", null, $hx)['json']['data']['achievements']);
    $me = http('PATCH', "$base/api/v1/profile/me/privacy", ['show_achievements' => true], $h);
    check_same([200, true], [$me['status'], $me['json']['data']['privacy']['show_achievements']]);
    $seen = http('GET', "$base/api/v1/users/{$u}", null, $hx)['json']['data'];
    // The walk was two hours ago: run at night or early in the morning, it earns that badge too.
    check_same(['first_walk'], array_values(array_diff(array_column($seen['achievements'], 'code'), ['night_owl', 'early_bird', 'new_year'])));
    check(!array_key_exists('points', $seen));

    $locked = http('POST', "$base/api/v1/achievements/km_10/post", [], $h);
    check_same([404, 'NOT_FOUND'], [$locked['status'], $locked['json']['error']['code']]);
    check_same('This achievement was not found.', $locked['json']['error']['message']);
    check_same(404, http('POST', "$base/api/v1/achievements/" . rawurlencode("first_walk' OR 1") . '/post', [], $h)['status']);
    $bad = http('POST', "$base/api/v1/achievements/first_walk/post", ['visibility' => 'everyone'], $h);
    check_same(422, $bad['status']);
    $post = http('POST', "$base/api/v1/achievements/first_walk/post", ['visibility' => 'public', 'text' => 'My first!'], $h);
    check_same(201, $post['status']);
    check_same(['achievement', 'first_walk', 'My first!'], [$post['json']['data']['type'], $post['json']['data']['achievement'], $post['json']['data']['text']]);
    $again = http('POST', "$base/api/v1/achievements/first_walk/post", [], $h);
    check_same([409, 'ALREADY_SHARED'], [$again['status'], $again['json']['error']['code']]);
    $fromX = http('GET', "$base/api/v1/posts/{$post['json']['data']['id']}", null, $hx);
    check_same([200, 'first_walk'], [$fromX['status'], $fromX['json']['data']['achievement']]);
    check_same(404, http('POST', "$base/api/v1/achievements/first_walk/post", [], $hx)['status'], 'not the viewer\'s');

    // The public profile page on the website names the achievement of a public Achievement post.
    $username = (string) Database::fetchValue('SELECT username FROM user_profiles WHERE user_id = :u', ['u' => $u]);
    $page = http('GET', "$base/@{$username}?lang=en", null, ['Accept' => 'text/html']);
    check_same(200, $page['status']);
    check(str_contains($page['body'], 'New achievement: First walk') && str_contains($page['body'], 'My first!'), 'the public page shows the achievement');
});

cleanup_test_users();
