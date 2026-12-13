<?php

declare(strict_types=1);

/*
 * Deleting a club. The creator (still an admin of it) sees what goes, types the club's name and deletes it:
 * members, requests, posts with their comments and photos, challenges and the picture go for good; the
 * club's walks stay with their participants (members-only ones become private); the other members are
 * told, in their language. Another admin cannot delete it. The admin panel deletes any club with a
 * required reason that the creator and the members are told; it is audited and closes the club's reports.
 * Over HTTP: the creator's DELETE, and a stranger refused.
 */

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\Lang;
use Cityrova\Modules\Challenge\ChallengeService;
use Cityrova\Modules\Club\ClubService;
use Cityrova\Modules\Event\EventService;
use Cityrova\Modules\Media\MediaService;
use Cityrova\Modules\Post\PostService;

require_once dirname(__DIR__) . '/Support/fixtures.php';
require_once dirname(__DIR__) . '/Support/http.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: integration tests run only with APP_ENV=development)\n";
    return;
}

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();

/** A club made by $creator with $members joined, and something of everything in it. */
function cd_club(int $creator, array $members, string $visibility = 'public'): array
{
    $club = ClubService::create($creator, ['name' => 'E2E Διαγραφή ' . bin2hex(random_bytes(3)), 'city_id' => 1, 'visibility' => $visibility]);
    foreach ($members as $m) {
        ClubService::join($m, $club['id']);
        if ($visibility === 'private') {
            ClubService::approve($creator, $club['id'], $m);
        }
    }
    $tmp = tempnam(sys_get_temp_dir(), 'cdl');
    file_put_contents($tmp, jpeg_with_exif(80, 60));
    $media = MediaService::store($members[0], $tmp, 'post')['id'];
    @unlink($tmp);
    MediaService::process($media);
    $post = PostService::create($members[0], ['club_id' => $club['id'], 'text' => 'Καλημέρα club', 'media_ids' => [$media]])['id'];
    PostService::comment($creator, $post, ['body' => 'Καλημέρα!']);
    $walk = EventService::create($creator, [
        'title' => 'E2E Βόλτα του club', 'city_id' => 1, 'visibility' => 'club', 'club_id' => $club['id'],
        'meeting_point_label' => 'Λιοντάρια', 'meeting_lat' => 35.339, 'meeting_lng' => 25.1335,
        'starts_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 2 * 86400), 'expected_duration_minutes' => 60, 'public_place_confirmed' => true,
    ])['id'];
    EventService::join($members[0], $walk, ['safety_ack' => true]);
    $challenge = ChallengeService::create($creator, [
        'kind' => 'club', 'club_id' => $club['id'], 'title' => 'E2E 30 km του club', 'metric' => 'distance', 'goal_value' => 30000,
        'starts_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600), 'ends_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 7 * 86400),
    ])['id'];
    $storage = (string) Database::fetchValue('SELECT storage_key FROM media_files WHERE id = :m', ['m' => $media]);
    return ['id' => $club['id'], 'name' => $club['name'], 'post' => $post, 'walk' => $walk, 'challenge' => $challenge, 'media' => $media, 'storage' => $storage];
}

/** The newest notification of a type for a user, or null. */
function cd_notice(int $userId, string $type): ?array
{
    $n = Database::fetch(
        'SELECT * FROM notifications WHERE user_id = :u AND event_type = :t ORDER BY id DESC LIMIT 1',
        ['u' => $userId, 't' => $type]
    );
    return $n ? $n + ['payload' => json_decode((string) $n['payload_json'], true)] : null;
}

$creator = make_user('cdcreator');
$m1 = make_user('cdm1');
$m2 = make_user('cdm2');
$coadmin = make_user('cdcoadmin');
$stranger = make_user('cdstranger');
Database::execute("UPDATE users SET locale = 'en' WHERE id = :u", ['u' => $m2]);

T::test('club deletion: only the creator, and only after typing the name', function () use ($creator, $m1, $m2, $coadmin, $stranger) {
    $c = cd_club($creator, [$m1, $m2, $coadmin]);
    ClubService::setRole($creator, $c['id'], $coadmin, 'admin');
    check_same(true, ClubService::show($creator, $c['id'])['can_delete'], 'the creator may');
    check_same(false, ClubService::show($coadmin, $c['id'])['can_delete'], 'another admin may not');
    check_same(false, ClubService::show($m1, $c['id'])['can_delete']);
    foreach ([$coadmin, $m1, $stranger] as $who) {
        check_throws(fn () => ClubService::deletionPreview($who, $c['id']), HttpException::class, 'preview is the creator\'s');
        check_throws(fn () => ClubService::deleteByCreator($who, $c['id'], ['confirm_name' => $c['name']]), HttpException::class, 'delete is the creator\'s');
    }
    $p = ClubService::deletionPreview($creator, $c['id']);
    // Two posts: the member's, and the invitation the club walk posted in the club.
    check_same(['name' => $c['name'], 'members' => 4, 'notify' => 3, 'pending' => 0, 'posts' => 2, 'comments' => 1, 'photos' => 1, 'challenges' => 1, 'walks' => 1], $p);
    foreach ([[], ['confirm_name' => ''], ['confirm_name' => 'Άλλο όνομα'], ['confirm_name' => ['x']]] as $body) {
        check_throws(fn () => ClubService::deleteByCreator($creator, $c['id'], $body), ValidationException::class, 'wrong name refused');
    }
    check_same('active', ClubService::find($c['id'])['status'], 'nothing happened yet');
    // A creator who stepped down from admin can no longer delete it.
    ClubService::setRole($coadmin, $c['id'], $creator, 'member');
    check_throws(fn () => ClubService::deleteByCreator($creator, $c['id'], ['confirm_name' => $c['name']]), HttpException::class, 'no longer an admin');
});

T::test('club deletion by the creator: content goes, walks stay with their people, members are told', function () use ($creator, $m1, $m2) {
    $c = cd_club($creator, [$m1, $m2], 'private');
    $paths = MediaService::paths($c['storage']);
    check((bool) array_filter($paths, 'is_file'), 'the photo is on disk');
    // Case and spacing do not matter.
    $done = ClubService::deleteByCreator($creator, $c['id'], ['confirm_name' => '  ' . mb_strtoupper($c['name']) . ' ']);
    check_same(2, $done['notified']);
    check_same(null, ClubService::find($c['id']), 'the club row is gone');
    $left = static fn (string $sql): int => (int) Database::fetchValue($sql, ['c' => $c['id']]);
    check_same(0, $left('SELECT COUNT(*) FROM walking_club_members WHERE club_id = :c'));
    check_same(0, $left('SELECT COUNT(*) FROM posts WHERE club_id = :c'));
    check_same(0, (int) Database::fetchValue('SELECT COUNT(*) FROM comments WHERE post_id = :p', ['p' => $c['post']]));
    check_same(null, Database::fetch('SELECT id FROM challenges WHERE id = :id', ['id' => $c['challenge']]), 'the club challenge is gone');
    check_same(null, MediaService::find($c['media']), 'the photo row is gone');
    check(!array_filter($paths, 'is_file'), 'and its files');
    // The walk is kept, now private and without the club; the member who joined still sees it, the organizer too.
    $walk = EventService::find($c['walk']);
    check_same(['scheduled', 'private', null], [$walk['status'], $walk['visibility'], $walk['club_id']]);
    check_same($c['walk'], EventService::show($m1, $c['walk'])['id'], 'the participant keeps the walk');
    check_same($c['walk'], EventService::show($creator, $c['walk'])['id']);
    check_throws(fn () => EventService::show($m2, $c['walk']), HttpException::class, 'a member who had not joined no longer sees it');
    // Members told in their own language; the creator is not told about their own act.
    $n1 = cd_notice($m1, 'club_deleted');
    check($n1 !== null && $n1['payload'] === ['title' => $c['name']] && $n1['actor_user_id'] === null, 'm1 told');
    check(cd_notice($m2, 'club_deleted') !== null, 'm2 told');
    check_same(null, cd_notice($creator, 'club_deleted'), 'not the creator');
    check(in_array('club_deleted', \Cityrova\Modules\Notification\NotificationService::PUSH_TYPES, true), 'pushed');
    check_same('Το club «' . $c['name'] . '» διαγράφηκε από τον δημιουργό του.', Lang::using('el', fn () => __('push.club_deleted', ['title' => $c['name']])));
    check_same('The club “' . $c['name'] . '” was deleted by its creator.', Lang::using('en', fn () => __('push.club_deleted', ['title' => $c['name']])));
    $log = Database::fetch("SELECT * FROM audit_logs WHERE action = 'club.delete_own' AND target_type = 'club' AND target_id = :c", ['c' => $c['id']]);
    check($log !== null && (int) $log['actor_user_id'] === $creator, 'audited too');
    check_same($c['name'], json_decode((string) $log['metadata_json'], true)['name']);
    // A notification about the club that is gone opens nothing and errors nowhere.
    check_throws(fn () => ClubService::show($m1, $c['id']), HttpException::class);
});

T::test('club deletion by the admin panel: reason required, creator and members told, audited, reports closed', function () use ($creator, $m1, $m2, $stranger) {
    $admin = make_user('cdadmin');
    $c = cd_club($creator, [$m1, $m2]);
    // The creator has left (another admin runs it): they are still told.
    ClubService::setRole($creator, $c['id'], $m1, 'admin');
    ClubService::leave($creator, $c['id']);
    Database::insert(
        "INSERT INTO user_reports (reporter_user_id, target_type, target_id, target_user_id, reason, status, created_at)
         VALUES (:r, 'club', :c, :u, 'spam', 'open', UTC_TIMESTAMP())",
        ['r' => $stranger, 'c' => $c['id'], 'u' => $creator]
    );
    foreach (['', '   ', 'abc', str_repeat('x', ClubService::DELETE_REASON_MAX + 1)] as $bad) {
        check_throws(fn () => ClubService::deleteByAdmin($admin, $c['id'], $bad), ValidationException::class, 'reason required');
    }
    check(ClubService::find($c['id']) !== null, 'nothing happened yet');
    check_throws(fn () => ClubService::deleteByAdmin($admin, 999999999, 'Παραβίαση όρων'), HttpException::class);
    $reason = "Ανεπιθύμητες\n  διαφημίσεις";
    $done = ClubService::deleteByAdmin($admin, $c['id'], $reason, '127.0.0.1');
    check_same(3, $done['notified'], 'two members and the creator');
    check_same(null, ClubService::find($c['id']));
    foreach ([$creator, $m1, $m2] as $who) {
        $n = cd_notice($who, 'club_removed');
        check($n !== null && $n['payload'] === ['title' => $c['name'], 'reason' => 'Ανεπιθύμητες διαφημίσεις'], "user $who told with the reason");
    }
    check_same(
        'The club “' . $c['name'] . '” was deleted by the CITYROVA team. Reason: Ανεπιθύμητες διαφημίσεις',
        Lang::using('en', fn () => __('push.club_removed', ['title' => $c['name'], 'reason' => 'Ανεπιθύμητες διαφημίσεις']))
    );
    $log = Database::fetch("SELECT * FROM audit_logs WHERE action = 'club.delete' AND target_type = 'club' AND target_id = :c", ['c' => $c['id']]);
    check($log !== null && (int) $log['actor_user_id'] === $admin && $log['ip_address'] === '127.0.0.1', 'audited');
    $meta = json_decode((string) $log['metadata_json'], true);
    check_same(['Ανεπιθύμητες διαφημίσεις', 2, 2], [$meta['reason'], $meta['members'], $meta['posts']]);
    check_same('actioned', (string) Database::fetchValue("SELECT status FROM user_reports WHERE target_type = 'club' AND target_id = :c", ['c' => $c['id']]), 'report closed');
    // A club already removed by moderation can still be deleted.
    $d = cd_club($creator, [$m1]);
    Database::execute("UPDATE walking_clubs SET status = 'removed' WHERE id = :c", ['c' => $d['id']]);
    check_same(2, ClubService::deleteByAdmin($admin, $d['id'], 'Παραβίαση όρων χρήσης')['notified']);
});

T::test('club deletion over HTTP: the creator deletes, a stranger is refused', function () use ($creator, $m1, $stranger) {
    $base = rtrim((string) (getenv('TEST_BASE_URL') ?: config('app.url')), '/');
    $password = 'Cd-' . bin2hex(random_bytes(4));
    $tok = [];
    foreach (['creator' => $creator, 'stranger' => $stranger] as $k => $id) {
        Database::execute('UPDATE users SET password_hash = :h WHERE id = :u', ['h' => password_hash($password, PASSWORD_DEFAULT), 'u' => $id]);
        $r = http('POST', "$base/api/v1/auth/login", ['email' => user_email($id), 'password' => $password]);
        check_same(200, $r['status'], "login $k");
        $tok[$k] = ['Authorization' => 'Bearer ' . $r['json']['data']['tokens']['access_token']];
    }
    $c = cd_club($creator, [$m1]);
    check_same(403, http('GET', "$base/api/v1/clubs/{$c['id']}/deletion", null, $tok['stranger'])['status']);
    check_same(403, http('DELETE', "$base/api/v1/clubs/{$c['id']}", ['confirm_name' => $c['name']], $tok['stranger'])['status']);
    $p = http('GET', "$base/api/v1/clubs/{$c['id']}/deletion", null, $tok['creator']);
    check_same([200, 1], [$p['status'], $p['json']['data']['notify']]);
    $wrong = http('DELETE', "$base/api/v1/clubs/{$c['id']}", ['confirm_name' => 'λάθος'], $tok['creator']);
    check_same(422, $wrong['status']);
    check(isset($wrong['json']['error']['fields']['confirm_name']) || str_contains($wrong['body'], 'confirm_name'), 'the field is named');
    $ok = http('DELETE', "$base/api/v1/clubs/{$c['id']}", ['confirm_name' => $c['name']], $tok['creator']);
    check_same([200, true, 1], [$ok['status'], $ok['json']['data']['deleted'], $ok['json']['data']['notified']]);
    check_same(404, http('GET', "$base/api/v1/clubs/{$c['id']}", null, $tok['creator'])['status']);
});

Database::execute("DELETE FROM audit_logs WHERE action IN ('club.delete', 'club.delete_own') AND metadata_json LIKE '%E2E Διαγραφή%'");
Database::execute("DELETE FROM walk_events WHERE title = 'E2E Βόλτα του club'");
cleanup_test_users();
Database::execute('DELETE FROM rate_limits');
