<?php

declare(strict_types=1);

/*
 * CITYROVA installer: from an empty database to a working site, once per server.
 *
 *   php bin/install.php               asks its questions
 *   php bin/install.php --help        every option, for an install without questions
 *
 * In this order, stopping at the first problem:
 *   1. PHP version and extensions
 *   2. the settings file .env: written from your answers (production values, a new JWT secret), or the one
 *      already there is used as it is
 *   3. the database login is tried, and the database made if it does not exist yet
 *   4. the storage folders
 *   5. the tables (every file in migrations/, the same as bin/migrate.php)
 *   6. the first admin, unless there is one already
 *   7. preflight: what is still missing before the launch (not a stop: the accounts can follow)
 *   8. storage/installed.lock, so the installer does not run twice. Updates go through deploy/update.sh,
 *      or bin/migrate.php after a new copy of the code.
 *
 * Passwords are never options (they would stay in the shell history). It asks for them, or reads them from
 * CITYROVA_DB_PASSWORD, CITYROVA_ADMIN_PASSWORD and CITYROVA_SMTP_PASSWORD.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__);
$lockFile = $root . '/storage/installed.lock';
$envFile = $root . '/.env';

$opts = getopt('', [
    'help', 'no-interaction',
    'url:', 'db-host:', 'db-port:', 'db-name:', 'db-user:',
    'smtp-host:', 'smtp-port:', 'smtp-encryption:', 'smtp-user:', 'mail-from:',
    'support-email:', 'privacy-email:', 'legal-name:', 'legal-address:', 'tile-url:',
    'admin-email:', 'admin-name:', 'skip-admin',
]);

if (isset($opts['help'])) {
    echo <<<HELP
    CITYROVA installer

      php bin/install.php [options]

    Without --no-interaction it asks for anything not given here. With it, the defaults are used and a
    missing required answer stops the install.

      --url=URL              the site's address (default https://cityrova.gr)
      --db-host=HOST         default localhost
      --db-port=PORT         default 3306
      --db-name=NAME         default cityrova
      --db-user=USER         default cityrova
      --smtp-host=HOST       mail server; empty: mail is only written to storage/mail (nobody receives it)
      --smtp-port=PORT       default 587
      --smtp-encryption=tls|ssl   default tls
      --smtp-user=USER
      --mail-from=ADDRESS    default no-reply@ the site's host
      --support-email=ADDRESS, --privacy-email=ADDRESS   default support@ and privacy@ the site's host
      --legal-name=NAME, --legal-address=TEXT            shown on the legal pages
      --tile-url=URL         map tiles (https, with {z}/{x}/{y}); empty keeps OpenStreetMap's, which preflight flags
      --admin-email=ADDRESS, --admin-name=NAME           the first admin
      --skip-admin           make no admin now (bin/console.php admin:create later)

    Passwords: asked for, or CITYROVA_DB_PASSWORD, CITYROVA_SMTP_PASSWORD, CITYROVA_ADMIN_PASSWORD.

    HELP;
    exit(0);
}

$interactive = !isset($opts['no-interaction']);
$step = 0;

function say(string $line = ''): void
{
    echo $line . PHP_EOL;
}

function heading(string $title): void
{
    global $step;
    $step++;
    say();
    say("{$step}. {$title}");
}

function stop(string $message): never
{
    fwrite(STDERR, PHP_EOL . 'Install stopped: ' . $message . PHP_EOL);
    exit(1);
}

/** An answer: the option, else the question, else the default. $required: an empty answer is not accepted. */
function ask(string $question, ?string $option, string $default = '', bool $required = false): string
{
    global $opts, $interactive;
    if ($option !== null && isset($opts[$option])) {
        return trim((string) $opts[$option]);
    }
    if (!$interactive) {
        if ($required && $default === '') {
            stop("--{$option} is needed with --no-interaction");
        }
        return $default;
    }
    while (true) {
        echo '   ' . $question . ($default !== '' ? " [{$default}]" : '') . ': ';
        $line = fgets(STDIN);
        if ($line === false) {
            stop('no more input');
        }
        $answer = trim($line);
        if ($answer === '') {
            $answer = $default;
        }
        if ($answer !== '' || !$required) {
            return $answer;
        }
    }
}

/** A password: the environment variable, else asked for without showing it where the terminal allows. */
function askSecret(string $question, string $envVar, bool $required = true, bool $confirm = false): string
{
    global $interactive;
    $value = getenv($envVar);
    if ($value !== false && $value !== '') {
        return $value;
    }
    if (!$interactive) {
        if ($required) {
            stop("{$envVar} is needed with --no-interaction");
        }
        return '';
    }
    $hide = DIRECTORY_SEPARATOR === '/' && function_exists('stream_isatty') && stream_isatty(STDIN);
    while (true) {
        echo '   ' . $question . ': ';
        $hide && shell_exec('stty -echo');
        $line = fgets(STDIN);
        $hide && shell_exec('stty echo');
        $hide && print PHP_EOL;
        if ($line === false) {
            stop('no more input');
        }
        $secret = rtrim($line, "\r\n");
        if ($secret === '' && $required) {
            continue;
        }
        if ($confirm && $secret !== '') {
            echo '   Again: ';
            $hide && shell_exec('stty -echo');
            $again = rtrim((string) fgets(STDIN), "\r\n");
            $hide && shell_exec('stty echo');
            $hide && print PHP_EOL;
            if ($again !== $secret) {
                say('   Those two were not the same. Once more.');
                continue;
            }
        }
        return $secret;
    }
}

/** A value as .env writes it. The loader does not unescape, so a value with both kinds of quote cannot be stored. */
function envValue(string $value): string
{
    if (preg_match('/[\r\n]/', $value)) {
        stop('a setting cannot span lines');
    }
    if ($value === '' || preg_match('/^[^\s#"\'\\\\]+$/', $value)) {
        return $value;
    }
    if (!str_contains($value, '"')) {
        return '"' . $value . '"';
    }
    if (!str_contains($value, "'")) {
        return "'" . $value . "'";
    }
    stop('a setting may hold " or \' but not both');
}

/** Tries the database login. Returns null when it works, else the reason (never the password). */
function tryDatabase(string $host, int $port, string $name, string $user, string $password): ?string
{
    if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {
        return 'the database name may hold only letters, digits and _';
    }
    try {
        new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4", $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5,
        ]);
        return null;
    } catch (PDOException $e) {
        if ((int) ($e->errorInfo[1] ?? 0) === 1049) {
            return null; // unknown database: the login works, and step 3 makes it
        }
        return $e->getMessage();
    }
}

say('CITYROVA installer');

// --- 1 ---------------------------------------------------------------------------------------------------
heading('PHP');
if (is_file($lockFile)) {
    stop('this server is already installed (' . trim((string) file_get_contents($lockFile)) . ').' . PHP_EOL
        . 'To update: deploy/update.sh, or php bin/migrate.php after copying the new code.' . PHP_EOL
        . 'To install from scratch on purpose: empty the database, then delete storage/installed.lock.');
}
$missing = [];
if (PHP_VERSION_ID < 80200) {
    $missing[] = 'PHP 8.2 or newer (this is ' . PHP_VERSION . ')';
}
foreach (['pdo', 'pdo_mysql', 'openssl', 'curl', 'gd', 'fileinfo', 'mbstring'] as $ext) {
    if (!extension_loaded($ext)) {
        $missing[] = "the PHP extension {$ext}";
    }
}
if ($missing) {
    stop('this server needs ' . implode(', ', $missing) . '.');
}
say('   PHP ' . PHP_VERSION . ' with every extension it needs.');

// --- 2 ---------------------------------------------------------------------------------------------------
heading('Settings (.env)');
if (is_file($envFile)) {
    say('   Using the .env that is already here. To answer the questions instead, move it away and run this again.');
} else {
    $url = rtrim(ask('Site address', 'url', 'https://cityrova.gr', true), '/');
    $parts = parse_url($url);
    if (!$parts || !in_array($parts['scheme'] ?? '', ['http', 'https'], true) || empty($parts['host'])) {
        stop("{$url} is not a site address like https://cityrova.gr");
    }
    $host = (string) $parts['host'];
    $https = $parts['scheme'] === 'https';
    if (!$https) {
        say('   Note: without https the app cannot sign in on phones, and preflight will not pass.');
    }

    say('   The database. Its login must exist already (docs/SERVER_GUIDE.md, step 5, or your host\'s panel).');
    while (true) {
        $dbHost = ask('Database server', 'db-host', 'localhost');
        $dbPort = (int) ask('Port', 'db-port', '3306');
        $dbName = ask('Database name', 'db-name', 'cityrova');
        $dbUser = ask('Database user', 'db-user', 'cityrova');
        $dbPass = askSecret('Database password', 'CITYROVA_DB_PASSWORD', false);
        $problem = tryDatabase($dbHost, $dbPort, $dbName, $dbUser, $dbPass);
        if ($problem === null) {
            say('   The database login works.');
            break;
        }
        if (!$interactive || getenv('CITYROVA_DB_PASSWORD')) {
            stop("the database login failed: {$problem}");
        }
        say("   That login failed: {$problem}");
        say('   Try again.');
        unset($opts['db-host'], $opts['db-port'], $opts['db-name'], $opts['db-user']);
    }

    say('   Mail: sign-in codes, password resets and account mail.');
    $smtpHost = ask('SMTP server (empty: mail only goes to storage/mail and nobody receives it)', 'smtp-host');
    $smtp = ['port' => '587', 'encryption' => 'tls', 'user' => '', 'password' => ''];
    if ($smtpHost !== '') {
        $smtp['port'] = ask('SMTP port', 'smtp-port', '587');
        $smtp['encryption'] = ask('Encryption, tls or ssl', 'smtp-encryption', 'tls');
        if (!in_array($smtp['encryption'], ['tls', 'ssl'], true)) {
            stop('the encryption is tls or ssl');
        }
        $smtp['user'] = ask('SMTP user', 'smtp-user', '');
        $smtp['password'] = askSecret('SMTP password', 'CITYROVA_SMTP_PASSWORD', false);
    }
    $mailFrom = ask('Mail is sent from', 'mail-from', 'no-reply@' . $host);
    $support = ask('Support email (shown on the site)', 'support-email', 'support@' . $host);
    $privacy = ask('Privacy email (shown on the site)', 'privacy-email', 'privacy@' . $host);
    foreach (['Mail from' => $mailFrom, 'Support email' => $support, 'Privacy email' => $privacy] as $what => $address) {
        if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
            stop("{$what}: {$address} is not an email address");
        }
    }
    $legalName = ask('Legal name of the company or person behind the site', 'legal-name', 'CITYROVA');
    $legalAddress = ask('Legal address (shown on the legal pages)', 'legal-address', '');
    $tileUrl = ask('Map tiles URL (empty: OpenStreetMap\'s own, fine to start, not for real traffic)', 'tile-url', '');
    if ($tileUrl !== '' && !str_starts_with($tileUrl, 'https://')) {
        stop('the map tiles URL starts with https://');
    }

    $values = [
        'APP_ENV' => 'production',
        'APP_DEBUG' => 'false',
        'APP_URL' => $url,
        'APP_BASE_PATH' => rtrim((string) ($parts['path'] ?? ''), '/'),
        'SECURE_COOKIES' => $https ? 'true' : 'false',
        'DB_HOST' => $dbHost,
        'DB_PORT' => (string) $dbPort,
        'DB_DATABASE' => $dbName,
        'DB_USERNAME' => $dbUser,
        'DB_PASSWORD' => $dbPass,
        'JWT_SECRET' => bin2hex(random_bytes(32)),
        'MAIL_DRIVER' => $smtpHost !== '' ? 'smtp' : 'log',
        'MAIL_FROM_ADDRESS' => $mailFrom,
        'SMTP_HOST' => $smtpHost,
        'SMTP_PORT' => $smtp['port'],
        'SMTP_ENCRYPTION' => $smtp['encryption'],
        'SMTP_USERNAME' => $smtp['user'],
        'SMTP_PASSWORD' => $smtp['password'],
        'SUPPORT_EMAIL' => $support,
        'PRIVACY_EMAIL' => $privacy,
        'LEGAL_ENTITY_NAME' => $legalName,
        'LEGAL_ADDRESS' => $legalAddress,
        'DEV_ADMIN_EMAIL' => '',
        'DEV_ADMIN_PASSWORD' => '',
        'PUSH_DRIVER' => 'none',
    ];
    if ($tileUrl !== '') {
        $values['MAP_TILE_URL'] = $tileUrl;
    }

    $template = (string) @file_get_contents($root . '/.env.example');
    if ($template === '') {
        stop('.env.example is missing: copy the whole cityrova-backend folder');
    }
    $lines = preg_split('/\R/', $template) ?: [];
    $written = [];
    foreach ($lines as $i => $line) {
        if (preg_match('/^([A-Z0-9_]+)=/', $line, $m) && array_key_exists($m[1], $values)) {
            $lines[$i] = $m[1] . '=' . envValue($values[$m[1]]);
            $written[$m[1]] = true;
        }
    }
    foreach ($values as $key => $value) {
        if (!isset($written[$key])) {
            $lines[] = $key . '=' . envValue($value);
        }
    }
    $header = '# Written by bin/install.php on ' . gmdate('Y-m-d H:i') . ' UTC. Keep a copy in a password manager.';
    $tmp = $envFile . '.tmp';
    $old = umask(0027);
    $ok = file_put_contents($tmp, $header . "\n" . implode("\n", $lines) . "\n") !== false;
    umask($old);
    if (!$ok || !rename($tmp, $envFile)) {
        @unlink($tmp);
        stop('could not write .env in ' . $root . ': the folder must be writable for this one step');
    }
    @chmod($envFile, 0640);
    say('   Wrote .env with production settings and a new JWT secret.');
    say('   Google sign-in, the Android key fingerprints and Firebase push are not asked here:');
    say('   add them to .env when you have them (docs/OWNER_SWITCH_ON.md). Preflight below lists them.');
}

// From here the app's own code runs, with the .env above.
require $root . '/src/bootstrap.php';

use Cityrova\Core\Database;
use Cityrova\Core\Migrator;
use Cityrova\Modules\Admin\RoleService;
use Cityrova\Support\AdminAccount;
use Cityrova\Support\Preflight;

// --- 3 ---------------------------------------------------------------------------------------------------
heading('Database');
try {
    Migrator::createDatabaseIfMissing();
    Database::pdo();
} catch (Throwable $e) {
    stop('the database is not reachable with the settings in .env: ' . $e->getMessage());
}
$tables = (int) Database::fetchValue('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()');
say('   Database ' . config('database.name') . ($tables ? " is reachable and already holds {$tables} table(s): the missing ones are added." : ' is reachable and empty.'));

// --- 4 ---------------------------------------------------------------------------------------------------
heading('Storage folders');
foreach (['logs', 'cache', 'mail', 'uploads', 'uploads/incoming', 'exports', 'push', 'og'] as $dir) {
    $path = $root . '/storage/' . $dir;
    if (!is_dir($path) && !@mkdir($path, 0775, true)) {
        stop("could not make storage/{$dir}");
    }
    if (!is_writable($path)) {
        stop("storage/{$dir} is not writable. On a VPS: chown -R the site's user storage/ (docs/SERVER_GUIDE.md, step 4).");
    }
}
say('   storage/ has its folders and they are writable.');

// --- 5 ---------------------------------------------------------------------------------------------------
heading('Tables');
try {
    $ran = (new Migrator($root . '/migrations'))->migrate(static function (string $line): void {
        say('   ' . $line);
    });
} catch (Throwable $e) {
    stop('a migration failed: ' . $e->getMessage() . PHP_EOL . 'Fix the cause and run this again: finished migrations are not repeated.');
}
$total = (int) Database::fetchValue('SELECT COUNT(*) FROM schema_migrations');
say('   ' . ($ran ? 'Applied ' . count($ran) . " migration(s), {$total} in all." : "Every migration was already applied ({$total})."));

// --- 6 ---------------------------------------------------------------------------------------------------
heading('First admin');
$admins = RoleService::countWithRole('super_admin');
if ($admins > 0) {
    say("   There is already {$admins} super admin: none made.");
} elseif (isset($opts['skip-admin'])) {
    say('   Skipped. Later: php bin/console.php admin:create --email=you@example.com --name="Your name"');
} else {
    say('   This account signs in at ' . rtrim((string) config('app.url'), '/') . '/admin and can do everything.');
    while (true) {
        $email = ask('Admin email', 'admin-email', '', true);
        $name = ask('Admin name', 'admin-name', 'Admin');
        $password = askSecret('Admin password (at least ' . (int) config('auth.password_min', 10) . ' characters)', 'CITYROVA_ADMIN_PASSWORD', true, true);
        try {
            $userId = AdminAccount::create($email, $password, 'super_admin', $name);
            say("   Admin ready: user #{$userId}.");
            break;
        } catch (InvalidArgumentException $e) {
            if (!$interactive || getenv('CITYROVA_ADMIN_PASSWORD')) {
                stop($e->getMessage());
            }
            say('   ' . $e->getMessage() . '. Try again.');
            unset($opts['admin-email'], $opts['admin-name']);
        }
    }
}

// --- 7 ---------------------------------------------------------------------------------------------------
heading('Preflight');
[$settings, $machine] = Preflight::current();
$checks = Preflight::run($settings, $machine);
$failed = 0;
foreach ($checks as $c) {
    if ($c['level'] === 'ok') {
        continue;
    }
    $failed += $c['level'] === 'fail' ? 1 : 0;
    say('   ' . str_pad(strtoupper($c['level']), 5) . ' ' . $c['check'] . '  (' . $c['detail'] . ')');
}
say($failed ? "   {$failed} check(s) still block the launch. Fix them in .env, then: php bin/console.php preflight"
    : '   Ready for production.');

// --- 8 ---------------------------------------------------------------------------------------------------
heading('Done');
file_put_contents($lockFile, 'installed ' . gmdate('Y-m-d H:i') . " UTC, {$total} migrations\n");
say('   Wrote storage/installed.lock: this installer will not run again here.');
say();
say('Still to do on the server (docs/SERVER_GUIDE.md has each step):');
say('  - the web server\'s document root is ' . $root . '/public, nothing above it');
say('  - HTTPS for ' . (parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'the site'));
say('  - the worker, always running: deploy/systemd/cityrova-worker.service');
say('    (no systemd? a cron job every minute: php ' . $root . '/bin/worker.php --once)');
say('  - nightly backups: deploy/systemd/cityrova-backup.timer');
say('  - then: php bin/console.php preflight, until it says "Ready for production"');
