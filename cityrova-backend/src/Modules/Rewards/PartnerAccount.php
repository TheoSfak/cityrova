<?php

declare(strict_types=1);

namespace Cityrova\Modules\Rewards;

use Cityrova\Core\Database;

/**
 * A partner shop's sign-in with its contact email and a password of its own. The password is set on the
 * shop's page (reached once from the emailed link); a forgotten one is replaced the same way: the link is
 * emailed again. Signing in leaves the same "this phone is the shop's" cookie as opening the link does.
 */
final class PartnerAccount
{
    public const MIN_PASSWORD = 8;
    public const MAX_PASSWORD = 200;

    /** Sets (or changes) the shop's password. Returns an error key of lang/, or null when it was set. */
    public static function setPassword(int $merchantId, string $password, string $repeat): ?string
    {
        $email = (string) Database::fetchValue('SELECT contact_email FROM merchants WHERE id = :id', ['id' => $merchantId]);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return 'shop.pw_no_email';
        }
        $n = mb_strlen($password);
        if ($n < self::MIN_PASSWORD || $n > self::MAX_PASSWORD) {
            return 'shop.pw_short';
        }
        if ($password !== $repeat) {
            return 'shop.pw_repeat';
        }
        Database::execute(
            'UPDATE merchants SET password_hash = :h, password_set_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = :id',
            ['h' => password_hash($password, PASSWORD_DEFAULT), 'id' => $merchantId]
        );
        return null;
    }

    /** The active or paused shop with this email and password, or null. */
    public static function check(string $email, string $password): ?array
    {
        $email = mb_strtolower(trim($email));
        $rows = $email === '' || $password === '' ? [] : Database::fetchAll(
            "SELECT * FROM merchants WHERE contact_email = :e AND password_hash IS NOT NULL AND status IN ('active','paused') ORDER BY id",
            ['e' => $email]
        );
        foreach ($rows as $m) {
            if (password_verify($password, (string) $m['password_hash'])) {
                Database::execute('UPDATE merchants SET last_login_at = UTC_TIMESTAMP() WHERE id = :id', ['id' => (int) $m['id']]);
                return $m;
            }
        }
        if (!$rows) {
            password_verify($password, '$2y$10$abcdefghijklmnopqrstuuFp0Nk7m5hY1oVhcl0Uo2k0bEHd7G3uK'); // the same time either way
        }
        return null;
    }

    /** Forgot the password: the shop's link is emailed again to its address (nothing is told either way). */
    public static function forgot(string $email): void
    {
        $email = mb_strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        $ids = Database::fetchAll("SELECT id FROM merchants WHERE contact_email = :e AND status IN ('active','paused') ORDER BY id LIMIT 3", ['e' => $email]);
        foreach ($ids as $r) {
            RewardService::sendLink((int) $r['id']);
        }
    }
}
