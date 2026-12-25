<?php

declare(strict_types=1);

namespace Cityrova\Core;

use PDO;
use PDOException;
use PDOStatement;

/**
 * Single shared MariaDB connection (site, API, admin, workers).
 * Native prepared statements only (ATTR_EMULATE_PREPARES = false), UTC session.
 */
final class Database
{
    /** How long a request waits for a free connection before it gives up. */
    private const WAIT_SECONDS = 3.0;

    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                config('database.host'),
                (int) config('database.port'),
                config('database.name')
            );
            $pdo = self::patiently(static fn (): PDO => new PDO($dsn, (string) config('database.user'), (string) config('database.password'), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_STRINGIFY_FETCHES => false,
            ]));
            $pdo->exec("SET time_zone = '+00:00', NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
            self::$pdo = $pdo;
        }
        return self::$pdo;
    }

    /**
     * Shared hosting allows an account only so many connections at once (about 20 on Hostinger), and the app's Home alone
     * asks for more than 20 things together. Each connection is held for some milliseconds, so a request that finds
     * them all taken waits its turn instead of answering 500. Any other failure is thrown at once.
     *
     * @template T
     * @param callable():T $connect
     * @return T
     */
    public static function patiently(callable $connect, float $waitSeconds = self::WAIT_SECONDS): mixed
    {
        $until = microtime(true) + $waitSeconds;
        for ($pause = 20; ; $pause = min(200, $pause * 2)) {
            try {
                return $connect();
            } catch (PDOException $e) {
                if (!self::isFull($e) || microtime(true) >= $until) {
                    throw $e;
                }
                // A random pause, so those who wait do not all come back together.
                usleep(random_int(intdiv($pause, 2), $pause) * 1000);
            }
        }
    }

    /** Whether the database only had no room for one more connection right now. */
    private static function isFull(PDOException $e): bool
    {
        return match ((int) ($e->errorInfo[1] ?? $e->getCode())) {
            1040, 1203 => true, // too many connections: of everybody, of this user
            1226 => str_contains($e->getMessage(), 'max_user_connections'), // the same code tells of hourly limits, which do not pass soon
            // Not reached at all. Hostinger refuses the connections over its limit with "Operation not permitted", before
            // the database hears of them; "temporarily unavailable" is a full socket queue.
            2002 => str_contains($e->getMessage(), 'Operation not permitted') || str_contains($e->getMessage(), 'temporarily unavailable'),
            default => false,
        };
    }

    public static function disconnect(): void
    {
        self::$pdo = null;
    }

    public static function run(string $sql, array $params = []): PDOStatement
    {
        $stmt = self::pdo()->prepare($sql);
        foreach ($params as $key => $value) {
            $name = is_int($key) ? $key + 1 : (str_starts_with($key, ':') ? $key : ':' . $key);
            $type = match (true) {
                is_int($value) => PDO::PARAM_INT,
                is_bool($value) => PDO::PARAM_BOOL,
                $value === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            };
            $stmt->bindValue($name, $value, $type);
        }
        $stmt->execute();
        return $stmt;
    }

    public static function fetch(string $sql, array $params = []): ?array
    {
        $row = self::run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public static function fetchAll(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll();
    }

    public static function fetchValue(string $sql, array $params = []): mixed
    {
        $value = self::run($sql, $params)->fetchColumn();
        return $value === false ? null : $value;
    }

    /** Returns affected row count. */
    public static function execute(string $sql, array $params = []): int
    {
        return self::run($sql, $params)->rowCount();
    }

    /** Runs an INSERT and returns the new auto-increment id. */
    public static function insert(string $sql, array $params = []): int
    {
        self::run($sql, $params);
        return (int) self::pdo()->lastInsertId();
    }

    /**
     * Builds a prepared-statement IN list: [":p0,:p1", ['p0' => 1, 'p1' => 2]].
     * An empty list yields "NULL" so that "x IN (NULL)" matches nothing.
     * @param list<int|string> $values
     * @return array{0:string,1:array<string,int|string>}
     */
    public static function in(array $values, string $prefix = 'in'): array
    {
        $values = array_values(array_unique($values));
        if (!$values) {
            return ['NULL', []];
        }
        $names = [];
        $params = [];
        foreach ($values as $i => $value) {
            $names[] = ':' . $prefix . $i;
            $params[$prefix . $i] = $value;
        }
        return [implode(',', $names), $params];
    }

    /**
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public static function transaction(callable $fn): mixed
    {
        $pdo = self::pdo();
        if ($pdo->inTransaction()) {
            return $fn();
        }
        $pdo->beginTransaction();
        try {
            $result = $fn();
            $pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}
