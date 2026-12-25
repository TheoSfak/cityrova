<?php

declare(strict_types=1);

namespace Cityrova\Modules\Auth;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Jwt;
use Cityrova\Core\Logger;
use Cityrova\Modules\Admin\AuditLog;

/**
 * Short-lived JWT access tokens + opaque, hashed refresh tokens with rotation and reuse detection.
 * A replaced refresh token still works while the one that replaced it has never been used: the app may have closed,
 * or lost its connection, before it could save the new one. The new one is then cancelled, so if somebody else holds
 * either of them, the second to use theirs is refused and the device session ends for both.
 * Access tokens carry the user's token_version ("tv"); bumping it revokes every access token at once.
 */
final class TokenService
{
    public static function issue(int $userId, ?string $deviceName, ?string $ip, ?string $familyId = null): array
    {
        $user = Database::fetch('SELECT token_version FROM users WHERE id = :id', ['id' => $userId]);
        if (!$user) {
            throw HttpException::unauthorized();
        }
        $accessTtl = (int) config('auth.access_ttl', 900);
        $refreshTtl = (int) config('auth.refresh_ttl', 5184000);
        $now = time();

        $access = Jwt::encode([
            'iss' => config('auth.jwt_issuer'),
            'sub' => (string) $userId,
            'iat' => $now,
            'nbf' => $now,
            'exp' => $now + $accessTtl,
            'jti' => bin2hex(random_bytes(8)),
            'tv' => (int) $user['token_version'],
            'typ' => 'access',
        ], (string) config('auth.jwt_secret'));

        $refresh = random_token(48);
        Database::insert(
            'INSERT INTO refresh_tokens (user_id, family_id, token_hash, device_name, ip_address, created_at, expires_at)
             VALUES (:u, :f, :h, :d, :ip, UTC_TIMESTAMP(), :e)',
            [
                'u' => $userId,
                'f' => $familyId ?? bin2hex(random_bytes(16)),
                'h' => token_hash($refresh),
                'd' => $deviceName !== null ? mb_substr($deviceName, 0, 100) : null,
                'ip' => $ip,
                'e' => utc_plus($refreshTtl),
            ]
        );

        return [
            'token_type' => 'Bearer',
            'access_token' => $access,
            'expires_in' => $accessTtl,
            'refresh_token' => $refresh,
            'refresh_expires_in' => $refreshTtl,
        ];
    }

    /**
     * Rotates a refresh token. Presenting one that was already replaced revokes its whole family, unless the
     * replacement is still waiting to be used (see above).
     */
    public static function refresh(string $refreshToken, ?string $ip): array
    {
        // The transaction only commits a successful rotation. Revocations triggered by a
        // rejected token are written after it, so throwing the 401 cannot roll them back.
        $outcome = Database::transaction(static function () use ($refreshToken, $ip): array {
            // One renewal at a time for each person, so two tokens of a family are never judged side by side.
            Database::fetch(
                'SELECT id FROM users WHERE id = (SELECT user_id FROM refresh_tokens WHERE token_hash = :h) FOR UPDATE',
                ['h' => token_hash($refreshToken)]
            );
            $row = Database::fetch(
                'SELECT r.*, u.status FROM refresh_tokens r JOIN users u ON u.id = r.user_id
                 WHERE r.token_hash = :h FOR UPDATE',
                ['h' => token_hash($refreshToken)]
            );
            if (!$row) {
                return ['reject' => 'invalid'];
            }
            $unused = null;
            if ($row['revoked_at'] !== null) {
                if (!in_array($row['revoked_reason'], ['rotated', 'superseded'], true)) {
                    return ['reject' => 'invalid', 'row' => $row];
                }
                $unused = $row['revoked_reason'] === 'rotated' ? self::unusedReplacement($row) : null;
                if ($unused === null) {
                    return ['reject' => 'reuse', 'row' => $row];
                }
            }
            if (strtotime($row['expires_at'] . ' UTC') <= time()) {
                return ['reject' => 'invalid'];
            }
            if (!in_array($row['status'], ['active', 'pending_deletion'], true)) {
                return ['reject' => 'inactive', 'row' => $row];
            }
            if ($unused !== null) {
                Database::execute(
                    'UPDATE refresh_tokens SET revoked_at = UTC_TIMESTAMP(), revoked_reason = \'superseded\' WHERE id = :id',
                    ['id' => $unused]
                );
            }
            Database::execute(
                'UPDATE refresh_tokens SET revoked_at = UTC_TIMESTAMP(), revoked_reason = \'rotated\', last_used_at = UTC_TIMESTAMP()
                 WHERE id = :id',
                ['id' => (int) $row['id']]
            );
            return ['tokens' => self::issue((int) $row['user_id'], $row['device_name'], $ip, $row['family_id'])];
        });

        if (isset($outcome['tokens'])) {
            return $outcome['tokens'];
        }
        $row = $outcome['row'] ?? null;
        if ($outcome['reject'] === 'reuse') {
            // A rotated token was presented again: it may be stolen. Kill the whole device session.
            self::revokeFamily($row['family_id'], 'reuse_detected');
            Logger::warning('Refresh token reuse detected', ['user_id' => (int) $row['user_id']]);
            AuditLog::record((int) $row['user_id'], 'auth.refresh_reuse_detected', 'user', (int) $row['user_id'], [], $ip);
        }
        if ($outcome['reject'] === 'inactive') {
            self::revokeFamily($row['family_id'], 'account_inactive');
            throw new HttpException(403, 'ACCOUNT_INACTIVE', __('auth.account_inactive'));
        }
        throw new HttpException(401, 'INVALID_REFRESH_TOKEN', __('auth.invalid_refresh'));
    }

    /** The id of the live token that replaced this one, if none given since has ever been used; else null. */
    private static function unusedReplacement(array $row): ?int
    {
        $later = Database::fetchAll(
            'SELECT id, last_used_at, revoked_at FROM refresh_tokens WHERE family_id = :f AND id > :id ORDER BY id DESC FOR UPDATE',
            ['f' => $row['family_id'], 'id' => (int) $row['id']]
        );
        // The newest one is revoked after a sign-out, a password change or a block: nothing to go back to.
        if (!$later || $later[0]['revoked_at'] !== null) {
            return null;
        }
        foreach ($later as $t) {
            if ($t['last_used_at'] !== null) {
                return null;
            }
        }
        return (int) $later[0]['id'];
    }

    /** Whose refresh token this is, or null. */
    public static function owner(string $refreshToken): ?int
    {
        $id = Database::fetchValue('SELECT user_id FROM refresh_tokens WHERE token_hash = :h', ['h' => token_hash($refreshToken)]);
        return $id === null || $id === false ? null : (int) $id;
    }

    /** Logs out one device: revokes the family the given refresh token belongs to. */
    public static function revokeByToken(string $refreshToken, int $userId): void
    {
        $row = Database::fetch(
            'SELECT family_id FROM refresh_tokens WHERE token_hash = :h AND user_id = :u',
            ['h' => token_hash($refreshToken), 'u' => $userId]
        );
        if ($row) {
            self::revokeFamily($row['family_id'], 'logout');
        }
    }

    public static function revokeFamily(string $familyId, string $reason): void
    {
        Database::execute(
            'UPDATE refresh_tokens SET revoked_at = UTC_TIMESTAMP(), revoked_reason = :r
             WHERE family_id = :f AND revoked_at IS NULL',
            ['r' => $reason, 'f' => $familyId]
        );
    }

    /**
     * Logs out every device: revokes all refresh tokens and invalidates all access tokens. Their push tokens go
     * too, so a phone that is no longer signed in shows no names or walk titles on its lock screen; the app
     * registers again when someone signs in on it.
     */
    public static function revokeAll(int $userId, string $reason = 'logout_all'): void
    {
        Database::execute('DELETE FROM notification_devices WHERE user_id = :u', ['u' => $userId]);
        Database::execute(
            'UPDATE refresh_tokens SET revoked_at = UTC_TIMESTAMP(), revoked_reason = :r
             WHERE user_id = :u AND revoked_at IS NULL',
            ['r' => $reason, 'u' => $userId]
        );
        Database::execute(
            'UPDATE users SET token_version = token_version + 1, updated_at = UTC_TIMESTAMP() WHERE id = :u',
            ['u' => $userId]
        );
    }

    /**
     * Validates an access token and returns the minimal user record.
     * @throws HttpException 401
     */
    public static function authenticate(string $jwt): array
    {
        try {
            $claims = Jwt::decode($jwt, (string) config('auth.jwt_secret'));
        } catch (\InvalidArgumentException) {
            throw HttpException::unauthorized();
        }
        if (($claims['typ'] ?? null) !== 'access' || ($claims['iss'] ?? null) !== config('auth.jwt_issuer')) {
            throw HttpException::unauthorized();
        }
        $user = Database::fetch(
            'SELECT id, email, status, locale, token_version, email_verified_at FROM users WHERE id = :id',
            ['id' => (int) ($claims['sub'] ?? 0)]
        );
        if (!$user || (int) $user['token_version'] !== (int) ($claims['tv'] ?? -1)) {
            throw HttpException::unauthorized();
        }
        if (!in_array($user['status'], ['active', 'pending_deletion'], true)) {
            throw new HttpException(403, 'ACCOUNT_INACTIVE', __('auth.account_inactive'));
        }
        $user['id'] = (int) $user['id'];
        return $user;
    }
}
