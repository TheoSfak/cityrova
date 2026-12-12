<?php

declare(strict_types=1);

/* CITYROVA front controller: public site, /api/v1 and /admin share one kernel and one MariaDB. */

require dirname(__DIR__) . '/src/bootstrap.php';

if (!Cityrova\Install\Installer::isInstalled()) {
    // Not installed yet (no .env), or an install that stopped part-way: the browser installer answers instead.
    if (Cityrova\Install\WebInstaller::intercept()) {
        exit;
    }
} else {
    // New code from a Git deployment may bring new migrations: the first request applies them.
    Cityrova\Install\AutoMigrate::check();
}

(new Cityrova\Core\App())->handle()->send();
// A walk just finished is processed now, with the answer already on the phone (the worker remains the fallback).
Cityrova\Core\AfterResponse::run();
