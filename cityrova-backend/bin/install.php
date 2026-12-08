<?php

declare(strict_types=1);

/*
 * CITYROVA installer for a terminal: from an empty database to a working site, once per server.
 * Without a terminal, open https://your-site/install in a browser instead (src/Install/WebInstaller.php).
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
if (PHP_VERSION_ID < 80200 || !extension_loaded('mbstring')) {
    fwrite(STDERR, 'Install stopped: CITYROVA needs PHP 8.2 or newer with the mbstring extension (this is PHP ' . PHP_VERSION . ").\n");
    exit(1);
}

require dirname(__DIR__) . '/src/bootstrap.php';

use Cityrova\Install\Installer;
use Cityrova\Support\AdminAccount;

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
      --tile-url=URL         fallback map tiles for devices without WebGL2 (https, with {z}/{x}/{y}); empty keeps OpenStreetMap's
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

function readHidden(bool $hide): string|false
{
    $hide && shell_exec('stty -echo');
    $line = fgets(STDIN);
    if ($hide) {
        shell_exec('stty echo');
        echo PHP_EOL;
    }
    return $line;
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
        $line = readHidden($hide);
        if ($line === false) {
            stop('no more input');
        }
        $secret = rtrim($line, "\r\n");
        if ($secret === '' && $required) {
            continue;
        }
        if ($confirm && $secret !== '') {
            echo '   Again: ';
            if (rtrim((string) readHidden($hide), "\r\n") !== $secret) {
                say('   Those two were not the same. Once more.');
                continue;
            }
        }
        return $secret;
    }
}

say('CITYROVA installer');

// --- 1 ---------------------------------------------------------------------------------------------------
heading('PHP');
if (Installer::isInstalled()) {
    stop('this server is already installed (' . trim((string) file_get_contents(Installer::lockFile())) . ').' . PHP_EOL
        . 'To update: deploy/update.sh, or php bin/migrate.php after copying the new code.' . PHP_EOL
        . 'To install from scratch on purpose: empty the database, then delete storage/installed.lock.');
}
if ($missing = Installer::missingRequirements()) {
    stop('this server needs ' . implode(', ', $missing) . '.');
}
say('   PHP ' . PHP_VERSION . ' with every extension it needs.');

// --- 2 ---------------------------------------------------------------------------------------------------
heading('Settings (.env)');
if (is_file(Installer::envFile())) {
    say('   Using the .env that is already here. To answer the questions instead, move it away and run this again.');
} else {
    $a = [];
    $a['url'] = rtrim(ask('Site address', 'url', 'https://cityrova.gr', true), '/');
    if (!str_starts_with($a['url'], 'https://')) {
        say('   Note: without https the app cannot sign in on phones, and preflight will not pass.');
    }

    say('   The database. Its login must exist already (docs/SERVER_GUIDE.md, step 5, or your host\'s panel).');
    while (true) {
        $a['db_host'] = ask('Database server', 'db-host', 'localhost');
        $a['db_port'] = ask('Port', 'db-port', '3306');
        $a['db_name'] = ask('Database name', 'db-name', 'cityrova');
        $a['db_user'] = ask('Database user', 'db-user', 'cityrova');
        $a['db_password'] = askSecret('Database password', 'CITYROVA_DB_PASSWORD', false);
        $problem = Installer::tryDatabase($a['db_host'], (int) $a['db_port'], $a['db_name'], $a['db_user'], $a['db_password']);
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
    $a['smtp_host'] = ask('SMTP server (empty: mail only goes to storage/mail and nobody receives it)', 'smtp-host');
    if ($a['smtp_host'] !== '') {
        $a['smtp_port'] = ask('SMTP port', 'smtp-port', '587');
        $a['smtp_encryption'] = ask('Encryption, tls or ssl', 'smtp-encryption', 'tls');
        $a['smtp_user'] = ask('SMTP user', 'smtp-user', '');
        $a['smtp_password'] = askSecret('SMTP password', 'CITYROVA_SMTP_PASSWORD', false);
    }
    $host = (string) parse_url($a['url'], PHP_URL_HOST);
    $a['mail_from'] = ask('Mail is sent from', 'mail-from', 'no-reply@' . $host);
    $a['support_email'] = ask('Support email (shown on the site)', 'support-email', 'support@' . $host);
    $a['privacy_email'] = ask('Privacy email (shown on the site)', 'privacy-email', 'privacy@' . $host);
    $a['legal_name'] = ask('Legal name of the company or person behind the site', 'legal-name', 'CITYROVA');
    $a['legal_address'] = ask('Legal address (shown on the legal pages)', 'legal-address', '');
    $a['tile_url'] = ask('Fallback map tiles URL, for devices without WebGL2 (empty: OpenStreetMap\'s own, fine for those few)', 'tile-url', '');

    try {
        Installer::writeEnv(Installer::settings($a), 'bin/install.php');
    } catch (RuntimeException $e) {
        stop($e->getMessage());
    }
    say('   Wrote .env with production settings and a new JWT secret.');
    say('   Google sign-in, the Android key fingerprints and Firebase push are not asked here:');
    say('   add them to .env when you have them (docs/OWNER_SWITCH_ON.md). Preflight below lists them.');
}

try {
    // --- 3 -----------------------------------------------------------------------------------------------
    heading('Database');
    $tables = Installer::prepareDatabase();
    say('   Database ' . config('database.name') . ($tables ? " is reachable and already holds {$tables} table(s): the missing ones are added." : ' is reachable and empty.'));

    // --- 4 -----------------------------------------------------------------------------------------------
    heading('Storage folders');
    Installer::prepareStorage();
    say('   storage/ has its folders and they are writable.');

    // --- 5 -----------------------------------------------------------------------------------------------
    heading('Tables');
    [$ran, $total] = Installer::migrate(static function (string $line): void {
        say('   ' . $line);
    });
    say('   ' . ($ran ? 'Applied ' . count($ran) . " migration(s), {$total} in all." : "Every migration was already applied ({$total})."));
} catch (RuntimeException $e) {
    stop($e->getMessage());
}

// --- 6 ---------------------------------------------------------------------------------------------------
heading('First admin');
$admins = Installer::superAdmins();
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
$failed = 0;
foreach (Installer::preflightProblems() as $c) {
    $failed += $c['level'] === 'fail' ? 1 : 0;
    say('   ' . str_pad(strtoupper($c['level']), 5) . ' ' . $c['check'] . '  (' . $c['detail'] . ')');
}
say($failed ? "   {$failed} check(s) still block the launch. Fix them in .env, then: php bin/console.php preflight"
    : '   Ready for production.');

// --- 8 ---------------------------------------------------------------------------------------------------
heading('Done');
try {
    Installer::writeLock($total, 'bin/install.php');
} catch (RuntimeException $e) {
    stop($e->getMessage());
}
say('   Wrote storage/installed.lock: this installer will not run again here.');
say();
say('Still to do on the server (docs/SERVER_GUIDE.md has each step):');
say('  - the web server\'s document root is ' . CITYROVA_ROOT . '/public, nothing above it');
say('  - HTTPS for ' . (parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'the site'));
say('  - the worker, always running: deploy/systemd/cityrova-worker.service');
say('    (no systemd? a cron job every minute: php ' . CITYROVA_ROOT . '/bin/worker.php --once)');
say('  - nightly backups: deploy/systemd/cityrova-backup.timer');
say('  - then: php bin/console.php preflight, until it says "Ready for production"');
