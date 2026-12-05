<?php

declare(strict_types=1);

/*
 * CITYROVA bootstrap: PSR-4 autoloading (Composer optional), .env, UTC, error reporting.
 * Shared by the web front controller, CLI workers and tests.
 */

define('CITYROVA_ROOT', dirname(__DIR__));

if (is_file(CITYROVA_ROOT . '/vendor/autoload.php')) {
    require CITYROVA_ROOT . '/vendor/autoload.php';
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'Cityrova\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $file = CITYROVA_ROOT . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

require_once CITYROVA_ROOT . '/src/helpers.php';

Cityrova\Core\Env::load(CITYROVA_ROOT . '/.env');

date_default_timezone_set('UTC');
mb_internal_encoding('UTF-8');

error_reporting(E_ALL);
ini_set('display_errors', config('app.debug') ? '1' : '0');
ini_set('log_errors', '1');
ini_set('error_log', CITYROVA_ROOT . '/storage/logs/php-error.log');
