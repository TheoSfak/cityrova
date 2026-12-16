<?php

declare(strict_types=1);

/*
 * Eligibility gates (group walks, clubs, guide applications), XP levels, and admin review / overrides.
 */

use Cityrova\Core\Database;
use Cityrova\Modules\Account\EligibilityService;
use Cityrova\Modules\Points\PointsService;
use Cityrova\Modules\Walk\Geo;
use Cityrova\Modules\Walk\PlannedRouteService;

require_once dirname(__DIR__) . '/Support/fixtures.php';
require_once dirname(__DIR__) . '/Support/http.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: HTTP tests run only with APP_ENV=development)\n";
    return;
}

$base = rtrim((string) (getenv('TEST_BASE_URL') ?: config('app.url')), '/');
Database::execute('DELETE FROM rate_limits');
cleanup_test_users();

$password = 'Elig-Test-' . bin2hex(random_bytes(3));
$uid = make_user('elig', 'public', $password, false);
$other = make_user('eligother', 'public', $password, false);

$token = http('POST', "$base/api/v1/auth/login", ['email' => user_email($uid), 'password' => $password])['json']['data']['tokens']['access_token'];
$tokOther = http('POST', "$base/api/v1/auth/login", ['email' => user_email($other), 'password' => $password])['json']['data']['tokens']['access_token'];
$h = ['Authorization' => 'Bearer ' . $token];
$hOther = ['Authorization' => 'Bearer ' . $tokOther];

$addValidWalk = static function (int $userId, int $meters = 1500): int {
    return Database::insert(
        "INSERT INTO walking_sessions (user_id, client_session_id, status, validation_status, distance_meters, active_duration_seconds, started_at, finished_at, city_id, created_at, updated_at)
         VALUES (:u, :cid, 'completed', 'valid', :m, 900, UTC_TIMESTAMP() - INTERVAL 1 HOUR, UTC_TIMESTAMP(), 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        ['u' => $userId, 'cid' => 'elig-' . bin2hex(random_bytes(6)), 'm' => $meters]
    );
};

T::test('XP levels compute accurately and show publicly without leaking raw XP points', function () use ($base, $h, $hOther, $uid, $addValidWalk) {
    check_same(1, PointsService::levelFromXp(0)['level']);
    check_same(2, PointsService::levelFromXp(30)['level']);
    check_same(3, PointsService::levelFromXp(100)['level']);
    check_same(10, PointsService::levelFromXp(12000)['level']);

    $sid = $addValidWalk($uid, 3000);
    PointsService::award($uid, 'walk_completed', 'walk_session', $sid, 'e-' . $sid, 35); // >= 30 XP -> Level 2

    $me = http('GET', "$base/api/v1/profile/me", null, $h)['json']['data'];
    check_same(2, $me['profile']['level']);
    check_same(2, $me['profile']['xp_level']['level']);
    check_same(35, $me['profile']['xp_level']['xp']);

    $pub = http('GET', "$base/api/v1/users/{$uid}", null, $hOther)['json']['data'];
    check_same(2, $pub['level'], 'other users see XP level badge');
    check(!array_key_exists('xp_level', $pub), 'raw XP stays private to owner');
});

T::test('eligibility gates progressively unlock group walks, clubs & guide applications', function () use ($base, $h, $uid, $password, $addValidWalk) {
    $eventPayload = [
        'title' => 'E2E Gate Test Walk',
        'city_id' => 1,
        'visibility' => 'public',
        'meeting_point_label' => 'Plateia',
        'meeting_lat' => 35.3387,
        'meeting_lng' => 25.1442,
        'starts_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400),
        'expected_duration_minutes' => 45,
        'public_place_confirmed' => true,
    ];

    // 1. After 1 walk ($addValidWalk from previous test): private walk allowed, public walk, club & guide blocked (403)
    $elig = http('GET', "$base/api/v1/profile/me/eligibility", null, $h);
    check_same(200, $elig['status']);
    check_same(true, $elig['json']['data']['event_private']['eligible']);
    check_same(false, $elig['json']['data']['event_public']['eligible']);
    check_same(false, $elig['json']['data']['club']['eligible']);
    check_same(false, $elig['json']['data']['guide']['eligible']);

    $blockedPublic = http('POST', "$base/api/v1/walk-events", $eventPayload, $h);
    check_same(403, $blockedPublic['status']);
    check_same('ELIGIBILITY_REQUIRED', $blockedPublic['json']['error']['code']);

    $privOk = http('POST', "$base/api/v1/walk-events", ['visibility' => 'private'] + $eventPayload, $h);
    check_same(201, $privOk['status']);

    check_same(403, http('POST', "$base/api/v1/clubs", ['name' => 'E2E Blocked Club', 'city_id' => 1], $h)['status']);
    check_same(403, http('POST', "$base/api/v1/guide-applications", ['pitch' => 'Long enough guide application pitch text here.'], $h)['status']);

    // 2. Unlock 1 social co-walk achievement -> unlocks public group walk, club still needs 5 walks
    Database::insert(
        "INSERT INTO user_achievements (user_id, code, unlocked_at) VALUES (:u, 'first_co_walk', UTC_TIMESTAMP())",
        ['u' => $uid]
    );
    check_same(201, http('POST', "$base/api/v1/walk-events", $eventPayload, $h)['status']);
    check_same(403, http('POST', "$base/api/v1/clubs", ['name' => 'E2E Still Locked', 'city_id' => 1], $h)['status']);

    // 3. Add 4 more valid walks (total 5) -> unlocks Walking Club creation
    for ($i = 0; $i < 4; $i++) {
        $addValidWalk($uid, 1200);
    }
    $clubOk = http('POST', "$base/api/v1/clubs", ['name' => 'E2E Eligible Club', 'city_id' => 1, 'visibility' => 'public'], $h);
    check_same(201, $clubOk['status']);
    check_same(403, http('POST', "$base/api/v1/guide-applications", ['pitch' => 'Still need 10 walks and a planned route first.'], $h)['status']);

    // 4. Add 5 more valid walks (total 10) + 1 planned route -> unlocks guide self-application
    for ($i = 0; $i < 5; $i++) {
        $addValidWalk($uid, 1500);
    }
    $line = [[35.3387, 25.1342], [35.3387, 25.1386]];
    $plan = PlannedRouteService::create($uid, [
        'title' => 'E2E Guide Pitch Route',
        'waypoints' => $line,
        'polyline' => Geo::encode($line),
    ]);
    $appRes = http('POST', "$base/api/v1/guide-applications", [
        'pitch' => 'Ιστορικές απογευματινές βόλτες στο κέντρο και το παλιό λιμάνι.',
        'sample_topics' => 'Ιστορία, Αρχιτεκτονική',
    ], $h);
    check_same(201, $appRes['status']);
    check_same('pending', $appRes['json']['data']['status']);
    check_same(409, http('POST', "$base/api/v1/guide-applications", ['pitch' => 'Duplicate pending submission test text.'], $h)['status']);

    // 5. Admin reviews & approves application on /admin/guide-applications/{id}/review -> guide unlocked + notified
    $adminEmail = (string) env('DEV_ADMIN_EMAIL', '');
    $adminPassword = (string) env('DEV_ADMIN_PASSWORD', '');
    if ($adminEmail !== '' && $adminPassword !== '') {
        $jar = tempnam(sys_get_temp_dir(), 'elig_adm');
        $loginPage = http('GET', "$base/admin/login", null, [], null, $jar);
        preg_match('/name="_csrf" value="([^"]+)"/', $loginPage['body'], $m);
        http('POST', "$base/admin/login", null, [], ['email' => $adminEmail, 'password' => $adminPassword, '_csrf' => $m[1]], $jar);

        $toursPage = http('GET', "$base/admin/tours", null, ['Accept' => 'text/html'], null, $jar);
        check_same(200, $toursPage['status']);
        check(str_contains($toursPage['body'], 'Αιτήσεις ξεναγών'), 'guide applications section visible');
        preg_match('/name="_csrf" value="([^"]+)"/', $toursPage['body'], $mc);

        $appId = $appRes['json']['data']['id'];
        check_same(303, http('POST', "$base/admin/guide-applications/{$appId}/review", null, [], ['_csrf' => $mc[1], 'decision' => 'approve'], $jar)['status']);

        $meAfter = http('GET', "$base/api/v1/profile/me", null, $h)['json']['data'];
        check_same(true, $meAfter['profile']['guide'], 'user promoted to verified guide');
        $notes = array_column(http('GET', "$base/api/v1/notifications", null, $h)['json']['data'], 'type');
        check(in_array('guide_approved', $notes, true), 'guide_approved notification delivered');

        // Admin trusted-creator toggle on a 0-walk user
        $user0 = make_user('eligzero', 'public', $password, false);
        $tok0 = http('POST', "$base/api/v1/auth/login", ['email' => user_email($user0), 'password' => $password])['json']['data']['tokens']['access_token'];
        $h0 = ['Authorization' => 'Bearer ' . $tok0];
        check_same(403, http('POST', "$base/api/v1/clubs", ['name' => 'E2E Untrusted Zero', 'city_id' => 1], $h0)['status']);
        $uPage = http('GET', "$base/admin/users/{$user0}", null, ['Accept' => 'text/html'], null, $jar);
        preg_match('/name="_csrf" value="([^"]+)"/', $uPage['body'], $mu);
        check_same(303, http('POST', "$base/admin/users/{$user0}/creator-trust", null, [], ['_csrf' => $mu[1], 'action' => 'grant'], $jar)['status']);
        check_same(201, http('POST', "$base/api/v1/clubs", ['name' => 'E2E Trusted Club', 'city_id' => 1], $h0)['status']);
        @unlink($jar);
    }

    Database::execute('DELETE FROM planned_routes WHERE id = :id', ['id' => $plan['id']]);
});

cleanup_test_users();
Database::execute('DELETE FROM rate_limits');
