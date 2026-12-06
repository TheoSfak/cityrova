<?php

declare(strict_types=1);

/*
 * Phase 7 without a database: the production preflight passes a production configuration and names
 * each development setting that must not go live; no value is spliced into SQL text unless it is one
 * of the reviewed fragments (placeholder lists, fixed SQL with named parameters, table names from a match).
 */

use Cityrova\Support\Preflight;

$prod = [
    'env' => 'production', 'debug' => false, 'url' => 'https://cityrova.gr', 'base_path' => '', 'secure_cookies' => true,
    'jwt_secret' => bin2hex(random_bytes(32)) . 'x', 'android_fingerprints' => [implode(':', str_split(strtoupper(hash('sha256', 'k')), 2))],
    'mail_driver' => 'smtp', 'push_driver' => 'fcm', 'fcm_credentials' => __FILE__, 'dev_admin_email' => '', 'dev_admin_password' => '',
    'tile_url' => 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
];
$machine = ['storage_writable' => true, 'gd_freetype' => true, 'fonts' => true];
$levels = static fn (array $s, array $m): array => array_column(Preflight::run($s, $m), 'level', 'check');

T::test('preflight: a production configuration passes every check', function () use ($prod, $machine, $levels) {
    check_same([], array_keys(array_filter($levels($prod, $machine), static fn ($l) => $l !== 'ok')));
});

T::test('preflight: each development setting fails its own check', function () use ($prod, $machine, $levels) {
    $cases = [
        'APP_ENV is production' => ['env' => 'development'],
        'APP_DEBUG is off' => ['debug' => true],
        'APP_URL is https at the domain root' => ['url' => 'http://cityrova.gr'],
        'SECURE_COOKIES is on (secure session cookie + HSTS)' => ['secure_cookies' => false],
        'JWT_SECRET is long and random' => ['jwt_secret' => str_repeat('a', 80)],
        'ANDROID_SHA256_FINGERPRINTS set (App Links)' => ['android_fingerprints' => []],
        'MAIL_DRIVER sends real mail' => ['mail_driver' => 'log'],
        'No development admin in .env' => ['dev_admin_password' => 'x'],
        'Map tiles over https' => ['tile_url' => 'http://tiles.example/{z}/{x}/{y}.png'],
    ];
    foreach ($cases as $check => $change) {
        $failing = array_keys(array_filter($levels(array_merge($prod, $change), $machine), static fn ($l) => $l === 'fail'));
        check_same([$check], $failing, $check);
    }
    check_same('fail', $levels(array_merge($prod, ['url' => 'https://example.gr/cityrova']), $machine)['APP_URL is https at the domain root'], 'sub-folder');
    check_same('fail', $levels(array_merge($prod, ['android_fingerprints' => ['aa:bb']]), $machine)['ANDROID_SHA256_FINGERPRINTS set (App Links)'], 'malformed fingerprint');
    check_same('warn', $levels(array_merge($prod, ['push_driver' => 'log']), $machine)['PUSH_DRIVER is fcm with a credentials file'], 'push is a warning');
    check_same('fail', $levels($prod, ['gd_freetype' => false] + $machine)['GD with FreeType (share images)']);
});

T::test('SQL: only reviewed fragments are spliced into query text', function () {
    $reviewed = [
        'in', 'cin', 'gin', 'oin', 'tin',                   // Database::in() placeholder lists
        'where', 'whereSql', 'extraWhere', 'sessionWhere', 'vis', 'box', 'sets', 'liveSql', 'notBlocked', // fixed SQL with :named params
        'table',                                             // from a match / constant map
    ];
    $found = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(CITYROVA_ROOT . '/src', FilesystemIterator::SKIP_DOTS));
    foreach ($files as $f) {
        if (!str_ends_with((string) $f, '.php')) {
            continue;
        }
        preg_match_all('/Database::\w+\((.*?)\);/s', (string) file_get_contents((string) $f), $calls);
        foreach ($calls[1] as $call) {
            if (!preg_match('/\b(SELECT|UPDATE|DELETE|INSERT|WHERE)\b/', $call)) {
                continue;
            }
            $sql = preg_split('/,\s*(\[|\$[a-zA-Z_]+\s*(\+|\)|$)|\$p\b|\$params\b)/', $call, 2)[0];
            preg_match_all('/\{\$([a-zA-Z_]\w*)[^}]*\}|"\s*\.\s*\$([a-zA-Z_]\w*)\s*\.\s*"|\'\s*\.\s*\$([a-zA-Z_]\w*)\s*\.\s*\'|"\s*\.\s*(self::[A-Z_]+)/', $sql, $m, PREG_SET_ORDER);
            foreach ($m as $x) {
                $name = ($x[1] ?? '') ?: (($x[2] ?? '') ?: (($x[3] ?? '') ?: ($x[4] ?? '')));
                if ($name !== '' && !str_starts_with($name, 'self::') && !in_array($name, $reviewed, true)) { // class constants are fixed
                    $found[] = $name . ' in ' . basename((string) $f);
                }
            }
        }
    }
    check_same([], array_values(array_unique($found)), 'unreviewed value spliced into SQL');
});
