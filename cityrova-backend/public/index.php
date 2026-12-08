<?php

declare(strict_types=1);

/* CITYROVA front controller: public site, /api/v1 and /admin share one kernel and one MariaDB. */

require dirname(__DIR__) . '/src/bootstrap.php';

// Not installed yet (no .env), or an install that stopped part-way: the browser installer answers instead.
if (!Cityrova\Install\Installer::isInstalled() && Cityrova\Install\WebInstaller::intercept()) {
    exit;
}

(new Cityrova\Core\App())->handle()->send();
