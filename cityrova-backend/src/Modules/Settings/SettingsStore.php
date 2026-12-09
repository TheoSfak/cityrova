<?php

declare(strict_types=1);

namespace Cityrova\Modules\Settings;

use Cityrova\Core\Database;
use RuntimeException;

/**
 * Settings changed from the admin panel, in app_settings. A stored value takes precedence over .env.
 * Secrets are encrypted with AES-256-GCM under a key derived from JWT_SECRET: whoever can read the
 * database alone cannot read them, and changing JWT_SECRET makes them unreadable (they are then
 * treated as not set and must be entered again).
 */
final class SettingsStore
{
    private const CIPHER = 'aes-256-gcm';
    private const PREFIX = 'v1:';

    /** @return array<string, string> name => stored value, for names starting with $prefix */
    public static function all(string $prefix): array
    {
        try {
            $rows = Database::fetchAll('SELECT name, value FROM app_settings WHERE name LIKE :p', ['p' => $prefix . '%']);
        } catch (\Throwable) {
            return []; // no database yet (installer) or the migration has not run: .env alone applies
        }
        return array_column($rows, 'value', 'name');
    }

    /** @param array<string, ?string> $values name => value; null removes the setting */
    public static function put(array $values, ?int $adminId): void
    {
        Database::transaction(static function () use ($values, $adminId): void {
            foreach ($values as $name => $value) {
                if ($value === null) {
                    Database::execute('DELETE FROM app_settings WHERE name = :n', ['n' => $name]);
                    continue;
                }
                Database::execute(
                    'INSERT INTO app_settings (name, value, updated_by, updated_at) VALUES (:n, :v, :u, UTC_TIMESTAMP())
                     ON DUPLICATE KEY UPDATE value = VALUES(value), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)',
                    ['n' => $name, 'v' => $value, 'u' => $adminId]
                );
            }
        });
    }

    public static function encrypt(string $plain): string
    {
        $iv = random_bytes(12);
        $cipher = openssl_encrypt($plain, self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) {
            throw new RuntimeException('Could not encrypt the setting');
        }
        return self::PREFIX . base64_encode($iv . $tag . $cipher);
    }

    /** The plain text, or null when the value is not ours or the key changed. */
    public static function decrypt(string $stored): ?string
    {
        if (!str_starts_with($stored, self::PREFIX)) {
            return null;
        }
        $raw = base64_decode(substr($stored, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) < 29) {
            return null;
        }
        $plain = openssl_decrypt(substr($raw, 28), self::CIPHER, self::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        return $plain === false ? null : $plain;
    }

    private static function key(): string
    {
        $secret = (string) config('auth.jwt_secret');
        if (strlen($secret) < 32) {
            throw new RuntimeException('JWT_SECRET must be set before secrets can be stored');
        }
        return hash_hmac('sha256', 'cityrova app_settings v1', $secret, true);
    }
}
