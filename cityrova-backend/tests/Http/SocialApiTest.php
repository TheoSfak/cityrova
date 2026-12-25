<?php

declare(strict_types=1);

/*
 * Phase 2 over HTTP against the running site: multipart upload + worker + signed media URLs,
 * posts/feeds/follows/reactions through /api/v1, public profile and club pages, the admin
 * moderation queue, and the emailed data export download.
 * The worker runs in the served copy (TEST_SERVER_ROOT) because uploads live in its storage/.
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

/** Runs the served copy's worker until the given queues are empty (also runs housekeeping). */
$serverWorker = static function (string $queues) use ($serverRoot): void {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($serverRoot . '/bin/worker.php') . ' --queue=' . escapeshellarg($queues) . ' --once 2>&1', $out, $code);
    check_same(0, $code, 'worker exit code: ' . implode("\n", $out));
};

/** multipart/form-data POST with one file. */
$upload = static function (string $url, string $token, string $bytes, string $filename, array $fields = []): array {
    $tmp = tempnam(sys_get_temp_dir(), 'crv');
    file_put_contents($tmp, $bytes);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer ' . $token],
        CURLOPT_POSTFIELDS => $fields + ['file' => new CURLFile($tmp, 'application/octet-stream', $filename)],
        CURLOPT_TIMEOUT => 20,
    ]);
    $body = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    @unlink($tmp);
    return ['status' => $status, 'json' => json_decode($body, true)];
};

/** Newest link in mail to $to (served copy's mail log) matching $pattern; group 1 is returned. */
$serverMailLink = static function (string $to, string $pattern) use ($serverRoot): string {
    $files = glob($serverRoot . '/storage/mail/*.eml') ?: [];
    rsort($files);
    foreach ($files as $file) {
        $raw = (string) file_get_contents($file);
        if (!str_contains($raw, 'To: <' . $to . '>')) {
            continue;
        }
        preg_match_all('/\r\n\r\n([A-Za-z0-9+\/=\r\n]+?)\r\n--/', $raw, $parts);
        foreach ($parts[1] as $b64) {
            if (preg_match($pattern, (string) base64_decode(str_replace("\r\n", '', $b64)), $m)) {
                return $m[1];
            }
        }
    }
    throw new RuntimeException("No mail matching {$pattern} for {$to}");
};

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();

$password = 'Walk-the-city-' . bin2hex(random_bytes(3));
$login = static function (int $userId) use ($base, $password): string {
    $r = http('POST', "$base/api/v1/auth/login", ['email' => user_email($userId), 'password' => $password]);
    check_same(200, $r['status'], 'login');
    return $r['json']['data']['tokens']['access_token'];
};
$s = [
    'ana' => make_user('apiana', 'public', $password),
    'bob' => make_user('apibob', 'public', $password),
    'kim' => make_user('apikim', 'private', $password),
];
$tok = ['ana' => $login($s['ana']), 'bob' => $login($s['bob']), 'kim' => $login($s['kim'])];
$auth = static fn (string $who): array => ['Authorization' => 'Bearer ' . $tok[$who]];

T::test('API media upload: 202 processing, worker strips EXIF, signed URL serves JPEG', function () use ($base, $upload, $serverWorker, $tok, $auth, &$s) {
    check_same(401, http('POST', "$base/api/v1/media")['status'], 'auth required');
    $bad = $upload("$base/api/v1/media", $tok['ana'], "<?php phpinfo();", 'photo.jpg');
    check_same(422, $bad['status'], 'PHP disguised as JPG rejected');

    $r = $upload("$base/api/v1/media", $tok['ana'], jpeg_with_exif(), 'IMG_0001.jpg', ['purpose' => 'post']);
    check_same(202, $r['status']);
    check_same('processing', $r['json']['data']['status']);
    $id = $r['json']['data']['id'];
    check_same(404, http('GET', "$base/api/v1/media/$id", null, $auth('bob'))['status'], 'only the owner can poll');

    $serverWorker('media');
    $ready = http('GET', "$base/api/v1/media/$id", null, $auth('ana'))['json']['data'];
    check_same('ready', $ready['status']);
    $img = http('GET', $ready['url'], null, ['Accept' => 'image/*']);
    check_same(200, $img['status']);
    check_same('image/jpeg', $img['headers']['content-type'] ?? null);
    check(!str_contains($img['body'], 'GPSLatitude-TEST') && !str_contains($img['body'], 'Exif'), 'served bytes have no EXIF');
    check(!in_array('FFE1', jpeg_markers($img['body']), true), 'no APP1 segment');
    check_same(200, http('GET', $ready['thumb_url'])['status']);
    check_same(404, http('GET', preg_replace('/s=[^&]+/', 's=AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA', $ready['url']))['status'], 'tampered signature');
    check_same(404, http('GET', str_replace('/full?', '/thumb?', $ready['url']))['status'], 'variant swap');
    $s['media'] = $id;
});

T::test('API posts, follows, feed, reactions, comments, profiles', function () use ($base, $auth, &$s) {
    $created = http('POST', "$base/api/v1/posts", ['text' => 'Βόλτα στο Κούλε', 'visibility' => 'public', 'media_ids' => [$s['media']]], $auth('ana'));
    check_same(201, $created['status']);
    $post = $created['json']['data'];
    check_same('photo', $post['type']);
    $s['post'] = $post['id'];
    $s['followersPost'] = http('POST', "$base/api/v1/posts", ['text' => 'Μόνο για ακόλουθους', 'visibility' => 'followers'], $auth('ana'))['json']['data']['id'];

    check_same(404, http('GET', "$base/api/v1/posts/{$s['followersPost']}", null, $auth('bob'))['status'], 'not yet a follower');
    $f = http('POST', "$base/api/v1/users/{$s['ana']}/follow", null, $auth('bob'));
    check_same('accepted', $f['json']['data']['status']);
    check_same(200, http('GET', "$base/api/v1/posts/{$s['followersPost']}", null, $auth('bob'))['status'], 'follower can read');

    $feed = http('GET', "$base/api/v1/feed?limit=1", null, $auth('bob'));
    check_same(200, $feed['status']);
    check_same(1, count($feed['json']['data']));
    check(is_string($feed['json']['meta']['next_cursor']), 'cursor returned');
    $page2 = http('GET', "$base/api/v1/feed?limit=1&cursor=" . urlencode($feed['json']['meta']['next_cursor']), null, $auth('bob'));
    check_same($s['post'], $page2['json']['data'][0]['id'], 'second page');

    $kimFollow = http('POST', "$base/api/v1/users/{$s['kim']}/follow", null, $auth('bob'));
    check_same('pending', $kimFollow['json']['data']['status'], 'private profile needs approval');
    $requests = http('GET', "$base/api/v1/me/follow-requests", null, $auth('kim'));
    check_same([$s['bob']], array_column($requests['json']['data'], 'id'));
    check_same(200, http('POST', "$base/api/v1/me/follow-requests/{$s['bob']}/accept", null, $auth('kim'))['status']);

    $react = http('PUT', "$base/api/v1/posts/{$s['post']}/reaction", ['type' => 'kudos'], $auth('bob'));
    check_same('kudos', $react['json']['data']['my_reaction']);
    check_same(422, http('PUT', "$base/api/v1/posts/{$s['post']}/reaction", ['type' => 'angry'], $auth('bob'))['status']);
    $comment = http('POST', "$base/api/v1/posts/{$s['post']}/comments", ['body' => 'Υπέροχη θέα!'], $auth('bob'));
    check_same(201, $comment['status']);
    $comments = http('GET', "$base/api/v1/posts/{$s['post']}/comments", null, $auth('ana'));
    check_same('Υπέροχη θέα!', $comments['json']['data'][0]['body']);
    check($comments['json']['data'][0]['can_delete'], 'post owner may delete');
    check_same(false, $comments['json']['data'][0]['can_edit'], 'but not edit');
    $cid = $comments['json']['data'][0]['id'];
    check_same(404, http('PATCH', "$base/api/v1/comments/$cid", ['body' => 'Άλλο'], $auth('ana'))['status'], 'only the author edits');
    $edit = http('PATCH', "$base/api/v1/comments/$cid", ['body' => 'Υπέροχη θέα, ξανά!'], $auth('bob'));
    check_same(200, $edit['status']);
    check_same('Υπέροχη θέα, ξανά!', $edit['json']['data']['body']);
    check($edit['json']['data']['edited_at'] !== null, 'marked edited');

    $notes = http('GET', "$base/api/v1/notifications", null, $auth('ana'));
    check(count($notes['json']['data']) >= 3, 'follower + reaction + comment notifications');
    check_same(0, http('POST', "$base/api/v1/notifications/read", [], $auth('ana'))['json']['data']['unread']);

    $profile = http('GET', "$base/api/v1/users/{$s['ana']}", null, $auth('bob'))['json']['data'];
    check_same(true, $profile['relationship']['following'] === 'accepted');
    check(!isset($profile['email']) && !isset($profile['date_of_birth']), 'no private fields on profiles');
    $byName = http('GET', "$base/api/v1/users/by-username/" . $profile['username'], null, $auth('bob'));
    check_same($s['ana'], $byName['json']['data']['id']);
    $search = http('GET', "$base/api/v1/users/search?q=" . urlencode('E2E Apiana'), null, $auth('bob'));
    check(in_array($s['ana'], array_column($search['json']['data'], 'id'), true), 'search finds by display name');
    $followers = http('GET', "$base/api/v1/users/{$s['ana']}/followers", null, $auth('bob'));
    check_same([$s['bob']], array_column($followers['json']['data'], 'id'));
    $s['anaUsername'] = $profile['username'];
});

T::test('API clubs and walk pings', function () use ($base, $auth, &$s) {
    $club = http('POST', "$base/api/v1/clubs", ['name' => 'E2E Λεμονάδα Walkers', 'city_id' => 1, 'description' => 'Βόλτες κάθε Κυριακή πρωί.'], $auth('ana'));
    check_same(201, $club['status']);
    $s['club'] = $club['json']['data'];
    check_same('active', http('POST', "$base/api/v1/clubs/{$s['club']['id']}/join", null, $auth('bob'))['json']['data']['status']);
    $members = http('GET', "$base/api/v1/clubs/{$s['club']['id']}/members", null, $auth('kim'));
    check_same(2, count($members['json']['data']), 'public club members are listed');
    check_same(201, http('POST', "$base/api/v1/posts", ['text' => 'Κυριακή 8:00 στην Πλατεία Ελευθερίας', 'club_id' => $s['club']['id'], 'post_type' => 'club_announcement'], $auth('ana'))['status']);
    check_same(1, count(http('GET', "$base/api/v1/clubs/{$s['club']['id']}/posts", null, $auth('kim'))['json']['data']), 'public club posts are public');

    // ana and bob become buddies; kim follows bob but bob does not follow kim.
    http('POST', "$base/api/v1/users/{$s['bob']}/follow", null, $auth('ana'));
    $ping = http('POST', "$base/api/v1/pings", ['message' => 'Βόλτα στον Μώλο σε μισή ώρα;', 'area_label' => 'Λιμάνι'], $auth('ana'));
    check_same(201, $ping['status']);
    $pingId = $ping['json']['data']['id'];
    check_same([$pingId], array_column(http('GET', "$base/api/v1/pings", null, $auth('bob'))['json']['data'], 'id'));
    check_same(404, http('GET', "$base/api/v1/pings/$pingId", null, $auth('kim'))['status'], 'non-buddy cannot see');
    check_same('in', http('PUT', "$base/api/v1/pings/$pingId/response", ['status' => 'in'], $auth('bob'))['json']['data']['my_response']);
    check_same(201, http('POST', "$base/api/v1/pings/$pingId/messages", ['body' => 'Έρχομαι!'], $auth('bob'))['status']);

    // The answer reaches ana's open app, she says she saw it, and bob's open app hears it.
    $pulse = static fn (string $who): array => http('GET', "$base/api/v1/pings/pulse", null, $auth($who))['json']['data'];
    $see = static fn (string $who, mixed $ids) => http('POST', "$base/api/v1/pings/$pingId/seen", ['user_ids' => $ids], $auth($who))['status'];
    $told = static fn (): int => (int) \Cityrova\Core\Database::fetchValue(
        "SELECT COUNT(*) FROM notifications WHERE user_id = :u AND event_type = 'ping_seen'", ['u' => $s['bob']]);
    $p = $pulse('ana');
    check_same([[$pingId, $s['bob'], 'in']], array_map(static fn ($a) => [$a['ping']['id'], $a['user']['id'], $a['status']], $p['answers']));
    check_same([[], 5000], [$p['seen'], $p['poll_after_ms']]);
    check_same([[], [], 5000], array_values($pulse('bob')), 'bob waits to hear');
    check_same([[], [], null], array_values($pulse('kim')), 'nobody waits for kim: the app stops asking');
    check_same(404, $see('kim', [$s['bob']]), 'not kim\'s ping');
    check_same(404, $see('bob', [$s['bob']]), 'bob cannot say it for ana');
    check_same([422, 422], [$see('ana', []), $see('ana', 'x')]);
    check_same([200, 200], [$see('ana', [$s['bob'], $s['kim']]), $see('ana', [$s['bob']])]);
    check_same(1, $told(), 'told once');
    check_same(0, (int) \Cityrova\Core\Database::fetchValue(
        "SELECT COUNT(*) FROM notifications WHERE user_id = :u AND event_type = 'ping_response' AND read_at IS NULL", ['u' => $s['ana']]), 'and the bell knows');
    $p = $pulse('bob');
    check_same([[$pingId, $s['ana']]], array_map(static fn ($a) => [$a['ping']['id'], $a['user']['id']], $p['seen']));
    check_same(null, $p['poll_after_ms'], 'bob has nothing left to wait for');
    check_same([[], 5000], [$pulse('ana')['answers'], $pulse('ana')['poll_after_ms']], 'someone else may still answer');
    check_same(true, http('GET', "$base/api/v1/pings/$pingId", null, $auth('bob'))['json']['data']['my_response_seen']);
    // A changed answer is a new one; the same answer again is not.
    http('PUT', "$base/api/v1/pings/$pingId/response", ['status' => 'in'], $auth('bob'));
    check_same([], $pulse('ana')['answers'], 'the same answer again');
    http('PUT', "$base/api/v1/pings/$pingId/response", ['status' => 'maybe'], $auth('bob'));
    check_same(['maybe'], array_column($pulse('ana')['answers'], 'status'));
    $chat = http('GET', "$base/api/v1/pings/$pingId/messages?after_id=0", null, $auth('ana'))['json'];
    check_same('Έρχομαι!', $chat['data'][0]['body']);
    check_same(true, $chat['meta']['chat_open'], 'the chat says it is open');
    check_same($chat['data'][0]['id'], $chat['meta']['last_id']);
    $mid = $chat['data'][0]['id'];
    check_same(404, http('DELETE', "$base/api/v1/pings/$pingId/messages/$mid", null, $auth('ana'))['status'], 'only the sender deletes');
    check_same(200, http('DELETE', "$base/api/v1/pings/$pingId/messages/$mid", null, $auth('bob'))['status']);
    $after = http('GET', "$base/api/v1/pings/$pingId/messages?after_id=$mid", null, $auth('ana'))['json'];
    check_same([$mid], $after['meta']['deleted_ids'], 'an open chat learns of the delete');
    check_same(200, http('DELETE', "$base/api/v1/pings/$pingId", null, $auth('ana'))['status']);
    check_same(false, http('GET', "$base/api/v1/pings/$pingId/messages", null, $auth('bob'))['json']['meta']['chat_open'], 'and closed after cancel');

    // An invite to bob alone: bob chats at once, kim never sees it, and kim (not a buddy) cannot be invited.
    $invite = http('POST', "$base/api/v1/pings", ['message' => 'Οι δυο μας στο λιμάνι;', 'invitee_user_id' => $s['bob']], $auth('ana'));
    check_same([201, $s['bob']], [$invite['status'], $invite['json']['data']['invitee']['id'] ?? null]);
    $inviteId = $invite['json']['data']['id'];
    check_same(true, http('GET', "$base/api/v1/pings/$inviteId", null, $auth('bob'))['json']['data']['can_chat'], 'the invitee can chat');
    check_same(201, http('POST', "$base/api/v1/pings/$inviteId/messages", ['body' => 'Ναι!'], $auth('bob'))['status'], 'without answering first');
    check_same(2000, http('GET', "$base/api/v1/pings/$inviteId/messages", null, $auth('ana'))['json']['meta']['poll_after_ms']);
    check_same(404, http('GET', "$base/api/v1/pings/$inviteId", null, $auth('kim'))['status'], 'nobody else sees it');
    check_same(422, http('POST', "$base/api/v1/pings", ['message' => 'Βόλτα;', 'invitee_user_id' => $s['kim']], $auth('ana'))['status'], 'buddies only');

    // Meeting up: ana shows bob where she is; kim, outside the invite, gets nothing.
    check_same(201, http('POST', "$base/api/v1/pings/$inviteId/meet", null, $auth('ana'))['status']);
    check_same(true, http('POST', "$base/api/v1/me/position", ['lat' => 35.3387, 'lng' => 25.1342, 'accuracy' => 8], $auth('ana'))['json']['data']['sharing']);
    $meet = http('GET', "$base/api/v1/pings/$inviteId/meet", null, $auth('bob'))['json']['data'];
    check_same([$s['ana'], 'live', 35.3387], [$meet['people'][0]['user']['id'] ?? null, $meet['people'][0]['state'] ?? null, $meet['people'][0]['position']['lat'] ?? null]);
    check(in_array(http('GET', "$base/api/v1/pings/$inviteId/meet", null, $auth('kim'))['status'], [403, 404], true), 'kim cannot see the meet-up');
    check_same(200, http('DELETE', "$base/api/v1/pings/$inviteId", null, $auth('ana'))['status']);
    check_same(false, http('POST', "$base/api/v1/me/position", ['lat' => 35.3387, 'lng' => 25.1342], $auth('ana'))['json']['data']['sharing'], 'cancelling the invite stops it');

    // Sharing with friends for a while: buddies only.
    check_same(422, http('PUT', "$base/api/v1/location-shares", ['viewer_ids' => [$s['kim']], 'minutes' => 60], $auth('ana'))['status'], 'buddies only');
    check_same(true, http('PUT', "$base/api/v1/location-shares", ['viewer_ids' => [$s['bob']], 'minutes' => 60], $auth('ana'))['json']['data']['sharing']);
    $shared = http('GET', "$base/api/v1/shared-locations", null, $auth('bob'));
    check_same([$s['ana'], 10000], [$shared['json']['data'][0]['user']['id'] ?? null, $shared['json']['meta']['poll_after_ms'] ?? null]);
    check_same([], http('GET', "$base/api/v1/shared-locations", null, $auth('kim'))['json']['data']);
    check_same(false, http('DELETE', "$base/api/v1/location-shares", null, $auth('ana'))['json']['data']['sharing'], 'stop all');
    Database::execute("DELETE FROM jobs WHERE job = 'ping.chat_push'");
});

T::test('public profile and club pages: SSR, Open Graph, Play referrer, privacy', function () use ($base, &$s) {
    $page = http('GET', "$base/@{$s['anaUsername']}", null, ['Accept' => 'text/html']);
    check_same(200, $page['status']);
    check(str_contains($page['body'], 'Βόλτα στο Κούλε'), 'public post shown');
    check(!str_contains($page['body'], 'Μόνο για ακόλουθους'), 'followers-only post hidden');
    check(str_contains($page['body'], 'property="og:title"'), 'Open Graph');
    check(str_contains($page['body'], 'referrer=user%3A' . $s['ana']), 'Play Store referrer');
    check(str_contains($page['headers']['content-security-policy'] ?? '', "default-src 'self'"), 'CSP');
    $kim = Database::fetchValue('SELECT username FROM user_profiles WHERE user_id = :u', ['u' => $s['kim']]);
    check_same(404, http('GET', "$base/@$kim", null, ['Accept' => 'text/html'])['status'], 'private profile has no page');
    check_same(404, http('GET', "$base/@nobody_here_123", null, ['Accept' => 'text/html'])['status']);

    $club = http('GET', "$base/clubs/{$s['club']['slug']}", null, ['Accept' => 'text/html']);
    check_same(200, $club['status']);
    check(str_contains($club['body'], 'Λεμονάδα Walkers') && str_contains($club['body'], 'Κυριακή 8:00'), 'club page with announcement');
    check(str_contains($club['body'], 'referrer=club%3A' . $s['club']['id']), 'club referrer');
});

T::test('report → admin moderation queue → content removed', function () use ($base, $auth, &$s) {
    $r = http('POST', "$base/api/v1/reports", ['target_type' => 'post', 'target_id' => $s['followersPost'], 'reason' => 'spam'], $auth('bob'));
    check_same(202, $r['status']);
    check_same(422, http('POST', "$base/api/v1/reports", ['target_type' => 'post', 'target_id' => $s['followersPost'], 'reason' => 'boring'], $auth('bob'))['status']);

    check_same(302, http('GET', "$base/admin/moderation", null, ['Accept' => 'text/html'])['status'], 'signed-out admin redirected');
    $adminEmail = (string) env('DEV_ADMIN_EMAIL', '');
    if ($adminEmail === '') {
        echo "      (admin part skipped: DEV_ADMIN_EMAIL not set)\n";
        return;
    }
    $jar = tempnam(sys_get_temp_dir(), 'crv');
    $form = http('GET', "$base/admin/login", null, [], null, $jar);
    preg_match('/name="_csrf" value="([^"]+)"/', $form['body'], $m);
    check_same(303, http('POST', "$base/admin/login", null, [], ['email' => $adminEmail, 'password' => (string) env('DEV_ADMIN_PASSWORD', ''), '_csrf' => $m[1]], $jar)['status']);
    $queue = http('GET', "$base/admin/moderation", null, [], null, $jar);
    check_same(200, $queue['status']);
    check(str_contains($queue['body'], '/admin/moderation/post/' . $s['followersPost']), 'reported post in queue');
    $item = http('GET', "$base/admin/moderation/post/{$s['followersPost']}", null, [], null, $jar);
    check(str_contains($item['body'], 'Μόνο για ακόλουθους'), 'content preview');
    preg_match('/name="_csrf" value="([^"]+)"/', $item['body'], $m);
    check_same(403, http('POST', "$base/admin/moderation/post/{$s['followersPost']}", null, [], ['action' => 'remove_content'], $jar)['status'], 'CSRF required');
    check_same(303, http('POST', "$base/admin/moderation/post/{$s['followersPost']}", null, [], ['action' => 'remove_content', 'note' => 'e2e', '_csrf' => $m[1]], $jar)['status']);
    check_same(404, http('GET', "$base/api/v1/posts/{$s['followersPost']}", null, $auth('bob'))['status'], 'removed post is gone');

    // A reported comment edited afterwards: the moderator sees it as reported and as it is now.
    $cid = http('POST', "$base/api/v1/posts/{$s['post']}/comments", ['body' => 'Αρχικό κείμενο αναφοράς'], $auth('bob'))['json']['data']['id'];
    check_same(202, http('POST', "$base/api/v1/reports", ['target_type' => 'comment', 'target_id' => $cid, 'reason' => 'harassment'], $auth('ana'))['status']);
    http('PATCH', "$base/api/v1/comments/$cid", ['body' => 'Αθώο κείμενο'], $auth('bob'));
    $item = http('GET', "$base/admin/moderation/comment/$cid", null, [], null, $jar);
    check(str_contains($item['body'], 'Αθώο κείμενο'), 'the text now');
    check(str_contains($item['body'], 'Αρχικό κείμενο αναφοράς'), 'the text as reported');
    check(str_contains($item['body'], 'Όπως ήταν τότε'), 'marked as changed');
    @unlink($jar);
});

T::test('data export: request, worker builds, emailed link downloads JSON once valid', function () use ($base, $auth, $serverWorker, $serverMailLink, &$s) {
    $r = http('POST', "$base/api/v1/account/export-request", null, $auth('ana'));
    check_same(202, $r['status']);
    check_same(429, http('POST', "$base/api/v1/account/export-request", null, $auth('ana'))['status'], 'one per day');
    $serverWorker('default,mail');
    $token = $serverMailLink(user_email($s['ana']), '#/account/export/([A-Za-z0-9_-]+)#');
    $file = http('GET', "$base/account/export/$token", null, ['Accept' => 'application/json']);
    check_same(200, $file['status']);
    check(str_contains($file['headers']['content-disposition'] ?? '', 'attachment'), 'download');
    check_same('no-store', $file['headers']['cache-control'] ?? null);
    $data = json_decode($file['body'], true);
    check_same('cityrova-export-v1', $data['format']);
    check_same(404, http('GET', "$base/account/export/{$token}x", null, ['Accept' => 'text/html'])['status'], 'bad token');

    // Expire it and let housekeeping delete the file from the server's storage.
    Database::execute('UPDATE data_exports SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 SECOND WHERE user_id = :u', ['u' => $s['ana']]);
    $serverWorker('default');
    check_same(404, http('GET', "$base/account/export/$token", null, ['Accept' => 'text/html'])['status'], 'expired link');
});

// Delete through the API so the server erases its own photo files, then remove the accounts.
if (isset($s['post'])) {
    http('DELETE', "$base/api/v1/posts/{$s['post']}", null, $auth('ana'));
}
cleanup_test_users();
Database::execute('DELETE FROM rate_limits');
Database::execute("DELETE FROM jobs WHERE queue = 'mail' AND payload_json LIKE '%e2e-%@cityrova.test%'");
