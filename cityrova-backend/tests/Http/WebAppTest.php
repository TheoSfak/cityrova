<?php

declare(strict_types=1);

/*
 * The app in the browser (/app): its page and the rules it runs under, the session in a cookie no script can read,
 * "Continue with Google" by redirect, and the admin panel kept out of reach of a script on the same address.
 */

use Cityrova\Core\App;
use Cityrova\Core\Config;
use Cityrova\Core\Database;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\Jwt;
use Cityrova\Modules\Auth\GoogleTokenVerifier;
use Cityrova\Modules\Auth\GoogleWebSignIn;
use Cityrova\Modules\Auth\WebSession;

require_once dirname(__DIR__) . '/Support/fixtures.php';
require_once dirname(__DIR__) . '/Support/http.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: HTTP tests run only with APP_ENV=development)\n";
    return;
}

$base = rtrim((string) (getenv('TEST_BASE_URL') ?: config('app.url')), '/');
Database::execute('DELETE FROM rate_limits');
cleanup_test_users();
$password = 'Walk-the-city-web';
$user = make_user('web', 'public', $password);
$email = user_email($user);
const WEB = ['X-Auth-Transport' => 'cookie'];

/** A request handled here, without the web server: for what must be set up in this process (Google's answers). */
$inside = static fn (string $method, string $path, array $body = [], array $headers = [], array $query = [], array $cookies = []): Response =>
    (new App())->handle(new Request($method, $path, $query, $body, array_change_key_case($headers), [], $cookies));

T::test('web app: every address under /app gives the same page, with its own rules', function () use ($base) {
    $home = http('GET', "$base/app");
    check_same(200, $home['status']);
    check(str_contains($home['body'], '<base href="'), 'its files load from their version folder');
    check(str_contains($home['body'], 'name="cityrova-web"'), 'settings in the page');
    check(!str_contains($home['body'], 'googletagmanager') && !str_contains($home['body'], 'analytics.js'), 'no analytics');
    check_same($home['body'], http('GET', "$base/app/walk/5")['body']);
    check_same('no-cache', $home['headers']['cache-control']);
    $csp = $home['headers']['content-security-policy'];
    check(str_contains($csp, "script-src 'self';") && str_contains($csp, "style-src 'self'; style-src-attr 'unsafe-inline'"), $csp);
    check(str_contains($home['headers']['permissions-policy'], 'geolocation=(self)'), 'may ask where you are');
    preg_match('#<base href="([^"]+)"#', $home['body'], $m);
    $origin = preg_replace('#^(https?://[^/]+).*#', '$1', $base);
    $script = http('GET', $origin . $m[1] . 'app.js');
    check_same(200, $script['status'], 'its script is served');
    check_same(404, http('GET', "$base/apple")['status']);
    // Nothing of this loosens the rest of the site.
    $site = http('GET', "$base/help")['headers'];
    check(!str_contains($site['content-security-policy'], 'unsafe-inline') && !str_contains($site['content-security-policy'], 'blob:'), 'the site keeps its rules');
    check(str_contains($site['permissions-policy'], 'geolocation=()'), 'the site never asks where you are');
});

T::test('web session: the refresh token lives in a cookie, never in an answer', function () use ($base, $email, $password) {
    $jar = tempnam(sys_get_temp_dir(), 'crv');
    $none = http('POST', "$base/api/v1/auth/refresh", [], WEB, null, $jar);
    check_same(200, $none['status'], 'nobody signed in is an answer, not an error');
    check_same(null, $none['json']['data']['tokens']);

    $in = http('POST', "$base/api/v1/auth/login", ['email' => $email, 'password' => $password, 'device_name' => 'CITYROVA web'], WEB, null, $jar);
    check_same(200, $in['status']);
    check(isset($in['json']['data']['tokens']['access_token']), 'access token');
    check(!isset($in['json']['data']['tokens']['refresh_token']), 'no refresh token in the body');
    $cookie = $in['headers']['set-cookie'] ?? '';
    check(str_starts_with($cookie, WebSession::COOKIE . '='), $cookie);
    foreach (['HttpOnly', 'SameSite=Strict', 'path=' . rtrim((string) config('app.base_path'), '/') . '/api/v1/auth'] as $part) {
        check(stripos($cookie, $part) !== false, "$part in: $cookie");
    }
    $old = explode(';', substr($cookie, strlen(WebSession::COOKIE) + 1))[0];

    $again = http('POST', "$base/api/v1/auth/refresh", [], WEB, null, $jar);
    check_same(200, $again['status']);
    check(!isset($again['json']['data']['tokens']['refresh_token']), 'nor when renewed');
    $access = $again['json']['data']['tokens']['access_token'];
    check_same(200, http('GET', "$base/api/v1/profile/me", null, ['Authorization' => "Bearer $access"])['status']);
    check(!str_contains($again['headers']['set-cookie'] ?? '', $old), 'the cookie was replaced');

    // Without the header the cookie does nothing: a form or a picture of another site cannot use it.
    check_same(422, http('POST', "$base/api/v1/auth/refresh", [], [], null, $jar)['status']);
    // With it, only from the site's own pages.
    check_same(403, http('POST', "$base/api/v1/auth/refresh", [], WEB + ['Sec-Fetch-Site' => 'cross-site'], null, $jar)['status']);
    check_same(403, http('POST', "$base/api/v1/auth/refresh", [], WEB + ['Origin' => 'https://localhost'], null, $jar)['status'], "not even from the phone app's address");
    check_same(403, http('POST', "$base/api/v1/auth/login", ['email' => $email, 'password' => $password], WEB + ['Origin' => 'https://evil.example'])['status']);

    // Signing out needs only the cookie, and ends the session on the server.
    $out = http('DELETE', "$base/api/v1/auth/session", null, WEB, null, $jar);
    check_same(200, $out['status']);
    check(stripos($out['headers']['set-cookie'] ?? '', 'expires=') !== false, 'the cookie goes');
    check_same(null, http('POST', "$base/api/v1/auth/refresh", [], WEB, null, $jar)['json']['data']['tokens']);
    check_same(403, http('DELETE', "$base/api/v1/auth/session", null, [], null, $jar)['status'], 'only for the web app');
    @unlink($jar);
});

T::test('web session: a refused cookie is dropped, and a new password keeps this browser signed in', function () use ($base, $email, $password, $user) {
    $bad = http('POST', "$base/api/v1/auth/refresh", [], WEB + ['Cookie' => WebSession::COOKIE . '=not-a-token']);
    check_same(401, $bad['status']);
    check_same('INVALID_REFRESH_TOKEN', $bad['json']['error']['code']);
    check(str_starts_with($bad['headers']['set-cookie'] ?? '', WebSession::COOKIE . '='), 'dropped');

    $jar = tempnam(sys_get_temp_dir(), 'crv');
    $in = http('POST', "$base/api/v1/auth/login", ['email' => $email, 'password' => $password], WEB, null, $jar);
    $changed = http('POST', "$base/api/v1/profile/me/password", ['current_password' => $password, 'password' => $password . '-2'],
        WEB + ['Authorization' => 'Bearer ' . $in['json']['data']['tokens']['access_token']], null, $jar);
    check_same(200, $changed['status']);
    check(!isset($changed['json']['data']['tokens']['refresh_token']), 'in the cookie here too');
    check(isset(http('POST', "$base/api/v1/auth/refresh", [], WEB, null, $jar)['json']['data']['tokens']['access_token']), 'still signed in');
    @unlink($jar);
});

T::test('the phone app signs in as before: tokens in the answer, no cookie', function () use ($base, $email, $password) {
    $in = http('POST', "$base/api/v1/auth/login", ['email' => $email, 'password' => $password . '-2'], ['Origin' => 'https://localhost']);
    check_same(200, $in['status']);
    check(isset($in['json']['data']['tokens']['refresh_token']), 'refresh token in the body');
    check(!isset($in['headers']['set-cookie']), 'no cookie');
    $tokens = $in['json']['data']['tokens'];
    $new = http('POST', "$base/api/v1/auth/refresh", ['refresh_token' => $tokens['refresh_token']])['json']['data']['tokens'];
    check(isset($new['refresh_token']), 'renewed in the body');
    check_same(200, http('POST', "$base/api/v1/auth/logout", ['refresh_token' => $new['refresh_token']], ['Authorization' => 'Bearer ' . $new['access_token']])['status']);
});

T::test('admin panel: pages only, never read by a script', function () use ($base) {
    foreach (['empty', 'iframe'] as $dest) {
        check_same(403, http('GET', "$base/admin", null, ['Sec-Fetch-Dest' => $dest])['status'], $dest);
    }
    check_same(302, http('GET', "$base/admin", null, ['Sec-Fetch-Dest' => 'document'])['status'], 'opened in a tab: to the sign-in page');
    check_same(302, http('GET', "$base/admin")['status'], 'a browser that does not say');
    check_same('same-origin', http('GET', "$base/admin/login")['headers']['cross-origin-opener-policy'] ?? null);
    // The site's form token, which a script can read from any page, is not the panel's.
    $jar = tempnam(sys_get_temp_dir(), 'crv');
    preg_match('/name="_csrf" value="([^"]+)"/', http('GET', "$base/account-deletion", null, [], null, $jar)['body'], $m);
    $r = http('POST', "$base/admin/login", null, [], ['email' => 'x@y.z', 'password' => 'x', '_csrf' => $m[1]], $jar);
    check_same(403, $r['status']);
    @unlink($jar);
});

// ---- Google by redirect, with a key of our own in place of Google's
$key = @openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => 'C:/xampp/apache/conf/openssl.cnf'])
    ?: @openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
if ($key === false) {
    echo "  (Google by redirect skipped: OpenSSL cannot generate keys here)\n";
} else {
    $rsa = openssl_pkey_get_details($key)['rsa'];
    GoogleTokenVerifier::$jwksProvider = static fn (): array => ['keys' => [['kty' => 'RSA', 'kid' => 'web', 'alg' => 'RS256', 'n' => Jwt::b64($rsa['n']), 'e' => Jwt::b64($rsa['e'])]]];
    $idToken = static function (string $sub, string $nonce) use ($key): string {
        $head = Jwt::b64(json_encode(['alg' => 'RS256', 'kid' => 'web']));
        $body = Jwt::b64(json_encode(['iss' => 'https://accounts.google.com', 'aud' => 'web-client', 'sub' => $sub, 'email' => "e2e-g-$sub@cityrova.test",
            'email_verified' => true, 'name' => 'Web Google', 'iat' => time(), 'exp' => time() + 600, 'nonce' => $nonce]));
        openssl_sign("$head.$body", $sig, $key, OPENSSL_ALGO_SHA256);
        return "$head.$body." . Jwt::b64($sig);
    };
    $sub = 'web' . bin2hex(random_bytes(4));
    /** Goes to Google and comes back; $alter changes what comes back. */
    $trip = static function (?callable $alter = null) use ($inside, $idToken, $sub): string {
        $go = $inside('GET', '/app/google/start');
        parse_str((string) parse_url($go->headers['Location'], PHP_URL_QUERY), $asked);
        check_same('S256', $asked['code_challenge_method']);
        check(!str_contains($go->headers['Location'], 'the-secret'), 'the secret stays on the server');
        GoogleWebSignIn::$exchange = static function (array $fields) use ($idToken, $sub, $asked): array {
            check_same('the-secret', $fields['client_secret']);
            check_same($asked['code_challenge'], rtrim(strtr(base64_encode(hash('sha256', $fields['code_verifier'], true)), '+/', '-_'), '='), 'PKCE');
            return ['id_token' => $idToken($sub, $fields['code'] === 'other-nonce' ? 'x' : $asked['nonce'])];
        };
        $back = ['state' => $asked['state'], 'code' => 'ok'];
        $done = $inside('GET', '/app/google/callback', [], [], $alter ? $alter($back) : $back);
        parse_str((string) parse_url($done->headers['Location'], PHP_URL_QUERY), $q);
        return (string) $q['google'];
    };

    T::test('Google in the browser: hidden without the secret', function () use ($inside) {
        Config::set('auth.google_client_ids', ['web-client']);
        Config::set('auth.google_client_secret', '');
        check(str_contains($inside('GET', '/app')->body, '&quot;google&quot;:false'), 'no button');
        check(str_ends_with($inside('GET', '/app/google/start')->headers['Location'], '/app/login'), 'nowhere to go');
        Config::set('auth.google_client_secret', 'the-secret');
        check(str_contains($inside('GET', '/app')->body, '&quot;google&quot;:true'), 'a button');
    });

    T::test('Google in the browser: wrong state, wrong nonce, cancelled, or no trip at all signs nobody in', function () use ($inside, $trip) {
        check_same('failed', $trip(static fn (array $b): array => ['state' => 'other'] + $b));
        check_same('failed', $trip(static fn (array $b): array => ['code' => 'other-nonce'] + $b));
        check_same('cancelled', $trip(static fn (array $b): array => ['state' => $b['state'], 'error' => 'access_denied']));
        check_same(401, $inside('POST', '/api/v1/auth/google/web', [], WEB)->status);
    });

    T::test('Google in the browser: a new person gives the 18+ details, then comes back signed in', function () use ($inside, $trip) {
        check_same('ok', $trip());
        check_same(403, $inside('POST', '/api/v1/auth/google/web')->status, 'only for the web app');
        $r = $inside('POST', '/api/v1/auth/google/web', ['device_name' => 'CITYROVA web'], WEB);
        check_same('REGISTRATION_INCOMPLETE', json_decode($r->body, true)['error']['code']);
        $r = $inside('POST', '/api/v1/auth/google/web', ['date_of_birth' => '1990-01-01', 'accept_terms' => true, 'accept_privacy' => true, 'confirm_age_18' => true], WEB);
        check_same(201, $r->status);
        check_same(WebSession::COOKIE, $r->cookies[0][0]);
        check(!isset(json_decode($r->body, true)['data']['tokens']['refresh_token']), 'in the cookie');
        check_same(401, $inside('POST', '/api/v1/auth/google/web', [], WEB)->status, 'used once');
        check_same('ok', $trip());
        check_same(200, $inside('POST', '/api/v1/auth/google/web', [], WEB)->status);
    });
    GoogleTokenVerifier::$jwksProvider = GoogleWebSignIn::$exchange = null;
    Config::reset();
    Database::execute("DELETE FROM users WHERE email LIKE 'e2e-g-%@cityrova.test'");
}
cleanup_test_users();
Database::execute('DELETE FROM rate_limits');
