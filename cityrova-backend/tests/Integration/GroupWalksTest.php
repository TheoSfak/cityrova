<?php

declare(strict_types=1);

/*
 * Phase 3 (Group Walks & MVP Event Chat) against the development database, calling the services
 * directly. Covers creation rules, the visibility rule, safety notice, join/approval/invitations/
 * capacity, updates and cancellation, lists, the event chat (smart polling, unread, read-only
 * after 48 h), chat push throttling, notification push and the FCM v1 transport, the after-party
 * album, reminders/completion/«Thank the Organizer», reports, export and account deletion.
 * Times are moved by editing rows, so nothing waits on the clock.
 */

use Cityrova\Core\Config;
use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Modules\Account\AccountDeletionService;
use Cityrova\Modules\Club\ClubService;
use Cityrova\Modules\Event\EventAlbumService;
use Cityrova\Modules\Event\EventChatService;
use Cityrova\Modules\Event\EventService;
use Cityrova\Modules\Export\ExportService;
use Cityrova\Modules\Media\MediaService;
use Cityrova\Modules\Moderation\ReportService;
use Cityrova\Modules\Notification\NotificationService;
use Cityrova\Modules\Post\PostService;
use Cityrova\Modules\Push\PushService;
use Cityrova\Modules\Social\GraphService;

require_once dirname(__DIR__) . '/Support/fixtures.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: integration tests run only with APP_ENV=development)\n";
    return;
}

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();
$jobsBefore = (int) Database::fetchValue('SELECT COALESCE(MAX(id), 0) FROM jobs');
$pushLog = CITYROVA_ROOT . '/storage/push/push.log';
$pushLogBefore = is_file($pushLog) ? (string) file_get_contents($pushLog) : null;
Config::set('push.driver', 'log');

function gw_input(array $over = []): array
{
    return array_merge([
        'title' => 'E2E Βόλτα στο Λιμάνι',
        'description' => 'Χαλαρή βόλτα μέχρι τον Κούλε.',
        'city_id' => 1,
        'visibility' => 'public',
        'meeting_point_label' => 'Λιοντάρια, Πλατεία Ελευθερίου Βενιζέλου',
        'meeting_lat' => 35.339,
        'meeting_lng' => 25.1335,
        'starts_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 2 * 86400),
        'expected_duration_minutes' => 90,
        'expected_distance_meters' => 6200,
        'pace' => 'moderate',
        'public_place_confirmed' => true,
    ], $over);
}

/** Moves a walk so that it starts $startsIn seconds from now (negative = in the past). */
function gw_shift(int $eventId, int $startsIn): void
{
    $minutes = (int) EventService::find($eventId)['expected_duration_minutes'];
    $start = time() + $startsIn;
    $end = $start + $minutes * 60;
    Database::execute(
        'UPDATE walk_events SET starts_at = :s, ends_at = :e, chat_closes_at = :c WHERE id = :id',
        ['s' => gmdate('Y-m-d H:i:s', $start), 'e' => gmdate('Y-m-d H:i:s', $end), 'c' => gmdate('Y-m-d H:i:s', $end + 48 * 3600), 'id' => $eventId]
    );
}

function gw_notes(int $userId, string $type): int
{
    return (int) Database::fetchValue('SELECT COUNT(*) FROM notifications WHERE user_id = :u AND event_type = :t', ['u' => $userId, 't' => $type]);
}

function gw_photo(int $owner): int
{
    $tmp = tempnam(sys_get_temp_dir(), 'crv');
    file_put_contents($tmp, jpeg_with_exif(80, 60));
    $media = MediaService::store($owner, $tmp, 'event');
    @unlink($tmp);
    MediaService::process($media['id']);
    return $media['id'];
}

function gw_sees(int $viewer, int $eventId): bool
{
    try {
        EventService::requireVisible($viewer, $eventId);
        return true;
    } catch (HttpException) {
        return false;
    }
}

function gw_buddies(int $a, int $b): void
{
    GraphService::follow($a, $b);
    GraphService::follow($b, $a);
}

function gw_device(int $userId): string
{
    $token = 'e2e-token-' . $userId . '-' . bin2hex(random_bytes(12));
    NotificationService::registerDevice($userId, ['token' => $token, 'platform' => 'android']);
    return $token;
}

/** Push log entries written after $offset bytes. */
function gw_push_lines(string $path, int $offset): array
{
    if (!is_file($path)) {
        return [];
    }
    $tail = substr((string) file_get_contents($path), $offset);
    return array_values(array_map(static fn ($l) => json_decode($l, true), array_filter(explode("\n", $tail))));
}

T::test('walk events: create checks meeting point, time and club; adds a walk invitation post', function () {
    $org = make_user('gworg');
    $missing = gw_input();
    unset($missing['public_place_confirmed']);
    $e = check_throws(fn () => EventService::create($org, $missing), ValidationException::class);
    check(isset($e->fields['public_place_confirmed']), 'public place must be confirmed');
    $e = check_throws(fn () => EventService::create($org, gw_input(['starts_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 300)])), ValidationException::class);
    check(isset($e->fields['starts_at']), 'too soon');
    $e = check_throws(fn () => EventService::create($org, gw_input(['starts_at' => '2030-05-10T08:00:00'])), ValidationException::class);
    check(isset($e->fields['starts_at']), 'time zone required');
    $e = check_throws(fn () => EventService::create($org, gw_input(['meeting_lat' => null])), ValidationException::class);
    check(isset($e->fields['meeting_lat']), 'coordinates required');
    $e = check_throws(fn () => EventService::create($org, gw_input(['visibility' => 'club'])), ValidationException::class);
    check(isset($e->fields['club_id']), 'club walk needs a club');
    $e = check_throws(fn () => EventService::create($org, gw_input(['max_participants' => 1])), ValidationException::class);
    check(isset($e->fields['max_participants']), 'at least two people');

    $ev = EventService::create($org, gw_input(['starts_at' => gmdate('Y-m-d\TH:i:sP', time() + 86400)]));
    check((bool) preg_match('/^e2e-volta-sto-limani-[0-9a-f]{6}$/', $ev['slug']), 'readable, unguessable slug: ' . $ev['slug']);
    check_same('upcoming', $ev['phase']);
    check_same(1, $ev['participant_count']);
    check_same('organizer', $ev['my_participation']['role']);
    check_same(35.339, $ev['meeting_point']['lat'], 'organizer sees coordinates');
    check_same(true, $ev['chat']['open']);
    check_same(true, $ev['can']['edit']);
    check(str_ends_with($ev['web_url'], '/walks/' . $ev['slug']), 'web url');

    $post = Database::fetch('SELECT * FROM posts WHERE walk_event_id = :e', ['e' => $ev['id']]);
    check_same('walk_invitation', $post['post_type']);
    check_same('public', $post['visibility']);
    check_same($ev['id'], PostService::show($org, (int) $post['id'])['walk_event']['id'], 'post links the walk');

    $private = EventService::create($org, gw_input(['visibility' => 'private']));
    check_same(null, Database::fetchValue('SELECT id FROM posts WHERE walk_event_id = :e', ['e' => $private['id']]), 'no feed post for invite-only walks');
});

T::test('walk events: visibility rule, blocks, coordinates only for people going', function () {
    $org = make_user('gvorg');
    $buddy = make_user('gvbud');
    $stranger = make_user('gvstr');
    $member = make_user('gvmem');
    gw_buddies($org, $buddy);
    $club = ClubService::create($org, ['name' => 'E2E Club Walks ' . bin2hex(random_bytes(2)), 'city_id' => 1]);
    ClubService::join($member, $club['id']);

    $pub = EventService::create($org, gw_input());
    $bud = EventService::create($org, gw_input(['visibility' => 'buddies']));
    $priv = EventService::create($org, gw_input(['visibility' => 'private']));
    $clubWalk = EventService::create($org, gw_input(['visibility' => 'club', 'club_id' => $club['id']]));

    check(gw_sees($stranger, $pub['id']) && gw_sees(0, $pub['id']), 'public: everyone');
    check(gw_sees($buddy, $bud['id']) && !gw_sees($stranger, $bud['id']) && !gw_sees(0, $bud['id']), 'buddies only');
    check(!gw_sees($buddy, $priv['id']), 'private: not without an invitation');
    check_same(1, EventService::invite($org, $priv['id'], [$buddy])['invited']);
    check(gw_sees($buddy, $priv['id']), 'private: invited');
    check(gw_sees($member, $clubWalk['id']) && !gw_sees($stranger, $clubWalk['id']), 'club members only');

    $seen = EventService::show($stranger, $pub['id']);
    check_same('Λιοντάρια, Πλατεία Ελευθερίου Βενιζέλου', $seen['meeting_point']['label']);
    check_same(null, $seen['meeting_point']['lat'], 'no coordinates before joining');
    check(is_string($seen['safety_notice']), 'safety notice for strangers');
    check_same(null, $seen['chat']);
    check_same(null, EventService::show($buddy, $pub['id'])['safety_notice'], 'no notice between buddies');

    GraphService::block($org, $stranger);
    check(!gw_sees($stranger, $pub['id']), 'blocked users do not see the walk');
    GraphService::unblock($org, $stranger);
});

T::test('walk events: safety acknowledgement, join, approval, invitations, capacity, leave', function () {
    $org = make_user('gjorg');
    $a = make_user('gja');
    $b = make_user('gjb');
    $c = make_user('gjc');
    $d = make_user('gjd');
    gw_buddies($org, $b);
    $ev = EventService::create($org, gw_input(['max_participants' => 3]));

    $e = check_throws(fn () => EventService::join($a, $ev['id']), ValidationException::class);
    check(isset($e->fields['safety_ack']), 'strangers acknowledge the safety notice');
    $joined = EventService::join($a, $ev['id'], ['safety_ack' => true]);
    check_same('going', $joined['my_participation']['status']);
    check_same(35.339, $joined['meeting_point']['lat'], 'coordinates once going');
    check_same(1, gw_notes($org, 'event_joined'));
    check_same(3, EventService::join($b, $ev['id'])['participant_count'], 'buddies join without the notice');
    $full = check_throws(fn () => EventService::join($c, $ev['id'], ['safety_ack' => true]), HttpException::class);
    check_same('EVENT_FULL', $full->errorCode);

    EventService::leave($b, $ev['id']);
    check_same(2, (int) EventService::find($ev['id'])['participant_count']);
    check_same('going', EventService::join($c, $ev['id'], ['safety_ack' => true])['my_participation']['status']);
    check_same('ORGANIZER_CANNOT_LEAVE', check_throws(fn () => EventService::leave($org, $ev['id']), HttpException::class)->errorCode);
    EventService::removeParticipant($org, $ev['id'], $c);
    check_same(403, check_throws(fn () => EventService::join($c, $ev['id'], ['safety_ack' => true]), HttpException::class)->status, 'removed people cannot rejoin');

    $ev2 = EventService::create($org, gw_input(['requires_approval' => true]));
    check_same('pending', EventService::join($a, $ev2['id'], ['safety_ack' => true])['my_participation']['status']);
    check_same(1, gw_notes($org, 'event_join_request'));
    [$pending] = EventService::participants($org, $ev2['id'], 'pending', null, null);
    check_same([$a], array_map(static fn ($p) => $p['user']['id'], $pending));
    check_throws(fn () => EventService::participants($a, $ev2['id'], 'pending', null, null), HttpException::class, 'organizer only');
    EventService::decide($org, $ev2['id'], $a, 'approve');
    check_same('going', EventService::participant($ev2['id'], $a)['status']);
    check_same(1, gw_notes($a, 'event_approved'));

    EventService::join($d, $ev2['id'], ['safety_ack' => true]);
    EventService::decide($org, $ev2['id'], $d, 'decline');
    check_throws(fn () => EventService::join($d, $ev2['id'], ['safety_ack' => true]), HttpException::class, 'declined');

    $inv = EventService::invite($org, $ev2['id'], [$b, $c]);
    check_same(1, $inv['invited']);
    check_same([$c], $inv['skipped'], 'only people connected to the organizer');
    check_same(1, gw_notes($b, 'event_invite'));
    check_same('going', EventService::join($b, $ev2['id'])['my_participation']['status'], 'an invitation counts as approval');

    [$going] = EventService::participants($a, $ev2['id'], 'going', null, null);
    check_same([$org, $a, $b], array_map(static fn ($p) => $p['user']['id'], $going), 'roster, organizer first');
    check_throws(fn () => EventService::participants($d, $ev2['id'], 'going', null, null), HttpException::class, 'roster for people going');
});

T::test('walk events: updates notify people going, approval switch admits requests, cancel closes chat', function () {
    $org = make_user('guorg');
    $a = make_user('gua');
    $b = make_user('gub');
    $ev = EventService::create($org, gw_input(['requires_approval' => true, 'max_participants' => 3]));
    EventService::join($a, $ev['id'], ['safety_ack' => true]);
    EventService::decide($org, $ev['id'], $a, 'approve');
    EventService::join($b, $ev['id'], ['safety_ack' => true]);
    Database::execute('UPDATE walk_events SET reminder_sent_at = UTC_TIMESTAMP() WHERE id = :id', ['id' => $ev['id']]);

    EventService::update($org, $ev['id'], ['starts_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 3 * 86400)]);
    check_same(1, gw_notes($a, 'event_updated'));
    check_same(0, gw_notes($b, 'event_updated'), 'pending requests are not told');
    check_same(null, EventService::find($ev['id'])['reminder_sent_at'], 'a new time gets a new reminder');
    EventService::update($org, $ev['id'], ['title' => 'E2E Νέος τίτλος']);
    check_same(1, gw_notes($a, 'event_updated'), 'a title change is not worth a push');
    check(isset(check_throws(fn () => EventService::update($org, $ev['id'], ['max_participants' => 1]), ValidationException::class)->fields['max_participants']), 'not below people going');
    check_same(403, check_throws(fn () => EventService::update($a, $ev['id'], ['title' => 'Χακ']), HttpException::class)->status);

    EventService::update($org, $ev['id'], ['requires_approval' => false]);
    check_same('going', EventService::participant($ev['id'], $b)['status'], 'waiting requests admitted');
    check_same(1, gw_notes($b, 'event_approved'));

    EventService::cancel($org, $ev['id']);
    $row = EventService::find($ev['id']);
    check_same('cancelled', $row['status']);
    check(EventService::ts($row['chat_closes_at']) <= time(), 'chat closes at once');
    check_same(1, gw_notes($a, 'event_cancelled'));
    check_same(1, gw_notes($b, 'event_cancelled'));
    check_same('CHAT_CLOSED', check_throws(fn () => EventChatService::post($a, $ev['id'], ['body' => 'Γιατί;']), HttpException::class)->errorCode);
    check_same('EVENT_CLOSED', check_throws(fn () => EventService::join(make_user('gulate'), $ev['id'], ['safety_ack' => true]), HttpException::class)->errorCode);
    check_same('cancelled', EventService::show($a, $ev['id'])['phase']);
});

T::test('walk events: upcoming list order and cursor, mine and past', function () {
    $org = make_user('glorg');
    $viewer = make_user('glv');
    $ids = [];
    foreach ([3, 1, 2] as $days) {
        $ids[$days] = EventService::create($org, gw_input(['title' => "E2E Σειρά {$days}", 'starts_at' => gmdate('Y-m-d\TH:i:s\Z', time() + $days * 86400 + 3600)]))['id'];
    }
    $seen = [];
    $cursor = null;
    $pages = 0;
    do {
        [$items, $cursor] = EventService::list($viewer, ['limit' => 2, 'cursor' => $cursor, 'city_id' => 1]);
        check(count($items) <= 2, 'page size');
        foreach ($items as $item) {
            $seen[] = $item['id'];
        }
        $pages++;
    } while ($cursor !== null && $pages < 50);
    $mine = array_values(array_filter($seen, static fn ($id) => in_array($id, $ids, true)));
    check_same([$ids[1], $ids[2], $ids[3]], $mine, 'soonest first across pages');
    check_same(count($seen), count(array_unique($seen)), 'no duplicates across pages');

    EventService::join($viewer, $ids[1], ['safety_ack' => true]);
    EventService::join($viewer, $ids[2], ['safety_ack' => true]);
    gw_shift($ids[1], -86400 * 4);
    [$active] = EventService::list($viewer, ['scope' => 'mine']);
    check_same([$ids[2]], array_column($active, 'id'), 'mine: upcoming or open chat');
    [$past] = EventService::list($viewer, ['scope' => 'past']);
    check_same([$ids[1]], array_column($past, 'id'), 'past walks');
    check_same([[], null], EventService::list(0, ['scope' => 'mine']), 'anonymous has no "mine"');
});

T::test('walk events: upcoming filters by time window, pace, distance and near; clubs sort by members', function () {
    $org = make_user('gforg');
    $viewer = make_user('gfv');
    // Far in the future and far from anything else, so other walks in the database stay out.
    $day = time() + 80 * 86400;
    $at = static fn (int $h) => gmdate('Y-m-d\TH:i:s\Z', $day + $h * 3600);
    $here = ['meeting_lat' => 35.512, 'meeting_lng' => 24.018]; // Chania
    $a = EventService::create($org, gw_input($here + ['starts_at' => $at(1), 'pace' => 'relaxed', 'expected_distance_meters' => 3000]))['id'];
    $b = EventService::create($org, gw_input($here + ['starts_at' => $at(5), 'pace' => 'brisk', 'expected_distance_meters' => 8000]))['id'];
    $c = EventService::create($org, gw_input(['meeting_lat' => 35.339, 'meeting_lng' => 25.1335, 'starts_at' => $at(30), 'pace' => 'brisk', 'expected_distance_meters' => 14000]))['id'];
    $ours = static fn (array $q) => array_values(array_intersect(
        array_column(EventService::list($viewer, $q + ['limit' => 50, 'from' => $at(0), 'to' => $at(48)])[0], 'id'), [$a, $b, $c]));

    check_same([$a, $b, $c], $ours([]), 'the window holds all three, soonest first');
    check_same([$a, $b], $ours(['to' => $at(24)]), 'to: the first day only');
    check_same([$c], $ours(['from' => $at(24)]), 'from: the second day only');
    check_same([$b, $c], $ours(['pace' => 'brisk']), 'pace');
    check_same([$a], $ours(['distance' => 'short']), 'short: under 5 km');
    check_same([$b], $ours(['distance' => 'medium']), 'medium: 5 to 10 km');
    check_same([$c], $ours(['distance' => 'long']), 'long: over 10 km');
    check_same([$a, $b], $ours(['near' => '35.52,24.03']), 'near: within 5 km of Chania');
    check_same([$c], $ours(['near' => '35.34,25.13']), 'near: Heraklion');
    check_same([$a, $b, $c], $ours(['pace' => 'fast', 'distance' => 'huge', 'near' => 'x,y', 'from' => 'soon']), 'bad values are ignored');

    $name = 'E2E Sort ' . bin2hex(random_bytes(2));
    $ids = [];
    foreach ([2, 5, 3] as $n) {
        $club = ClubService::create($org, ['name' => "{$name} {$n}", 'city_id' => 1]);
        Database::execute('UPDATE walking_clubs SET member_count = :n WHERE id = :id', ['n' => 1000 + $n, 'id' => $club['id']]);
        $ids[$n] = $club['id'];
    }
    $seen = [];
    $cursor = null;
    do {
        [$page, $cursor] = ClubService::list($viewer, ['q' => $name, 'sort' => 'popular', 'limit' => 2, 'cursor' => $cursor]);
        array_push($seen, ...array_column($page, 'id'));
    } while ($cursor !== null && count($seen) < 10);
    check_same([$ids[5], $ids[3], $ids[2]], $seen, 'popular: most members first, across pages');
    check_same([$ids[3], $ids[5], $ids[2]], array_column(ClubService::list($viewer, ['q' => $name])[0], 'id'), 'default: newest first');
});

T::test('event chat: participants only, smart polling, unread counts, delete, read-only after 48 h', function () {
    $org = make_user('gcorg');
    $a = make_user('gca');
    $outsider = make_user('gcout');
    $ev = EventService::create($org, gw_input());
    EventService::join($a, $ev['id'], ['safety_ack' => true]);

    check_same(403, check_throws(fn () => EventChatService::messages($outsider, $ev['id'], []), HttpException::class)->status);
    check_throws(fn () => EventChatService::post($outsider, $ev['id'], ['body' => 'Γεια']), HttpException::class);
    $m1 = EventChatService::post($a, $ev['id'], ['body' => 'Καλημέρα!']);
    $m2 = EventChatService::post($org, $ev['id'], ['body' => 'Φέρτε νερό.', 'media_id' => gw_photo($org)]);
    check_same('ready', $m2['media']['status']);
    check(isset(check_throws(fn () => EventChatService::post($a, $ev['id'], ['body' => '  ']), ValidationException::class)->fields['body']), 'empty');

    [$items, $meta] = EventChatService::messages($a, $ev['id'], []);
    check_same([$m1['id'], $m2['id']], array_column($items, 'id'), 'oldest first');
    check_same(5000, $meta['poll_after_ms'], 'poll every 5 s while open');
    check_same(true, $meta['chat_open']);
    [$new] = EventChatService::messages($a, $ev['id'], ['after_id' => $m1['id']]);
    check_same([$m2['id']], array_column($new, 'id'), 'after_id returns only newer');
    [$none, $meta2] = EventChatService::messages($a, $ev['id'], ['after_id' => $m2['id']]);
    check_same([], $none);
    check_same($m2['id'], $meta2['last_id'], 'empty poll keeps the cursor');
    check_same(0, EventService::show($a, $ev['id'])['chat']['unread_count']);
    $m3 = EventChatService::post($org, $ev['id'], ['body' => 'Ξεκινάμε στις 8.']);
    check_same(1, EventService::show($a, $ev['id'])['chat']['unread_count']);
    [$older, $metaOlder] = EventChatService::messages($a, $ev['id'], ['before_id' => $m3['id'], 'limit' => 1]);
    check_same([$m2['id']], array_column($older, 'id'), 'history page');
    check_same(true, $metaOlder['has_more_before']);

    check_same(403, check_throws(fn () => EventChatService::delete($a, $ev['id'], $m3['id']), HttpException::class)->status, 'only sender or organizer');
    $photoId = (int) Database::fetchValue('SELECT media_id FROM walk_event_messages WHERE id = :id', ['id' => $m2['id']]);
    EventChatService::delete($org, $ev['id'], $m2['id']);
    EventChatService::delete($org, $ev['id'], $m1['id']);
    [$after] = EventChatService::messages($a, $ev['id'], []);
    $tomb = $after[0];
    check_same(true, $tomb['deleted']);
    check_same(null, $tomb['body']);
    check_same(null, MediaService::find($photoId), 'deleted message photo purged');

    gw_shift($ev['id'], -86400 * 3);
    check_same('CHAT_CLOSED', check_throws(fn () => EventChatService::post($a, $ev['id'], ['body' => 'Ευχαριστώ!']), HttpException::class)->errorCode);
    [$read, $closed] = EventChatService::messages($a, $ev['id'], []);
    check_same(3, count($read), 'still readable');
    check_same(false, $closed['chat_open']);
    check_same(null, $closed['poll_after_ms'], 'stop polling');
});

T::test('event chat push: members off the chat screen only, bursts coalesced, no message text', function () use ($pushLog) {
    $org = make_user('gporg');
    $a = make_user('gpa');
    $b = make_user('gpb');
    $ev = EventService::create($org, gw_input());
    EventService::join($a, $ev['id'], ['safety_ack' => true]);
    EventService::join($b, $ev['id'], ['safety_ack' => true]);
    gw_device($org);
    gw_device($a);
    $tokenB = gw_device($b);

    EventChatService::messages($a, $ev['id'], []); // a has the chat open
    $m1 = EventChatService::post($org, $ev['id'], ['body' => 'Μυστικό σημείο 35.3390']);
    $m2 = EventChatService::post($org, $ev['id'], ['body' => 'Δεύτερο']);
    check((bool) Database::fetchValue("SELECT 1 FROM jobs WHERE job = 'event.chat_push' AND queue = 'push' AND payload_json LIKE :p", ['p' => '%"message_id":' . $m2['id'] . '%']), 'push job queued');

    $offset = is_file($pushLog) ? filesize($pushLog) : 0;
    EventChatService::deliverPush($ev['id'], $m1['id']);
    clearstatcache();
    check_same([], gw_push_lines($pushLog, $offset), 'older message in a burst does not push');
    EventChatService::deliverPush($ev['id'], $m2['id']);
    $lines = gw_push_lines($pushLog, $offset);
    check_same([$b], array_column($lines, 'user_id'), 'only b (a is polling, org sent it)');
    $entry = $lines[0];
    check(!str_contains(json_encode($entry, JSON_UNESCAPED_UNICODE), 'Μυστικό') && !str_contains(json_encode($entry), '35.339'), 'no message text or coordinates');
    check(str_contains($entry['notification']['body'], 'E2E Βόλτα στο Λιμάνι'), 'names the walk');
    check_same('event_message', $entry['data']['type']);
    check_same('event-' . $ev['id'] . '-chat', $entry['android']['collapse_key']);
    check(!str_contains(json_encode($entry), $tokenB), 'token masked in the log');
});

T::test('push: notifications are pushed once, with actor and walk title only', function () use ($pushLog) {
    $org = make_user('gnorg');
    $a = make_user('gna');
    gw_device($org);
    $ev = EventService::create($org, gw_input());
    EventService::join($a, $ev['id'], ['safety_ack' => true]);
    $id = (int) Database::fetchValue("SELECT id FROM notifications WHERE user_id = :u AND event_type = 'event_joined'", ['u' => $org]);
    check((bool) Database::fetchValue("SELECT 1 FROM jobs WHERE job = 'push.notifications' AND payload_json LIKE :p", ['p' => '%' . $id . '%']), 'push job queued');

    clearstatcache();
    $offset = is_file($pushLog) ? filesize($pushLog) : 0;
    NotificationService::deliverPush([$id]);
    $lines = gw_push_lines($pushLog, $offset);
    check_same(1, count($lines));
    check_same('E2E Gna έρχεται στη βόλτα «E2E Βόλτα στο Λιμάνι».', $lines[0]['notification']['body']);
    check_same((string) $ev['id'], $lines[0]['data']['event_id']);
    check_same((string) $a, $lines[0]['data']['actor_id'], 'the push says who it is about');
    check(!isset($lines[0]['data']['meeting_lat']) && !str_contains(json_encode($lines[0]), '35.339'), 'no coordinates');
    check(Database::fetchValue('SELECT pushed_at FROM notifications WHERE id = :id', ['id' => $id]) !== null, 'marked pushed');
    clearstatcache();
    $offset = filesize($pushLog);
    NotificationService::deliverPush([$id]);
    check_same([], gw_push_lines($pushLog, $offset), 'never twice');
});

T::test('push (fcm): service-account OAuth token, v1 send, dead tokens removed', function () {
    $conf = null;
    foreach ([getenv('OPENSSL_CONF') ?: '', 'C:/xampp/php/extras/openssl/openssl.cnf', 'C:/xampp/apache/conf/openssl.cnf'] as $candidate) {
        if ($candidate !== '' && is_file($candidate)) {
            $conf = $candidate;
            break;
        }
    }
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + ($conf ? ['config' => $conf] : []));
    check($key !== false, 'RSA key for the test service account');
    openssl_pkey_export($key, $pem, null, $conf ? ['config' => $conf] : []);
    $public = openssl_pkey_get_details($key)['key'];
    $credentials = tempnam(sys_get_temp_dir(), 'fcm');
    file_put_contents($credentials, json_encode(['client_email' => 'push@cityrova-test.iam.gserviceaccount.com', 'private_key' => $pem]));
    $cache = CITYROVA_ROOT . '/storage/cache/fcm_token.json';
    @unlink($cache);
    Config::set('push.driver', 'fcm');
    Config::set('push.fcm_project_id', 'cityrova-test');
    Config::set('push.fcm_credentials', $credentials);

    $calls = [];
    PushService::$transport = static function (string $url, array $headers, string $body) use (&$calls): array {
        $calls[] = ['url' => $url, 'headers' => $headers, 'body' => $body];
        if (str_contains($url, 'oauth2.googleapis.com')) {
            return ['status' => 200, 'body' => '{"access_token":"ya29.e2e","expires_in":3600}'];
        }
        if (str_contains($body, 'e2e-dead')) {
            return ['status' => 404, 'body' => '{"error":{"code":404,"status":"NOT_FOUND","details":[{"@type":"type.googleapis.com/google.firebase.fcm.v1.FcmError","errorCode":"UNREGISTERED"}]}}'];
        }
        return ['status' => 200, 'body' => '{"name":"projects/cityrova-test/messages/1"}'];
    };
    try {
        $u = make_user('gfcm');
        NotificationService::registerDevice($u, ['token' => 'e2e-live-' . bin2hex(random_bytes(12))]);
        NotificationService::registerDevice($u, ['token' => 'e2e-dead-' . bin2hex(random_bytes(12))]);
        $stats = PushService::send([$u], 'CITYROVA', 'Δοκιμή', ['event_id' => 7], 'event-7');
        check_same(['sent' => 1, 'failed' => 0, 'removed' => 1], $stats);
        check_same(1, (int) Database::fetchValue('SELECT COUNT(*) FROM notification_devices WHERE user_id = :u', ['u' => $u]), 'dead token forgotten');

        check_same('https://oauth2.googleapis.com/token', $calls[0]['url']);
        parse_str($calls[0]['body'], $form);
        check_same('urn:ietf:params:oauth:grant-type:jwt-bearer', $form['grant_type']);
        [$h, $c, $sig] = explode('.', $form['assertion']);
        $b64 = static fn (string $s): string => (string) base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4));
        check_same(1, openssl_verify($h . '.' . $c, $b64($sig), $public, OPENSSL_ALGO_SHA256), 'RS256 signature verifies');
        $claims = json_decode($b64($c), true);
        check_same('https://www.googleapis.com/auth/firebase.messaging', $claims['scope']);
        check_same('push@cityrova-test.iam.gserviceaccount.com', $claims['iss']);

        $send = $calls[1];
        check_same('https://fcm.googleapis.com/v1/projects/cityrova-test/messages:send', $send['url']);
        check(in_array('Authorization: Bearer ya29.e2e', $send['headers'], true), 'bearer token');
        $message = json_decode($send['body'], true)['message'];
        check_same(['event_id' => '7'], $message['data'], 'data values are strings');
        check_same('HIGH', $message['android']['priority']);
        check_same('event-7', $message['android']['notification']['tag']);

        $count = count($calls);
        PushService::send([$u], 'CITYROVA', 'Ξανά');
        check_same($count + 1, count($calls), 'OAuth token reused from cache');
    } finally {
        PushService::$transport = null;
        Config::set('push.driver', 'log');
        @unlink($credentials);
        @unlink($cache);
    }
});

T::test('after-party album: participants only, from the start to 14 days after, uploader or organizer deletes', function () {
    $org = make_user('gaorg');
    $a = make_user('gaa');
    $outsider = make_user('gaout');
    $ev = EventService::create($org, gw_input());
    EventService::join($a, $ev['id'], ['safety_ack' => true]);
    $p1 = gw_photo($a);
    check_same('ALBUM_CLOSED', check_throws(fn () => EventAlbumService::add($a, $ev['id'], ['media_ids' => [$p1]]), HttpException::class)->errorCode, 'not before the walk');

    gw_shift($ev['id'], -3600);
    check_same(true, EventService::show($a, $ev['id'])['can']['album_upload']);
    $added = EventAlbumService::add($a, $ev['id'], ['media_ids' => [$p1], 'caption' => 'Στον μόλο']);
    check_same(1, count($added));
    check_same('Στον μόλο', $added[0]['caption']);
    [$items] = EventAlbumService::list($org, $ev['id'], null, null);
    check_same([$added[0]['id']], array_column($items, 'id'));
    check_same(true, $items[0]['can_delete'], 'organizer can remove');
    check_same(403, check_throws(fn () => EventAlbumService::list($outsider, $ev['id'], null, null), HttpException::class)->status);
    check(isset(check_throws(fn () => EventAlbumService::add($a, $ev['id'], ['media_ids' => [$p1]]), ValidationException::class)->fields['media_ids']), 'same photo twice');
    check_throws(fn () => EventAlbumService::add($a, $ev['id'], ['media_ids' => [gw_photo($org)]]), ValidationException::class, 'someone else’s photo');
    check_throws(fn () => PostService::create($a, ['media_ids' => [$p1], 'visibility' => 'public']), ValidationException::class, 'album photo reused in a post');

    check_throws(fn () => EventAlbumService::remove($outsider, $ev['id'], $added[0]['id']), HttpException::class);
    EventAlbumService::remove($org, $ev['id'], $added[0]['id']);
    check_same(null, MediaService::find($p1), 'photo deleted');
    check_same([], EventAlbumService::list($a, $ev['id'], null, null)[0]);

    gw_shift($ev['id'], -20 * 86400);
    check_same('ALBUM_CLOSED', check_throws(fn () => EventAlbumService::add($a, $ev['id'], ['media_ids' => [gw_photo($a)]]), HttpException::class)->errorCode, 'closed after 14 days');
});

T::test('housekeeping: one reminder, completion, then «Thank the Organizer»', function () {
    $org = make_user('ghorg');
    $a = make_user('gha');
    $b = make_user('ghb');
    $ev = EventService::create($org, gw_input());
    EventService::join($a, $ev['id'], ['safety_ack' => true]);
    EventService::join($b, $ev['id'], ['safety_ack' => true]);
    check_same('EVENT_NOT_ENDED', check_throws(fn () => EventService::thank($a, $ev['id']), HttpException::class)->errorCode);

    gw_shift($ev['id'], 1800);
    EventService::housekeeping();
    EventService::housekeeping();
    check_same(1, gw_notes($a, 'event_reminder'), 'one reminder');
    check_same(1, gw_notes($org, 'event_reminder'), 'organizer reminded too');

    gw_shift($ev['id'], -3 * 3600);
    EventService::housekeeping();
    check_same('completed', EventService::find($ev['id'])['status']);
    check_same(1, gw_notes($a, 'event_completed'));
    check_same(0, gw_notes($org, 'event_completed'));
    check_same(true, EventService::show($a, $ev['id'])['can']['thank']);

    $after = EventService::thank($a, $ev['id']);
    check_same(true, $after['my_participation']['thanked_organizer']);
    check_same(false, $after['can']['thank']);
    EventService::thank($a, $ev['id']);
    check_same(1, gw_notes($org, 'event_thanks'), 'once');
    check_same(1, EventService::show($b, $ev['id'])['organizer']['thanks_received'], 'trust signal');
    check_same(403, check_throws(fn () => EventService::thank($org, $ev['id']), HttpException::class)->status);
    check_same(true, EventService::show($a, $ev['id'])['chat']['open'], 'chat open for 48 h after the walk');
});

T::test('reports: walks and chat messages can be reported; moderators remove and restore', function () {
    $org = make_user('grorg');
    $a = make_user('gra');
    $outsider = make_user('grout');
    $mod = make_user('grmod');
    $ev = EventService::create($org, gw_input());
    EventService::join($a, $ev['id'], ['safety_ack' => true]);
    $m = EventChatService::post($org, $ev['id'], ['body' => 'Αγοράστε φθηνά παπούτσια εδώ']);

    ReportService::create($a, ['target_type' => 'event', 'target_id' => $ev['id'], 'reason' => 'spam']);
    ReportService::create($a, ['target_type' => 'event_message', 'target_id' => $m['id'], 'reason' => 'spam']);
    check_throws(fn () => ReportService::create($outsider, ['target_type' => 'event_message', 'target_id' => $m['id'], 'reason' => 'spam']), HttpException::class, 'only people in the chat');
    check_same('Αγοράστε φθηνά παπούτσια εδώ', ReportService::preview('event_message', $m['id'])['text']);

    ReportService::resolve($mod, 'event_message', $m['id'], 'remove_content', null, null);
    [$items] = EventChatService::messages($a, $ev['id'], []);
    check_same(true, $items[0]['deleted']);
    ReportService::resolve($mod, 'event', $ev['id'], 'remove_content', 'spam', null);
    check(!gw_sees($a, $ev['id']) && !gw_sees(0, $ev['id']), 'removed walk is hidden');
    check_same(404, check_throws(fn () => EventService::cancel($org, $ev['id']), HttpException::class)->status, 'organizer cannot touch a removed walk');
    ReportService::resolve($mod, 'event', $ev['id'], 'restore_content', null, null);
    check_same('scheduled', EventService::find($ev['id'])['status']);
    Database::execute("DELETE FROM moderation_actions WHERE target_type IN ('event','event_message') AND target_id IN (:e, :m)", ['e' => $ev['id'], 'm' => $m['id']]);
    Database::execute("DELETE FROM audit_logs WHERE target_type IN ('event','event_message') AND target_id IN (:e, :m)", ['e' => $ev['id'], 'm' => $m['id']]);
});

T::test('people suggestions: followers, walk companions, then people followed by those you follow', function () {
    $me = make_user('sgme', 'public');
    $fan = make_user('sgfan', 'public');         // follows me, not followed back
    $org = make_user('sgorg', 'public');         // organised a walk I went on
    $walker = make_user('sgwalker', 'public');   // went on it too
    $friend = make_user('sgfriend', 'public');
    $friend2 = make_user('sgfriend2', 'private');
    $two = make_user('sgtwo', 'public');         // followed by two people I follow
    $one = make_user('sgone', 'private');        // followed by one
    $muted = make_user('sgmuted', 'public');
    $blocked = make_user('sgblocked', 'public');
    $back = make_user('sgback', 'public');       // we follow each other already
    GraphService::follow($fan, $me);
    GraphService::follow($muted, $me);
    GraphService::mute($me, $muted);
    GraphService::follow($blocked, $me);
    GraphService::block($me, $blocked);
    GraphService::follow($back, $me);
    GraphService::follow($me, $back);
    GraphService::follow($me, $friend);
    GraphService::follow($me, $friend2);
    GraphService::acceptRequest($friend2, $me);
    foreach ([[$friend, $two], [$friend2, $two], [$friend, $one], [$friend, $me]] as [$a, $b]) {
        GraphService::follow($a, $b);
    }
    check(!in_array($one, array_column(GraphService::suggested($me, 20), 'id'), true), 'a follow request is not a follow');
    GraphService::acceptRequest($one, $friend);
    $event = EventService::create($org, gw_input())['id'];
    EventService::join($me, $event, ['safety_ack' => true]);
    EventService::join($walker, $event, ['safety_ack' => true]);
    gw_shift($event, -4 * 3600);

    $rows = GraphService::suggested($me, 20);
    $got = array_map(static fn ($r) => [$r['id'], $r['reason'], $r['mutual_count']], $rows);
    $walked = array_slice($got, 1, 2);
    sort($walked);
    $expectWalked = [[$org, 'walked_together', null], [$walker, 'walked_together', null]];
    sort($expectWalked);
    check_same([$fan, 'follows_you', null], $got[0] ?? null, 'a follower I do not follow back comes first');
    check_same($expectWalked, $walked, 'then the people from the walk');
    check_same([[$two, 'mutual', 2], [$one, 'mutual', 1]], array_slice($got, 3), 'then by how many I follow follow them');
    check_same(5, count($rows), 'never myself, people I follow, muted or blocked people');
    check_same(['none', true], [$rows[0]['following'], $rows[0]['follows_you']], 'how I stand with them');
    check_same('private', $rows[4]['profile_visibility']);
    check(!array_key_exists('email', $rows[0]) && !array_key_exists('date_of_birth', $rows[0]), 'no private fields');

    GraphService::follow($me, $fan);
    check(!in_array($fan, array_column(GraphService::suggested($me, 20), 'id'), true), 'gone once followed');
    check_same([], GraphService::suggested(make_user('sgnew', 'public'), 20), 'nobody for a new account');
});

T::test('export and account deletion: walks, participations and messages', function () {
    $org = make_user('gdorg');
    $a = make_user('gda');
    $ev = EventService::create($org, gw_input());
    EventService::join($a, $ev['id'], ['safety_ack' => true]);
    EventChatService::post($a, $ev['id'], ['body' => 'Θα έρθω.']);
    EventChatService::post($org, $ev['id'], ['body' => 'Τέλεια.']);
    $own = EventService::create($a, gw_input(['title' => 'E2E Δική μου βόλτα']));
    EventService::join($org, $own['id'], ['safety_ack' => true]);

    $collect = new ReflectionMethod(ExportService::class, 'collect');
    $data = $collect->invoke(null, $a);
    check_same([$own['id']], array_map('intval', array_column($data['walk_events_organized'], 'id')));
    check_same(2, count($data['walk_event_participations']));
    check_same(['Θα έρθω.'], array_column($data['walk_event_messages'], 'body'));

    AccountDeletionService::purgeContent($a);
    check_same(null, EventService::find($own['id']), 'organized walk removed');
    check_same(1, gw_notes($org, 'event_cancelled'), 'participants told');
    check_same(null, EventService::participant($ev['id'], $a));
    check_same(1, (int) EventService::find($ev['id'])['participant_count']);
    [$items] = EventChatService::messages($org, $ev['id'], []);
    check_same(['Τέλεια.'], array_column($items, 'body'), 'their messages are gone, others stay');
});

// Leave no queued push jobs or log lines behind.
Database::execute("DELETE FROM jobs WHERE id > :id AND job IN ('push.notifications', 'event.chat_push')", ['id' => $jobsBefore]);
if ($pushLogBefore === null) {
    @unlink($pushLog);
} else {
    file_put_contents($pushLog, $pushLogBefore);
}
cleanup_test_users();
Database::execute('DELETE FROM rate_limits');
