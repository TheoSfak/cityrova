<?php

declare(strict_types=1);

/*
 * End-to-end tests against the running site (default http://localhost/cityrova).
 * Covers CR-001 (email auth, JWT + refresh rotation), account deletion (CR-013), admin RBAC + CSRF.
 */

use Cityrova\Core\Database;
use Cityrova\Workers\Worker;

require_once dirname(__DIR__) . '/Support/http.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: HTTP tests run only with APP_ENV=development)\n";
    return;
}

$base = rtrim((string) (getenv('TEST_BASE_URL') ?: config('app.url')), '/');

/** Runs queued jobs and returns the newest link in mail sent to $to that matches $pathFragment. */
function mailed_link(string $to, string $pathFragment): string
{
    (new Worker(['mail'], 0))->run(true);
    $files = glob(CITYROVA_ROOT . '/storage/mail/*.eml') ?: [];
    rsort($files);
    foreach ($files as $file) {
        $raw = (string) file_get_contents($file);
        if (!str_contains($raw, 'To: <' . $to . '>')) {
            continue;
        }
        preg_match_all('/\r\n\r\n([A-Za-z0-9+\/=\r\n]+?)\r\n--/', $raw, $parts);
        foreach ($parts[1] as $b64) {
            $decoded = base64_decode(str_replace("\r\n", '', $b64));
            if (preg_match('#https?://[^\s"<]+' . preg_quote($pathFragment, '#') . '\?token=([A-Za-z0-9_-]+)#', (string) $decoded, $m)) {
                return $m[1];
            }
        }
    }
    throw new RuntimeException("No mail with {$pathFragment} for {$to}");
}

// Clean slate for rate limits and leftovers from a previous run (development database only).
Database::execute('DELETE FROM rate_limits');
$cleanup = static function (): void {
    Database::execute("DELETE FROM users WHERE email LIKE 'e2e-%@cityrova.test'");
};
$cleanup();

$run = bin2hex(random_bytes(3));
$email = "e2e-{$run}@cityrova.test";
$password = 'Walk-the-city-' . $run;
$username = 'e2e_' . $run;
$state = [];

T::test('health endpoint and JSON 404 envelope', function () use ($base) {
    check_same(200, http('GET', "$base/api/v1/health")['status']);
    $r = http('GET', "$base/api/v1/does-not-exist");
    check_same(404, $r['status']);
    check_same(false, $r['json']['success']);
    check_same('NOT_FOUND', $r['json']['error']['code']);
    check(strlen($r['json']['error']['request_id']) === 16, 'request_id present');
});

T::test('register validates 18+ and consents', function () use ($base, $email, $password, $username) {
    $r = http('POST', "$base/api/v1/auth/register", [
        'email' => $email, 'password' => $password, 'display_name' => 'E2E', 'username' => $username,
        'date_of_birth' => gmdate('Y-m-d', strtotime('-16 years')), 'accept_terms' => true, 'accept_privacy' => true,
    ]);
    check_same(422, $r['status']);
    check(isset($r['json']['error']['fields']['confirm_age_18']), 'age confirmation required');
    $r = http('POST', "$base/api/v1/auth/register", [
        'email' => $email, 'password' => $password, 'display_name' => 'E2E', 'username' => $username,
        'date_of_birth' => gmdate('Y-m-d', strtotime('-16 years')), 'accept_terms' => true, 'accept_privacy' => true, 'confirm_age_18' => true,
    ]);
    check_same(422, $r['status']);
    check(isset($r['json']['error']['fields']['date_of_birth']), 'minor rejected');
});

T::test('register returns 202 and does not reveal existing emails', function () use ($base, $email, $password, $username) {
    $payload = [
        'email' => $email, 'password' => $password, 'display_name' => 'Ελένη E2E', 'username' => $username,
        'date_of_birth' => '1990-04-02', 'city_id' => 1, 'accept_terms' => true, 'accept_privacy' => true, 'confirm_age_18' => true,
    ];
    $first = http('POST', "$base/api/v1/auth/register", $payload);
    check_same(202, $first['status'], 'first register');
    $again = http('POST', "$base/api/v1/auth/register", ['username' => $username . 'x'] + $payload);
    check_same(202, $again['status'], 'second register with same email');
    check_same($first['json']['data'], $again['json']['data'], 'identical responses');
});

T::test('the app sign-up screen: live username check, resend, English field errors, city chosen later', function () use ($base, $email, $password, $username, $run) {
    $taken = http('GET', "$base/api/v1/auth/username-available?username=$username");
    check_same(200, $taken['status']);
    check_same(false, $taken['json']['data']['available'], 'a registered username is taken');
    check_same(true, http('GET', "$base/api/v1/auth/username-available?username=free_{$run}")['json']['data']['available']);
    check_same(422, http('GET', "$base/api/v1/auth/username-available?username=A")['status'], 'a malformed one is refused');

    // The app sends Accept-Language; a minor's sign-up is refused with the message under the field, in English.
    $r = http('POST', "$base/api/v1/auth/register", [
        'email' => "e2e-{$run}-young@cityrova.test", 'password' => $password, 'display_name' => 'E2E', 'username' => "young_$run",
        'date_of_birth' => gmdate('Y-m-d', strtotime('-17 years')), 'city_id' => null,
        'accept_terms' => true, 'accept_privacy' => true, 'confirm_age_18' => true,
    ], ['Accept-Language' => 'en']);
    check_same(422, $r['status']);
    $message = (string) ($r['json']['error']['fields']['date_of_birth'][0] ?? $r['json']['error']['fields']['date_of_birth'] ?? '');
    check($message !== '' && !preg_match('/\p{Greek}/u', $message), 'English message for the date of birth: ' . $message);

    // "I will choose later": no city.
    $later = "e2e-{$run}-later@cityrova.test";
    check_same(202, http('POST', "$base/api/v1/auth/register", [
        'email' => $later, 'password' => $password, 'display_name' => 'E2E Later', 'username' => "later_$run",
        'date_of_birth' => '1991-05-06', 'city_id' => null, 'accept_terms' => true, 'accept_privacy' => true, 'confirm_age_18' => true,
    ])['status']);
    $row = Database::fetch('SELECT p.city_id, u.email_verified_at FROM users u JOIN user_profiles p ON p.user_id = u.id WHERE u.email = :e', ['e' => $later]);
    check($row !== null, 'account created');
    check_same(null, $row['city_id']);
    check_same(null, $row['email_verified_at'], 'waits for the email link');

    // "Send the link again" answers alike for a pending account and an unknown email.
    $known = http('POST', "$base/api/v1/auth/resend-verification", ['email' => $later]);
    $unknown = http('POST', "$base/api/v1/auth/resend-verification", ['email' => "nobody-$later"]);
    check_same(202, $known['status']);
    check_same($known['json']['data'], $unknown['json']['data'], 'no enumeration');
});

T::test('login blocked until email is verified, then verify link works', function () use ($base, $email, $password) {
    $r = http('POST', "$base/api/v1/auth/login", ['email' => $email, 'password' => $password]);
    check_same(403, $r['status']);
    check_same('EMAIL_NOT_VERIFIED', $r['json']['error']['code']);
    $token = mailed_link($email, '/verify-email');
    $page = http('GET', "$base/verify-email?token=$token", null, ['Accept' => 'text/html']);
    check_same(200, $page['status']);
    check(str_contains($page['body'], 'επιβεβαιώθηκε'), 'success page');
    check_same(400, http('GET', "$base/verify-email?token=$token")['status'], 'token single-use');
});

T::test('wrong password and unknown email give the same error', function () use ($base, $email) {
    $a = http('POST', "$base/api/v1/auth/login", ['email' => $email, 'password' => 'not-the-password']);
    $b = http('POST', "$base/api/v1/auth/login", ['email' => 'nobody-' . $email, 'password' => 'not-the-password']);
    check_same(401, $a['status']);
    check_same($a['json']['error']['code'], $b['json']['error']['code']);
    check_same($a['json']['error']['message'], $b['json']['error']['message']);
});

T::test('login issues JWT + refresh token; /profile/me hides nothing from owner only', function () use ($base, $email, $password, &$state) {
    $r = http('POST', "$base/api/v1/auth/login", ['email' => $email, 'password' => $password, 'device_name' => 'Pixel test']);
    check_same(200, $r['status']);
    $state['tokens'] = $r['json']['data']['tokens'];
    check_same('Bearer', $state['tokens']['token_type']);
    $me = http('GET', "$base/api/v1/profile/me", null, ['Authorization' => 'Bearer ' . $state['tokens']['access_token']]);
    check_same(200, $me['status']);
    check_same($email, $me['json']['data']['email']);
    check_same('private', $me['json']['data']['profile']['profile_visibility'], 'private by default');
    check_same('private', $me['json']['data']['privacy']['default_route_visibility'], 'routes private by default');
    check_same('heraklion', $me['json']['data']['profile']['city']['slug']);
});

T::test('API rejects missing/garbage bearer tokens', function () use ($base) {
    check_same(401, http('GET', "$base/api/v1/profile/me")['status']);
    check_same(401, http('GET', "$base/api/v1/profile/me", null, ['Authorization' => 'Bearer abc.def.ghi'])['status']);
});

T::test('profile update validates and persists', function () use ($base, &$state) {
    $auth = ['Authorization' => 'Bearer ' . $state['tokens']['access_token']];
    $bad = http('PATCH', "$base/api/v1/profile/me", ['profile_visibility' => 'everyone'], $auth);
    check_same(422, $bad['status']);
    $ok = http('PATCH', "$base/api/v1/profile/me", ['bio' => 'Βόλτες στο λιμάνι', 'profile_visibility' => 'public'], $auth);
    check_same(200, $ok['status']);
    check_same('Βόλτες στο λιμάνι', $ok['json']['data']['profile']['bio']);
    $p = http('PATCH', "$base/api/v1/profile/me/privacy", ['allow_walk_pings' => false], $auth);
    check_same(false, $p['json']['data']['privacy']['allow_walk_pings']);
});

T::test('refresh rotates tokens and detects reuse', function () use ($base, &$state) {
    $old = $state['tokens']['refresh_token'];
    $r = http('POST', "$base/api/v1/auth/refresh", ['refresh_token' => $old]);
    check_same(200, $r['status']);
    $new = $r['json']['data']['tokens'];
    check($new['refresh_token'] !== $old, 'rotated');
    $newer = http('POST', "$base/api/v1/auth/refresh", ['refresh_token' => $new['refresh_token']]);
    check_same(200, $newer['status'], 'the replacement was saved and used');
    $new = $newer['json']['data']['tokens'];
    $reuse = http('POST', "$base/api/v1/auth/refresh", ['refresh_token' => $old]);
    check_same(401, $reuse['status'], 'old token rejected');
    $afterReuse = http('POST', "$base/api/v1/auth/refresh", ['refresh_token' => $new['refresh_token']]);
    check_same(401, $afterReuse['status'], 'whole family revoked after reuse');
});

T::test('a replaced refresh token still works while its replacement was never used', function () use ($base, $email, $password) {
    $refresh = fn (string $t) => http('POST', "$base/api/v1/auth/refresh", ['refresh_token' => $t]);
    $login = fn () => http('POST', "$base/api/v1/auth/login", ['email' => $email, 'password' => $password])['json']['data']['tokens'];
    // The app closed before saving what it got, twice in a row: the old token goes on working.
    $first = $login()['refresh_token'];
    $lost = $refresh($first)['json']['data']['tokens']['refresh_token'];
    check_same(200, $refresh($first)['status'], 'the first replacement was lost');
    $again = $refresh($first);
    check_same(200, $again['status'], 'and the second');
    $kept = $again['json']['data']['tokens'];
    check_same(200, http('GET', "$base/api/v1/profile/me", null, ['Authorization' => 'Bearer ' . $kept['access_token']])['status']);
    $next = $refresh($kept['refresh_token']);
    check_same(200, $next['status'], 'the session goes on from the one that was kept');
    // Now that the replacement was used, the old one is refused and ends the session.
    check_same(401, $refresh($first)['status'], 'old token after its replacement was used');
    check_same(401, $refresh($next['json']['data']['tokens']['refresh_token'])['status'], 'the session is over');

    // Two holders: whoever comes second is refused, and both are out.
    $stolen = $login()['refresh_token'];
    $owner = $refresh($stolen)['json']['data']['tokens']['refresh_token'];
    $thief = $refresh($stolen)['json']['data']['tokens']['refresh_token'];
    check_same(401, $refresh($owner)['status'], 'a cancelled replacement is refused');
    check_same(401, $refresh($thief)['status'], 'and ends the other session too');

    // Signed out: the token before the last one does not bring the session back.
    $before = $login()['refresh_token'];
    $last = $refresh($before)['json']['data']['tokens'];
    check_same(200, http('POST', "$base/api/v1/auth/logout", ['refresh_token' => $last['refresh_token']], ['Authorization' => 'Bearer ' . $last['access_token']])['status']);
    check_same(401, $refresh($before)['status'], 'no way back after signing out');
    check($lost !== $kept['refresh_token'], 'each renewal gives a new token');
});

T::test('logout-all invalidates existing access tokens immediately', function () use ($base, $email, $password) {
    $login = http('POST', "$base/api/v1/auth/login", ['email' => $email, 'password' => $password]);
    $access = $login['json']['data']['tokens']['access_token'];
    $auth = ['Authorization' => 'Bearer ' . $access];
    $token = 'e2e-push-' . bin2hex(random_bytes(12));
    check_same(200, http('POST', "$base/api/v1/devices/push-token", ['token' => $token, 'platform' => 'android'], $auth)['status']);
    check_same(200, http('POST', "$base/api/v1/auth/logout-all", [], $auth)['status']);
    check_same(null, Database::fetchValue('SELECT 1 FROM notification_devices WHERE push_token = :t', ['t' => $token]), 'signing out everywhere stops pushes');
    check_same(401, http('GET', "$base/api/v1/profile/me", null, $auth)['status']);
    check_same(401, http('POST', "$base/api/v1/auth/refresh", ['refresh_token' => $login['json']['data']['tokens']['refresh_token']])['status']);
});

T::test('logout with the phone push token stops pushes to that phone only', function () use ($base, $email, $password) {
    $first = http('POST', "$base/api/v1/auth/login", ['email' => $email, 'password' => $password])['json']['data']['tokens'];
    $second = http('POST', "$base/api/v1/auth/login", ['email' => $email, 'password' => $password])['json']['data']['tokens'];
    $phone = 'e2e-push-a-' . bin2hex(random_bytes(12));
    $other = 'e2e-push-b-' . bin2hex(random_bytes(12));
    http('POST', "$base/api/v1/devices/push-token", ['token' => $phone, 'platform' => 'android'], ['Authorization' => 'Bearer ' . $first['access_token']]);
    http('POST', "$base/api/v1/devices/push-token", ['token' => $other, 'platform' => 'android'], ['Authorization' => 'Bearer ' . $second['access_token']]);
    $out = http('POST', "$base/api/v1/auth/logout", ['refresh_token' => $first['refresh_token'], 'push_token' => $phone], ['Authorization' => 'Bearer ' . $first['access_token']]);
    check_same(200, $out['status']);
    $left = array_column(Database::fetchAll('SELECT push_token FROM notification_devices WHERE push_token IN (:a, :b)', ['a' => $phone, 'b' => $other]), 'push_token');
    check_same([$other], $left, 'the other phone keeps its pushes');
    check_same(401, http('POST', "$base/api/v1/auth/refresh", ['refresh_token' => $first['refresh_token']])['status']);
    http('POST', "$base/api/v1/auth/logout-all", [], ['Authorization' => 'Bearer ' . $second['access_token']]);
});

T::test('forgot/reset password via API', function () use ($base, $email, &$password) {
    check_same(202, http('POST', "$base/api/v1/auth/forgot-password", ['email' => $email])['status']);
    check_same(202, http('POST', "$base/api/v1/auth/forgot-password", ['email' => 'nobody-' . $email])['status'], 'no enumeration');
    $token = mailed_link($email, '/reset-password');
    check_same(422, http('POST', "$base/api/v1/auth/reset-password", ['token' => $token, 'password' => 'short'])['status']);
    $password .= '-new';
    check_same(200, http('POST', "$base/api/v1/auth/reset-password", ['token' => $token, 'password' => $password])['status']);
    check_same(400, http('POST', "$base/api/v1/auth/reset-password", ['token' => $token, 'password' => $password])['status'], 'single use');
    check_same(200, http('POST', "$base/api/v1/auth/login", ['email' => $email, 'password' => $password])['status']);
});

T::test('in-app account deletion: schedule, sign-in still allowed, cancel', function () use ($base, $email, &$password) {
    $login = http('POST', "$base/api/v1/auth/login", ['email' => $email, 'password' => $password]);
    $auth = ['Authorization' => 'Bearer ' . $login['json']['data']['tokens']['access_token']];
    check_same(422, http('POST', "$base/api/v1/account/deletion-request", ['password' => 'wrong'], $auth)['status']);
    $r = http('POST', "$base/api/v1/account/deletion-request", ['password' => $password], $auth);
    check_same(202, $r['status']);
    check_same(401, http('GET', "$base/api/v1/profile/me", null, $auth)['status'], 'signed out everywhere');
    $login = http('POST', "$base/api/v1/auth/login", ['email' => $email, 'password' => $password]);
    check_same(200, $login['status']);
    check($login['json']['data']['user']['deletion_scheduled_for'] !== null, 'deletion date visible');
    $auth = ['Authorization' => 'Bearer ' . $login['json']['data']['tokens']['access_token']];
    // What the app checks after signing in: its own settings still load, with the date; the public profile does not.
    $me = http('GET', "$base/api/v1/profile/me", null, $auth);
    check_same(200, $me['status']);
    check($me['json']['data']['deletion_scheduled_for'] !== null, 'deletion date in /profile/me');
    check_same(404, http('GET', "$base/api/v1/users/" . $me['json']['data']['id'], null, $auth)['status'], 'profile hidden while pending');
    check_same(200, http('DELETE', "$base/api/v1/account/deletion-request", null, $auth)['status']);
    check_same(200, http('GET', "$base/api/v1/users/" . $me['json']['data']['id'], null, $auth)['status'], 'profile back after cancelling');
    check_same('active', Database::fetchValue('SELECT status FROM users WHERE email = :e', ['e' => $email]));
});

T::test('web account deletion: CSRF required, email link, confirm, worker anonymises', function () use ($base, $email) {
    $jar = tempnam(sys_get_temp_dir(), 'crv');
    $page = http('GET', "$base/account-deletion", null, ['Accept' => 'text/html'], null, $jar);
    check_same(200, $page['status']);
    preg_match('/name="_csrf" value="([^"]+)"/', $page['body'], $m);
    check(isset($m[1]), 'csrf field present');
    check_same(403, http('POST', "$base/account-deletion", null, [], ['email' => $email], $jar)['status'], 'missing CSRF rejected');
    $post = http('POST', "$base/account-deletion", null, [], ['email' => $email, '_csrf' => $m[1]], $jar);
    check_same(303, $post['status']);
    $token = mailed_link($email, '/account-deletion/confirm');
    $confirmPage = http('GET', "$base/account-deletion/confirm?token=$token", null, [], null, $jar);
    $when = gmdate('d/m/Y', time() + (int) config('auth.deletion_grace_days', 14) * 86400);
    check(str_contains($confirmPage['body'], $when), 'the date is stated before confirming');
    preg_match('/name="_csrf" value="([^"]+)"/', $confirmPage['body'], $m2);
    $done = http('POST', "$base/account-deletion/confirm", null, [], ['token' => $token, '_csrf' => $m2[1]], $jar);
    check_same(200, $done['status']);
    check_same('pending_deletion', Database::fetchValue('SELECT status FROM users WHERE email = :e', ['e' => $email]));

    // Fast-forward the grace period and run the worker.
    $userId = (int) Database::fetchValue('SELECT id FROM users WHERE email = :e', ['e' => $email]);
    Database::execute("UPDATE account_deletion_requests SET scheduled_for = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE user_id = :u AND status = 'scheduled'", ['u' => $userId]);
    Database::execute("UPDATE jobs SET available_at = UTC_TIMESTAMP() WHERE job = 'account.delete'");
    (new Worker(['default'], 0))->run(true);
    $user = Database::fetch('SELECT email, password_hash, status FROM users WHERE id = :u', ['u' => $userId]);
    check_same('deleted', $user['status']);
    check_same(null, $user['email']);
    check_same(null, $user['password_hash']);
    check_same(null, Database::fetch('SELECT * FROM user_profiles WHERE user_id = :u', ['u' => $userId]), 'profile removed');
    // Remove the anonymised test row itself (development database hygiene).
    Database::execute('DELETE FROM account_deletion_requests WHERE user_id = :u', ['u' => $userId]);
    Database::execute('DELETE FROM users WHERE id = :u', ['u' => $userId]);
    @unlink($jar);
});

T::test('admin panel: redirect when signed out, CSRF on login, RBAC', function () use ($base) {
    $r = http('GET', "$base/admin", null, ['Accept' => 'text/html']);
    check_same(302, $r['status']);
    check(str_ends_with($r['headers']['location'] ?? '', '/admin/login'), 'redirects to login');
    $jar = tempnam(sys_get_temp_dir(), 'crv');
    $form = http('GET', "$base/admin/login", null, [], null, $jar);
    preg_match('/name="_csrf" value="([^"]+)"/', $form['body'], $m);
    check_same(403, http('POST', "$base/admin/login", null, [], ['email' => 'x@y.z', 'password' => 'x'], $jar)['status']);
    $bad = http('POST', "$base/admin/login", null, [], ['email' => 'x@y.z', 'password' => 'wrong', '_csrf' => $m[1]], $jar);
    check_same(401, $bad['status']);
    $adminEmail = (string) env('DEV_ADMIN_EMAIL', '');
    $adminPassword = (string) env('DEV_ADMIN_PASSWORD', '');
    if ($adminEmail === '') {
        echo "      (admin login part skipped: DEV_ADMIN_EMAIL not set)\n";
        return;
    }
    $ok = http('POST', "$base/admin/login", null, [], ['email' => $adminEmail, 'password' => $adminPassword, '_csrf' => $m[1]], $jar);
    check_same(303, $ok['status']);
    $dash = http('GET', "$base/admin", null, [], null, $jar);
    check_same(200, $dash['status']);
    check(str_contains($dash['body'], 'Επισκόπηση'), 'dashboard rendered');
    check_same(200, http('GET', "$base/admin/users", null, [], null, $jar)['status']);
    check_same(200, http('GET', "$base/admin/audit", null, [], null, $jar)['status']);
    check_same(200, http('GET', "$base/admin/jobs", null, [], null, $jar)['status']);
    @unlink($jar);
});

T::test('public pages render with security headers', function () use ($base) {
    foreach (['/', '/privacy', '/terms', '/safety', '/account-deletion', '/forgot-password'] as $path) {
        $r = http('GET', $base . $path, null, ['Accept' => 'text/html']);
        check_same(200, $r['status'], $path);
        check(str_contains($r['headers']['content-security-policy'] ?? '', "frame-ancestors 'none'"), "CSP on $path");
        check_same('nosniff', $r['headers']['x-content-type-options'] ?? null);
    }
    $assetlinks = http('GET', "$base/.well-known/assetlinks.json");
    check_same(200, $assetlinks['status']);
    check(is_array($assetlinks['json']), 'assetlinks is JSON');
});

T::test('CORS allows only the Capacitor origins', function () use ($base) {
    $ok = http('OPTIONS', "$base/api/v1/auth/login", null, ['Origin' => 'https://localhost', 'Access-Control-Request-Method' => 'POST']);
    check_same(204, $ok['status']);
    check_same('https://localhost', $ok['headers']['access-control-allow-origin'] ?? null);
    $evil = http('OPTIONS', "$base/api/v1/auth/login", null, ['Origin' => 'https://evil.example', 'Access-Control-Request-Method' => 'POST']);
    check(!isset($evil['headers']['access-control-allow-origin']), 'no CORS header for foreign origin');
    // Errors thrown before or by the route (401 from ApiAuth, 404) carry the header too, so the app
    // can read an expired-token 401 and refresh instead of reporting a network failure.
    $expired = http('GET', "$base/api/v1/feed", null, ['Origin' => 'http://localhost', 'Authorization' => 'Bearer expired']);
    check_same([401, 'http://localhost'], [$expired['status'], $expired['headers']['access-control-allow-origin'] ?? null]);
    $missing = http('GET', "$base/api/v1/no-such-endpoint", null, ['Origin' => 'https://localhost']);
    check_same([404, 'https://localhost'], [$missing['status'], $missing['headers']['access-control-allow-origin'] ?? null]);
    check(!isset(http('GET', "$base/api/v1/feed", null, ['Origin' => 'https://evil.example'])['headers']['access-control-allow-origin']), 'still not for foreign origins');
});

$cleanup();
Database::execute('DELETE FROM rate_limits');
// Drop account.delete jobs whose request no longer exists (left by cancelled test deletions).
Database::execute("DELETE j FROM jobs j LEFT JOIN account_deletion_requests r ON r.id = JSON_VALUE(j.payload_json, '$.request_id')
    WHERE j.job = 'account.delete' AND (r.id IS NULL OR r.status <> 'scheduled')");
Database::execute("DELETE FROM jobs WHERE queue = 'mail' AND payload_json LIKE '%e2e-%@cityrova.test%'");
