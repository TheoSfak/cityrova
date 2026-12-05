<?php

declare(strict_types=1);

/* Applies pending SQL migrations: php bin/migrate.php */

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/src/bootstrap.php';

use Cityrova\Core\Migrator;

Migrator::createDatabaseIfMissing();
$ran = (new Migrator(CITYROVA_ROOT . '/migrations'))->migrate(static function (string $line): void {
    echo $line . PHP_EOL;
});
echo $ran ? 'Applied ' . count($ran) . ' migration(s).' . PHP_EOL : 'Nothing to migrate.' . PHP_EOL;
