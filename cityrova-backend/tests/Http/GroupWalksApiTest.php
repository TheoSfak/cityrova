<?php

declare(strict_types=1);

/*
 * Phase 3 over HTTP against the running site: /api/v1/walk-events (create, safety notice, join,
 * approval), the event chat with smart polling meta, the push queue in the served worker, album
 * upload + attach, the public /walks/{slug} page and the admin moderation view of a walk.
 */

use Cityrova\Core\Database;

require_once dirname(__DIR__) . '/Support/fixtures.php';
require_once dirname(__DIR__) . '/Support/http.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: HTTP tests run only with APP_ENV=development)\n";
    return;
}

$base = rtrim((string) (getenv('TEST_BASE_URL') ?: config('app.url')), '/');
$serverRoot = rtrim((string) (getenv('TEST_SERVER_ROOT') ?: (is_dir('C:/xampp/htdocs/cityrova') ? 'C:/xampp/htdocs/cityrova' : CITYROVA_ROOT)), '/\\');
$runWorker = static function (string $queues) use ($serverRoot): array {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($serverRoot . '/bin/worker.php') . ' --queue=' . escapeshellarg($queues) . ' --once 2>&1', $out, $code);
    check_same(0, $code, 'worker exit code: ' . implode("\n", $out));
    return $out;
};

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();
$password = 'Walk-the-city-' . bin2hex(random_bytes(3));
$who = ['org' => make_user('wapiorg', 'public', $password), 'eva' => make_user('wapieva', 'public', $password)];
$tok = [];
foreach ($who as $name => $id) {
    $r = http('POST', "$base/api/v1/auth/login", ['email' => user_email($id), 'password' => $password]);
    check_same(200, $r['status'], 'login');
    $tok[$name] = $r['json']['data']['tokens']['access_token'];
}
$as = static fn (string $name): array => ['Authorization' => 'Bearer ' . $tok[$name]];
$w = [];

T::test('API walk events: create, safety notice, join, approval, list', function () use ($base, $as, $who, &$w) {
    $input = [
        'title' => 'E2E API Βόλτα στα Τείχη',
        'city_id' => 1,
        'visibility' => 'public',
        'meeting_point_label' => 'Πύλη Χανίων',
        'meeting_lat' => 35.3378,
        'meeting_lng' => 25.1270,
        'starts_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400),
        'expected_duration_minutes' => 75,
        'public_place_confirmed' => true,
    ];
    check_same(401, http('POST', "$base/api/v1/walk-events", $input)['status']);
    $bad = http('POST', "$base/api/v1/walk-events", ['public_place_confirmed' => false] + $input, $as('org'));
    check_same(422, $bad['status']);
    $r = http('POST', "$base/api/v1/walk-events", $input, $as('org'));
    check_same(201, $r['status']);
    $w['event'] = $r['json']['data'];

    $seen = http('GET', "$base/api/v1/walk-events/{$w['event']['id']}", null, $as('eva'))['json']['data'];
    check_same(null, $seen['meeting_point']['lat']);
    check(is_string($seen['safety_notice']), 'safety notice shown');
    $noAck = http('POST', "$base/api/v1/walk-events/{$w['event']['id']}/join-requests", [], $as('eva'));
    check_same(422, $noAck['status']);
    check(isset($noAck['json']['error']['fields']['safety_ack']), 'safety_ack field error');
    $join = http('POST', "$base/api/v1/walk-events/{$w['event']['id']}/join-requests", ['safety_ack' => true], $as('eva'));
    check_same(200, $join['status']);
    check_same('going', $join['json']['data']['my_participation']['status']);
    check_same(35.3378, $join['json']['data']['meeting_point']['lat']);

    $approval = http('POST', "$base/api/v1/walk-events", ['requires_approval' => true, 'title' => 'E2E API Με έγκριση'] + $input, $as('org'))['json']['data'];
    $pending = http('POST', "$base/api/v1/walk-events/{$approval['id']}/join-requests", ['safety_ack' => true], $as('eva'));
    check_same(202, $pending['status'], 'request accepted for review');
    $list = http('GET', "$base/api/v1/walk-events/{$approval['id']}/join-requests", null, $as('org'))['json']['data'];
    check_same([$who['eva']], array_column(array_column($list, 'user'), 'id'));
    check_same(403, http('GET', "$base/api/v1/walk-events/{$approval['id']}/join-requests", null, $as('eva'))['status']);
    $ok = http('POST', "$base/api/v1/walk-events/{$approval['id']}/join-requests/{$who['eva']}", ['decision' => 'approve'], $as('org'));
    check_same('going', $ok['json']['data']['status']);

    $mine = http('GET', "$base/api/v1/walk-events?scope=mine", null, $as('eva'));
    check_same(200, $mine['status']);
    $ids = array_column($mine['json']['data'], 'id');
    check(in_array($w['event']['id'], $ids, true) && in_array($approval['id'], $ids, true), 'both in "mine"');
    check(array_key_exists('next_cursor', $mine['json']['meta']), 'cursor meta');
});

T::test('API event chat: post, smart polling meta, push job runs in the worker', function () use ($base, $as, $runWorker, &$w) {
    $id = $w['event']['id'];
    $sent = http('POST', "$base/api/v1/walk-events/$id/messages", ['body' => 'Ραντεβού στην πύλη!'], $as('org'));
    check_same(201, $sent['status']);
    $poll = http('GET', "$base/api/v1/walk-events/$id/messages", null, $as('eva'));
    check_same(200, $poll['status']);
    check_same(5000, $poll['json']['meta']['poll_after_ms']);
    check_same(true, $poll['json']['meta']['chat_open']);
    $last = $poll['json']['meta']['last_id'];
    $empty = http('GET', "$base/api/v1/walk-events/$id/messages?after_id=$last", null, $as('eva'));
    check_same([], $empty['json']['data']);

    Database::execute('UPDATE jobs SET available_at = UTC_TIMESTAMP() WHERE job = \'event.chat_push\' AND reserved_at IS NULL AND attempts = 0');
    $runWorker('push');
    check_same(0, (int) Database::fetchValue("SELECT COUNT(*) FROM jobs WHERE queue = 'push' AND failed_at IS NULL AND available_at <= UTC_TIMESTAMP()"), 'push queue drained');
    check_same(0, (int) Database::fetchValue("SELECT COUNT(*) FROM jobs WHERE queue = 'push' AND failed_at IS NOT NULL AND created_at > UTC_TIMESTAMP() - INTERVAL 10 MINUTE"), 'no failed push jobs');
});

T::test('API album: upload with purpose=event, attach after the start, list', function () use ($base, $as, $tok, $runWorker, &$w) {
    $id = $w['event']['id'];
    $tmp = tempnam(sys_get_temp_dir(), 'crv');
    file_put_contents($tmp, jpeg_with_exif(120, 90));
    $ch = curl_init("$base/api/v1/media");
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer ' . $tok['eva']],
        CURLOPT_POSTFIELDS => ['purpose' => 'event', 'file' => new CURLFile($tmp, 'image/jpeg', 'IMG_2001.jpg')],
    ]);
    $upload = json_decode((string) curl_exec($ch), true);
    curl_close($ch);
    @unlink($tmp);
    $mediaId = $upload['data']['id'];
    $runWorker('media');

    $early = http('POST', "$base/api/v1/walk-events/$id/album", ['media_ids' => [$mediaId]], $as('eva'));
    check_same(409, $early['status']);
    check_same('ALBUM_CLOSED', $early['json']['error']['code']);
    Database::execute(
        'UPDATE walk_events SET starts_at = UTC_TIMESTAMP() - INTERVAL 2 HOUR, ends_at = UTC_TIMESTAMP() - INTERVAL 45 MINUTE,
                chat_closes_at = UTC_TIMESTAMP() + INTERVAL 47 HOUR WHERE id = :id',
        ['id' => $id]
    );
    $added = http('POST', "$base/api/v1/walk-events/$id/album", ['media_ids' => [$mediaId], 'caption' => 'Ηλιοβασίλεμα'], $as('eva'));
    check_same(201, $added['status']);
    $album = http('GET', "$base/api/v1/walk-events/$id/album", null, $as('org'))['json']['data'];
    check_same([$mediaId], array_column(array_column($album, 'media'), 'id'));
    check_same(200, http('GET', $album[0]['media']['thumb_url'])['status'], 'signed thumb serves');

    // Deleted through the API so the served copy removes the files from its own storage.
    check_same(200, http('DELETE', "$base/api/v1/walk-events/$id/album/{$album[0]['id']}", null, $as('org'))['status'], 'organizer removes a photo');
    check_same([], http('GET', "$base/api/v1/walk-events/$id/album", null, $as('eva'))['json']['data']);

    $thanks = http('POST', "$base/api/v1/walk-events/$id/thanks", null, $as('eva'));
    check_same(200, $thanks['status']);
    check_same(true, $thanks['json']['data']['my_participation']['thanked_organizer']);
});

T::test('public /walks/{slug}: public walks only, place name without coordinates', function () use ($base, $as, &$w) {
    $page = http('GET', "$base/walks/{$w['event']['slug']}", null, ['Accept' => 'text/html']);
    check_same(200, $page['status']);
    check(str_contains($page['body'], 'E2E API Βόλτα στα Τείχη'), 'title');
    check(str_contains($page['body'], 'Πύλη Χανίων'), 'meeting point name');
    check(!str_contains($page['body'], '35.3378') && !str_contains($page['body'], '25.127'), 'no coordinates');
    check(str_contains($page['body'], 'referrer%3Dwalk%3A' . $w['event']['id']) || str_contains($page['body'], 'referrer=walk%3A' . $w['event']['id']), 'Play Store install referrer');
    check(str_contains($page['body'], 'og:title'), 'share tags');
    check(str_contains($page['body'], 'Η βόλτα ολοκληρώθηκε.'), 'ended walk says so (the album test moved it into the past)');

    $private = http('POST', "$base/api/v1/walk-events", [
        'title' => 'E2E API Ιδιωτική', 'city_id' => 1, 'visibility' => 'private', 'meeting_point_label' => 'Καφέ Μορόζινι',
        'meeting_lat' => 35.3392, 'meeting_lng' => 25.1332, 'starts_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400),
        'expected_duration_minutes' => 60, 'public_place_confirmed' => true,
    ], $as('org'))['json']['data'];
    check_same(404, http('GET', "$base/walks/{$private['slug']}", null, ['Accept' => 'text/html'])['status'], 'private walks have no page');
    check_same(404, http('GET', "$base/walks/no-such-walk-000000", null, ['Accept' => 'text/html'])['status']);
});

T::test('admin moderation shows a reported walk', function () use ($base, $as, &$w) {
    $r = http('POST', "$base/api/v1/reports", ['target_type' => 'event', 'target_id' => $w['event']['id'], 'reason' => 'unsafe_location'], $as('eva'));
    check_same(202, $r['status'], 'report filed');
    $adminEmail = (string) env('DEV_ADMIN_EMAIL', '');
    if ($adminEmail === '') {
        echo "      (admin part skipped: DEV_ADMIN_EMAIL not set)\n";
        return;
    }
    $jar = tempnam(sys_get_temp_dir(), 'jar');
    $form = http('GET', "$base/admin/login", null, [], null, $jar);
    preg_match('/name="_csrf" value="([^"]+)"/', $form['body'], $m);
    check_same(303, http('POST', "$base/admin/login", null, [], ['email' => $adminEmail, 'password' => (string) env('DEV_ADMIN_PASSWORD', ''), '_csrf' => $m[1]], $jar)['status']);
    $queue = http('GET', "$base/admin/moderation", null, [], null, $jar);
    check(str_contains($queue['body'], '/admin/moderation/event/' . $w['event']['id']), 'walk in the queue');
    $item = http('GET', "$base/admin/moderation/event/{$w['event']['id']}", null, [], null, $jar);
    check_same(200, $item['status']);
    check(str_contains($item['body'], 'Ομαδική βόλτα') && str_contains($item['body'], 'Πύλη Χανίων'), 'type label and preview');
    @unlink($jar);
    Database::execute("DELETE FROM user_reports WHERE target_type = 'event' AND target_id = :id", ['id' => $w['event']['id']]);
});

T::test('API group walks: repeat walk (+7 days) & waitlist auto-promotion', function () use ($base, $as, $who, $password) {
    $cid = make_user('wapiwait', 'public', $password);
    $tokC = http('POST', "$base/api/v1/auth/login", ['email' => user_email($cid), 'password' => $password])['json']['data']['tokens']['access_token'];
    $asC = ['Authorization' => 'Bearer ' . $tokC];

    $capEvent = http('POST', "$base/api/v1/walk-events", [
        'title' => 'E2E API Περιορισμένες Θέσεις',
        'city_id' => 1,
        'visibility' => 'public',
        'meeting_point_label' => 'Πλατεία',
        'meeting_lat' => 35.3378,
        'meeting_lng' => 25.1270,
        'starts_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400),
        'expected_duration_minutes' => 60,
        'max_participants' => 2,
        'public_place_confirmed' => true,
    ], $as('org'));
    check_same(201, $capEvent['status']);
    $eid = $capEvent['json']['data']['id'];

    // Non-waitlist join fails 409 EVENT_FULL once full, waitlist=true queues on waitlist
    check_same(200, http('POST', "$base/api/v1/walk-events/$eid/join-requests", ['safety_ack' => true], $as('eva'))['status']);
    check_same(409, http('POST', "$base/api/v1/walk-events/$eid/join-requests", ['safety_ack' => true], $asC)['status']);
    $wl = http('POST', "$base/api/v1/walk-events/$eid/join-requests", ['safety_ack' => true, 'waitlist' => true], $asC);
    check_same(202, $wl['status']);
    check_same('waitlist', $wl['json']['data']['my_participation']['status']);

    // Leaving frees the spot and automatically promotes the waitlisted walker to going
    check_same(200, http('DELETE', "$base/api/v1/walk-events/$eid/participation", null, $as('eva'))['status']);
    $promoted = http('GET', "$base/api/v1/walk-events/$eid", null, $asC);
    check_same('going', $promoted['json']['data']['my_participation']['status']);

    // Repeat creates a fresh walk +7 days later
    $rep = http('POST', "$base/api/v1/walk-events/$eid/repeat", [], $as('org'));
    check_same(201, $rep['status']);
    check($rep['json']['data']['id'] !== $eid, 'repeated walk gets new id');
    check_same('E2E API Περιορισμένες Θέσεις', $rep['json']['data']['title']);
    check_same(1, $rep['json']['data']['participant_count']);
});

cleanup_test_users();
Database::execute('DELETE FROM rate_limits');
