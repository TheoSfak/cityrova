<?php

declare(strict_types=1);

namespace Cityrova\Install;

use Cityrova\Core\Logger;
use Cityrova\Core\Migrator;

/**
 * Applies new migrations on the first request after new code arrives, for hosting where a Git deployment only
 * copies files and nothing runs bin/migrate.php (Hostinger's auto-deployment). On a server with deploy/update.sh
 * it finds nothing to do.
 *
 * Each request compares the migration file names with storage/cache/migrations.state: one glob and one small
 * read. When they differ, one request applies the new files under a lock while the others wait for it, so a
 * migration never runs twice. A failure is logged and tried again at most every five minutes, so a broken
 * migration does not slow every request.
 */
final class AutoMigrate
{
    private const RETRY_SECONDS = 300;

    private static function stateFile(): string
    {
        return CITYROVA_ROOT . '/storage/cache/migrations.state';
    }

    private static function signature(): string
    {
        $names = array_map('basename', array_merge(glob(CITYROVA_ROOT . '/migrations/*.sql') ?: [], glob(CITYROVA_ROOT . '/migrations/*.php') ?: []));
        sort($names);
        return sha1(implode("\n", $names));
    }

    /** Records the current migrations as applied (the installer calls this when it has run them). */
    public static function remember(): void
    {
        @file_put_contents(self::stateFile(), self::signature());
    }

    /** True when it has nothing to do: the state matches, or a recent failure is waiting out its pause. */
    private static function settled(string $signature): bool
    {
        $state = (string) @file_get_contents(self::stateFile());
        if ($state === $signature) {
            return true;
        }
        return preg_match('/^failed (\d+) ' . $signature . '$/', $state, $m) === 1 && time() - (int) $m[1] < self::RETRY_SECONDS;
    }

    /** Called on every request of an installed site, before the app. */
    public static function check(): void
    {
        $signature = self::signature();
        if (self::settled($signature)) {
            return;
        }
        $lock = @fopen(CITYROVA_ROOT . '/storage/cache/migrate.lock', 'c');
        if ($lock === false) {
            return;
        }
        try {
            flock($lock, LOCK_EX);
            if (self::settled($signature)) {
                return; // another request applied them while this one waited
            }
            @set_time_limit(300);
            $ran = (new Migrator(CITYROVA_ROOT . '/migrations'))->migrate();
            file_put_contents(self::stateFile(), $signature);
            if ($ran) {
                Logger::info('Applied new migrations after a deployment', ['migrations' => $ran]);
            }
        } catch (\Throwable $e) {
            @file_put_contents(self::stateFile(), 'failed ' . time() . ' ' . $signature);
            Logger::error('A migration failed after a deployment; retrying in 5 minutes', ['error' => $e->getMessage()]);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
