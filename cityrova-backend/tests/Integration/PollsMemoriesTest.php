<?php

declare(strict_types=1);

/*
 * Questions under a post, memories of shared walks, and that both leave with the account and come with the export.
 */

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Modules\Account\AccountDeletionService;
use Cityrova\Modules\Club\ClubService;
use Cityrova\Modules\Export\ExportService;
use Cityrova\Modules\Post\MemoryService;
use Cityrova\Modules\Post\PollService;
use Cityrova\Modules\Post\PostService;
use Cityrova\Modules\Post\PostSocial;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\User\UserService;

require_once dirname(__DIR__) . '/Support/fixtures.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: integration tests run only with APP_ENV=development)\n";
    return;
}

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();

/** A group walk that took place. @param list<int> $people the first one organized it */
function mem_event(array $people, string $at): int
{
    $id = Database::insert(
        "INSERT INTO walk_events (organizer_user_id, slug, title, city_id, visibility, status, meeting_point_label, meeting_lat, meeting_lng, starts_at, ends_at,
            expected_duration_minutes, chat_closes_at, participant_count, created_at, updated_at)
         VALUES (:o, :s, 'E2E Παλιά βόλτα', 1, 'public', 'completed', 'Κάπου', 35.33, 25.13, :a, :b, 60, :c, :n, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        ['o' => $people[0], 's' => 'e2e-pm-' . bin2hex(random_bytes(5)), 'a' => $at, 'b' => $at, 'c' => $at, 'n' => count($people)]
    );
    foreach ($people as $i => $u) {
        Database::execute("INSERT INTO walk_event_participants (event_id, user_id, role, status, requested_at) VALUES (:e, :u, :r, 'going', UTC_TIMESTAMP())",
            ['e' => $id, 'u' => $u, 'r' => $i === 0 ? 'organizer' : 'participant']);
    }
    return $id;
}

function mem_session(int $u, string $at, ?int $with = null): int
{
    $s = Database::insert(
        "INSERT INTO walking_sessions (user_id, client_session_id, status, finish_reason, started_at, finished_at, last_activity_at, active_duration_seconds, distance_meters, visibility, validation_status, created_at, updated_at)
         VALUES (:u, :c, 'completed', 'user', :a, :b, :l, 1800, 2500, 'private', 'valid', UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        ['u' => $u, 'c' => 'e2e-pm-' . bin2hex(random_bytes(6)), 'a' => $at, 'b' => $at, 'l' => $at]
    );
    if ($with) {
        Database::execute("INSERT INTO walk_session_companions (session_id, companion_user_id, status, created_at) VALUES (:s, :c, 'accepted', UTC_TIMESTAMP())", ['s' => $s, 'c' => $with]);
    }
    return $s;
}

function mem_buddies(int $a, int $b): void
{
    GraphService::follow($a, $b);
    GraphService::follow($b, $a);
}

T::test('polls: club staff in their club, and people who have organized a walk that took place', function () {
    [$org, $member, $plain] = [make_user('poo'), make_user('pom'), make_user('pop')];
    $poll = ['options' => ['Σάββατο', ' Κυριακή '], 'days' => 3];
    $e = check_throws(fn () => PostService::create($plain, ['text' => 'Πότε;', 'poll' => $poll]), HttpException::class);
    check_same(403, $e->status);
    mem_event([$plain], '2026-06-01 08:00:00');
    check_same(false, PollService::isOrganizer($plain), 'nobody came');
    mem_event([$plain, $member], '2026-06-08 08:00:00');
    check_same(true, PollService::isOrganizer($plain));
    $p = PostService::create($plain, ['text' => 'Πότε;', 'poll' => $poll, 'visibility' => 'public']);
    check_same(['Σάββατο', 'Κυριακή'], array_column($p['poll']['options'], 'label'));
    $club = ClubService::create($org, ['name' => 'E2E Ψηφοφορία ' . bin2hex(random_bytes(2)), 'city_id' => 1, 'visibility' => 'public'])['id'];
    ClubService::join($member, $club);
    check_throws(fn () => PostService::create($member, ['text' => 'Πού;', 'club_id' => $club, 'poll' => $poll]), HttpException::class);
    check(PostService::create($org, ['text' => 'Πού;', 'club_id' => $club, 'poll' => $poll])['poll'] !== null);
    foreach ([['options' => ['Μία']], ['options' => ['Ίδιο', 'ίδιο']], ['options' => ['1', '2', '3', '4', '5', '6']], ['options' => [str_repeat('α', 81), 'β']], 'ναι', ['options' => 'x']] as $bad) {
        check_throws(fn () => PostService::create($plain, ['text' => 'Τι;', 'poll' => $bad]), ValidationException::class);
    }
    check_throws(fn () => PostService::create($plain, ['text' => ' ', 'poll' => $poll]), ValidationException::class, 'a question');
});

T::test('polls: one vote, changeable; results after voting; nobody learns who voted for what', function () {
    [$a, $b, $c] = [make_user('pva'), make_user('pvb'), make_user('pvc')];
    mem_event([$a, $b], '2026-06-08 08:00:00');
    $p = PostService::create($a, ['text' => 'Πού πάμε;', 'visibility' => 'public', 'poll' => ['options' => ['Λιμάνι', 'Βουνό', 'Πάρκο']]]);
    [$x, $y, $z] = array_column($p['poll']['options'], 'id');
    $votes = static fn (int $viewer): array => (static fn ($q) => [$q['my_vote'], $q['total'], array_column($q['options'], 'votes')])(PostService::show($viewer, $p['id'])['poll']);
    PollService::vote($b, $p['id'], $x);
    check_same([null, 1, [null, null, null]], $votes($c), 'before voting: only how many answered');
    check_same([null, 1, [1, 0, 0]], $votes($a), 'the author sees them');
    check_same([$x, 1, [1, 0, 0]], $votes($b));
    PollService::vote($b, $p['id'], $y);
    PollService::vote($c, $p['id'], $y);
    check_same([$y, 2, [0, 2, 0]], $votes($b), 'changed, not added');
    $all = json_encode([PostService::show($a, $p['id'])['poll'], $p['poll']]);
    check(!str_contains($all, 'user') && !str_contains($all, (string) $b), 'no voters');
    check_throws(fn () => PollService::vote($c, $p['id'], $z + 999), ValidationException::class);
    $other = PostService::create($a, ['text' => 'Άλλη', 'visibility' => 'private', 'poll' => ['options' => ['1', '2']]]);
    check_throws(fn () => PollService::vote($c, $other['id'], $other['poll']['options'][0]['id']), HttpException::class);
    check_throws(fn () => PollService::vote($c, $p['id'], $other['poll']['options'][0]['id']), ValidationException::class, 'an answer of another question');
    check_same('POLL_STARTED', check_throws(fn () => PostService::update($a, $p['id'], ['text' => 'Κάτι άλλο;']), HttpException::class)->errorCode);
    PostService::update($a, $p['id'], ['visibility' => 'followers']);
    PostService::update($a, $p['id'], ['visibility' => 'public', 'text' => 'Πού πάμε;']);
    Database::execute('UPDATE polls SET ends_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE post_id = :p', ['p' => $p['id']]);
    $late = make_user('pvl');
    check_same([null, 2, [0, 2, 0]], $votes($late), 'over: everyone sees the result');
    check_same('POLL_ENDED', check_throws(fn () => PollService::vote($late, $p['id'], $x), HttpException::class)->errorCode);
});

T::test('memories: the same day a month, half a year or years ago, with someone who is still a buddy', function () {
    [$me, $friend, $gone, $muted] = [make_user('mem'), make_user('mef'), make_user('meg'), make_user('meu')];
    foreach ([$friend, $muted] as $u) {
        mem_buddies($me, $u);
    }
    GraphService::mute($muted, $me);
    $now = strtotime('2026-07-15 09:00 UTC');
    check_same([], MemoryService::today($me, $now));
    mem_session($me, '2026-06-15 07:00:00', $gone);
    mem_session($me, '2026-06-15 07:30:00', $muted);
    check_same([], MemoryService::today($me, $now), 'not a buddy; and someone who muted me');
    $s = mem_session($me, '2026-06-15 20:59:00', $friend); // 23:59 in Greece
    mem_session($me, '2026-06-15 21:01:00', $friend); // the 16th
    $m = MemoryService::today($me, $now)[0];
    check_same(['month', 1, $s, [$friend]], [$m['kind'], $m['n'], $m['session_id'], array_column($m['people'], 'id')]);
    $e = mem_event([$friend, $me, $gone], '2024-07-15 08:00:00');
    $m = MemoryService::today($me, $now)[0];
    check_same(['year', 2, $e, [$friend]], [$m['kind'], $m['n'], $m['event_id'], array_column($m['people'], 'id')], 'the older one wins');
    check_same([], MemoryService::today($friend, strtotime('2026-07-17 09:00 UTC')));
    check_same([], MemoryService::today($me, strtotime('2026-07-31 09:00 UTC')), 'June has no 31st');
    UserService::updatePrivacy($me, ['show_memories' => false]);
    check_same([], MemoryService::today($me, $now), 'switched off');
    check_same(false, UserService::me($me)['privacy']['show_memories']);
    UserService::updatePrivacy($me, ['show_memories' => true]);
    GraphService::block($friend, $me);
    check_same([], MemoryService::today($me, $now), 'blocked');
});

T::test('memories: the third walk together, right after it', function () {
    [$me, $friend] = [make_user('mth'), make_user('mtf')];
    mem_buddies($me, $friend);
    $now = strtotime('2026-07-15 18:00 UTC');
    mem_session($me, '2026-05-02 07:00:00', $friend);
    mem_event([$me, $friend], '2026-05-20 07:00:00');
    check_same([], MemoryService::today($me, $now));
    mem_session($friend, '2026-07-14 07:00:00', $me);
    check_same([], MemoryService::today($me, $now), 'my own walk is the one shown');
    $s = mem_session($me, '2026-07-14 07:00:00', $friend);
    $m = MemoryService::today($me, $now)[0];
    check_same(['third', $s, 'third:' . $friend], [$m['kind'], $m['session_id'], $m['key']], 'the same day counts once');
    check_same([], MemoryService::today($me, $now + 3 * 86400));

    // Another walk of the same days, with someone I have walked with often, does not hide it.
    [$one, $new, $often] = [make_user('mt1'), make_user('mtn'), make_user('mto')];
    mem_buddies($one, $new);
    mem_buddies($one, $often);
    foreach (['2026-04-01', '2026-04-02', '2026-04-03', '2026-04-04'] as $i => $day) {
        mem_event([$one, $often], $day . ' 07:00:00');
        if ($i < 2) {
            mem_event([$one, $new], $day . ' 17:00:00');
        }
    }
    mem_session($one, '2026-07-14 07:00:00', $often);
    mem_session($one, '2026-07-15 07:00:00', $new);
    check_same('third:' . $new, MemoryService::today($one, $now)[0]['key'] ?? null);

    // Half past midnight in Greece is another day than the evening before, though not in UTC.
    [$x, $y] = [make_user('mtx'), make_user('mty')];
    mem_buddies($x, $y);
    mem_event([$x, $y], '2026-05-05 07:00:00');
    mem_event([$x, $y], '2026-07-13 17:00:00');
    mem_event([$x, $y], '2026-07-13 21:30:00');
    check_same('third', MemoryService::today($x, $now)[0]['kind'] ?? null);
});

T::test('export and deletion: votes, hearts and mentions', function () {
    [$a, $b] = [make_user('pea'), make_user('peb')];
    mem_buddies($a, $b);
    mem_event([$a, $b], '2026-06-08 08:00:00');
    $p = PostService::create($a, ['text' => 'Έλα @' . Database::fetchValue('SELECT username FROM user_profiles WHERE user_id = :u', ['u' => $b]), 'poll' => ['options' => ['Ναι', 'Όχι']]]);
    PollService::vote($b, $p['id'], $p['poll']['options'][0]['id']);
    $k = PostService::comment($a, $p['id'], ['body' => 'Σχόλιο'])['id'];
    PostSocial::heart($b, $k, true);
    $export = static function (int $u): array {
        $id = ExportService::request($u)['id'];
        ExportService::build($id);
        return json_decode((string) file_get_contents(CITYROVA_ROOT . '/storage/exports/' . Database::fetchValue('SELECT file_key FROM data_exports WHERE id = :id', ['id' => $id]) . '.json'), true);
    };
    $mine = $export($b);
    check_same(['Ναι', 1, 1], [$mine['poll_votes'][0]['answer'], count($mine['comment_hearts']), count($mine['mentions_of_me'])]);
    PostService::update($a, $p['id'], ['visibility' => 'private']);
    ExportService::purge($b);
    Database::execute('DELETE FROM rate_limits');
    check_same([], $export($b)['mentions_of_me'], 'not of a post that is closed to them now');
    PostService::update($a, $p['id'], ['visibility' => 'followers']);
    $theirs = $export($a);
    check_same([['answer' => 'Ναι', 'votes' => 1], ['answer' => 'Όχι', 'votes' => 0]], $theirs['posts'][0]['poll'], 'counts, never names');
    AccountDeletionService::purgeContent($b);
    $left = PostService::show($a, $p['id']);
    check_same([0, [], 0], [$left['poll']['total'], $left['mentions'], (int) Database::fetchValue('SELECT reaction_count FROM comments WHERE id = :id', ['id' => $k])]);
    ExportService::purge($a);
    foreach ([$a, $b] as $u) {
        Database::execute("DELETE FROM jobs WHERE job = 'mail.send' AND payload_json LIKE :to", ['to' => '%' . user_email($u) . '%']);
    }
});

cleanup_test_users();
