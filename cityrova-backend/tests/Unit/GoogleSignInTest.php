<?php

declare(strict_types=1);

/*
 * Google Sign-In (CR-001) end to end through AuthService, with a locally generated RSA key
 * standing in for Google's JWKS. Runs against the development database only.
 */

use Cityrova\Core\Config;
use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Jwt;
use Cityrova\Modules\Auth\AuthService;
use Cityrova\Modules\Auth\GoogleTokenVerifier;

if (config('app.env') !== 'development') {
    echo "  (skipped: needs APP_ENV=development)\n";
    return;
}
$key = @openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => 'C:/xampp/apache/conf/openssl.cnf'])
    ?: @openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
if ($key === false) {
    echo "  (skipped: OpenSSL cannot generate keys here)\n";
    return;
}
$details = openssl_pkey_get_details($key);
$kid = 'test-kid';
GoogleTokenVerifier::$jwksProvider = static fn (): array => ['keys' => [[
    'kty' => 'RSA', 'kid' => $kid, 'alg' => 'RS256',
    'n' => Jwt::b64($details['rsa']['n']), 'e' => Jwt::b64($details['rsa']['e']),
]]];
$clientId = 'test-client.apps.googleusercontent.com';
Config::set('auth.google_client_ids', [$clientId]);

$idToken = static function (array $claims) use ($key, $kid, $clientId): string {
    $claims += ['iss' => 'https://accounts.google.com', 'aud' => $clientId, 'iat' => time(), 'exp' => time() + 600, 'email_verified' => true];
    $head = Jwt::b64(json_encode(['alg' => 'RS256', 'kid' => $kid, 'typ' => 'JWT']));
    $body = Jwt::b64(json_encode($claims));
    openssl_sign($head . '.' . $body, $sig, $key, OPENSSL_ALGO_SHA256);
    return $head . '.' . $body . '.' . Jwt::b64($sig);
};

$sub = 'g-' . bin2hex(random_bytes(4));
$email = 'e2e-google-' . $sub . '@cityrova.test';
$ip = '127.0.0.9';
Database::execute("DELETE FROM rate_limits");

T::test('Google: rejects wrong audience, bad signature and unverified email', function () use ($idToken, $sub, $email, $ip) {
    foreach ([
        $idToken(['sub' => $sub, 'email' => $email, 'aud' => 'someone-else']),
        $idToken(['sub' => $sub, 'email' => $email, 'email_verified' => false]),
        $idToken(['sub' => $sub, 'email' => $email, 'exp' => time() - 3600]),
        substr($idToken(['sub' => $sub, 'email' => $email]), 0, -4) . 'AAAA',
    ] as $token) {
        $e = check_throws(fn () => AuthService::google(['id_token' => $token], $ip), HttpException::class);
        check_same('INVALID_GOOGLE_TOKEN', $e->errorCode);
    }
});

T::test('Google: new user needs 18+ and consents, then is created verified', function () use ($idToken, $sub, $email, $ip) {
    $token = $idToken(['sub' => $sub, 'email' => $email, 'name' => 'Γιώργος Τεστ']);
    $e = check_throws(fn () => AuthService::google(['id_token' => $token], $ip), HttpException::class);
    check_same('REGISTRATION_INCOMPLETE', $e->errorCode);
    $result = AuthService::google([
        'id_token' => $token, 'date_of_birth' => '1988-06-01',
        'accept_terms' => true, 'accept_privacy' => true, 'confirm_age_18' => true,
    ], $ip);
    check_same(true, $result['created']);
    check(isset($result['tokens']['access_token'], $result['tokens']['refresh_token']), 'tokens issued');
    $user = Database::fetch('SELECT u.*, p.username, p.display_name FROM users u JOIN user_profiles p ON p.user_id = u.id WHERE u.id = :id', ['id' => $result['user_id']]);
    check($user['email_verified_at'] !== null, 'verified');
    check_same('Γιώργος Τεστ', $user['display_name']);
    check(str_starts_with($user['username'], 'giorgos'), 'transliterated username: ' . $user['username']);
    check_same(3, (int) Database::fetchValue('SELECT COUNT(*) FROM privacy_consents WHERE user_id = :u', ['u' => $result['user_id']]));
});

T::test('Google: returning user signs in without extra fields', function () use ($idToken, $sub, $email, $ip) {
    $result = AuthService::google(['id_token' => $idToken(['sub' => $sub, 'email' => $email])], $ip);
    check_same(false, $result['created']);
});

T::test('Google: different Google identity for a linked email is a conflict', function () use ($idToken, $email, $ip) {
    $e = check_throws(fn () => AuthService::google(['id_token' => $idToken(['sub' => 'other-sub', 'email' => $email])], $ip), HttpException::class);
    check_same('ACCOUNT_CONFLICT', $e->errorCode);
});

GoogleTokenVerifier::$jwksProvider = null;
Database::execute("DELETE FROM users WHERE email LIKE 'e2e-google-%@cityrova.test'");
Database::execute("DELETE FROM jobs WHERE queue = 'mail' AND payload_json LIKE '%e2e-google-%'");
