<?php

declare(strict_types=1);

/*
 * Squads: making one with Walking Buddies only, joining, the limits; the week (pooled validated walks,
 * everyone who was there when it began walked, a mid-week joiner not waited for, two people at least),
 * met once with credits, points and a notice, never undone; the streak with one rest week a month;
 * closing last week; nudges once a day; leaving hands the squad over, the last one archives it; a block
 * separates two people; export and account deletion. Over HTTP: the API, members only.
 */

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Modules\Points\AchievementService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Squad\SquadService as S;

require_once dirname(__DIR__) . '/Support/fixtures.php';
require_once dirname(__DIR__) . '/Support/http.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: integration tests run only with APP_ENV=development)\n";
    return;
}

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();

/** A finished, validated walk at a UTC time ('Y-m-d H:i:s'). */
function sq_walk(int $userId, int $metres, string $utc, string $validation = 'valid'): int
{
    return Database::insert(
        "INSERT INTO walking_sessions (user_id, client_session_id, status, finish_reason, started_at, finished_at, last_activity_at,
            active_duration_seconds, distance_meters, visibility, validation_status, city_id, created_at, updated_at)
         VALUES (:u, :c, 'completed', 'user', :s, :s2, :s3, 1800, :d, 'private', :v, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        ['u' => $userId, 'c' => 'e2e-sq-' . bin2hex(random_bytes(6)), 's' => $utc, 's2' => $utc, 's3' => $utc, 'd' => $metres, 'v' => $validation]
    );
}

/** Two people who follow each other: Walking Buddies. */
function sq_buddies(int $a, int $b): void
{
    GraphService::follow($a, $b);
    GraphService::follow($b, $a);
}

/** Moves everyone's joining back before this week began, so all of them are waited for. */
function sq_joined_before(int $squadId): void
{
    Database::execute('UPDATE squad_members SET joined_at = UTC_TIMESTAMP() - INTERVAL 10 DAY WHERE squad_id = :s AND joined_at IS NOT NULL', ['s' => $squadId]);
    Database::execute('UPDATE squads SET created_at = UTC_TIMESTAMP() - INTERVAL 10 DAY WHERE id = :s', ['s' => $squadId]);
}

/** A moment inside the squad's current week, in UTC: an hour after it began. */
function sq_this_week(int $squadId): string
{
    $s = S::find($squadId);
    $start = new DateTimeImmutable(S::weekStart($s) . ' 01:00:00', new DateTimeZone($s['timezone']));
    return $start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

$notes = static fn (int $u, string $type): int => (int) Database::fetchValue(
    'SELECT COUNT(*) FROM notifications WHERE user_id = :u AND event_type = :t', ['u' => $u, 't' => $type]
);

try {
    T::test('squads: made with Walking Buddies only, invitations, joining, names, goals and the limit of three', function () use ($notes) {
        $a = make_user('sqa');
        $b = make_user('sqb');
        $c = make_user('sqc');
        sq_buddies($a, $b);
        $sq = S::create($a, ['name' => '  Οι   Λιοντάρια ', 'emoji' => '🦁', 'weekly_goal_meters' => 25000, 'invite_ids' => [$b]]);
        check_same('Οι Λιοντάρια', $sq['name'], 'spaces tidied');
        check_same(25000, $sq['week']['goal_meters']);
        check_same('owner', $sq['me']['role']);
        check_same(1, $notes($b, 'squad_invite'));
        check_throws(fn () => S::create($a, ['name' => 'Χ', 'emoji' => '🦁']), ValidationException::class, 'one letter');
        check_throws(fn () => S::create($a, ['name' => 'Καλή παρέα', 'emoji' => '💩']), ValidationException::class, 'not one of the signs');
        check_throws(fn () => S::create($a, ['name' => 'Καλή παρέα', 'weekly_goal_meters' => 1000]), ValidationException::class, 'goal too small');
        check_throws(fn () => S::create($a, ['name' => 'Καλή παρέα', 'invite_ids' => [$c]]), ValidationException::class, 'not a buddy');
        check_throws(fn () => S::invite($a, $sq['id'], ['user_ids' => [$c]]), ValidationException::class, 'invite a stranger');
        check_throws(fn () => S::show($c, $sq['id']), HttpException::class, 'a stranger sees nothing');

        $list = S::list($b);
        check_same('invited', $list[0]['my_status']);
        check_same($a, $list[0]['invited_by']['id']);
        $joined = S::join($b, $sq['id']);
        check_same('active', $joined['me']['status']);
        check_same(2, $joined['active_count']);
        check_same(1, $notes($a, 'squad_joined'), 'the inviter hears');

        S::create($a, ['name' => 'Δεύτερη']);
        S::create($a, ['name' => 'Τρίτη']);
        $e = check_throws(fn () => S::create($a, ['name' => 'Τέταρτη']), HttpException::class);
        check_same(409, $e->status);
        check_throws(fn () => S::update($b, $sq['id'], ['name' => 'Δικό μου']), HttpException::class, 'only the owner edits');
        $edited = S::update($a, $sq['id'], ['name' => 'Λιοντάρια', 'weekly_goal_meters' => 30000]);
        check_same('Λιοντάρια', $edited['name']);
        check_same(25000, $edited['week']['goal_meters'], 'this week keeps its goal');
        check_same(30000, $edited['next_goal_meters'], 'the new one from next week');
    });

    T::test('squads: the week pools validated walks, waits for everyone, is met once with credits, points and a notice', function () use ($notes) {
        $a = make_user('sqd');
        $b = make_user('sqe');
        $outsider = make_user('sqf');
        sq_buddies($a, $b);
        $id = S::create($a, ['name' => 'Παρέα της Δευτέρας', 'weekly_goal_meters' => 5000, 'invite_ids' => [$b]])['id'];
        S::join($b, $id);
        sq_joined_before($id);
        Database::execute('UPDATE squad_weeks SET goal_meters = 5000 WHERE squad_id = :s', ['s' => $id]);
        $at = sq_this_week($id);
        sq_walk($a, 6000, $at);
        sq_walk($b, 9000, $at, 'suspicious'); // does not count
        sq_walk($outsider, 9000, $at);
        S::walkChanged($a);
        $show = S::show($a, $id);
        check_same(6000, $show['week']['meters']);
        check_same(false, $show['week']['met'], 'B has not walked yet');
        $bRow = array_values(array_filter($show['members'], static fn ($m) => $m['user']['id'] === $b))[0];
        check_same([false, true, true], [$bRow['walked'], $bRow['required'], $bRow['can_nudge']]);
        check_same(1, S::list($a)[0]['waiting_count']);

        $bWalk = sq_walk($b, 1200, $at);
        S::walkChanged($b);
        $show = S::show($b, $id);
        check_same(true, $show['week']['met']);
        check_same(7200, $show['week']['meters']);
        check_same(1, $show['streak']);
        check_same([1, 1], [$notes($a, 'squad_week_met'), $notes($b, 'squad_week_met')]);
        check_same(2, (int) Database::fetchValue('SELECT COUNT(*) FROM squad_week_credits WHERE squad_id = :s', ['s' => $id]));
        $pts = static fn (int $u): int => (int) Database::fetchValue("SELECT COALESCE(SUM(points_delta), 0) FROM points_ledger WHERE user_id = :u AND reason_code = 'squad_week'", ['u' => $u]);
        check_same([15, 15], [$pts($a), $pts($b)]);
        AchievementService::check($a);
        check((bool) Database::fetchValue("SELECT 1 FROM user_achievements WHERE user_id = :u AND code = 'squad_first_week'", ['u' => $a]), 'squad badge');

        // Counted again: no second notice or payment. A deleted walk takes nothing back.
        S::walkChanged($a);
        Database::execute('DELETE FROM walking_sessions WHERE id = :id', ['id' => $bWalk]);
        S::walkChanged($b);
        check_same(true, S::show($a, $id)['week']['met'], 'a met week stays met');
        check_same([1, 15], [$notes($a, 'squad_week_met'), $pts($a)]);
    });

    T::test('squads: a mid-week joiner is not waited for; one person alone never meets a week', function () {
        $a = make_user('sqg');
        $b = make_user('sqh');
        sq_buddies($a, $b);
        $id = S::create($a, ['name' => 'Μόνος', 'weekly_goal_meters' => 5000])['id'];
        sq_joined_before($id);
        Database::execute('UPDATE squad_weeks SET goal_meters = 5000 WHERE squad_id = :s', ['s' => $id]);
        sq_walk($a, 8000, sq_this_week($id));
        S::walkChanged($a);
        check_same(false, S::show($a, $id)['week']['met'], 'alone');
        S::invite($a, $id, ['user_ids' => [$b]]);
        $show = S::join($b, $id); // joins now: helps, but is not waited for this week
        check_same(true, $show['week']['met'], 'two people, the goal, and the newcomer not required');
        $bRow = array_values(array_filter($show['members'], static fn ($m) => $m['user']['id'] === $b))[0];
        check_same(false, $bRow['required']);
    });

    T::test('squads: the streak, one rest week a month, a missed week ends it, last week closed by housekeeping', function () {
        $a = make_user('sqi');
        $b = make_user('sqj');
        sq_buddies($a, $b);
        $id = S::create($a, ['name' => 'Σερί', 'invite_ids' => [$b]])['id'];
        S::join($b, $id);
        Database::execute("UPDATE squads SET created_at = '2026-01-01 08:00:00' WHERE id = :s", ['s' => $id]);
        Database::execute("UPDATE squad_members SET joined_at = '2026-01-01 08:00:00' WHERE squad_id = :s", ['s' => $id]);
        foreach (['2026-01-05', '2026-01-12'] as $w) {
            Database::execute(
                "INSERT INTO squad_weeks (squad_id, week_start, goal_meters, meters, result, met_at, closed_at, updated_at)
                 VALUES (:s, :w, 20000, 21000, 'met', :m, :c, UTC_TIMESTAMP())",
                ['s' => $id, 'w' => $w, 'm' => $w . ' 18:00:00', 'c' => $w . ' 18:00:00']
            );
        }
        $s = S::find($id);
        check_same(2, S::streak($s, '2026-01-19', true));
        S::closeWeek($s, '2026-01-19');
        check_same('rested', Database::fetchValue("SELECT result FROM squad_weeks WHERE squad_id = :s AND week_start = '2026-01-19'", ['s' => $id]));
        check_same(2, S::streak($s, '2026-01-26', true), 'a rested week keeps the streak, adds nothing');
        S::closeWeek($s, '2026-01-26');
        check_same('missed', Database::fetchValue("SELECT result FROM squad_weeks WHERE squad_id = :s AND week_start = '2026-01-26'", ['s' => $id]), 'January already rested');
        check_same(0, S::streak($s, '2026-02-02', true));
        // A new month brings the rest week back, but there is no streak left to save.
        S::closeWeek($s, '2026-02-02');
        check_same('missed', Database::fetchValue("SELECT result FROM squad_weeks WHERE squad_id = :s AND week_start = '2026-02-02'", ['s' => $id]));

        // Housekeeping closes last week once its grace time is over (and only for a squad that existed then).
        $c = make_user('sqk');
        $d = make_user('sql');
        sq_buddies($c, $d);
        $old = S::create($c, ['name' => 'Παλιά', 'invite_ids' => [$d]])['id'];
        S::join($d, $old);
        sq_joined_before($old);
        $new = S::create($d, ['name' => 'Καινούρια'])['id'];
        S::housekeeping(100000);
        $prev = (new DateTimeImmutable(S::weekStart(S::find($old))))->modify('-7 days')->format('Y-m-d');
        $closed = Database::fetch('SELECT result, closed_at FROM squad_weeks WHERE squad_id = :s AND week_start = :w', ['s' => $old, 'w' => $prev]);
        $graceOver = time() >= strtotime($prev . ' 00:00:00 ' . S::find($old)['timezone']) + 7 * 86400 + S::CLOSE_GRACE_HOURS * 3600;
        if ($graceOver) {
            check_same('missed', $closed['result'] ?? null, 'a quiet last week is missed');
        }
        check_same(null, Database::fetchValue('SELECT closed_at FROM squad_weeks WHERE squad_id = :s AND week_start = :w', ['s' => $new, 'w' => $prev]), 'not for a new squad');
    });

    T::test('squads: nudges once a day; leaving hands over; the last one archives; a block separates; export and deletion', function () use ($notes) {
        $a = make_user('sqm');
        $b = make_user('sqn');
        $c = make_user('sqo');
        sq_buddies($a, $b);
        sq_buddies($a, $c);
        sq_buddies($b, $c);
        $id = S::create($a, ['name' => 'Τρεις', 'invite_ids' => [$b, $c]])['id'];
        S::join($b, $id);
        S::join($c, $id);
        $show = S::nudge($a, $id, ['user_id' => $b]);
        check_same(1, $notes($b, 'squad_nudge'));
        $bRow = array_values(array_filter($show['members'], static fn ($m) => $m['user']['id'] === $b))[0];
        check_same([true, false], [$bRow['nudged_today'], $bRow['can_nudge']]);
        check_throws(fn () => S::nudge($a, $id, ['user_id' => $b]), HttpException::class, 'once a day');
        check_throws(fn () => S::nudge($a, $id, ['user_id' => $a]), ValidationException::class, 'not yourself');
        sq_walk($c, 2000, sq_this_week($id));
        check_throws(fn () => S::nudge($a, $id, ['user_id' => $c]), HttpException::class, 'C already walked');

        // The owner removes, the owner leaves: the longest-standing member takes over.
        check_throws(fn () => S::remove($b, $id, $c), HttpException::class, 'only the owner removes');
        S::leave($a, $id);
        check_same($b, (int) S::find($id)['owner_user_id']);
        check_throws(fn () => S::show($a, $id), HttpException::class, 'gone after leaving');
        S::leave($a, $id); // again: nothing happens

        // A block between members: the blocked person leaves the squad.
        GraphService::block($b, $c);
        check_same(1, S::show($b, $id)['active_count']);
        check_throws(fn () => S::show($c, $id), HttpException::class);

        $export = S::export($b);
        check_same('Τρεις', $export['memberships'][0]['squad']);
        check_same(true, $export['memberships'][0]['owner']);
        S::leave($b, $id);
        check_same('archived', S::find($id)['status'], 'nobody left');

        // Account deletion: the person leaves every squad, the squad goes on with the others.
        $e = make_user('sqp');
        $f = make_user('sqq');
        sq_buddies($e, $f);
        $other = S::create($e, ['name' => 'Συνεχίζει', 'invite_ids' => [$f]])['id'];
        S::join($f, $other);
        S::purgeUser($e);
        check_same($f, (int) S::find($other)['owner_user_id']);
        check_same('active', S::find($other)['status']);
        check_same(0, (int) Database::fetchValue('SELECT COUNT(*) FROM squad_members WHERE user_id = :u', ['u' => $e]));
    });

    T::test('squads: Friday nudge tells members short of the goal how far there is to go, once a day', function () use ($notes) {
        $a = make_user('squ');
        $b = make_user('sqv');
        sq_buddies($a, $b);
        $id = S::create($a, ['name' => 'Παρασκευή', 'weekly_goal_meters' => 10000, 'invite_ids' => [$b]])['id'];
        S::join($b, $id);
        sq_walk($a, 2000, sq_this_week($id)); // short of the 10 km goal
        $zone = new DateTimeZone(S::find($id)['timezone']);
        $friday = (new DateTimeImmutable('now', $zone))->modify('next friday')->setTime(18, 0)->setTimezone(new DateTimeZone('UTC'));

        check_same(0, S::fridayNudge((new DateTimeImmutable('now', $zone))->setTime(10, 0)->setTimezone(new DateTimeZone('UTC'))), 'not before the hour');
        S::fridayNudge($friday); // other squads left over from earlier tests may also be short of their goal
        check_same(1, $notes($a, 'squad_week_reminder'));
        check_same(1, $notes($b, 'squad_week_reminder'));
        S::fridayNudge($friday); // once a day: this squad is not told again
        check_same(1, $notes($a, 'squad_week_reminder'));
        check_same(1, $notes($b, 'squad_week_reminder'));

        // A squad that already met the week is left alone.
        $met = S::create($a, ['name' => 'Έτοιμη', 'weekly_goal_meters' => S::GOAL_MIN, 'invite_ids' => [$b]])['id'];
        S::join($b, $met);
        sq_walk($a, S::GOAL_MIN, sq_this_week($met));
        sq_walk($b, S::GOAL_MIN, sq_this_week($met));
        S::recompute($met, S::weekStart(S::find($met)));
        $metFriday = (new DateTimeImmutable('now', new DateTimeZone(S::find($met)['timezone'])))->modify('next friday')->setTime(18, 0)->setTimezone(new DateTimeZone('UTC'));
        S::fridayNudge($metFriday); // a squad that already met the week sends nothing for itself
        check_same(1, $notes($a, 'squad_week_reminder'), 'no new reminder for the met squad');
    });

    T::test('squads over HTTP: create, list, show, nudge; members only; signed in only', function () {
        $base = rtrim((string) (getenv('TEST_BASE_URL') ?: config('app.url')), '/') . '/api/v1';
        $a = make_user('sqr', 'public', 'E2e-squad-pass-1');
        $b = make_user('sqs', 'public', 'E2e-squad-pass-1');
        $c = make_user('sqt', 'public', 'E2e-squad-pass-1');
        sq_buddies($a, $b);
        $token = static function (int $u) use ($base): array {
            $r = http('POST', $base . '/auth/login', ['email' => user_email($u), 'password' => 'E2e-squad-pass-1', 'device_name' => 'test']);
            check_same(200, $r['status']);
            return ['Authorization' => 'Bearer ' . $r['json']['data']['tokens']['access_token']];
        };
        [$ha, $hb, $hc] = [$token($a), $token($b), $token($c)];
        $made = http('POST', $base . '/squads', ['name' => 'Από το API', 'emoji' => '🌊', 'weekly_goal_meters' => 15000, 'invite_ids' => [$b]], $ha);
        check_same(201, $made['status'], $made['body']);
        $id = $made['json']['data']['id'];
        check_same(200, http('POST', $base . "/squads/{$id}/join", [], $hb)['status']);
        $list = http('GET', $base . '/squads', null, $hb);
        check_same('active', $list['json']['data'][0]['my_status']);
        check_same(200, http('POST', $base . "/squads/{$id}/nudge", ['user_id' => $a], $hb)['status']);
        check_same(409, http('POST', $base . "/squads/{$id}/nudge", ['user_id' => $a], $hb)['status']);
        check_same(404, http('GET', $base . "/squads/{$id}", null, $hc)['status'], 'a stranger');
        check_same(422, http('POST', $base . '/squads', ['name' => 'x'], $ha)['status']);
        check_same(401, http('GET', $base . '/squads')['status']);
    });
} finally {
    cleanup_test_users();
}
