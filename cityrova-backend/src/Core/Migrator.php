<?php

declare(strict_types=1);

namespace Cityrova\Core;

use PDO;

/**
 * Applies numbered files from migrations/ in order and records them in schema_migrations.
 * An .sql file may contain several statements separated by a line that is exactly ";" or by ";\n".
 * A .php file returns a callable for work SQL cannot do (such as filling a table from PHP code);
 * it runs once, in the same name order as the SQL files.
 */
final class Migrator
{
    public function __construct(private readonly string $dir)
    {
    }

    public static function createDatabaseIfMissing(): void
    {
        $name = (string) config('database.name');
        if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {
            throw new \RuntimeException('Invalid database name');
        }
        $dsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', config('database.host'), (int) config('database.port'));
        $user = (string) config('database.user');
        $password = (string) config('database.password');
        // A database that already exists is left alone. This matters on hosts where the app's login may use its
        // own database but not run CREATE DATABASE, which fails there even with IF NOT EXISTS.
        try {
            new PDO($dsn . ';dbname=' . $name, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            return;
        } catch (\PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1049) { // 1049: unknown database. Anything else is a real failure.
                throw $e;
            }
        }
        $pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }

    /** @return list<string> applied file names */
    public function migrate(?callable $output = null): array
    {
        $pdo = Database::pdo();
        $pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
            filename VARCHAR(191) NOT NULL PRIMARY KEY,
            applied_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

        $applied = array_column(Database::fetchAll('SELECT filename FROM schema_migrations'), 'filename');
        $files = array_merge(glob($this->dir . '/*.sql') ?: [], glob($this->dir . '/*.php') ?: []);
        usort($files, static fn (string $a, string $b): int => strcmp(basename($a), basename($b)));

        $ran = [];
        foreach ($files as $file) {
            $name = basename($file);
            if (in_array($name, $applied, true)) {
                continue;
            }
            $output && $output("Migrating {$name}");
            if (str_ends_with($name, '.php')) {
                $step = require $file;
                if (!is_callable($step)) {
                    throw new \RuntimeException("Migration {$name} must return a callable");
                }
                $step();
            } else {
                foreach (self::splitStatements((string) file_get_contents($file)) as $statement) {
                    $pdo->exec($statement);
                }
            }
            Database::execute('INSERT INTO schema_migrations (filename, applied_at) VALUES (:f, UTC_TIMESTAMP())', ['f' => $name]);
            $ran[] = $name;
        }
        return $ran;
    }

    /** @return list<string> */
    public static function splitStatements(string $sql): array
    {
        // Strip "-- comment" lines, then split on semicolons at end of line.
        // The /u flag matters: without it \R also matches byte 0x85, which occurs inside
        // UTF-8 Greek letters (e.g. "υ" = CF 85) and would corrupt the SQL.
        $lines = array_filter(
            preg_split('/\R/u', $sql) ?: [],
            static fn (string $l): bool => !preg_match('/^\s*--/u', $l)
        );
        $parts = preg_split('/;\s*(?:\R|$)/u', implode("\n", $lines)) ?: [];
        return array_values(array_filter(array_map('trim', $parts), static fn (string $s): bool => $s !== ''));
    }
}
