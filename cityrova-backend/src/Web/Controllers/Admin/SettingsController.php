<?php

declare(strict_types=1);

namespace Cityrova\Web\Controllers\Admin;

use Cityrova\Core\Database;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\Session;
use Cityrova\Core\View;
use Cityrova\Modules\Admin\AuditLog;
use Cityrova\Modules\Mail\MailSettings;
use Cityrova\Modules\Settings\Analytics;
use Cityrova\Modules\Settings\SettingsStore;
use Cityrova\Modules\Walk\RoutingService;

/** /admin/settings — site settings kept in the database, operational flags, and system diagnostics. */
final class SettingsController
{
    public function index(Request $request): Response
    {
        $old = Session::pullFlash('settings_old') ?? [];
        $mail = MailSettings::current();
        unset($mail['password']); // never sent back to the browser
        $ops = SettingsStore::all('ops.');
        $systemStates = Database::fetchAll('SELECT state_key, state_value, updated_at FROM system_state ORDER BY state_key');
        $rateLimitsCount = (int) Database::fetchValue('SELECT COUNT(*) FROM rate_limits');
        $dbVersion = (string) (Database::fetchValue('SELECT VERSION()') ?? '');

        return Response::html(View::render('admin/settings', [
            'title' => __('admin.settings'),
            'admin' => $request->attributes['admin'],
            'mail' => $mail,
            'routing' => RoutingService::status(),
            'gaId' => Analytics::id(),
            'ops' => [
                'registration_enabled' => ($ops['ops.registration_enabled'] ?? '1') !== '0',
                'team_note' => (string) ($ops['ops.team_note'] ?? ''),
                'announcement_enabled' => ($ops['ops.announcement_enabled'] ?? '0') === '1',
                'announcement_title' => (string) ($ops['ops.announcement_title'] ?? ''),
                'announcement_body' => (string) ($ops['ops.announcement_body'] ?? ''),
                'announcement_tone' => (string) ($ops['ops.announcement_tone'] ?? 'info'),
                'gates' => \Cityrova\Modules\Account\EligibilityService::thresholds(),
            ],
            'diagnostics' => [
                'php_version' => PHP_VERSION,
                'db_version' => $dbVersion,
                'app_env' => (string) config('app.env'),
                'app_url' => (string) config('app.url'),
                'push_driver' => (string) config('push.driver'),
                'google_clients' => count((array) config('auth.google_client_ids', [])),
                'rate_limits' => $rateLimitsCount,
                'storage' => self::storageStats(),
                'system_state' => $systemStates,
            ],
            'old' => $old,
            'errors' => Session::pullFlash('settings_errors') ?? [],
            'flash' => Session::pullFlash('admin_flash'),
            'testError' => Session::pullFlash('settings_test_error'),
            'nav' => 'settings',
        ], 'layouts/admin'));
    }

    public function saveMail(Request $request): Response
    {
        $adminId = (int) $request->attributes['admin']['id'];
        try {
            MailSettings::save($request->body, $adminId);
        } catch (ValidationException $e) {
            $old = $request->body;
            unset($old['password'], $old['_csrf']);
            Session::flash('settings_errors', $e->fields);
            Session::flash('settings_old', $old);
            return Response::redirect(url('/admin/settings'), 303);
        }
        $mail = MailSettings::current();
        AuditLog::record($adminId, 'settings.mail', 'settings', null, [
            'driver' => $mail['driver'], 'host' => $mail['host'], 'port' => $mail['port'], 'encryption' => $mail['encryption'],
            'from_address' => $mail['from_address'],
            'smtp_secret' => !empty($request->body['clear_password']) ? 'cleared' : ((string) ($request->body['password'] ?? '') !== '' ? 'changed' : 'kept'),
        ], $request->ip());
        Session::flash('admin_flash', 'Οι ρυθμίσεις email αποθηκεύτηκαν. Στείλτε ένα δοκιμαστικό για να βεβαιωθείτε ότι λειτουργούν.');
        return Response::redirect(url('/admin/settings'), 303);
    }

    /** The openrouteservice key that makes drawn routes follow streets. */
    public function saveRouting(Request $request): Response
    {
        $adminId = (int) $request->attributes['admin']['id'];
        try {
            $what = RoutingService::saveKey($request->body, $adminId);
        } catch (ValidationException $e) {
            Session::flash('settings_errors', $e->fields);
            return Response::redirect(url('/admin/settings'), 303);
        }
        AuditLog::record($adminId, 'settings.routing', 'settings', null, ['ors_key' => $what], $request->ip());
        Session::flash('admin_flash', $what === 'cleared'
            ? 'Το κλειδί δρομολόγησης διαγράφηκε.'
            : ($what === 'changed' ? 'Το κλειδί δρομολόγησης αποθηκεύτηκε: οι νέες διαδρομές ακολουθούν τους δρόμους.' : 'Τίποτα δεν άλλαξε.'));
        return Response::redirect(url('/admin/settings'), 303);
    }

    /** The Google Analytics 4 measurement ID for the public website (loaded only with each visitor's consent). */
    public function saveAnalytics(Request $request): Response
    {
        $adminId = (int) $request->attributes['admin']['id'];
        try {
            $what = Analytics::save($request->body, $adminId);
        } catch (ValidationException $e) {
            Session::flash('settings_errors', $e->fields);
            Session::flash('settings_old', ['ga_id' => (string) ($request->body['ga_id'] ?? '')]);
            return Response::redirect(url('/admin/settings') . '#analytics', 303);
        }
        AuditLog::record($adminId, 'settings.analytics', 'settings', null, ['ga_id' => Analytics::id(), 'change' => $what], $request->ip());
        Session::flash('admin_flash', match ($what) {
            'changed' => 'Το Google Analytics είναι ενεργό: ο ιστότοπος ζητά συγκατάθεση από κάθε επισκέπτη και μετρά όσους αποδεχτούν.',
            'cleared' => 'Το Google Analytics απενεργοποιήθηκε: ο ιστότοπος δεν φορτώνει πια τίποτα από την Google.',
            default => 'Τίποτα δεν άλλαξε.',
        });
        return Response::redirect(url('/admin/settings') . '#analytics', 303);
    }

    public function saveOps(Request $request): Response
    {
        $adminId = (int) $request->attributes['admin']['id'];
        $regEnabled = !empty($request->body['registration_enabled']) ? '1' : '0';
        $note = mb_substr(trim((string) ($request->body['team_note'] ?? '')), 0, 1000);
        $annEnabled = !empty($request->body['announcement_enabled']) ? '1' : '0';
        $annTitle = mb_substr(trim((string) ($request->body['announcement_title'] ?? '')), 0, 120);
        $annBody = mb_substr(trim((string) ($request->body['announcement_body'] ?? '')), 0, 500);
        $annTone = in_array($request->body['announcement_tone'] ?? '', ['info', 'warn', 'promo'], true)
            ? (string) $request->body['announcement_tone'] : 'info';
        $annUpdated = ($annEnabled === '1' && ($annTitle !== '' || $annBody !== '')) ? gmdate('Y-m-d\TH:i:s\Z') : null;

        $gatePuts = [];
        foreach (\Cityrova\Modules\Account\EligibilityService::DEFAULTS as $gk => $def) {
            $raw = $request->body[$gk] ?? $def;
            $val = max(0, min(100, is_numeric($raw) ? (int) $raw : $def));
            $gatePuts['ops.' . $gk] = (string) $val;
        }

        SettingsStore::put([
            'ops.registration_enabled' => $regEnabled,
            'ops.team_note' => $note !== '' ? $note : null,
            'ops.announcement_enabled' => $annEnabled,
            'ops.announcement_title' => $annTitle !== '' ? $annTitle : null,
            'ops.announcement_body' => $annBody !== '' ? $annBody : null,
            'ops.announcement_tone' => $annTone,
            'ops.announcement_updated_at' => $annUpdated,
        ] + $gatePuts, $adminId);
        AuditLog::record($adminId, 'settings.ops', 'settings', null, [
            'registration_enabled' => $regEnabled === '1',
            'announcement_enabled' => $annEnabled === '1',
        ], $request->ip());
        Session::flash('admin_flash', 'Οι λειτουργικοί έλεγχοι αποθηκεύτηκαν.');
        return Response::redirect(url('/admin/settings') . '#ops', 303);
    }

    public function clearRateLimits(Request $request): Response
    {
        $adminId = (int) $request->attributes['admin']['id'];
        $deleted = Database::execute('DELETE FROM rate_limits');
        AuditLog::record($adminId, 'settings.rate_limits_cleared', 'system', null, ['deleted' => $deleted], $request->ip());
        Session::flash('admin_flash', "Καθαρίστηκαν {$deleted} εγγραφές rate limit.");
        return Response::redirect(url('/admin/settings') . '#diagnostics', 303);
    }

    public function testMail(Request $request): Response
    {
        $adminId = (int) $request->attributes['admin']['id'];
        $to = trim((string) $request->input('test_to', ''));
        $error = MailSettings::sendTest($to);
        AuditLog::record($adminId, 'settings.mail_test', 'settings', null, ['ok' => $error === null], $request->ip());
        if ($error !== null) {
            Session::flash('settings_test_error', $error);
        } else {
            $driver = MailSettings::current()['driver'];
            Session::flash('admin_flash', $driver === 'smtp'
                ? 'Ο διακομιστής SMTP δέχτηκε το δοκιμαστικό email για ' . $to . '. Ελέγξτε τα εισερχόμενα (και τα ανεπιθύμητα).'
                : 'Η αποστολή μέσω SMTP είναι κλειστή: το email γράφτηκε στο storage/mail αντί να σταλεί.');
        }
        return Response::redirect(url('/admin/settings'), 303);
    }

    /** @return array<string, array{files:int, bytes:int}> */
    private static function storageStats(): array
    {
        $base = CITYROVA_ROOT . '/storage';
        $out = [];
        foreach (['uploads', 'logs', 'mail', 'exports', 'push'] as $dir) {
            $path = $base . '/' . $dir;
            $files = 0;
            $bytes = 0;
            if (is_dir($path)) {
                $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS));
                foreach ($it as $f) {
                    if ($f->isFile()) {
                        $files++;
                        $bytes += $f->getSize();
                    }
                }
            }
            $out[$dir] = ['files' => $files, 'bytes' => $bytes];
        }
        return $out;
    }
}
