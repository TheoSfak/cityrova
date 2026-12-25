<?php

declare(strict_types=1);

namespace Cityrova\Modules\Settings;

use Cityrova\Core\Http\ValidationException;

/**
 * Google Analytics 4 on the public website. The measurement ID (G-…) is saved in Admin → Settings. The tag
 * loads only after a visitor accepts the cookie banner (public/assets/js/analytics.js), never on pages whose
 * address can carry a token (password reset, email verification, account deletion) or in the admin panel,
 * and the address it reports has no query string. The app does not use it, on the phone or in the browser (/app).
 */
final class Analytics
{
    public const SETTING = 'analytics.ga_id';
    private const PATTERN = '/^G-[A-Z0-9]{4,20}$/';
    private const SKIP = '#/(admin|app|iphone-test|account-deletion|verify-email|reset-password)(/|$)#';

    private static ?string $cached = null;
    private static bool $loaded = false;

    /** The saved measurement ID, or null when none is set. */
    public static function id(): ?string
    {
        if (!self::$loaded) {
            $value = (string) (SettingsStore::all(self::SETTING)[self::SETTING] ?? '');
            self::$cached = preg_match(self::PATTERN, $value) ? $value : null;
            self::$loaded = true;
        }
        return self::$cached;
    }

    /** Whether the page at $path may load the tag (an ID is set and the page carries no token). */
    public static function enabledFor(string $path): bool
    {
        return self::id() !== null && !preg_match(self::SKIP, $path);
    }

    /** @return array{script: string, connect: string, img: string} extra CSP sources for pages that may load the tag */
    public static function cspSources(): array
    {
        return [
            'script' => ' https://www.googletagmanager.com',
            'connect' => ' https://*.google-analytics.com https://*.analytics.google.com https://www.googletagmanager.com',
            'img' => ' https://*.google-analytics.com https://*.googletagmanager.com',
        ];
    }

    /** Admin → Settings → Analytics: a new ID replaces the saved one; empty removes it. Returns changed|cleared|unchanged. */
    public static function save(array $input, int $adminId): string
    {
        $id = strtoupper(trim((string) ($input['ga_id'] ?? '')));
        $current = self::id();
        if ($id === '') {
            if ($current === null) {
                return 'unchanged';
            }
            SettingsStore::put([self::SETTING => null], $adminId);
            self::forget();
            return 'cleared';
        }
        if (!preg_match(self::PATTERN, $id)) {
            throw new ValidationException(['ga_id' => 'Το αναγνωριστικό μέτρησης μοιάζει με G-XXXXXXXXXX (Google Analytics 4).']);
        }
        if ($id === $current) {
            return 'unchanged';
        }
        SettingsStore::put([self::SETTING => $id], $adminId);
        self::forget();
        return 'changed';
    }

    public static function forget(): void
    {
        self::$loaded = false;
        self::$cached = null;
    }
}
