<?php

declare(strict_types=1);

namespace Cityrova\Support;

use Cityrova\Modules\Link\DeepLinkService;

/**
 * Production readiness checks (php bin/console.php preflight). Pure: takes the settings and a few
 * facts about the machine, returns one line per check, so a deploy can refuse to go live with
 * development settings (debug on, plain HTTP, no HSTS, demo admin, mail to the log, no App Link keys).
 */
final class Preflight
{
    /**
     * @param array<string,mixed> $s  settings: env, debug, url, base_path, secure_cookies, jwt_secret,
     *        android_fingerprints, ios_app_ids, mail_driver, push_driver, fcm_credentials, dev_admin_email, dev_admin_password, tile_url
     * @param array<string,bool> $machine  storage_writable, gd_freetype, fonts
     * @return list<array{check:string, level:string, detail:string}> level: ok | fail | warn
     */
    public static function run(array $s, array $machine): array
    {
        $out = [];
        $add = static function (string $check, bool $ok, string $detail, bool $required = true) use (&$out): void {
            $out[] = ['check' => $check, 'level' => $ok ? 'ok' : ($required ? 'fail' : 'warn'), 'detail' => $detail];
        };
        $url = (string) ($s['url'] ?? '');
        $add('APP_ENV is production', ($s['env'] ?? '') === 'production', 'APP_ENV=' . ($s['env'] ?? ''));
        $add('APP_DEBUG is off', empty($s['debug']), 'error details must never reach visitors');
        $add('APP_URL is https at the domain root', str_starts_with($url, 'https://') && (parse_url($url, PHP_URL_PATH) ?? '') === '' && ($s['base_path'] ?? '') === '', $url);
        $add('SECURE_COOKIES is on (secure session cookie + HSTS)', !empty($s['secure_cookies']), 'SECURE_COOKIES=true');
        $secret = (string) ($s['jwt_secret'] ?? '');
        $add('JWT_SECRET is long and random', strlen($secret) >= 64 && count(array_unique(str_split($secret))) >= 10, strlen($secret) . ' characters');
        $prints = (array) ($s['android_fingerprints'] ?? []);
        $badPrints = array_filter($prints, static fn ($p): bool => !preg_match('/^([0-9A-F]{2}:){31}[0-9A-F]{2}$/', (string) $p));
        $add('ANDROID_SHA256_FINGERPRINTS set (App Links)', $prints !== [] && $badPrints === [], $prints === [] ? 'empty: /.well-known/assetlinks.json lists no app' : ($badPrints ? 'not AA:BB:… (64 hex): ' . implode(', ', $badPrints) : count($prints) . ' fingerprint(s)'));
        // Optional until the iOS app ships; a malformed id would make Apple ignore the whole file.
        $iosIds = (array) ($s['ios_app_ids'] ?? []);
        $badIos = array_filter($iosIds, static fn ($id): bool => !DeepLinkService::validAppleAppId((string) $id));
        $add('IOS_APP_IDS set (Universal Links)', $iosIds !== [] && $badIos === [], $iosIds === [] ? 'empty: iOS opens links in Safari' : ($badIos ? 'not TEAMID.bundle: ' . implode(', ', $badIos) : count($iosIds) . ' app id(s)'), $iosIds !== []);
        $add('MAIL_DRIVER sends real mail', ($s['mail_driver'] ?? 'log') === 'smtp', 'MAIL_DRIVER=' . ($s['mail_driver'] ?? ''));
        $push = ($s['push_driver'] ?? 'log') === 'fcm' && is_file((string) ($s['fcm_credentials'] ?? ''));
        $add('PUSH_DRIVER is fcm with a credentials file', $push, 'without it there are no push notifications', false);
        $add('No development admin in .env', ($s['dev_admin_email'] ?? '') === '' && ($s['dev_admin_password'] ?? '') === '', 'DEV_ADMIN_EMAIL / DEV_ADMIN_PASSWORD must be empty');
        $add('Map tiles over https', str_starts_with((string) ($s['tile_url'] ?? ''), 'https://'), (string) ($s['tile_url'] ?? ''));
        $add('storage/ is writable', !empty($machine['storage_writable']), 'uploads, exports, share images, logs');
        $add('GD with FreeType (share images)', !empty($machine['gd_freetype']), 'php-gd built with FreeType');
        $add('Share image fonts present', !empty($machine['fonts']), 'resources/fonts/DejaVuSansCondensed*.ttf');
        return $out;
    }

    /** The settings and machine facts of this installation. */
    public static function current(): array
    {
        $dirs = ['storage/uploads', 'storage/exports', 'storage/og', 'storage/logs', 'storage/cache'];
        $writable = true;
        foreach ($dirs as $d) {
            $writable = $writable && is_dir(CITYROVA_ROOT . '/' . $d) && is_writable(CITYROVA_ROOT . '/' . $d);
        }
        return [[
            'env' => config('app.env'), 'debug' => config('app.debug'), 'url' => config('app.url'), 'base_path' => config('app.base_path'),
            'secure_cookies' => config('app.secure_cookies'), 'jwt_secret' => config('auth.jwt_secret'),
            'android_fingerprints' => config('app.android_cert_fingerprints', []), 'ios_app_ids' => config('app.ios_app_ids', []), 'mail_driver' => config('mail.driver'),
            'push_driver' => config('push.driver'), 'fcm_credentials' => config('push.fcm_credentials'),
            'dev_admin_email' => (string) env('DEV_ADMIN_EMAIL', ''), 'dev_admin_password' => (string) env('DEV_ADMIN_PASSWORD', ''),
            'tile_url' => config('maps.tile_url'),
        ], [
            'storage_writable' => $writable,
            'gd_freetype' => function_exists('imagettftext') && (gd_info()['FreeType Support'] ?? false),
            'fonts' => is_file(CITYROVA_ROOT . '/resources/fonts/DejaVuSansCondensed.ttf') && is_file(CITYROVA_ROOT . '/resources/fonts/DejaVuSansCondensed-Bold.ttf'),
        ]];
    }
}
