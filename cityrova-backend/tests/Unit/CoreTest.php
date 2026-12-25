<?php

declare(strict_types=1);

use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\Http\Router;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\Jwt;
use Cityrova\Core\Logger;
use Cityrova\Core\Migrator;
use Cityrova\Core\Validator;
use Cityrova\Modules\Auth\GoogleTokenVerifier;
use Cityrova\Modules\User\UserService;
use Cityrova\Support\PlayStore;
use Cityrova\Support\QrCode;

$secret = str_repeat('k', 40);

T::test('JWT round-trip', function () use ($secret) {
    $token = Jwt::encode(['sub' => '5', 'exp' => time() + 60], $secret);
    check_same('5', Jwt::decode($token, $secret)['sub']);
});

T::test('JWT rejects tampered payload', function () use ($secret) {
    [$h, , $s] = explode('.', Jwt::encode(['sub' => '5', 'exp' => time() + 60], $secret));
    $forged = $h . '.' . Jwt::b64(json_encode(['sub' => '1', 'exp' => time() + 60])) . '.' . $s;
    check_throws(fn () => Jwt::decode($forged, $secret), InvalidArgumentException::class);
});

T::test('JWT rejects expired and alg=none tokens', function () use ($secret) {
    check_throws(fn () => Jwt::decode(Jwt::encode(['exp' => time() - 120], $secret), $secret), InvalidArgumentException::class);
    $none = Jwt::b64('{"alg":"none","typ":"JWT"}') . '.' . Jwt::b64('{"sub":"1"}') . '.';
    check_throws(fn () => Jwt::decode($none, $secret), InvalidArgumentException::class);
});

T::test('JWT refuses short secrets', function () {
    check_throws(fn () => Jwt::encode(['a' => 1], 'short'), InvalidArgumentException::class);
});

T::test('Validator casts and reports errors', function () {
    $clean = Validator::validate(
        ['email' => ' A@B.GR ', 'n' => '7', 'ok' => '1', 'extra' => 'x'],
        ['email' => 'required|email', 'n' => 'int|min:1', 'ok' => 'accepted']
    );
    check_same(['email' => 'a@b.gr', 'n' => 7, 'ok' => true], $clean);
    $e = check_throws(fn () => Validator::validate(['email' => 'nope'], ['email' => 'required|email', 'x' => 'required']), ValidationException::class);
    check(isset($e->fields['email'], $e->fields['x']), 'both fields reported');
});

T::test('Validator regex rule accepts pipes when given as list', function () {
    $clean = Validator::validate(['u' => 'abc'], ['u' => ['required', 'regex:/^(abc|def)$/']]);
    check_same('abc', $clean['u']);
});

T::test('Router matches params, 404s and 405s', function () {
    $r = new Router();
    $r->get('/users/{id:\d+}', fn (Request $req) => Response::text('user ' . $req->param('id')));
    $r->group('/api/v1', [], function (Router $r) {
        $r->post('/things', fn () => Response::text('created', 201));
    });
    check_same('user 42', $r->dispatch(new Request('GET', '/users/42'))->body);
    check_same(201, $r->dispatch(new Request('POST', '/api/v1/things'))->status);
    $e = check_throws(fn () => $r->dispatch(new Request('GET', '/users/abc')), HttpException::class);
    check_same(404, $e->status);
    $e = check_throws(fn () => $r->dispatch(new Request('GET', '/api/v1/things')), HttpException::class);
    check_same(405, $e->status);
});

T::test('Logger scrubs secrets and coordinates', function () {
    $scrubbed = Logger::scrub(['password' => 'x', 'nested' => ['latitude' => 35.3, 'refresh_token' => 'y'], 'ok' => 1]);
    check_same('[redacted]', $scrubbed['password']);
    check_same('[redacted]', $scrubbed['nested']['latitude']);
    check_same('[redacted]', $scrubbed['nested']['refresh_token']);
    check_same(1, $scrubbed['ok']);
});

T::test('Migration splitter handles comments and multiple statements', function () {
    $parts = Migrator::splitStatements("-- comment\nCREATE TABLE a (x INT);\n\nINSERT INTO a VALUES (1);\n");
    check_same(2, count($parts));
});

T::test('Adult check: 18+ only', function () {
    check(UserService::isAdult(gmdate('Y-m-d', strtotime('-30 years'))));
    check(!UserService::isAdult(gmdate('Y-m-d', strtotime('-17 years'))));
    check(!UserService::isAdult(gmdate('Y-m-d', strtotime('+1 day'))));
    check(UserService::isAdult(gmdate('Y-m-d', strtotime('-18 years'))));
});

T::test('Greek usernames are transliterated', function () {
    check_same('giorgos papadopoulos', UserService::transliterate('Γιώργος Παπαδόπουλος'));
    check(preg_match(UserService::USERNAME_REGEX, 'maria.k') === 1);
    check(preg_match(UserService::USERNAME_REGEX, '.maria') === 0);
    check(preg_match(UserService::USERNAME_REGEX, 'Maria') === 0);
});

T::test('Play Store link carries the deferred deep-link referrer', function () {
    $url = PlayStore::url('walk', 12);
    check(str_contains($url, 'id=gr.cityrova.app'), 'package');
    check(str_contains($url, 'referrer=walk%3A12'), 'referrer: ' . $url);
    check(!str_contains(PlayStore::url('bogus', 1), 'referrer'), 'unknown target ignored');
});

T::test('QR matrix has correct size, finder patterns and timing', function () {
    $m = QrCode::matrix('https://play.google.com/store/apps/details?id=gr.cityrova.app');
    check_same(33, count($m), 'version 4 = 33 modules');
    foreach ([[0, 0], [26, 0], [0, 26]] as [$x, $y]) {
        check($m[$y][$x] && $m[$y + 6][$x + 6] && !$m[$y + 1][$x + 1] && $m[$y + 3][$x + 3], 'finder at ' . $x . ',' . $y);
    }
    for ($i = 8; $i < 25; $i++) {
        check_same($i % 2 === 0, $m[6][$i], 'timing');
    }
    check($m[33 - 8][8], 'dark module');
});

T::test('Google JWK → PEM verifies an RS256 signature', function () {
    $key = @openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => 'C:/xampp/apache/conf/openssl.cnf'])
        ?: @openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    if ($key === false) {
        echo "      (skipped: OpenSSL cannot generate keys in this environment)\n";
        return;
    }
    $details = openssl_pkey_get_details($key);
    $pem = GoogleTokenVerifier::jwkToPem(Jwt::b64($details['rsa']['n']), Jwt::b64($details['rsa']['e']));
    openssl_sign('hello', $sig, $key, OPENSSL_ALGO_SHA256);
    check_same(1, openssl_verify('hello', $sig, $pem, OPENSSL_ALGO_SHA256));
    check_same(trim($details['key']), trim($pem), 'PEM identical to OpenSSL export');
});

T::test('Migration splitter keeps UTF-8 intact (Greek υ contains byte 0x85)', function () {
    $parts = Migrator::splitStatements("INSERT INTO c VALUES ('Ρέθυμνο');\nSELECT 1;");
    check_same("INSERT INTO c VALUES ('Ρέθυμνο')", $parts[0]);
});

T::test('Worker handler map points at real Job classes', function () {
    $handlers = (new ReflectionClassConstant(Cityrova\Workers\Worker::class, 'HANDLERS'))->getValue();
    foreach (['mail.send', 'account.delete', 'media.process', 'account.export'] as $job) {
        check(isset($handlers[$job]), "handler for $job");
    }
    foreach ($handlers as $job => $class) {
        check(class_exists($class), "$job → $class exists");
        check(is_subclass_of($class, Cityrova\Workers\Jobs\Job::class), "$class implements Job");
    }
});

T::test('Greek transliteration handles accented diphthongs (club slugs, usernames)', function () {
    check_same('limaniou', Cityrova\Modules\User\UserService::transliterate('Λιμανιού'));
    check_same('kairos', Cityrova\Modules\User\UserService::transliterate('Καίρος'));
    check_same('irakleiou', Cityrova\Modules\User\UserService::transliterate('Ηρακλείου'));
});

/** What PDO throws when the server refuses a connection. */
$refused = static function (int $code, string $message): PDOException {
    $e = new PDOException($message, $code);
    $e->errorInfo = ['HY000', $code, $message];
    return $e;
};

T::test('A full database is waited for, not answered with an error', function () use ($refused) {
    foreach ([[1040, 'Too many connections'], [1203, "User u already has more than 'max_user_connections' active connections"],
        [1226, "User 'u' has exceeded the 'max_user_connections' resource (current value: 20)"],
        [2002, 'SQLSTATE[HY000] [2002] Operation not permitted'], [2002, 'Resource temporarily unavailable']] as [$code, $message]) {
        $tries = 0;
        check_same('open', Cityrova\Core\Database::patiently(function () use (&$tries, $refused, $code, $message) {
            return ++$tries < 3 ? throw $refused($code, $message) : 'open';
        }));
        check_same(3, $tries, "tries after $code");
    }
});

T::test('Waiting for a connection ends, and other failures are not waited for', function () use ($refused) {
    $from = microtime(true);
    check_throws(fn () => Cityrova\Core\Database::patiently(fn () => throw $refused(1040, 'Too many connections'), 0.1), PDOException::class);
    check(microtime(true) - $from < 1, 'gives up in time');
    foreach ([[1045, 'Access denied'], [2002, 'Connection refused'], [1226, "User 'u' has exceeded the 'max_connections_per_hour' resource (current value: 500)"]] as [$code, $message]) {
        $tries = 0;
        $connect = function () use (&$tries, $refused, $code, $message) {
            $tries++;
            throw $refused($code, $message);
        };
        check_throws(fn () => Cityrova\Core\Database::patiently($connect), PDOException::class);
        check_same(1, $tries, "tries after $code");
    }
});
