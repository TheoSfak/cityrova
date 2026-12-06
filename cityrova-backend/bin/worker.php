<?php

declare(strict_types=1);

/*
 * CITYROVA background worker.
 *   php bin/worker.php                      # all queues, forever
 *   php bin/worker.php --queue=mail --once  # drain one queue and exit (cron-friendly)
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/src/bootstrap.php';

$options = getopt('', ['queue:', 'once', 'max-jobs:', 'sleep:']);
$queues = isset($options['queue']) ? explode(',', (string) $options['queue']) : ['mail', 'push', 'gps', 'media', 'default'];

$worker = new Cityrova\Workers\Worker($queues, (int) ($options['sleep'] ?? 2));
$count = $worker->run(
    isset($options['once']),
    (int) ($options['max-jobs'] ?? 0),
    static function (string $line): void {
        echo '[' . gmdate('H:i:s') . '] ' . $line . PHP_EOL;
    }
);
echo "Processed {$count} job(s)." . PHP_EOL;
