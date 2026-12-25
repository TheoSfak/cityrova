<?php

declare(strict_types=1);

/*
 * Phase 7 without a database: the production preflight passes a production configuration and names
 * each development setting that must not go live; no value is spliced into SQL text unless it is one
 * of the reviewed fragments (placeholder lists, fixed SQL with named parameters, table names from a match).
 */

use Cityrova\Modules\Link\DeepLinkService;
use Cityrova\Support\Preflight;

$prod = [
    'env' => 'production', 'debug' => false, 'url' => 'https://cityrova.gr', 'base_path' => '', 'secure_cookies' => true,
    'jwt_secret' => bin2hex(random_bytes(32)) . 'x', 'android_fingerprints' => [implode(':', str_split(strtoupper(hash('sha256', 'k')), 2))], 'ios_app_ids' => ['ABCDE12345.gr.cityrova.app'],
    'mail_driver' => 'smtp', 'smtp_host' => 'smtp.example.gr', 'push_driver' => 'fcm', 'fcm_project_id' => 'cityrova-app',
    'google_client_ids' => ['123456789012-abc123def456.apps.googleusercontent.com'], 'dev_admin_email' => '', 'dev_admin_password' => '',
    'tile_url' => 'https://tile.openstreetmap.org/{z}/{x}/{y}.png', 'style_url' => 'https://tiles.openfreemap.org/styles/liberty',
];
$machine = ['storage_writable' => true, 'gd_freetype' => true, 'fonts' => true, 'fcm_file' => ['state' => 'ok', 'project_id' => 'cityrova-app']];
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
        'Play app signing: ANDROID_SHA256_FINGERPRINTS' => ['android_fingerprints' => []],
        'Mail: SMTP (Admin → Settings → Email, or MAIL_DRIVER=smtp and SMTP_HOST)' => ['mail_driver' => 'log'],
        'No development admin in .env' => ['dev_admin_password' => 'x'],
        'Map tiles over https' => ['tile_url' => 'http://tiles.example/{z}/{x}/{y}.png'],
        'Vector map style over https' => ['style_url' => 'http://tiles.example/style.json'],
    ];
    foreach ($cases as $check => $change) {
        $failing = array_keys(array_filter($levels(array_merge($prod, $change), $machine), static fn ($l) => $l === 'fail'));
        check_same([$check], $failing, $check);
    }
    check_same('fail', $levels(array_merge($prod, ['url' => 'https://example.gr/cityrova']), $machine)['APP_URL is https at the domain root'], 'sub-folder');
    check_same('fail', $levels(array_merge($prod, ['android_fingerprints' => ['aa:bb']]), $machine)['Play app signing: ANDROID_SHA256_FINGERPRINTS'], 'malformed fingerprint');
    check_same('fail', $levels($prod, ['gd_freetype' => false] + $machine)['GD with FreeType (share images)']);
});

T::test('preflight: each owner account is set, missing or wrong, and only wrong or launch-blocking fails', function () use ($prod, $machine) {
    $state = static function (array $s, array $m, string $prefix): array {
        foreach (Preflight::run($s, $m) as $c) {
            if (str_starts_with($c['check'], $prefix)) {
                return [$c['state'], $c['level']];
            }
        }
        throw new RuntimeException('no check ' . $prefix);
    };
    $cases = [
        // [settings change, machine change, check, expected state, expected level]
        [[], [], 'Play app signing', 'set', 'ok'],
        [['android_fingerprints' => []], [], 'Play app signing', 'missing', 'fail'],
        [['android_fingerprints' => ['aa:bb']], [], 'Play app signing', 'wrong', 'fail'],
        [[], [], 'Mail', 'set', 'ok'],
        [['mail_driver' => 'log'], [], 'Mail', 'missing', 'fail'],
        [['smtp_host' => ' '], [], 'Mail', 'wrong', 'fail'],
        [[], [], 'Firebase push', 'set', 'ok'],
        [['push_driver' => 'log'], ['fcm_file' => ['state' => 'none', 'project_id' => '']], 'Firebase push', 'missing', 'warn'],
        [['push_driver' => 'none'], [], 'Firebase push', 'missing', 'warn'],
        [['fcm_project_id' => ''], [], 'Firebase push', 'wrong', 'fail'],
        [['fcm_project_id' => 'Cityrova App'], [], 'Firebase push', 'wrong', 'fail'],
        [[], ['fcm_file' => ['state' => 'missing', 'project_id' => '']], 'Firebase push', 'wrong', 'fail'],
        [[], ['fcm_file' => ['state' => 'not_service_account', 'project_id' => '']], 'Firebase push', 'wrong', 'fail'],
        [[], ['fcm_file' => ['state' => 'ok', 'project_id' => 'another-project']], 'Firebase push', 'wrong', 'fail'],
        [[], [], 'Google sign-in', 'set', 'ok'],
        [['google_client_ids' => []], [], 'Google sign-in', 'missing', 'warn'],
        [['google_client_ids' => ['abc.apps.googleusercontent.com']], [], 'Google sign-in', 'wrong', 'fail'],
        [['google_client_ids' => ['123-abc.apps.googleusercontent.com', 'gr.cityrova.app']], [], 'Google sign-in', 'wrong', 'fail'],
        [[], [], 'Apple Universal Links', 'set', 'ok'],
        [['ios_app_ids' => []], [], 'Apple Universal Links', 'missing', 'warn'],
        [['ios_app_ids' => ['gr.cityrova.app']], [], 'Apple Universal Links', 'wrong', 'fail'],
    ];
    foreach ($cases as [$change, $machineChange, $check, $expectState, $expectLevel]) {
        $label = $check . ' ' . json_encode($change + $machineChange);
        check_same([$expectState, $expectLevel], $state(array_merge($prod, $change), array_merge($machine, $machineChange), $check), $label);
    }
    // The owner-free development defaults: every account missing, none wrong; the two the launch needs fail.
    $dev = array_merge($prod, ['android_fingerprints' => [], 'mail_driver' => 'log', 'smtp_host' => '', 'push_driver' => 'log', 'fcm_project_id' => '', 'google_client_ids' => [], 'ios_app_ids' => []]);
    $accounts = array_filter(Preflight::run($dev, array_merge($machine, ['fcm_file' => ['state' => 'none', 'project_id' => '']])), static fn ($c) => $c['group'] === 'accounts');
    check_same(['missing'], array_values(array_unique(array_column($accounts, 'state'))));
    check_same(2, count(array_filter($accounts, static fn ($c) => $c['level'] === 'fail')));
    // Server checks carry no account state.
    foreach (Preflight::run($prod, $machine) as $c) {
        check($c['group'] === 'accounts' ? $c['state'] !== '' : $c['state'] === '', $c['check']);
    }
});

T::test('preflight: the Firebase key file is inspected without revealing it', function () {
    $dir = sys_get_temp_dir() . '/cityrova-preflight-' . bin2hex(random_bytes(4));
    mkdir($dir);
    $key = @openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => 'C:/xampp/apache/conf/openssl.cnf'])
        ?: @openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    check($key !== false, 'test key');
    openssl_pkey_export($key, $pem, null, ['config' => 'C:/xampp/apache/conf/openssl.cnf']) || openssl_pkey_export($key, $pem);
    $account = ['type' => 'service_account', 'project_id' => 'cityrova-app', 'client_email' => 'push@cityrova-app.iam.gserviceaccount.com', 'private_key' => $pem];
    $files = [
        'ok' => json_encode($account),
        'not_json' => 'not json',
        'not_service_account' => json_encode(['type' => 'authorized_user'] + $account),
        'no_key' => json_encode(array_diff_key($account, ['private_key' => 1])),
        'bad_key' => json_encode(['private_key' => "-----BEGIN PRIVATE KEY-----\nAAAA\n-----END PRIVATE KEY-----\n"] + $account),
    ];
    try {
        foreach ($files as $name => $text) {
            file_put_contents("{$dir}/{$name}.json", $text);
        }
        check_same(['state' => 'none', 'project_id' => ''], Preflight::serviceAccount(''));
        check_same(['state' => 'missing', 'project_id' => ''], Preflight::serviceAccount("{$dir}/nothing.json"));
        check_same(['state' => 'ok', 'project_id' => 'cityrova-app'], Preflight::serviceAccount("{$dir}/ok.json"));
        check_same('not_json', Preflight::serviceAccount("{$dir}/not_json.json")['state']);
        check_same('not_service_account', Preflight::serviceAccount("{$dir}/not_service_account.json")['state']);
        check_same('not_service_account', Preflight::serviceAccount("{$dir}/no_key.json")['state']);
        check_same('bad_key', Preflight::serviceAccount("{$dir}/bad_key.json")['state']);
    } finally {
        array_map('unlink', glob($dir . '/*') ?: []);
        rmdir($dir);
    }
});

T::test('SQL: only reviewed fragments are spliced into query text', function () {
    $reviewed = [
        'in', 'in2', 'inZones', 'cin', 'gin', 'oin', 'tin', 'exactIn', // Database::in() placeholder lists
        'match',                                             // PeopleSearch::matchSql: fixed SQL with :named params
        'where', 'whereSql', 'extraWhere', 'sessionWhere', 'vis', 'box', 'sets', 'liveSql', 'notBlocked', // fixed SQL with :named params
        // (ClubAdminController::index splices 'where' too: a fixed name/slug LIKE filter, the search text bound as :q/:q2.
        //  Deleting a club, ClubService::destroy/deletionCounts, splices nothing: every value is a :named param.)
        'table',                                             // from a match / constant map
        'order',                                             // a fixed ORDER BY chosen by a match
        'tooOld',                                            // NotificationService::housekeeping: fixed age conditions from constants
        'reach', 'scope', 'column',                          // MentionService: reachSql() and two fixed columns/conditions, ids bound
        'here', 'below', 'shown',                            // PostSocial::shown(): fixed SQL for a fixed alias, viewer bound
        'scoreSql', 'from',                                  // WalkerDiscovery: filters and score from whitelisted values, :named params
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

T::test('iOS Universal Links: apple-app-site-association lists the app paths, only for well-formed ids', function () {
    check_same(['applinks' => ['details' => []]], DeepLinkService::appleAssociation([]), 'no app: Safari opens every link');
    check_same(['applinks' => ['details' => []]], DeepLinkService::appleAssociation(['gr.cityrova.app', 'abcde12345.gr.cityrova.app']), 'malformed ids are left out');
    $a = DeepLinkService::appleAssociation(['ABCDE12345.gr.cityrova.app']);
    check_same(['ABCDE12345.gr.cityrova.app'], $a['applinks']['details'][0]['appIDs']);
    check_same([['/' => '/r/*'], ['/' => '/walks/*'], ['/' => '/clubs/*'], ['/' => '/explore/*'], ['/' => '/@*'], ['/' => '/p/*'], ['/' => '/b/*']], $a['applinks']['details'][0]['components']);
    check(DeepLinkService::validAppleAppId('ABCDE12345.gr.cityrova.app') && !DeepLinkService::validAppleAppId('ABCDE12345.app'), 'needs a bundle id with a dot');
});

T::test('app links: the Android manifest and the iOS entitlements open exactly DeepLinkService::APP_PATHS', function () {
    $app = dirname(CITYROVA_ROOT) . '/cityrova-app';
    $manifest = (string) file_get_contents($app . '/android/app/src/main/AndroidManifest.xml');
    preg_match_all('#android:pathPrefix="([^"]+)"#', $manifest, $m);
    check_same(DeepLinkService::APP_PATHS, $m[1], 'AndroidManifest.xml pathPrefix list');
    // iOS opens the same paths through apple-app-site-association (built from APP_PATHS); the app claims the domain.
    check(str_contains((string) file_get_contents($app . '/ios/App/App/App.entitlements'), 'applinks:$(CITYROVA_LINK_HOST)'), 'iOS associated domains declared');
});

T::test('map background: the vector style credits are parsed, and only a usable host enters the security policy', function () {
    check_same([
        ['text' => 'OpenFreeMap', 'url' => 'https://openfreemap.org'],
        ['text' => '© OpenMapTiles', 'url' => 'https://www.openmaptiles.org/'],
        ['text' => '© OpenStreetMap contributors', 'url' => 'https://www.openstreetmap.org/copyright'],
    ], \Cityrova\Support\MapTiles::attribution('OpenFreeMap|https://openfreemap.org; © OpenMapTiles|https://www.openmaptiles.org/; © OpenStreetMap contributors|https://www.openstreetmap.org/copyright'));
    check_same([['text' => 'Plain', 'url' => ''], ['text' => 'Bad', 'url' => '']], \Cityrova\Support\MapTiles::attribution('Plain; ;Bad|javascript:alert(1)'), 'no link without an http(s) URL');
    check_same(' https://tiles.openfreemap.org', \Cityrova\Support\MapTiles::origin('https://tiles.openfreemap.org/styles/liberty'));
    check_same(' https://*.tile.example.org', \Cityrova\Support\MapTiles::origin('https://{s}.tile.example.org/{z}/{x}/{y}.png'));
    check_same('', \Cityrova\Support\MapTiles::origin(''), 'switched off');
    check_same('', \Cityrova\Support\MapTiles::origin('javascript:alert(1)'));
    $client = \Cityrova\Support\MapTiles::client();
    check_same(['tile_url', 'attribution', 'attribution_url', 'max_zoom', 'style_url', 'style_attribution'], array_keys($client));
    check(str_starts_with($client['style_url'], 'https://'), 'a vector style by default');
});
