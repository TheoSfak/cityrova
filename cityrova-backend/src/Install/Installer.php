<?php

declare(strict_types=1);

namespace Cityrova\Install;

use Cityrova\Core\Config;
use Cityrova\Core\Database;
use Cityrova\Core\Env;
use Cityrova\Core\Migrator;
use Cityrova\Modules\Admin\RoleService;
use Cityrova\Support\Preflight;
use PDO;
use PDOException;

/**
 * The install steps shared by bin/install.php (terminal) and WebInstaller (/install in a browser).
 * Each step throws \RuntimeException with a message meant for the person installing; nothing here prints.
 */
final class Installer
{
    public const EXTENSIONS = ['pdo', 'pdo_mysql', 'openssl', 'curl', 'gd', 'fileinfo', 'mbstring'];
    public const STORAGE_DIRS = ['logs', 'cache', 'mail', 'uploads', 'uploads/incoming', 'exports', 'push', 'og'];

    public static function lockFile(): string
    {
        return CITYROVA_ROOT . '/storage/installed.lock';
    }

    public static function envFile(): string
    {
        return CITYROVA_ROOT . '/.env';
    }

    public static function isInstalled(): bool
    {
        return is_file(self::lockFile());
    }

    /** @return list<string> what this PHP lacks, empty when it has everything */
    public static function missingRequirements(): array
    {
        $missing = [];
        if (PHP_VERSION_ID < 80200) {
            $missing[] = 'PHP 8.2 or newer (this is ' . PHP_VERSION . ')';
        }
        foreach (self::EXTENSIONS as $ext) {
            if (!extension_loaded($ext)) {
                $missing[] = "the PHP extension {$ext}";
            }
        }
        return $missing;
    }

    /** Tries a database login. Null when it works (an unknown database counts: the install makes it), else the reason. */
    public static function tryDatabase(string $host, int $port, string $name, string $user, string $password): ?string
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
            return (int) ($e->errorInfo[1] ?? 0) === 1049 ? null : $e->getMessage();
        }
    }

    /**
     * Checks the answers and turns them into .env settings with the production values.
     * Keys: url, db_host, db_port, db_name, db_user, db_password, smtp_host, smtp_port, smtp_encryption, smtp_user,
     * smtp_password, mail_from, support_email, privacy_email, legal_name, legal_address, tile_url.
     * Empty mail addresses default to no-reply@, support@ and privacy@ the site's host.
     *
     * @return array<string,string>
     */
    public static function settings(array $a): array
    {
        $get = static fn (string $k, string $default = ''): string => trim((string) ($a[$k] ?? '')) !== '' ? trim((string) $a[$k]) : $default;

        $url = rtrim($get('url'), '/');
        $parts = parse_url($url);
        if (!$parts || !in_array($parts['scheme'] ?? '', ['http', 'https'], true) || empty($parts['host']) || isset($parts['query'])) {
            throw new \RuntimeException("Site address: {$url} is not an address like https://cityrova.gr");
        }
        $host = (string) $parts['host'];

        $dbName = $get('db_name');
        if (!preg_match('/^[A-Za-z0-9_]+$/', $dbName)) {
            throw new \RuntimeException('Database name: only letters, digits and _');
        }
        if ($get('db_user') === '') {
            throw new \RuntimeException('Database user: needed');
        }
        $port = $get('db_port', '3306');
        if (!ctype_digit($port)) {
            throw new \RuntimeException('Database port: a number, usually 3306');
        }

        $smtpHost = $get('smtp_host');
        $encryption = $get('smtp_encryption', 'tls');
        if (!in_array($encryption, ['tls', 'ssl'], true)) {
            throw new \RuntimeException('SMTP encryption: tls or ssl');
        }
        $smtpPort = $get('smtp_port', '587');
        if (!ctype_digit($smtpPort)) {
            throw new \RuntimeException('SMTP port: a number, usually 587');
        }

        $emails = [
            'Mail from' => $get('mail_from', 'no-reply@' . $host),
            'Support email' => $get('support_email', 'support@' . $host),
            'Privacy email' => $get('privacy_email', 'privacy@' . $host),
        ];
        foreach ($emails as $what => $address) {
            if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
                throw new \RuntimeException("{$what}: {$address} is not an email address");
            }
        }
        $tileUrl = $get('tile_url');
        if ($tileUrl !== '' && !str_starts_with($tileUrl, 'https://')) {
            throw new \RuntimeException('Map tiles URL: it starts with https://');
        }

        $values = [
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'APP_URL' => $url,
            'APP_BASE_PATH' => rtrim((string) ($parts['path'] ?? ''), '/'),
            'SECURE_COOKIES' => $parts['scheme'] === 'https' ? 'true' : 'false',
            'DB_HOST' => $get('db_host', 'localhost'),
            'DB_PORT' => $port,
            'DB_DATABASE' => $dbName,
            'DB_USERNAME' => $get('db_user'),
            'DB_PASSWORD' => (string) ($a['db_password'] ?? ''),
            'JWT_SECRET' => bin2hex(random_bytes(32)),
            'MAIL_DRIVER' => $smtpHost !== '' ? 'smtp' : 'log',
            'MAIL_FROM_ADDRESS' => $emails['Mail from'],
            'SMTP_HOST' => $smtpHost,
            'SMTP_PORT' => $smtpPort,
            'SMTP_ENCRYPTION' => $encryption,
            'SMTP_USERNAME' => $smtpHost !== '' ? $get('smtp_user') : '',
            'SMTP_PASSWORD' => $smtpHost !== '' ? (string) ($a['smtp_password'] ?? '') : '',
            'SUPPORT_EMAIL' => $emails['Support email'],
            'PRIVACY_EMAIL' => $emails['Privacy email'],
            'LEGAL_ENTITY_NAME' => $get('legal_name', 'CITYROVA'),
            'LEGAL_ADDRESS' => $get('legal_address'),
            'DEV_ADMIN_EMAIL' => '',
            'DEV_ADMIN_PASSWORD' => '',
            'PUSH_DRIVER' => 'none',
        ];
        if ($tileUrl !== '') {
            $values['MAP_TILE_URL'] = $tileUrl;
        }
        foreach ($values as $key => $value) {
            self::envValue($value, $key); // refuse what .env cannot hold before anything is written
        }
        return $values;
    }

    /** A value as .env writes it. The loader does not unescape, so a value with both kinds of quote cannot be stored. */
    public static function envValue(string $value, string $key = 'a setting'): string
    {
        if (preg_match('/[\r\n]/', $value)) {
            throw new \RuntimeException("{$key}: it cannot span lines");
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
        throw new \RuntimeException("{$key}: it may hold \" or ' but not both");
    }

    /** Writes .env from .env.example with these settings (0640), then makes this request read it. */
    public static function writeEnv(array $values, string $writtenBy): void
    {
        $template = (string) @file_get_contents(CITYROVA_ROOT . '/.env.example');
        if ($template === '') {
            throw new \RuntimeException('.env.example is missing: upload the whole cityrova-backend folder');
        }
        $lines = preg_split('/\R/', $template) ?: [];
        $written = [];
        foreach ($lines as $i => $line) {
            if (preg_match('/^([A-Z0-9_]+)=/', $line, $m) && array_key_exists($m[1], $values)) {
                $lines[$i] = $m[1] . '=' . self::envValue((string) $values[$m[1]], $m[1]);
                $written[$m[1]] = true;
            }
        }
        foreach ($values as $key => $value) {
            if (!isset($written[$key])) {
                $lines[] = $key . '=' . self::envValue((string) $value, $key);
            }
        }
        $header = '# Written by ' . $writtenBy . ' on ' . gmdate('Y-m-d H:i') . ' UTC. Keep a copy in a password manager.';
        $file = self::envFile();
        $tmp = $file . '.tmp';
        $old = umask(0027);
        $ok = file_put_contents($tmp, $header . "\n" . implode("\n", $lines) . "\n") !== false;
        umask($old);
        if (!$ok || !rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException('could not write .env in ' . CITYROVA_ROOT . ': that folder must be writable for this step');
        }
        @chmod($file, 0640);
        self::reload();
    }

    /** Makes this request read .env again: the settings were loaded before it existed. */
    public static function reload(): void
    {
        Env::load(self::envFile());
        Config::reset();
        Database::disconnect();
    }

    /** @return int the number of tables already there */
    public static function prepareDatabase(): int
    {
        try {
            Migrator::createDatabaseIfMissing();
            Database::pdo();
        } catch (\Throwable $e) {
            throw new \RuntimeException('the database is not reachable with these settings: ' . $e->getMessage());
        }
        return (int) Database::fetchValue('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()');
    }

    public static function prepareStorage(): void
    {
        foreach (self::STORAGE_DIRS as $dir) {
            $path = CITYROVA_ROOT . '/storage/' . $dir;
            if (!is_dir($path) && !@mkdir($path, 0775, true)) {
                throw new \RuntimeException("could not make storage/{$dir}");
            }
            if (!is_writable($path)) {
                throw new \RuntimeException("storage/{$dir} is not writable by PHP");
            }
        }
    }

    /** @return array{0:list<string>,1:int} the migrations applied now, and how many are applied in all */
    public static function migrate(?callable $output = null): array
    {
        try {
            $ran = (new Migrator(CITYROVA_ROOT . '/migrations'))->migrate($output);
        } catch (\Throwable $e) {
            throw new \RuntimeException('a migration failed: ' . $e->getMessage() . '. Fix the cause and run the install again: finished migrations are not repeated.');
        }
        return [$ran, (int) Database::fetchValue('SELECT COUNT(*) FROM schema_migrations')];
    }

    public static function superAdmins(): int
    {
        return RoleService::countWithRole('super_admin');
    }

    /** @return list<array{level:string,check:string,detail:string}> the checks that are not ok */
    public static function preflightProblems(): array
    {
        [$settings, $machine] = Preflight::current();
        return array_values(array_filter(Preflight::run($settings, $machine), static fn (array $c): bool => $c['level'] !== 'ok'));
    }

    public static function writeLock(int $migrations, string $by): void
    {
        if (file_put_contents(self::lockFile(), 'installed ' . gmdate('Y-m-d H:i') . " UTC by {$by}, {$migrations} migrations\n") === false) {
            throw new \RuntimeException('could not write storage/installed.lock');
        }
    }
}
