<?php

declare(strict_types=1);

namespace Cityrova\Modules\Mail;

use Cityrova\Core\Http\ValidationException;
use Cityrova\Modules\Settings\SettingsStore;

/**
 * How mail is sent: the values saved in Admin → Settings, over the MAIL_* and SMTP_* lines of .env.
 * Each value saved in the panel replaces its .env line; anything not saved keeps the .env value.
 * The SMTP password is stored encrypted (SettingsStore) and never shown again.
 */
final class MailSettings
{
    public const ENCRYPTIONS = ['ssl', 'tls', 'none'];

    private const NAMES = [
        'driver' => 'mail.driver',
        'from_address' => 'mail.from_address',
        'from_name' => 'mail.from_name',
        'host' => 'mail.smtp.host',
        'port' => 'mail.smtp.port',
        'encryption' => 'mail.smtp.encryption',
        'username' => 'mail.smtp.username',
        'password' => 'mail.smtp.password',
    ];

    /**
     * The settings the mailer uses now.
     * @return array{driver:string, from_address:string, from_name:string, host:string, port:int, encryption:string,
     *               username:string, password:string, has_password:bool, password_unreadable:bool, saved:bool}
     */
    public static function current(): array
    {
        $stored = SettingsStore::all('mail.');
        $pick = static fn (string $key, string $env): string => array_key_exists(self::NAMES[$key], $stored) ? (string) $stored[self::NAMES[$key]] : $env;

        $password = (string) config('mail.smtp.password', '');
        $unreadable = false;
        if (array_key_exists(self::NAMES['password'], $stored)) {
            $plain = SettingsStore::decrypt((string) $stored[self::NAMES['password']]);
            $unreadable = $plain === null;
            $password = $plain ?? '';
        }
        return [
            'driver' => $pick('driver', (string) config('mail.driver', 'log')),
            'from_address' => $pick('from_address', (string) config('mail.from_address', '')),
            'from_name' => $pick('from_name', (string) config('mail.from_name', 'CITYROVA')),
            'host' => $pick('host', (string) config('mail.smtp.host', '')),
            'port' => (int) $pick('port', (string) config('mail.smtp.port', 587)),
            'encryption' => $pick('encryption', (string) config('mail.smtp.encryption', 'tls')),
            'username' => $pick('username', (string) config('mail.smtp.username', '')),
            'password' => $password,
            'has_password' => $password !== '' || $unreadable,
            'password_unreadable' => $unreadable,
            'saved' => $stored !== [],
        ];
    }

    /**
     * Saves the Admin → Settings → Email form. An empty password keeps the stored one;
     * clear_password removes it. Sending through SMTP needs a host.
     */
    public static function save(array $input, int $adminId): void
    {
        $text = static fn (string $k): string => trim((string) ($input[$k] ?? ''));
        $enabled = !empty($input['smtp_enabled']);
        $fromAddress = $text('from_address');
        $fromName = $text('from_name');
        $host = strtolower($text('host'));
        $port = $text('port');
        $encryption = $text('encryption');
        $username = $text('username');
        $password = (string) ($input['password'] ?? ''); // not trimmed: spaces can be part of a password
        $clearPassword = !empty($input['clear_password']);

        $errors = [];
        if (!filter_var($fromAddress, FILTER_VALIDATE_EMAIL)) {
            $errors['from_address'] = 'Ένα έγκυρο email, π.χ. no-reply@cityrova.gr';
        }
        if ($fromName === '' || mb_strlen($fromName) > 100) {
            $errors['from_name'] = 'Από 1 έως 100 χαρακτήρες';
        }
        if ($host !== '' && (strlen($host) > 255 || !preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/', $host))) {
            $errors['host'] = 'Ένα όνομα διακομιστή, π.χ. smtp.hostinger.com';
        } elseif ($enabled && $host === '') {
            $errors['host'] = 'Χρειάζεται για την αποστολή μέσω SMTP';
        }
        if (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
            $errors['port'] = 'Ένας αριθμός θύρας: συνήθως 465 (SSL) ή 587 (TLS)';
        }
        if (!in_array($encryption, self::ENCRYPTIONS, true)) {
            $errors['encryption'] = 'SSL, TLS ή καμία';
        }
        if (mb_strlen($username) > 255) {
            $errors['username'] = 'Έως 255 χαρακτήρες';
        }
        if (strlen($password) > 255) {
            $errors['password'] = 'Έως 255 χαρακτήρες';
        }
        // A line break in a header value or an SMTP command would let it inject another one.
        foreach (['from_address' => $fromAddress, 'from_name' => $fromName, 'username' => $username, 'password' => $password] as $field => $value) {
            if (preg_match('/[\r\n\0]/', $value)) {
                $errors[$field] = 'Χωρίς αλλαγές γραμμής';
            }
        }
        if ($errors) {
            throw new ValidationException($errors);
        }

        $values = [
            self::NAMES['driver'] => $enabled ? 'smtp' : null,
            self::NAMES['from_address'] => $fromAddress,
            self::NAMES['from_name'] => $fromName,
            self::NAMES['host'] => $host,
            self::NAMES['port'] => (string) (int) $port,
            self::NAMES['encryption'] => $encryption,
            self::NAMES['username'] => $username,
        ];
        if ($clearPassword) {
            $values[self::NAMES['password']] = null;
        } elseif ($password !== '') {
            $values[self::NAMES['password']] = SettingsStore::encrypt($password);
        }
        SettingsStore::put($values, $adminId);
    }

    /** Sends one message now, not through the queue. Returns null when the server accepted it, else the error. */
    public static function sendTest(string $to): ?string
    {
        if (!filter_var($to, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $to)) {
            return 'Μη έγκυρη διεύθυνση παραλήπτη';
        }
        try {
            Mailer::deliver(
                $to,
                'CITYROVA: δοκιμαστικό email',
                '<p>Αυτό είναι ένα δοκιμαστικό email από τις ρυθμίσεις του CITYROVA.</p><p>Αν το διαβάζετε, η αποστολή email λειτουργεί.</p>'
            );
            return null;
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
    }
}
