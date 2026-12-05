<?php

declare(strict_types=1);

/* CITYROVA front controller: public site, /api/v1 and /admin share one kernel and one MariaDB. */

require dirname(__DIR__) . '/src/bootstrap.php';

(new Cityrova\Core\App())->handle()->send();
