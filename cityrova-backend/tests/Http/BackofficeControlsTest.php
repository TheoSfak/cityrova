<?php

declare(strict_types=1);

/* End-to-end HTTP checks for the enhanced backoffice controls. */

use Cityrova\Core\Database;
use Cityrova\Modules\Admin\RoleService;
use Cityrova\Modules\Club\ClubService;
use Cityrova\Modules\Event\EventService;
use Cityrova\Modules\Post\PostService;
use Cityrova\Modules\Walk\Geo;
use Cityrova\Modules\Walk\PlannedRouteService;
use Cityrova\Modules\Walk\TourService;
use Cityrova\Modules\Walk\WalkSessionService;

require_once dirname(__DIR__) . '/Support/fixtures.php';
require_once dirname(__DIR__) . '/Support/http.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: HTTP tests run only with APP_ENV=development)\n";
    return;
}

$base = rtrim((string) (getenv('TEST_BASE_URL') ?: config('app.url')), '/');
$adminEmail = (string) env('DEV_ADMIN_EMAIL', '');
$adminPassword = (string) env('DEV_ADMIN_PASSWORD', '');
if ($adminEmail === '' || $adminPassword === '') {
    echo "  (skipped: DEV_ADMIN_EMAIL / DEV_ADMIN_PASSWORD not set)\n";
    return;
}

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();
$jobsBefore = (int) Database::fetchValue('SELECT COALESCE(MAX(id), 0) FROM jobs');

$jar = tempnam(sys_get_temp_dir(), 'bo_adm');
$form = http('GET', "$base/admin/login", null, [], null, $jar);
preg_match('/name="_csrf" value="([^"]+)"/', $form['body'], $m);
check_same(303, http('POST', "$base/admin/login", null, [], [
    'email' => $adminEmail,
    'password' => $adminPassword,
    '_csrf' => $m[1],
], $jar)['status'], 'admin login');

$csrf = static function (string $path) use ($base, $jar): string {
    $res = http('GET', $base . $path, null, ['Accept' => 'text/html'], null, $jar);
    check_same(200, $res['status'], "GET {$path}");
    preg_match('/name="_csrf" value="([^"]+)"/', $res['body'], $mm);
    return $mm[1] ?? '';
};

$uid = make_user('backoffice', 'public', 'Str0ngPassw0rd!');
Database::execute('UPDATE users SET email_verified_at = NULL WHERE id = :id', ['id' => $uid]);
$post = PostService::create($uid, ['text' => 'E2E backoffice test post', 'visibility' => 'public']);
$club = ClubService::create($uid, ['name' => 'E2E Backoffice Club', 'city_id' => 1, 'visibility' => 'public']);
$event = EventService::create($uid, [
    'title' => 'E2E Backoffice Walk',
    'city_id' => 1,
    'visibility' => 'public',
    'meeting_point_label' => 'Plateia',
    'meeting_lat' => 35.3387,
    'meeting_lng' => 25.1442,
    'starts_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 7200),
    'expected_duration_minutes' => 45,
    'public_place_confirmed' => true,
]);
[$walk] = WalkSessionService::start($uid, ['client_session_id' => 'e2e-bo-' . bin2hex(random_bytes(5)), 'started_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 600)]);
Database::execute("UPDATE walking_sessions SET status = 'completed', validation_status = 'suspicious', distance_meters = 1200 WHERE id = :id", ['id' => $walk['id']]);

TourService::setGuide($uid, true);
$line = [[35.3387, 25.1342], [35.3387, 25.1386]];
$plan = PlannedRouteService::create($uid, [
    'title' => 'E2E Tour Route',
    'waypoints' => $line,
    'polyline' => Geo::encode($line),
]);
$tour = TourService::create($uid, ['route_id' => $plan['id'], 'title' => 'E2E Backoffice Tour']);

T::test('backoffice dashboard, user filters & manual email/profile controls', function () use ($base, $jar, $csrf, $uid) {
    $dash = http('GET', "$base/admin", null, ['Accept' => 'text/html'], null, $jar);
    check_same(200, $dash['status']);
    check(str_contains($dash['body'], 'Βόλτες ανά ημέρα'), 'dashboard walk trend chart');
    check(str_contains($dash['body'], 'Χοάνη ενεργοποίησης χρηστών'), 'dashboard activation funnel');

    $users = http('GET', "$base/admin/users?verified=unverified&q=" . urlencode("#{$uid}"), null, ['Accept' => 'text/html'], null, $jar);
    check_same(200, $users['status']);
    check(str_contains($users['body'], "/admin/users/{$uid}"), 'filtered user found');

    $token = $csrf("/admin/users/{$uid}");
    check_same(303, http('POST', "$base/admin/users/{$uid}/verify-email", null, [], ['_csrf' => $token], $jar)['status']);
    check(Database::fetchValue('SELECT email_verified_at FROM users WHERE id = :id', ['id' => $uid]) !== null, 'email verified by admin');

    check_same(303, http('POST', "$base/admin/users/{$uid}/profile", null, [], [
        '_csrf' => $token,
        'display_name' => 'Edited By Admin',
        'bio' => 'should be cleared',
        'clear_bio' => '1',
        'city_id' => '1',
        'profile_visibility' => 'public',
    ], $jar)['status']);
    $prof = Database::fetch('SELECT display_name, bio FROM user_profiles WHERE user_id = :id', ['id' => $uid]);
    check_same('Edited By Admin', $prof['display_name']);
    check_same(null, $prof['bio']);
});

T::test('backoffice posts, walks, clubs, events, tours, cities, jobs & audit controls', function () use ($base, $jar, $csrf, $post, $walk, $club, $event, $tour) {
    // Posts
    $token = $csrf('/admin/posts');
    check_same(303, http('POST', "$base/admin/posts/{$post['id']}/moderate", null, [], ['_csrf' => $token, 'action' => 'remove'], $jar)['status']);
    check_same('removed', Database::fetchValue('SELECT moderation_status FROM posts WHERE id = :id', ['id' => $post['id']]));
    check_same(303, http('POST', "$base/admin/posts/{$post['id']}/moderate", null, [], ['_csrf' => $token, 'action' => 'restore'], $jar)['status']);
    check_same('visible', Database::fetchValue('SELECT moderation_status FROM posts WHERE id = :id', ['id' => $post['id']]));

    // Walks
    $token = $csrf('/admin/walks?validation=suspicious');
    check_same(303, http('POST', "$base/admin/walks/{$walk['id']}/validation", null, [], ['_csrf' => $token, 'validation_status' => 'valid'], $jar)['status']);
    check_same('valid', Database::fetchValue('SELECT validation_status FROM walking_sessions WHERE id = :id', ['id' => $walk['id']]));
    check_same(303, http('POST', "$base/admin/walks/{$walk['id']}/reprocess", null, [], ['_csrf' => $token], $jar)['status']);

    // Clubs status
    $token = $csrf("/admin/clubs/{$club['id']}");
    check_same(303, http('POST', "$base/admin/clubs/{$club['id']}/status", null, [], ['_csrf' => $token, 'status' => 'archived'], $jar)['status']);
    check_same('archived', Database::fetchValue('SELECT status FROM walking_clubs WHERE id = :id', ['id' => $club['id']]));

    // Events
    $token = $csrf("/admin/events/{$event['id']}");
    check_same(303, http('POST', "$base/admin/events/{$event['id']}/status", null, [], ['_csrf' => $token, 'action' => 'cancel'], $jar)['status']);
    check_same('cancelled', Database::fetchValue('SELECT status FROM walk_events WHERE id = :id', ['id' => $event['id']]));

    // Tours
    $token = $csrf("/admin/tours/{$tour['id']}");
    check_same(303, http('POST', "$base/admin/tours/{$tour['id']}/moderate", null, [], ['_csrf' => $token, 'action' => 'remove'], $jar)['status']);
    check_same('removed', Database::fetchValue('SELECT moderation_status FROM tours WHERE id = :id', ['id' => $tour['id']]));

    // Cities
    $citiesPage = http('GET', "$base/admin/cities", null, ['Accept' => 'text/html'], null, $jar);
    check_same(200, $citiesPage['status']);
    check_same(200, http('GET', "$base/admin/cities/1", null, ['Accept' => 'text/html'], null, $jar)['status']);

    // Audit & Jobs & Settings
    $audit = http('GET', "$base/admin/audit?action=post.remove", null, ['Accept' => 'text/html'], null, $jar);
    check_same(200, $audit['status']);
    check(str_contains($audit['body'], 'post.remove'), 'audit filtered by action');
    check_same(200, http('GET', "$base/admin/jobs", null, ['Accept' => 'text/html'], null, $jar)['status']);
    check_same(200, http('GET', "$base/admin/settings", null, ['Accept' => 'text/html'], null, $jar)['status']);
});

T::test('backoffice CSV exports (with formula guard), announcement banner, tour stop studio & partner nudges', function () use ($base, $jar, $csrf, $uid, $tour) {
    // 1. Tour Stop Studio: add stop with quiz + delete stop
    $stopCsrf = $csrf("/admin/tours/{$tour['id']}");
    check_same(303, http('POST', "$base/admin/tours/{$tour['id']}/stops", null, [], [
        '_csrf' => $stopCsrf,
        'title' => 'Ενετικό Λιμάνι',
        'lat' => '35.3387',
        'lng' => '25.1342',
        'story' => 'Ιστορικό σημείο εκκίνησης.',
        'quiz_question' => 'Τι χρώμα έχει ο φάρος;',
        'quiz_options' => "Λευκός\nΚόκκινος",
        'quiz_answer' => '0',
    ], $jar)['status']);
    $stopId = (int) Database::fetchValue('SELECT id FROM tour_stops WHERE tour_id = :t ORDER BY id DESC LIMIT 1', ['t' => $tour['id']]);
    check($stopId > 0, 'tour stop added from backoffice studio');
    check_same(303, http('POST', "$base/admin/tours/{$tour['id']}/stops/{$stopId}/delete", null, [], ['_csrf' => $stopCsrf], $jar)['status']);
    check_same(0, (int) Database::fetchValue('SELECT COUNT(*) FROM tour_stops WHERE id = :id', ['id' => $stopId]), 'tour stop deleted from backoffice');

    // 2. CSV export & spreadsheet formula injection neutralization (=CMD...)
    Database::execute("UPDATE user_profiles SET display_name = '=CMD|calc' WHERE user_id = :id", ['id' => $uid]);
    $uCsv = http('GET', "$base/admin/users/export?q=" . urlencode("#{$uid}"), null, [], null, $jar);
    check_same(200, $uCsv['status']);
    check(str_starts_with($uCsv['headers']['content-type'] ?? '', 'text/csv'), 'users CSV content type');
    check(str_contains($uCsv['body'], "'=CMD|calc"), 'CSV injection neutralized');
    check_same(200, http('GET', "$base/admin/walks/export", null, [], null, $jar)['status'], 'walks CSV export');
    check_same(200, http('GET', "$base/admin/merchants/export", null, [], null, $jar)['status'], 'merchants CSV export');

    // 3. In-app announcement banner via /admin/settings/ops -> /api/v1/meta/announcement
    $setCsrf = $csrf('/admin/settings');
    check_same(303, http('POST', "$base/admin/settings/ops", null, [], [
        '_csrf' => $setCsrf,
        'registration_enabled' => '1',
        'announcement_enabled' => '1',
        'announcement_tone' => 'promo',
        'announcement_title' => 'Σαββατοκύριακο Βόλτας',
        'announcement_body' => 'Διπλοί πόντοι σε όλες τις διαδρομές!',
    ], $jar)['status']);
    $ann = http('GET', "$base/api/v1/meta/announcement");
    check_same(200, $ann['status']);
    check_same('promo', $ann['json']['data']['tone']);
    check_same('Σαββατοκύριακο Βόλτας', $ann['json']['data']['title']);
    check_same(303, http('POST', "$base/admin/settings/ops", null, [], [
        '_csrf' => $setCsrf,
        'registration_enabled' => '1',
        'announcement_enabled' => '0',
        'announcement_tone' => 'info',
        'announcement_title' => '',
        'announcement_body' => '',
    ], $jar)['status']);
    check_same(null, http('GET', "$base/api/v1/meta/announcement")['json']['data']);

    // 4. Automated partner nudges (free trial expiring in 3 days + low coupon stock)
    $soon = (new DateTimeImmutable('today +3 days', new DateTimeZone('Europe/Athens')))->format('Y-m-d');
    $endOffer = (new DateTimeImmutable('today +20 days', new DateTimeZone('Europe/Athens')))->format('Y-m-d');
    $mId = Database::insert(
        "INSERT INTO merchants (status, name, category, contact_email, free_until, redeem_token, created_at, updated_at)
         VALUES ('active', 'E2E Nudge Cafe', 'coffee', 'e2e-nudge@example.com', :fu, :tok, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        ['fu' => $soon, 'tok' => \Cityrova\Modules\Rewards\RewardService::token()]
    );
    Database::insert(
        "INSERT INTO merchant_offers (merchant_id, status, created_by, title_el, stock, issued, starts_on, ends_on, created_at, updated_at)
         VALUES (:m, 'active', 'team', '1+1 Καφές', 20, 17, CURDATE(), :eo, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        ['m' => $mId, 'eo' => $endOffer]
    );
    $nudgedFirst = \Cityrova\Modules\Rewards\RewardService::sendPartnerNudges();
    check($nudgedFirst >= 2, "sent expiring & low-stock nudges (got {$nudgedFirst})");
    check_same(0, \Cityrova\Modules\Rewards\RewardService::sendPartnerNudges(), 'nudges are sent at most once');
    Database::execute('DELETE FROM merchants WHERE id = :id', ['id' => $mId]);
});

@unlink($jar);
Database::execute('DELETE FROM planned_routes WHERE id = :id', ['id' => $plan['id']]);
Database::execute('DELETE FROM jobs WHERE id > :id', ['id' => $jobsBefore]);
cleanup_test_users();
Database::execute('DELETE FROM rate_limits');
