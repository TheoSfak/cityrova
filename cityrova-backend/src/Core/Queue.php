<?php

declare(strict_types=1);

namespace Cityrova\Core;

/**
 * MariaDB-backed job queue (table `jobs`) consumed by bin/worker.php.
 * Heavy work (mail, GPS processing, EXIF stripping, H3, FCM) never runs while a client waits for an answer:
 * a just-finished walk may get a head start after the answer is sent (AfterResponse + Worker::runNow).
 */
final class Queue
{
    public static function push(string $job, array $payload = [], string $queue = 'default', int $delaySeconds = 0): int
    {
        return Database::insert(
            'INSERT INTO jobs (queue, job, payload_json, attempts, available_at, created_at)
             VALUES (:q, :j, :p, 0, UTC_TIMESTAMP() + INTERVAL :d SECOND, UTC_TIMESTAMP())',
            [
                'q' => $queue,
                'j' => $job,
                'p' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'd' => max(0, $delaySeconds),
            ]
        );
    }

    /**
     * Atomically reserves the next available job. Works on MariaDB 10.4
     * (no SKIP LOCKED needed): the UPDATE ... LIMIT 1 claims a row with a unique worker token.
     */
    public static function reserve(string $queue, string $workerId, int $staleAfterSeconds = 900): ?array
    {
        $token = $workerId . ':' . bin2hex(random_bytes(6));
        $claimed = Database::execute(
            'UPDATE jobs SET reserved_at = UTC_TIMESTAMP(), reserved_by = :t, attempts = attempts + 1
             WHERE queue = :q AND failed_at IS NULL AND available_at <= UTC_TIMESTAMP()
               AND (reserved_at IS NULL OR reserved_at < UTC_TIMESTAMP() - INTERVAL :stale SECOND)
             ORDER BY id LIMIT 1',
            ['t' => $token, 'q' => $queue, 'stale' => $staleAfterSeconds]
        );
        if ($claimed === 0) {
            return null;
        }
        $job = Database::fetch('SELECT * FROM jobs WHERE reserved_by = :t', ['t' => $token]);
        if ($job) {
            $job['payload'] = json_decode((string) $job['payload_json'], true) ?: [];
        }
        return $job;
    }

    /** Claims one particular job, if no worker has it yet (the same claim as reserve(), by id). */
    public static function reserveId(int $jobId, string $workerId): ?array
    {
        $token = $workerId . ':' . bin2hex(random_bytes(6));
        $claimed = Database::execute(
            'UPDATE jobs SET reserved_at = UTC_TIMESTAMP(), reserved_by = :t, attempts = attempts + 1
             WHERE id = :id AND failed_at IS NULL AND reserved_at IS NULL AND available_at <= UTC_TIMESTAMP()',
            ['t' => $token, 'id' => $jobId]
        );
        if ($claimed === 0) {
            return null;
        }
        $job = Database::fetch('SELECT * FROM jobs WHERE reserved_by = :t', ['t' => $token]);
        if ($job) {
            $job['payload'] = json_decode((string) $job['payload_json'], true) ?: [];
        }
        return $job;
    }

    public static function complete(int $jobId): void
    {
        Database::execute('DELETE FROM jobs WHERE id = :id', ['id' => $jobId]);
    }

    public static function release(array $job, string $error, int $maxAttempts = 5): void
    {
        $attempts = (int) $job['attempts'];
        if ($attempts >= $maxAttempts) {
            Database::execute(
                'UPDATE jobs SET failed_at = UTC_TIMESTAMP(), reserved_at = NULL, reserved_by = NULL, last_error = :e WHERE id = :id',
                ['e' => mb_substr($error, 0, 2000), 'id' => (int) $job['id']]
            );
            return;
        }
        $backoff = min(3600, 30 * (2 ** ($attempts - 1)));
        Database::execute(
            'UPDATE jobs SET reserved_at = NULL, reserved_by = NULL, last_error = :e,
                available_at = UTC_TIMESTAMP() + INTERVAL :b SECOND WHERE id = :id',
            ['e' => mb_substr($error, 0, 2000), 'b' => $backoff, 'id' => (int) $job['id']]
        );
    }

    public static function retry(int $jobId): void
    {
        Database::execute(
            'UPDATE jobs SET failed_at = NULL, attempts = 0, reserved_at = NULL, reserved_by = NULL,
                available_at = UTC_TIMESTAMP() WHERE id = :id',
            ['id' => $jobId]
        );
    }
}
