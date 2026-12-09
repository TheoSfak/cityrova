<?php

declare(strict_types=1);

namespace Cityrova\Support;

use Cityrova\Modules\Link\DeepLinkService;

/**
 * Production readiness checks (php bin/console.php preflight). Pure: takes the settings and a few
 * facts about the machine, returns one line per check, so a deploy can refuse to go live with
 * development settings (debug on, plain HTTP, no HSTS, demo admin, mail to the log, no App Link keys).
 *
 * Two groups. "server": settings this server decides. "accounts": what the owner brings from outside
 * accounts (Play app signing, mail, Firebase, Google sign-in, Apple), each set, missing or wrong
 * (docs/OWNER_SWITCH_ON.md). Something wrong always fails; something missing fails only when the app
 * cannot launch without it.
 */
final class Preflight
{
    /** A Google OAuth client id: the project number, a dash, the client part. */
    private const GOOGLE_CLIENT_ID = '/^[0-9]+-[a-z0-9]+\.apps\.googleusercontent\.com$/';

    /** A Firebase project id: 6-30 lowercase letters, digits and dashes, starting with a letter. */
    private const FIREBASE_PROJECT_ID = '/^[a-z][a-z0-9-]{4,28}[a-z0-9]$/';

    /**
     * @param array<string,mixed> $s  settings: env, debug, url, base_path, secure_cookies, jwt_secret,
     *        android_fingerprints, ios_app_ids, mail_driver, smtp_host, push_driver, fcm_project_id,
     *        google_client_ids, dev_admin_email, dev_admin_password, tile_url, style_url
     * @param array<string,mixed> $machine  storage_writable, gd_freetype, fonts (bool), and
     *        fcm_file: what serviceAccount() found at FCM_CREDENTIALS
     * @return list<array{check:string, level:string, detail:string, group:string, state:string}>
     *         level: ok | fail | warn; group: server | accounts; state (accounts only): set | missing | wrong
     */
    public static function run(array $s, array $machine): array
    {
        $out = [];
        $add = static function (string $check, bool $ok, string $detail, bool $required = true) use (&$out): void {
            $out[] = ['check' => $check, 'level' => $ok ? 'ok' : ($required ? 'fail' : 'warn'), 'detail' => $detail, 'group' => 'server', 'state' => ''];
        };
        $account = static function (string $check, string $state, string $detail, bool $required) use (&$out): void {
            $level = match ($state) { 'set' => 'ok', 'wrong' => 'fail', default => $required ? 'fail' : 'warn' };
            $out[] = ['check' => $check, 'level' => $level, 'detail' => $detail, 'group' => 'accounts', 'state' => $state];
        };

        $url = (string) ($s['url'] ?? '');
        $add('APP_ENV is production', ($s['env'] ?? '') === 'production', 'APP_ENV=' . ($s['env'] ?? ''));
        $add('APP_DEBUG is off', empty($s['debug']), 'error details must never reach visitors');
        $add('APP_URL is https at the domain root', str_starts_with($url, 'https://') && (parse_url($url, PHP_URL_PATH) ?? '') === '' && ($s['base_path'] ?? '') === '', $url);
        $add('SECURE_COOKIES is on (secure session cookie + HSTS)', !empty($s['secure_cookies']), 'SECURE_COOKIES=true');
        $secret = (string) ($s['jwt_secret'] ?? '');
        $add('JWT_SECRET is long and random', strlen($secret) >= 64 && count(array_unique(str_split($secret))) >= 10, strlen($secret) . ' characters');
        $add('No development admin in .env', ($s['dev_admin_email'] ?? '') === '' && ($s['dev_admin_password'] ?? '') === '', 'DEV_ADMIN_EMAIL / DEV_ADMIN_PASSWORD must be empty');
        $add('Map tiles over https', str_starts_with((string) ($s['tile_url'] ?? ''), 'https://'), (string) ($s['tile_url'] ?? ''));
        $style = (string) ($s['style_url'] ?? '');
        $add('Vector map style over https', str_starts_with($style, 'https://'), $style === '' ? 'MAP_STYLE_URL=false: every map uses the raster tiles (MAP_TILE_URL), so they carry all the traffic' : $style, $style !== '');
        $add('storage/ is writable', !empty($machine['storage_writable']), 'uploads, exports, share images, logs');
        $add('GD with FreeType (share images)', !empty($machine['gd_freetype']), 'php-gd built with FreeType');
        $add('Share image fonts present', !empty($machine['fonts']), 'resources/fonts/DejaVuSansCondensed*.ttf');

        // Play app signing: the key fingerprints Android checks before it opens cityrova.gr links in the app.
        $prints = array_values((array) ($s['android_fingerprints'] ?? []));
        $badPrints = array_filter($prints, static fn ($p): bool => !preg_match('/^([0-9A-F]{2}:){31}[0-9A-F]{2}$/', (string) $p));
        $account('Play app signing: ANDROID_SHA256_FINGERPRINTS', match (true) {
            $prints === [] => 'missing', $badPrints !== [] => 'wrong', default => 'set',
        }, match (true) {
            $prints === [] => 'empty: links open in the browser, not the app',
            $badPrints !== [] => 'not AA:BB:… (64 hex): ' . implode(', ', $badPrints),
            default => count($prints) . ' fingerprint(s); the app signing key must be one',
        }, true);

        // Mail: sign-up confirmations, password resets and account mail.
        $smtp = ($s['mail_driver'] ?? 'log') === 'smtp';
        $smtpHost = trim((string) ($s['smtp_host'] ?? ''));
        $account('Mail: SMTP (Admin → Settings → Email, or MAIL_DRIVER=smtp and SMTP_HOST)', match (true) {
            !$smtp => 'missing', $smtpHost === '' => 'wrong', default => 'set',
        }, match (true) {
            !$smtp => 'MAIL_DRIVER=' . ($s['mail_driver'] ?? '') . ': no one can confirm an account',
            $smtpHost === '' => 'SMTP_HOST is empty',
            default => 'through ' . $smtpHost,
        }, true);

        // Firebase push. Not set up is allowed (no notifications on the phone); half set up is not.
        $driver = (string) ($s['push_driver'] ?? 'log');
        $project = (string) ($s['fcm_project_id'] ?? '');
        $file = (array) ($machine['fcm_file'] ?? ['state' => 'none', 'project_id' => '']);
        $fileState = (string) ($file['state'] ?? 'none');
        $fileProject = (string) ($file['project_id'] ?? '');
        if ($driver !== 'fcm') {
            $pushState = 'missing';
            $pushDetail = 'PUSH_DRIVER=' . $driver . ': no notifications on the phone';
        } elseif (!preg_match(self::FIREBASE_PROJECT_ID, $project)) {
            [$pushState, $pushDetail] = ['wrong', $project === '' ? 'FCM_PROJECT_ID is empty' : 'FCM_PROJECT_ID is not a Firebase project id: ' . $project];
        } elseif ($fileState !== 'ok') {
            $pushState = 'wrong';
            $pushDetail = 'FCM_CREDENTIALS: ' . match ($fileState) {
                'none' => 'not set',
                'missing' => 'no file there',
                'unreadable' => 'this user cannot read it',
                'not_json' => 'not a JSON file',
                'not_service_account' => 'not a service-account key (type, client_email, private_key)',
                'bad_key' => 'its private_key does not load',
                default => $fileState,
            };
        } elseif ($fileProject !== $project) {
            [$pushState, $pushDetail] = ['wrong', 'the key is for project ' . $fileProject . ', FCM_PROJECT_ID is ' . $project];
        } else {
            [$pushState, $pushDetail] = ['set', 'project ' . $project];
        }
        $account('Firebase push: PUSH_DRIVER=fcm, FCM_PROJECT_ID, FCM_CREDENTIALS', $pushState, $pushDetail, false);

        // Google sign-in. Not set up is allowed (the app shows no Google button); a malformed id is not.
        $ids = array_values((array) ($s['google_client_ids'] ?? []));
        $badIds = array_filter($ids, static fn ($id): bool => !preg_match(self::GOOGLE_CLIENT_ID, (string) $id));
        $account('Google sign-in: GOOGLE_CLIENT_IDS', match (true) {
            $ids === [] => 'missing', $badIds !== [] => 'wrong', default => 'set',
        }, match (true) {
            $ids === [] => 'empty: sign-in with email only',
            $badIds !== [] => 'not …apps.googleusercontent.com: ' . implode(', ', $badIds),
            default => count($ids) . ' client id(s); the app must be built with the web one',
        }, false);

        // Apple: optional until the iOS app ships; a malformed id would make Apple ignore the whole file.
        $iosIds = array_values((array) ($s['ios_app_ids'] ?? []));
        $badIos = array_filter($iosIds, static fn ($id): bool => !DeepLinkService::validAppleAppId((string) $id));
        $account('Apple Universal Links: IOS_APP_IDS', match (true) {
            $iosIds === [] => 'missing', $badIos !== [] => 'wrong', default => 'set',
        }, match (true) {
            $iosIds === [] => 'empty until the iOS app ships: iOS opens links in Safari',
            $badIos !== [] => 'not TEAMID.bundle: ' . implode(', ', $badIos),
            default => count($iosIds) . ' app id(s)',
        }, false);

        return $out;
    }

    /**
     * What is at FCM_CREDENTIALS, without revealing it: state none | missing | unreadable | not_json |
     * not_service_account | bad_key | ok, and the project the key belongs to.
     *
     * @return array{state:string, project_id:string}
     */
    public static function serviceAccount(string $path): array
    {
        $result = static fn (string $state, string $project = ''): array => ['state' => $state, 'project_id' => $project];
        if ($path === '') {
            return $result('none');
        }
        if (!is_file($path)) {
            return $result('missing');
        }
        $text = is_readable($path) ? @file_get_contents($path) : false;
        if ($text === false) {
            return $result('unreadable');
        }
        $json = json_decode($text, true);
        if (!is_array($json)) {
            return $result('not_json');
        }
        if (($json['type'] ?? '') !== 'service_account' || empty($json['client_email']) || empty($json['private_key'])) {
            return $result('not_service_account');
        }
        $project = (string) ($json['project_id'] ?? '');
        return openssl_pkey_get_private((string) $json['private_key']) === false ? $result('bad_key', $project) : $result('ok', $project);
    }

    /** The settings and machine facts of this installation. */
    public static function current(): array
    {
        $dirs = ['storage/uploads', 'storage/exports', 'storage/og', 'storage/logs', 'storage/cache'];
        $writable = true;
        foreach ($dirs as $d) {
            $writable = $writable && is_dir(CITYROVA_ROOT . '/' . $d) && is_writable(CITYROVA_ROOT . '/' . $d);
        }
        $mail = \Cityrova\Modules\Mail\MailSettings::current(); // Admin → Settings over .env
        return [[
            'env' => config('app.env'), 'debug' => config('app.debug'), 'url' => config('app.url'), 'base_path' => config('app.base_path'),
            'secure_cookies' => config('app.secure_cookies'), 'jwt_secret' => config('auth.jwt_secret'),
            'android_fingerprints' => config('app.android_cert_fingerprints', []), 'ios_app_ids' => config('app.ios_app_ids', []),
            'mail_driver' => $mail['driver'], 'smtp_host' => $mail['host'],
            'push_driver' => config('push.driver'), 'fcm_project_id' => config('push.fcm_project_id'),
            'google_client_ids' => config('auth.google_client_ids', []),
            'dev_admin_email' => (string) env('DEV_ADMIN_EMAIL', ''), 'dev_admin_password' => (string) env('DEV_ADMIN_PASSWORD', ''),
            'tile_url' => config('maps.tile_url'), 'style_url' => \Cityrova\Support\MapTiles::styleUrl(),
        ], [
            'storage_writable' => $writable,
            'gd_freetype' => function_exists('imagettftext') && (gd_info()['FreeType Support'] ?? false),
            'fonts' => is_file(CITYROVA_ROOT . '/resources/fonts/DejaVuSansCondensed.ttf') && is_file(CITYROVA_ROOT . '/resources/fonts/DejaVuSansCondensed-Bold.ttf'),
            'fcm_file' => self::serviceAccount((string) config('push.fcm_credentials')),
        ]];
    }
}
