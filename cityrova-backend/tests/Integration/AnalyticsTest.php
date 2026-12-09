<?php

declare(strict_types=1);

/*
 * Admin → Settings → Google Analytics against the development database and the local site: only a G- measurement
 * ID is accepted; with one saved, public pages carry the ID, the consent script and the Google hosts in their CSP,
 * while token pages and the admin panel get none of it; clearing the ID removes everything.
 */

use Cityrova\Core\Database;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Modules\Settings\Analytics;

require_once __DIR__ . '/../Support/http.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: integration tests run only with APP_ENV=development)\n";
    return;
}

$saved = Database::fetchAll("SELECT name, value, updated_by, updated_at FROM app_settings WHERE name = 'analytics.ga_id'");
Database::execute("DELETE FROM app_settings WHERE name = 'analytics.ga_id'");
Analytics::forget();
$base = rtrim((string) (getenv('TEST_BASE_URL') ?: config('app.url')), '/');
$page = static fn (string $path): array => http('GET', $base . $path, null, ['Accept' => 'text/html']);

try {
    T::test('analytics: nothing saved means no tag, no banner and Google kept out of the CSP', function () use ($page) {
        check_same(null, Analytics::id());
        check_same('unchanged', Analytics::save(['ga_id' => ''], 1));
        $r = $page('/help');
        check_same(200, $r['status']);
        check(!str_contains($r['body'], 'cityrova-ga'), 'no measurement ID on the page');
        check(!str_contains($r['body'], 'data-consent'), 'no consent banner');
        check(!str_contains($r['headers']['content-security-policy'] ?? '', 'googletagmanager'), 'CSP unchanged');
    });

    T::test('analytics: only a GA4 measurement ID is accepted', function () {
        foreach (['UA-12345-1', 'G-', 'G-ab<script>', 'GTM-ABCDE', 'G-ABC DEF'] as $bad) {
            $threw = false;
            try {
                Analytics::save(['ga_id' => $bad], 1);
            } catch (ValidationException $e) {
                $threw = isset($e->fields['ga_id']);
            }
            check($threw, 'refused: ' . $bad);
        }
        check_same(null, Analytics::id());
        check_same('changed', Analytics::save(['ga_id' => ' g-test12345 '], 1));
        check_same('G-TEST12345', Analytics::id(), 'trimmed and upper-cased');
        check_same('unchanged', Analytics::save(['ga_id' => 'G-TEST12345'], 1));
    });

    T::test('analytics: public pages carry it; token pages and the admin panel never do', function () use ($page) {
        check(Analytics::enabledFor('/help') && Analytics::enabledFor('/@someone') && Analytics::enabledFor('/r/abc'), 'public pages');
        foreach (['/admin', '/admin/settings', '/reset-password', '/verify-email', '/account-deletion', '/account-deletion/confirm', '/cityrova/reset-password'] as $p) {
            check(!Analytics::enabledFor($p), 'skipped: ' . $p);
        }
        $r = $page('/help');
        check(str_contains($r['body'], '<meta name="cityrova-ga" content="G-TEST12345">'), 'ID on the page');
        check(str_contains($r['body'], 'js/analytics.js'), 'consent script');
        check(str_contains($r['body'], 'data-consent-choice="no"') && str_contains($r['body'], 'data-consent-choice="yes"'), 'Accept and Reject');
        check(str_contains($r['body'], 'data-consent-open'), 'Cookie settings link in the footer');
        check(!str_contains($r['body'], 'googletagmanager.com/gtag'), 'Google is not loaded by the page itself');
        $csp = $r['headers']['content-security-policy'] ?? '';
        check(str_contains($csp, "script-src 'self' https://www.googletagmanager.com"), 'CSP lets the tag load');
        check(str_contains($csp, 'https://*.google-analytics.com'), 'CSP lets it send');
        $reset = $page('/reset-password?token=abc');
        check(!str_contains($reset['body'], 'cityrova-ga'), 'not on the password reset page');
        check(!str_contains($reset['headers']['content-security-policy'] ?? '', 'googletagmanager'), 'no Google in its CSP');
    });

    T::test('analytics: clearing the ID turns it off', function () use ($page) {
        check_same('cleared', Analytics::save(['ga_id' => ''], 1));
        check_same(null, Analytics::id());
        check(!str_contains($page('/help')['body'], 'cityrova-ga'), 'gone from the page');
    });
} finally {
    Database::execute("DELETE FROM app_settings WHERE name = 'analytics.ga_id'");
    foreach ($saved as $row) {
        Database::execute('INSERT INTO app_settings (name, value, updated_by, updated_at) VALUES (:n, :v, :u, :t)',
            ['n' => $row['name'], 'v' => $row['value'], 'u' => $row['updated_by'], 't' => $row['updated_at']]);
    }
    Analytics::forget();
}
