<?php

declare(strict_types=1);

/*
 * CITYROVA console.
 *   php bin/console.php admin:create --email=you@example.com [--role=super_admin]
 *       (reads the password from the CITYROVA_ADMIN_PASSWORD env var or prompts on STDIN)
 *   php bin/console.php seed:dev        # development only: super admin from DEV_ADMIN_* in .env
 *   php bin/console.php preflight       # production readiness; exits 1 if any required check fails
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/src/bootstrap.php';

use Cityrova\Support\AdminAccount;

$command = $argv[1] ?? 'help';
// getopt() stops at the first plain word, which is the command itself, so the --key=value options after it are read here.
$options = [];
foreach (array_slice($argv, 2) as $arg) {
    if (preg_match('/^--(email|role|name)=(.*)$/s', $arg, $m)) {
        $options[$m[1]] = $m[2];
    }
}

$createAdmin = static function (string $email, string $password, string $role, string $name): void {
    try {
        $userId = AdminAccount::create($email, $password, $role, $name);
    } catch (\InvalidArgumentException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
    echo 'Admin ready: ' . mb_strtolower(trim($email)) . " ({$role}), user #{$userId}" . PHP_EOL;
};

switch ($command) {
    case 'admin:create':
        $email = (string) ($options['email'] ?? '');
        $role = (string) ($options['role'] ?? 'super_admin');
        $password = (string) (getenv('CITYROVA_ADMIN_PASSWORD') ?: '');
        if ($password === '') {
            echo 'Password: ';
            $password = trim((string) fgets(STDIN));
        }
        $createAdmin($email, $password, $role, (string) ($options['name'] ?? 'Admin'));
        break;

    case 'preflight':
        [$settings, $machine] = \Cityrova\Support\Preflight::current();
        $checks = \Cityrova\Support\Preflight::run($settings, $machine);
        $failed = count(array_filter($checks, static fn (array $c): bool => $c['level'] === 'fail'));
        echo 'Server' . PHP_EOL;
        foreach ($checks as $c) {
            if ($c['group'] === 'server') {
                echo '  ' . str_pad(strtoupper($c['level']), 5) . ' ' . $c['check'] . ($c['level'] === 'ok' ? '' : '  (' . $c['detail'] . ')') . PHP_EOL;
            }
        }
        echo PHP_EOL . 'Your accounts (docs/OWNER_SWITCH_ON.md)' . PHP_EOL;
        foreach ($checks as $c) {
            if ($c['group'] === 'accounts') {
                echo '  ' . str_pad($c['state'], 8) . ' ' . $c['check'] . '  (' . $c['detail'] . ')' . ($c['level'] === 'fail' ? '  <- blocks the launch' : '') . PHP_EOL;
            }
        }
        echo PHP_EOL . ($failed ? "{$failed} required check(s) failed: not ready for production." : 'Ready for production.') . PHP_EOL;
        exit($failed ? 1 : 0);

    case 'seed:dev':
        if (config('app.env') !== 'development') {
            fwrite(STDERR, "seed:dev runs only when APP_ENV=development\n");
            exit(1);
        }
        $email = (string) env('DEV_ADMIN_EMAIL', '');
        $password = (string) env('DEV_ADMIN_PASSWORD', '');
        if ($email === '' || $password === '') {
            fwrite(STDERR, "Set DEV_ADMIN_EMAIL and DEV_ADMIN_PASSWORD in .env\n");
            exit(1);
        }
        $createAdmin($email, $password, 'super_admin', 'Dev Admin');
        break;

    default:
        echo "Commands: admin:create --email= [--role=super_admin|admin|moderator] [--name=], preflight, seed:dev" . PHP_EOL;
}
