<?php

declare(strict_types=1);

/*
 * GET /batch against the running site: several small reads in one request, each answered as when asked alone.
 */

use Cityrova\Api\V1\BatchController;
use Cityrova\Core\Database;

require_once dirname(__DIR__) . '/Support/fixtures.php';
require_once dirname(__DIR__) . '/Support/http.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: HTTP tests run only with APP_ENV=development)\n";
    return;
}

$base = rtrim((string) (getenv('TEST_BASE_URL') ?: config('app.url')), '/') . '/api/v1';
Database::execute('DELETE FROM rate_limits');
cleanup_test_users();
$password = 'Batch-' . bin2hex(random_bytes(4));
$ask = static fn (array $paths): string => $base . '/batch?' . implode('&', array_map(static fn (string $p): string => 'get[]=' . rawurlencode($p), $paths));

T::test('batch: every read answers exactly as it does alone, in the order asked', function () use ($base, $password, $ask) {
    $u = make_user('batchone', 'public', $password);
    $login = http('POST', "$base/auth/login", ['email' => user_email($u), 'password' => $password]);
    check_same(200, $login['status'], 'login');
    $h = ['Authorization' => 'Bearer ' . $login['json']['data']['tokens']['access_token'], 'Accept-Language' => 'en'];

    $paths = BatchController::ALLOWED;
    $paths[array_search('/bingo', $paths, true)] = '/bingo?brief=1';
    $paths[array_search('/me/cowalk-tags', $paths, true)] = '/me/cowalk-tags?status=invited';
    $r = http('GET', $ask($paths), null, $h);
    check_same(200, $r['status']);
    $parts = json_decode($r['body'])->data;
    check_same(count($paths), count($parts));
    foreach ($paths as $i => $path) {
        $alone = http('GET', $base . $path, null, $h);
        check_same(200, $alone['status'], $path);
        check_same($alone['status'], $parts[$i]->status, $path);
        check_same(json_encode(json_decode($alone['body'])), json_encode($parts[$i]->body), $path);
    }
});

T::test('batch: only small reads, not too many, and only signed in', function () use ($base, $password, $ask) {
    $u = make_user('batchtwo', 'public', $password);
    $login = http('POST', "$base/auth/login", ['email' => user_email($u), 'password' => $password]);
    $h = ['Authorization' => 'Bearer ' . $login['json']['data']['tokens']['access_token']];
    foreach (['/profile/me', '/batch?get[]=/pings', '/../../admin', '/pings/1', 'pings', ''] as $path) {
        check_same(422, http('GET', $ask(['/pings', $path]), null, $h)['status'], "refused: $path");
    }
    check_same(422, http('GET', "$base/batch", null, $h)['status'], 'nothing asked');
    check_same(422, http('GET', "$base/batch?get=/pings", null, $h)['status'], 'not a list');
    check_same(422, http('GET', "$base/batch?get[0][a]=/pings", null, $h)['status'], 'a list in the list');
    check_same(422, http('GET', $ask(array_fill(0, BatchController::MAX + 1, '/pings')), null, $h)['status'], 'too many');
    check_same(401, http('GET', $ask(['/pings']))['status'], 'signed out');
});

T::test('batch: the app sends together exactly what the server accepts together', function () {
    $js = (string) file_get_contents(CITYROVA_ROOT . '/../cityrova-app/www/app.js');
    check(preg_match('~const BATCH = /\^\\\\/\((.+?)\)\(~', $js, $m) === 1, 'BATCH found in app.js');
    $app = array_map(static fn (string $p): string => '/' . str_replace('\\/', '/', $p), explode('|', $m[1]));
    check_same(BatchController::ALLOWED, $app);
    check(preg_match('/const BATCH_MAX = (\d+);/', $js, $m) === 1 && (int) $m[1] <= BatchController::MAX, 'not more at once than the server takes');
});

cleanup_test_users();
