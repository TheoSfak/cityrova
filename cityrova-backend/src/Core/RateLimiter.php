<?php

declare(strict_types=1);

namespace Cityrova\Core;

use Cityrova\Core\Http\HttpException;

/** Fixed-window rate limiter stored in MariaDB (works across PHP-FPM workers). */
final class RateLimiter
{
    /**
     * Records a hit and returns the number of seconds until the window resets
     * if the limit is exceeded, or 0 when the request is allowed.
     */
    public static function hit(string $key, int $maxHits, int $windowSeconds): int
    {
        $bucket = hash('sha256', $key);
        Database::execute(
            'INSERT INTO rate_limits (bucket_key, hits, window_started_at, expires_at)
             VALUES (:k, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL :w SECOND)
             ON DUPLICATE KEY UPDATE
                hits = IF(expires_at <= UTC_TIMESTAMP(), 1, hits + 1),
                window_started_at = IF(expires_at <= UTC_TIMESTAMP(), UTC_TIMESTAMP(), window_started_at),
                expires_at = IF(expires_at <= UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL :w2 SECOND, expires_at)',
            ['k' => $bucket, 'w' => $windowSeconds, 'w2' => $windowSeconds]
        );
        $row = Database::fetch(
            'SELECT hits, GREATEST(1, TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), expires_at)) AS retry_after
             FROM rate_limits WHERE bucket_key = :k',
            ['k' => $bucket]
        );
        if ($row && (int) $row['hits'] > $maxHits) {
            return (int) $row['retry_after'];
        }
        return 0;
    }

    /** Throws 429 when the limit is exceeded. */
    public static function enforce(string $key, int $maxHits, int $windowSeconds): void
    {
        $retry = self::hit($key, $maxHits, $windowSeconds);
        if ($retry > 0) {
            throw HttpException::tooManyRequests($retry);
        }
    }

    public static function clear(string $key): void
    {
        Database::execute('DELETE FROM rate_limits WHERE bucket_key = :k', ['k' => hash('sha256', $key)]);
    }

    public static function purgeExpired(): int
    {
        return Database::execute('DELETE FROM rate_limits WHERE expires_at < UTC_TIMESTAMP() - INTERVAL 1 HOUR');
    }
}
