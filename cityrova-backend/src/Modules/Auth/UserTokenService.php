<?php

declare(strict_types=1);

namespace Cityrova\Modules\Auth;

use Cityrova\Core\Database;

/**
 * Single-use, hashed, expiring tokens for email verification, password reset
 * and web account-deletion confirmation. Only the SHA-256 hash is stored.
 */
final class UserTokenService
{
    public const EMAIL_VERIFICATION = 'email_verification';
    public const PASSWORD_RESET = 'password_reset';
    public const ACCOUNT_DELETION = 'account_deletion';

    /** Issues a new token, invalidating older unused tokens of the same purpose. */
    public static function issue(int $userId, string $purpose, int $ttlSeconds): string
    {
        $token = random_token(32);
        Database::transaction(static function () use ($userId, $purpose, $ttlSeconds, $token): void {
            Database::execute(
                'UPDATE user_tokens SET used_at = UTC_TIMESTAMP() WHERE user_id = :u AND purpose = :p AND used_at IS NULL',
                ['u' => $userId, 'p' => $purpose]
            );
            Database::insert(
                'INSERT INTO user_tokens (user_id, purpose, token_hash, expires_at, created_at)
                 VALUES (:u, :p, :h, :e, UTC_TIMESTAMP())',
                ['u' => $userId, 'p' => $purpose, 'h' => token_hash($token), 'e' => utc_plus($ttlSeconds)]
            );
        });
        return $token;
    }

    /** Returns the user id if the token is valid and unexpired, without consuming it. */
    public static function peek(string $token, string $purpose): ?int
    {
        if ($token === '' || strlen($token) > 200) {
            return null;
        }
        $row = Database::fetch(
            'SELECT user_id FROM user_tokens
             WHERE token_hash = :h AND purpose = :p AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()',
            ['h' => token_hash($token), 'p' => $purpose]
        );
        return $row ? (int) $row['user_id'] : null;
    }

    /** Consumes the token atomically; returns the user id or null. */
    public static function consume(string $token, string $purpose): ?int
    {
        $userId = self::peek($token, $purpose);
        if ($userId === null) {
            return null;
        }
        $updated = Database::execute(
            'UPDATE user_tokens SET used_at = UTC_TIMESTAMP()
             WHERE token_hash = :h AND purpose = :p AND used_at IS NULL',
            ['h' => token_hash($token), 'p' => $purpose]
        );
        return $updated === 1 ? $userId : null;
    }
}
