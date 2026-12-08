<?php

declare(strict_types=1);

namespace Cityrova\Install;

use Cityrova\Support\AdminAccount;

/**
 * The installer in a browser, at /install, for hosting without a terminal. Same steps as bin/install.php.
 *
 * Who may use it. A new site is open to anyone who finds it first, so:
 *   - it exists only while the site is not installed: no .env yet, or an install that stopped part-way
 *     (storage/install.pending). Once storage/installed.lock is written, /install is the app's 404;
 *   - it asks for a setup code that it writes to storage/install-code.txt: only someone who can open the site's
 *     files (the hosting panel's File Manager, FTP) can read it. Ten wrong codes and the code is replaced;
 *   - it answers only over https (localhost and *.test excepted, for trying it out), because it carries the
 *     database and admin passwords;
 *   - every form carries a CSRF token; the page cannot be framed, cached or indexed.
 * While it exists, every other page of the site redirects to it.
 */
final class WebInstaller
{
    private const MAX_WRONG_CODES = 10;

    private static string $base = '';

    public static function pendingFile(): string
    {
        return CITYROVA_ROOT . '/storage/install.pending';
    }

    public static function codeFile(): string
    {
        return CITYROVA_ROOT . '/storage/install-code.txt';
    }

    private static function attemptsFile(): string
    {
        return CITYROVA_ROOT . '/storage/install-attempts';
    }

    /** Called by public/index.php before the app. True when it answered the request. */
    public static function intercept(): bool
    {
        if (Installer::isInstalled()) {
            return false;
        }
        $fresh = !is_file(Installer::envFile());
        $resuming = is_file(self::pendingFile());
        if (!$fresh && !$resuming) {
            return false; // a site with settings and no installer run: not ours (the development copy, a hand install)
        }
        self::$base = self::basePath();
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        if (self::$base !== '' && str_starts_with($path, self::$base)) {
            $path = substr($path, strlen(self::$base));
        }
        if (rtrim($path, '/') !== '/install') {
            header('Location: ' . self::$base . '/install', true, 302);
            header('Cache-Control: no-store');
            return true;
        }
        self::handle($fresh);
        return true;
    }

    /** "/cityrova" when served from a folder (through the project's root .htaccess), "" at the domain root. */
    private static function basePath(): string
    {
        $dir = str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php')));
        $dir = preg_replace('#/public$#', '', $dir) ?? '';
        return rtrim($dir, '/');
    }

    private static function isHttps(): bool
    {
        $https = strtolower((string) ($_SERVER['HTTPS'] ?? ''));
        return ($https !== '' && $https !== 'off')
            || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443'
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }

    private static function host(): string
    {
        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
        return preg_match('/^[a-z0-9.\-]+(:\d+)?$|^\[[0-9a-f:]+\](:\d+)?$/', $host) ? $host : 'localhost';
    }

    private static function isLocal(): bool
    {
        $name = (string) preg_replace('/:\d+$/', '', self::host());
        return in_array($name, ['localhost', '127.0.0.1', '[::1]'], true) || str_ends_with($name, '.localhost') || str_ends_with($name, '.test');
    }

    private static function handle(bool $fresh): void
    {
        header('Cache-Control: no-store');
        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex, nofollow');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; font-src 'self'; img-src 'self' data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

        if (!self::isHttps() && !self::isLocal()) {
            $url = 'https://' . self::host() . self::$base . '/install';
            self::page('Open this page over https', '<p>The installer carries your database and admin passwords, so it only works over a secure connection.</p>'
                . '<p><a class="button" href="' . self::e($url) . '">Open ' . self::e($url) . '</a></p>'
                . '<p class="muted">If that address does not open, switch on the free SSL certificate in your hosting panel first (often called AutoSSL or Let\'s Encrypt). The app needs https anyway.</p>', 0);
            return;
        }

        $code = self::currentCode();
        if ($code === null) {
            self::page('The storage folder is not writable', '<p>The installer could not write to <code>storage/</code> in ' . self::e(CITYROVA_ROOT) . '.</p>'
                . '<p>In your hosting panel\'s File Manager, give the <code>storage</code> folder and everything in it write permission (755 for folders is usually enough, 775 on some hosts), then reload this page.</p>', 0);
            return;
        }

        session_name('cityrova_install');
        session_set_cookie_params(['lifetime' => 0, 'path' => (self::$base === '' ? '/' : self::$base . '/'), 'secure' => self::isHttps(), 'httponly' => true, 'samesite' => 'Strict']);
        session_start();
        $_SESSION['csrf'] ??= bin2hex(random_bytes(16));
        $codeHash = hash('sha256', $code);
        $unlocked = hash_equals($codeHash, (string) ($_SESSION['unlocked'] ?? ''));

        $post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
        $expired = $post && !hash_equals((string) $_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''));
        $notice = $expired ? 'The form had expired, so nothing was saved. Please send it again.' : '';
        $action = $post && !$expired ? (string) ($_POST['action'] ?? '') : '';

        if (!$unlocked) {
            if ($action !== 'code') {
                self::codeForm($notice);
                return;
            }
            $given = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) ($_POST['code'] ?? '')));
            if (!hash_equals((string) preg_replace('/[^A-Z0-9]/', '', $code), $given)) {
                usleep(700000);
                $wrong = (int) @file_get_contents(self::attemptsFile()) + 1;
                if ($wrong >= self::MAX_WRONG_CODES) {
                    @unlink(self::codeFile());
                    @unlink(self::attemptsFile());
                    self::currentCode();
                    self::codeForm('That code was wrong ' . self::MAX_WRONG_CODES . ' times, so it was replaced: open install-code.txt again for the new one.');
                } else {
                    file_put_contents(self::attemptsFile(), (string) $wrong);
                    self::codeForm('That is not the code in storage/install-code.txt.');
                }
                return;
            }
            @unlink(self::attemptsFile());
            session_regenerate_id(true);
            $_SESSION['unlocked'] = $codeHash;
            $action = '';
        }

        if ($missing = Installer::missingRequirements()) {
            self::page('This server needs more PHP', '<p>CITYROVA cannot run until the hosting has:</p><ul><li>' . implode('</li><li>', array_map([self::class, 'e'], $missing))
                . '</li></ul><p class="muted">Most panels set the PHP version and its extensions under "Select PHP version" or "PHP settings". Then reload this page.</p>', 2);
            return;
        }

        if ($fresh) {
            $action === 'install' ? self::install() : self::settingsForm([], $notice);
        } else {
            $action === 'resume' ? self::resume() : self::resumeForm($notice);
        }
    }

    /** The setup code, written to storage/install-code.txt on first use. Null when storage/ cannot be written. */
    private static function currentCode(): ?string
    {
        $file = self::codeFile();
        if (is_file($file) && preg_match('/([A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4})/', (string) file_get_contents($file), $m)) {
            return $m[1];
        }
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
        $code = '';
        for ($i = 0; $i < 12; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)] . ($i === 3 || $i === 7 ? '-' : '');
        }
        $text = "CITYROVA setup code: {$code}\n\nType it on the /install page of your site. The installer deletes this file when it finishes.\n";
        $old = umask(0077);
        $ok = @file_put_contents($file, $text) !== false;
        umask($old);
        return $ok ? $code : null;
    }

    // --- The forms ---------------------------------------------------------------------------------------

    private static function codeForm(string $error = ''): void
    {
        $where = self::e(str_replace('\\', '/', CITYROVA_ROOT)) . '/storage/install-code.txt';
        self::page('Set up CITYROVA', ($error !== '' ? '<p class="error" role="alert">' . self::e($error) . '</p>' : '')
            . '<p>This page installs CITYROVA on this server: the settings, the database tables and the first admin. First, prove the site is yours.</p>'
            . '<p>The installer wrote a setup code to a file that only the site\'s owner can open:</p>'
            . '<p class="path"><code>' . $where . '</code></p>'
            . '<p class="muted">Open it in your hosting panel\'s File Manager (or over FTP), then type the code here.</p>'
            . '<form method="post" action="' . self::e(self::$base . '/install') . '">' . self::csrf()
            . '<input type="hidden" name="action" value="code">'
            . '<label class="field"><span>Setup code</span><input name="code" required autocomplete="off" autocapitalize="characters" spellcheck="false" placeholder="XXXX-XXXX-XXXX" class="code"></label>'
            . '<button class="button">Continue</button></form>', 1);
    }

    private static function settingsForm(array $old, string $error = ''): void
    {
        $scheme = self::isHttps() ? 'https' : 'http';
        $v = static fn (string $k, string $default = ''): string => self::e(array_key_exists($k, $old) ? (string) $old[$k] : $default);
        $min = (int) config('auth.password_min', 10);
        $field = static function (string $name, string $label, string $value, string $extra = '', string $hint = ''): string {
            return '<label class="field"><span>' . $label . '</span><input name="' . $name . '" value="' . $value . '" ' . $extra . '>'
                . ($hint !== '' ? '<small>' . $hint . '</small>' : '') . '</label>';
        };
        $secret = static fn (string $name, string $label, string $extra = '', string $hint = ''): string => '<label class="field"><span>' . $label . '</span><input type="password" name="' . $name . '" ' . $extra . '>'
            . ($hint !== '' ? '<small>' . $hint . '</small>' : '') . '</label>';

        $body = ($error !== '' ? '<p class="error" role="alert">' . self::e($error) . '</p>' : '')
            . '<p>Fill this in once. Pressing Install writes the settings, makes every table and the first admin, then switches this page off.</p>'
            . '<form method="post" action="' . self::e(self::$base . '/install') . '" autocomplete="off">' . self::csrf()
            . '<input type="hidden" name="action" value="install">'

            . '<fieldset><legend>The site</legend>'
            . $field('url', 'Site address', $v('url', $scheme . '://' . self::host() . self::$base), 'required inputmode="url"', 'With https://. The app talks to this address.')
            . '</fieldset>'

            . '<fieldset><legend>Database</legend>'
            . '<p class="muted">Make an empty database and a user for it in your hosting panel first (often "MySQL Databases"), and give the user all rights on it. The installer makes every table.</p>'
            . '<div class="row">' . $field('db_host', 'Server', $v('db_host', 'localhost'), 'required') . $field('db_port', 'Port', $v('db_port', '3306'), 'required inputmode="numeric" class="short"') . '</div>'
            . $field('db_name', 'Database name', $v('db_name'), 'required spellcheck="false"', 'On shared hosting it often starts with your account name, like account_cityrova.')
            . $field('db_user', 'Database user', $v('db_user'), 'required spellcheck="false"')
            . $secret('db_password', 'Database password', 'autocomplete="new-password"')
            . '</fieldset>'

            . '<fieldset><legend>Mail</legend>'
            . '<p class="muted">Sign-up codes, password resets and account mail go out through this mail account. Your hosting panel lists its SMTP details under Email.</p>'
            . $field('smtp_host', 'SMTP server <em>(empty: no mail is sent)</em>', $v('smtp_host'), 'spellcheck="false" placeholder="mail.' . self::e((string) preg_replace('/:\d+$/', '', self::host())) . '"')
            . '<div class="row">' . $field('smtp_port', 'Port', $v('smtp_port', '587'), 'inputmode="numeric" class="short"')
            . '<label class="field"><span>Encryption</span><select name="smtp_encryption">'
            . '<option value="tls"' . (($old['smtp_encryption'] ?? 'tls') === 'tls' ? ' selected' : '') . '>TLS (port 587)</option>'
            . '<option value="ssl"' . (($old['smtp_encryption'] ?? '') === 'ssl' ? ' selected' : '') . '>SSL (port 465)</option></select></label></div>'
            . $field('smtp_user', 'SMTP user', $v('smtp_user'), 'spellcheck="false"', 'Usually the whole address, like no-reply@cityrova.gr.')
            . $secret('smtp_password', 'SMTP password', 'autocomplete="new-password"')
            . $field('mail_from', 'Send mail from <em>(empty: no-reply@ your domain)</em>', $v('mail_from'), 'type="email"')
            . '</fieldset>'

            . '<fieldset><legend>Shown on the site</legend>'
            . $field('support_email', 'Support email <em>(empty: support@ your domain)</em>', $v('support_email'), 'type="email"')
            . $field('privacy_email', 'Privacy email <em>(empty: privacy@ your domain)</em>', $v('privacy_email'), 'type="email"')
            . $field('legal_name', 'Legal name', $v('legal_name', 'CITYROVA'), '', 'The company or person behind the site, for the Terms and Privacy pages.')
            . $field('legal_address', 'Legal address <em>(optional)</em>', $v('legal_address'))
            . $field('tile_url', 'Map tiles URL <em>(optional)</em>', $v('tile_url'), 'spellcheck="false" placeholder="https://…/{z}/{x}/{y}.png"', 'Empty uses OpenStreetMap\'s own server: fine to start, but its rules do not allow an app\'s traffic for long.')
            . '</fieldset>'

            . '<fieldset><legend>First admin</legend>'
            . '<p class="muted">This account signs in at <code>/admin</code> and can do everything.</p>'
            . $field('admin_name', 'Name', $v('admin_name'), 'required autocomplete="name"')
            . $field('admin_email', 'Email', $v('admin_email'), 'required type="email" autocomplete="email"')
            . $secret('admin_password', 'Password', 'required minlength="' . $min . '" autocomplete="new-password"', "At least {$min} characters.")
            . $secret('admin_password2', 'Password again', 'required minlength="' . $min . '" autocomplete="new-password"')
            . '</fieldset>'

            . '<button class="button">Install CITYROVA</button>'
            . '<p class="muted small">This takes up to a minute: it fills in more than a thousand cities. Leave the page open.</p>'
            . '</form>';
        self::page('Your settings', $body, 2);
    }

    private static function resumeForm(string $error = ''): void
    {
        $needsAdmin = self::needsAdmin();
        $min = (int) config('auth.password_min', 10);
        $body = ($error !== '' ? '<p class="error" role="alert">' . self::e($error) . '</p>' : '')
            . '<p>The settings are saved, but the install stopped before it finished. Fix what the message says (in the hosting panel, or in the <code>.env</code> file), then continue. Steps that finished are not repeated.</p>'
            . '<form method="post" action="' . self::e(self::$base . '/install') . '" autocomplete="off">' . self::csrf()
            . '<input type="hidden" name="action" value="resume">';
        if ($needsAdmin) {
            $old = (array) ($_SESSION['admin'] ?? []);
            $body .= '<fieldset><legend>First admin</legend>'
                . '<label class="field"><span>Name</span><input name="admin_name" required value="' . self::e((string) ($old['name'] ?? '')) . '"></label>'
                . '<label class="field"><span>Email</span><input name="admin_email" type="email" required value="' . self::e((string) ($old['email'] ?? '')) . '"></label>'
                . '<label class="field"><span>Password</span><input type="password" name="admin_password" required minlength="' . $min . '" autocomplete="new-password"><small>At least ' . $min . ' characters.</small></label>'
                . '<label class="field"><span>Password again</span><input type="password" name="admin_password2" required minlength="' . $min . '" autocomplete="new-password"></label>'
                . '</fieldset>';
        }
        $body .= '<button class="button">Continue the install</button></form>'
            . '<p class="muted small">To start over with other settings instead: delete <code>.env</code> and <code>storage/install.pending</code> in the File Manager, then reload.</p>';
        self::page('Finish the install', $body, 2);
    }

    private static function needsAdmin(): bool
    {
        try {
            return Installer::superAdmins() === 0;
        } catch (\Throwable) {
            return true; // no tables yet
        }
    }

    // --- The work ----------------------------------------------------------------------------------------

    /** @return array{0:string,1:string,2:string}|string name, email and password, or what is wrong with them */
    private static function adminAnswers(): array|string
    {
        $name = trim((string) ($_POST['admin_name'] ?? ''));
        $email = trim((string) ($_POST['admin_email'] ?? ''));
        $password = (string) ($_POST['admin_password'] ?? '');
        $min = (int) config('auth.password_min', 10);
        return match (true) {
            $name === '' => 'First admin: the name is needed.',
            !filter_var($email, FILTER_VALIDATE_EMAIL) => 'First admin: that email address is not valid.',
            strlen($password) < $min => "First admin: the password needs at least {$min} characters.",
            $password !== (string) ($_POST['admin_password2'] ?? '') => 'First admin: the two passwords were not the same.',
            default => [$name, $email, $password],
        };
    }

    private static function install(): void
    {
        $fields = ['url', 'db_host', 'db_port', 'db_name', 'db_user', 'db_password', 'smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_user', 'smtp_password',
            'mail_from', 'support_email', 'privacy_email', 'legal_name', 'legal_address', 'tile_url', 'admin_name', 'admin_email'];
        $a = [];
        foreach ($fields as $f) {
            $a[$f] = is_string($_POST[$f] ?? null) ? $_POST[$f] : '';
        }
        $keep = array_diff_key($a, ['db_password' => 1, 'smtp_password' => 1]); // passwords are never sent back into the page

        $admin = self::adminAnswers();
        if (is_string($admin)) {
            self::settingsForm($keep, $admin);
            return;
        }
        try {
            $settings = Installer::settings($a);
        } catch (\RuntimeException $e) {
            self::settingsForm($keep, $e->getMessage());
            return;
        }
        $problem = Installer::tryDatabase($settings['DB_HOST'], (int) $settings['DB_PORT'], $settings['DB_DATABASE'], $settings['DB_USERNAME'], $settings['DB_PASSWORD']);
        if ($problem !== null) {
            self::settingsForm($keep, 'The database login did not work: ' . $problem);
            return;
        }

        if (@file_put_contents(self::pendingFile(), 'started ' . gmdate('Y-m-d H:i') . " UTC\n") === false) {
            self::settingsForm($keep, 'Could not write to storage/: give it write permission and try again.');
            return;
        }
        try {
            Installer::writeEnv($settings, 'the web installer');
        } catch (\RuntimeException $e) {
            @unlink(self::pendingFile());
            self::settingsForm($keep, $e->getMessage() . '. In the File Manager, give the folder that holds .env.example write permission, or upload a .env yourself.');
            return;
        }
        $_SESSION['admin'] = ['name' => $admin[0], 'email' => $admin[1]];
        self::finish($admin);
    }

    private static function resume(): void
    {
        $admin = null;
        if (self::needsAdmin()) {
            $admin = self::adminAnswers();
            if (is_string($admin)) {
                self::resumeForm($admin);
                return;
            }
            $_SESSION['admin'] = ['name' => $admin[0], 'email' => $admin[1]];
        }
        self::finish($admin);
    }

    /** Steps 3 to 8 with the saved .env. On a failure the resume form says what stopped it. */
    private static function finish(?array $admin): void
    {
        @set_time_limit(300);
        ignore_user_abort(true);
        try {
            Installer::prepareDatabase();
            Installer::prepareStorage();
            [, $total] = Installer::migrate();
            if ($admin !== null && Installer::superAdmins() === 0) {
                try {
                    AdminAccount::create($admin[1], $admin[2], 'super_admin', $admin[0]);
                } catch (\InvalidArgumentException $e) {
                    throw new \RuntimeException('First admin: ' . $e->getMessage());
                }
            }
            $problems = Installer::preflightProblems();
            Installer::writeLock($total, 'the web installer');
        } catch (\Throwable $e) {
            self::resumeForm('The install stopped: ' . $e->getMessage());
            return;
        }

        foreach ([self::pendingFile(), self::codeFile(), self::attemptsFile()] as $file) {
            @unlink($file);
        }
        $_SESSION = [];
        session_destroy();

        $site = rtrim((string) config('app.url'), '/');
        $list = '';
        $blocking = 0;
        foreach ($problems as $c) {
            $blocking += $c['level'] === 'fail' ? 1 : 0;
            $list .= '<li class="' . ($c['level'] === 'fail' ? 'fail' : 'warn') . '"><strong>' . self::e($c['check']) . '</strong><br><span class="muted">' . self::e($c['detail']) . '</span></li>';
        }
        $root = self::e(str_replace('\\', '/', CITYROVA_ROOT));
        self::page('CITYROVA is installed', '<p class="ok">The settings are saved, the ' . $total . ' database migrations ran and the first admin is ready. This page is now switched off.</p>'
            . '<p><a class="button" href="' . self::e($site . '/admin') . '">Sign in to the admin</a> <a class="button button--quiet" href="' . self::e($site . '/') . '">Open the site</a></p>'
            . '<h2>Still to do</h2>'
            . '<ol class="todo">'
            . '<li><strong>The background worker.</strong> It sends the mail and push notifications and processes walks and photos. In your hosting panel, add a Cron Job that runs every minute:<br><code>php ' . $root . '/bin/worker.php --once</code><br><span class="muted">Some panels need the full path of PHP instead of <code>php</code>; the Cron Jobs page usually shows it.</span></li>'
            . '<li><strong>Backups.</strong> Switch on the hosting panel\'s daily backups of the database and of the <code>storage</code> folder.</li>'
            . '<li><strong>The accounts</strong> below, added to the <code>.env</code> file when you have them (docs/OWNER_SWITCH_ON.md says where each comes from).</li>'
            . '</ol>'
            . ($list !== '' ? '<h2>Preflight' . ($blocking ? ': ' . $blocking . ' still block the launch' : '') . '</h2><ul class="checks">' . $list . '</ul>' : '<p class="ok">Preflight: ready for production.</p>'), 3);
    }

    // --- Output ------------------------------------------------------------------------------------------

    private static function csrf(): string
    {
        return '<input type="hidden" name="csrf" value="' . self::e((string) $_SESSION['csrf']) . '">';
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** @param int $step 1 code, 2 settings, 3 done, 0 none */
    private static function page(string $title, string $body, int $step): void
    {
        $font = self::e(self::$base . '/assets/fonts/commissioner-latin.woff2');
        $steps = '';
        if ($step > 0) {
            foreach ([1 => 'Setup code', 2 => 'Settings', 3 => 'Done'] as $n => $label) {
                $steps .= '<li' . ($n === $step ? ' aria-current="step"' : '') . ($n < $step ? ' class="done"' : '') . '><span>' . $n . '</span> ' . $label . '</li>';
            }
            $steps = '<ol class="steps">' . $steps . '</ol>';
        }
        header('Content-Type: text/html; charset=utf-8');
        echo <<<HTML
        <!DOCTYPE html>
        <html lang="en">
        <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex, nofollow">
        <title>{$title} · CITYROVA installer</title>
        <style>
        @font-face { font-family: "Commissioner"; src: url("{$font}") format("woff2"); font-weight: 400 900; font-display: swap; }
        :root { --ink: #14324A; --ink-soft: #46606F; --chalk: #EEF2EF; --paper: #fff; --line: #C9D5CF; --pink: #C2306F; --lemon: #F2C230; --mint: #C5DBC3; --sea-wash: #C6E1E1; }
        *, *::before, *::after { box-sizing: border-box; }
        body { margin: 0; background: var(--chalk); color: var(--ink); font: 400 1.0625rem/1.55 "Commissioner", "Segoe UI", Roboto, system-ui, sans-serif; }
        main { width: min(720px, calc(100vw - 2rem)); margin: 2.5rem auto 4rem; }
        .brand { font-weight: 900; letter-spacing: 0.04em; font-size: 1.1rem; margin: 0 0 1.25rem; }
        .brand span { display: inline-block; background: var(--lemon); border-radius: 8px; padding: 0.1rem 0.5rem; margin-left: 0.4rem; font-weight: 700; letter-spacing: 0; font-size: 0.85rem; transform: rotate(-3deg); }
        .card { background: var(--paper); border: 2px solid var(--ink); border-radius: 18px; padding: clamp(1.25rem, 4vw, 2.25rem); box-shadow: 6px 6px 0 var(--ink); }
        h1 { font-size: clamp(1.7rem, 1.2rem + 2vw, 2.3rem); line-height: 1.1; margin: 0 0 1rem; letter-spacing: -0.02em; }
        h2 { font-size: 1.3rem; margin: 2rem 0 0.75rem; }
        p { margin: 0 0 1rem; }
        .muted { color: var(--ink-soft); }
        .small { font-size: 0.9rem; }
        code { font-family: ui-monospace, Consolas, monospace; font-size: 0.9em; background: var(--chalk); border-radius: 6px; padding: 0.1rem 0.35rem; overflow-wrap: anywhere; }
        .path code { display: block; padding: 0.6rem 0.8rem; }
        .steps { display: flex; flex-wrap: wrap; gap: 0.5rem 1.25rem; list-style: none; padding: 0; margin: 0 0 1.5rem; font-size: 0.92rem; color: var(--ink-soft); }
        .steps span { display: inline-grid; place-items: center; width: 1.6rem; height: 1.6rem; border-radius: 50%; border: 2px solid currentColor; font-weight: 700; font-size: 0.8rem; margin-right: 0.2rem; }
        .steps [aria-current] { color: var(--ink); font-weight: 700; }
        .steps [aria-current] span { background: var(--pink); border-color: var(--pink); color: #fff; }
        .steps .done span { background: var(--mint); border-color: var(--mint); color: var(--ink); }
        fieldset { border: 0; border-top: 2px solid var(--line); margin: 1.5rem 0 0; padding: 1.25rem 0 0; }
        legend { font-weight: 800; font-size: 1.15rem; padding: 0 0.6rem 0 0; }
        .field { display: block; margin: 0 0 1rem; }
        .field > span { display: block; font-weight: 600; margin-bottom: 0.3rem; }
        .field em { font-style: normal; font-weight: 400; color: var(--ink-soft); }
        .field small { display: block; color: var(--ink-soft); margin-top: 0.3rem; font-size: 0.88rem; }
        input, select { width: 100%; font: inherit; color: inherit; background: var(--paper); border: 2px solid var(--line); border-radius: 10px; padding: 0.6rem 0.75rem; }
        input:focus, select:focus { outline: 3px solid var(--lemon); outline-offset: 1px; border-color: var(--ink); }
        input.code { font-family: ui-monospace, Consolas, monospace; font-size: 1.3rem; letter-spacing: 0.12em; text-transform: uppercase; max-width: 18rem; }
        .row { display: grid; grid-template-columns: 1fr 9rem; gap: 0 1rem; }
        @media (max-width: 520px) { .row { grid-template-columns: 1fr; } }
        .button { display: inline-block; font: inherit; font-weight: 700; color: #fff; background: var(--pink); border: 2px solid var(--ink); border-radius: 999px; padding: 0.7rem 1.5rem; cursor: pointer; text-decoration: none; box-shadow: 3px 3px 0 var(--ink); margin: 0.5rem 0.5rem 0.5rem 0; }
        .button:hover { transform: translate(-1px, -1px); box-shadow: 4px 4px 0 var(--ink); }
        .button:focus-visible { outline: 3px solid var(--lemon); outline-offset: 2px; }
        .button--quiet { background: var(--paper); color: var(--ink); }
        .error { background: #FBE3EC; border: 2px solid var(--pink); border-radius: 12px; padding: 0.75rem 1rem; }
        .ok { background: var(--mint); border-radius: 12px; padding: 0.75rem 1rem; }
        .todo li, .checks li { margin-bottom: 0.8rem; }
        .checks { list-style: none; padding: 0; }
        .checks li { border-left: 5px solid var(--lemon); padding-left: 0.8rem; }
        .checks li.fail { border-color: var(--pink); }
        @media (prefers-reduced-motion: reduce) { .button:hover { transform: none; } }
        </style>
        </head>
        <body>
        <main>
        <p class="brand">CITYROVA <span>installer</span></p>
        <div class="card">
        {$steps}
        <h1>{$title}</h1>
        {$body}
        </div>
        </main>
        </body>
        </html>
        HTML;
    }
}
