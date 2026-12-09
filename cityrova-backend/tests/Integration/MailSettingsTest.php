<?php

declare(strict_types=1);

/*
 * Admin → Settings → Email against the development database: saved values replace the .env lines, the SMTP
 * password is stored encrypted and kept when the form leaves it empty, bad input is refused (header injection
 * included), and the mailer delivers with whatever is saved.
 */

use Cityrova\Core\Database;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Modules\Mail\MailSettings;
use Cityrova\Modules\Mail\Mailer;
use Cityrova\Modules\Settings\SettingsStore;

if (config('app.env') !== 'development') {
    echo "  (skipped: integration tests run only with APP_ENV=development)\n";
    return;
}

$savedRows = Database::fetchAll("SELECT name, value, updated_by, updated_at FROM app_settings WHERE name LIKE 'mail.%'");
Database::execute("DELETE FROM app_settings WHERE name LIKE 'mail.%'");

$form = [
    'smtp_enabled' => '1', 'from_address' => 'no-reply@cityrova.test', 'from_name' => 'CITYROVA test',
    'host' => 'SMTP.Example.TEST', 'port' => '465', 'encryption' => 'ssl', 'username' => 'no-reply@cityrova.test', 'password' => ' s3cret pass ',
];

try {
    T::test('mail settings: nothing saved means the .env values', function () {
        $m = MailSettings::current();
        check_same(false, $m['saved']);
        check_same((string) config('mail.driver'), $m['driver']);
        check_same((string) config('mail.smtp.host'), $m['host']);
    });

    T::test('mail settings: saved values replace .env; the password is encrypted at rest', function () use ($form) {
        MailSettings::save($form, 1);
        $m = MailSettings::current();
        check_same('smtp', $m['driver']);
        check_same('smtp.example.test', $m['host'], 'host is lower-cased');
        check_same(465, $m['port']);
        check_same('ssl', $m['encryption']);
        check_same('no-reply@cityrova.test', $m['from_address']);
        check_same(' s3cret pass ', $m['password'], 'password kept exactly, spaces included');
        check_same(true, $m['has_password']);
        $stored = (string) Database::fetchValue("SELECT value FROM app_settings WHERE name = 'mail.smtp.password'");
        check(!str_contains($stored, 's3cret'), 'password is not stored in clear');
        check(str_starts_with($stored, 'v1:'), 'encrypted format');
    });

    T::test('mail settings: an empty password keeps the saved one, clear_password removes it', function () use ($form) {
        MailSettings::save(['password' => ''] + $form, 1);
        check_same(' s3cret pass ', MailSettings::current()['password']);
        MailSettings::save(['password' => '', 'clear_password' => '1'] + $form, 1);
        check_same('', MailSettings::current()['password']);
        check_same(false, MailSettings::current()['has_password']);
    });

    T::test('mail settings: bad input is refused field by field', function () use ($form) {
        $e = check_throws(fn () => MailSettings::save([
            'from_address' => 'not-an-email', 'from_name' => "CITYROVA\r\nBcc: x@evil.test", 'host' => 'smtp host;rm',
            'port' => '70000', 'encryption' => 'starttls', 'password' => "p\r\nQUIT",
        ] + $form, 1), ValidationException::class);
        $fields = array_keys($e->fields ?? []);
        sort($fields);
        check_same(['encryption', 'from_address', 'from_name', 'host', 'password', 'port'], $fields);
        check_throws(fn () => MailSettings::save(['host' => ''] + $form, 1), ValidationException::class, 'SMTP on needs a host');
    });

    T::test('mail settings: SMTP off falls back to the .env driver; the mailer follows what is saved', function () use ($form) {
        MailSettings::save(['smtp_enabled' => ''] + $form, 1);
        check_same((string) config('mail.driver'), MailSettings::current()['driver']);
        if (MailSettings::current()['driver'] === 'log') {
            $before = glob(CITYROVA_ROOT . '/storage/mail/*.eml') ?: [];
            Mailer::deliver('someone@cityrova.test', 'Settings test', '<p>hello</p>');
            $new = array_values(array_diff(glob(CITYROVA_ROOT . '/storage/mail/*.eml') ?: [], $before));
            check_same(1, count($new), 'one .eml written');
            check(str_contains((string) file_get_contents($new[0]), 'no-reply@cityrova.test'), 'From is the saved address');
            @unlink($new[0]);
        }
        // SMTP on with a host nobody answers on: the error comes back instead of a silent loss.
        MailSettings::save(['host' => 'localhost', 'port' => '1', 'encryption' => 'none'] + $form, 1);
        check(MailSettings::sendTest('someone@cityrova.test') !== null, 'connection error reported');
        check(MailSettings::sendTest("a@b.test\r\nRCPT TO:<x@evil.test>") !== null, 'recipient with a line break refused');
    });

    T::test('settings store: a value from another key or tampered with reads as not set', function () {
        $enc = SettingsStore::encrypt('hello');
        check_same('hello', SettingsStore::decrypt($enc));
        check_same(null, SettingsStore::decrypt('plain text'));
        $raw = base64_decode(substr($enc, 3), true);
        $raw[strlen($raw) - 1] = chr(ord($raw[strlen($raw) - 1]) ^ 1);
        check_same(null, SettingsStore::decrypt('v1:' . base64_encode($raw)), 'tampered ciphertext');
    });
} finally {
    Database::execute("DELETE FROM app_settings WHERE name LIKE 'mail.%'");
    foreach ($savedRows as $row) {
        Database::execute('INSERT INTO app_settings (name, value, updated_by, updated_at) VALUES (:n, :v, :u, :t)',
            ['n' => $row['name'], 'v' => $row['value'], 'u' => $row['updated_by'], 't' => $row['updated_at']]);
    }
}
