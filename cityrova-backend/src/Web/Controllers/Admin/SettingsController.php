<?php

declare(strict_types=1);

namespace Cityrova\Web\Controllers\Admin;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\Session;
use Cityrova\Core\View;
use Cityrova\Modules\Admin\AuditLog;
use Cityrova\Modules\Mail\MailSettings;
use Cityrova\Modules\Settings\Analytics;
use Cityrova\Modules\Walk\RoutingService;

/** /admin/settings — site settings kept in the database: how email is sent (SMTP), the routing key, and Google Analytics. */
final class SettingsController
{
    public function index(Request $request): Response
    {
        $old = Session::pullFlash('settings_old') ?? [];
        $mail = MailSettings::current();
        unset($mail['password']); // never sent back to the browser
        return Response::html(View::render('admin/settings', [
            'title' => __('admin.settings'),
            'admin' => $request->attributes['admin'],
            'mail' => $mail,
            'routing' => RoutingService::status(),
            'gaId' => Analytics::id(),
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
}
