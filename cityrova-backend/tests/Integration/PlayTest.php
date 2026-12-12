<?php

declare(strict_types=1);

/*
 * Play: the mission of the day (draw, one re-draw, done by a validated walk that finished after the draw,
 * points and a notification once; each mission's check), and the city battle nudges (a city close behind
 * the one above tells its recent walkers, once a day, at most every few days, not those who turned it off).
 */

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Modules\City\CityRankingService as CR;
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\City\LeaderboardService;
use Cityrova\Modules\Points\MissionService as M;

require_once dirname(__DIR__) . '/Support/fixtures.php';
require_once dirname(__DIR__) . '/Support/http.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: integration tests run only with APP_ENV=development)\n";
    return;
}

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();

/** A validated walk of $metres that finished $agoSeconds ago. Returns its id. */
function play_walk(int $userId, int $metres, int $agoSeconds = 60, int $seconds = 1800, ?int $cityId = 1): int
{
    $end = gmdate('Y-m-d H:i:s', time() - $agoSeconds);
    $start = gmdate('Y-m-d H:i:s', time() - $agoSeconds - $seconds);
    return (int) Database::insert(
        "INSERT INTO walking_sessions (user_id, client_session_id, status, finish_reason, started_at, finished_at, last_activity_at,
            active_duration_seconds, distance_meters, visibility, validation_status, city_id, created_at, updated_at)
         VALUES (:u, :c, 'completed', 'user', :s, :f, :f2, :d, :m, 'private', 'valid', :city, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        ['u' => $userId, 'c' => 'e2e-pl-' . bin2hex(random_bytes(6)), 's' => $start, 'f' => $end, 'f2' => $end, 'd' => $seconds, 'm' => $metres, 'city' => $cityId]
    );
}

/** Accepted fixes for a walk, [lat, lng] in order. */
function play_points(int $sessionId, array $fixes): void
{
    foreach ($fixes as $i => [$lat, $lng]) {
        Database::insert(
            'INSERT INTO walking_points (session_id, segment_number, sequence_number, client_point_id, latitude, longitude, recorded_at, is_accepted)
             VALUES (:s, 1, :n, :c, :la, :ln, :t, 1)',
            ['s' => $sessionId, 'n' => $i + 1, 'c' => 'p' . $i, 'la' => $lat, 'ln' => $lng, 't' => gmdate('Y-m-d H:i:s', time() - 600 + $i)]
        );
    }
}

$plCityIds = [];
$plState = Database::fetchValue('SELECT state_value FROM system_state WHERE state_key = :k', ['k' => CR::NUDGE_STATE]);

try {
    T::test('mission: draw once a day, one re-draw, then no more', function () {
        $u = make_user('mis');
        check_same(null, M::today($u)['mission']);
        $a = M::draw($u)['mission'];
        check(in_array($a['code'], M::POOL, true), 'a code from the pool');
        check_same([false, 1], [$a['done'], $a['rerolls_left']]);
        check_same($a['code'], M::draw($u)['mission']['code'], 'drawing again keeps today’s');
        $b = M::reroll($u)['mission'];
        check($b['code'] !== $a['code'], 'a different mission');
        check_same(0, $b['rerolls_left']);
        $e = check_throws(static fn () => M::reroll($u), HttpException::class);
        check_same([409, 'MISSION_NO_REROLL'], [$e->status, $e->errorCode]);
    });

    T::test('mission: a walk after the draw that meets it completes it, with points and a notice, once', function () {
        $u = make_user('mis2');
        $early = play_walk($u, 3000, 7200);          // finished before the draw
        M::draw($u);
        Database::execute("UPDATE user_missions SET code = 'km2', drawn_at = UTC_TIMESTAMP() - INTERVAL 1 HOUR WHERE user_id = :u", ['u' => $u]);
        check_same(false, M::walkProcessed($early), 'a walk before the draw does not count');
        $short = play_walk($u, 1500);
        check_same(false, M::walkProcessed($short), '1.5 km is not 2');
        $good = play_walk($u, 2400);
        check_same(true, M::walkProcessed($good));
        $m = M::today($u)['mission'];
        check_same([true, $good], [$m['done'], $m['session_id']]);
        check_same(15, (int) Database::fetchValue("SELECT SUM(points_delta) FROM points_ledger WHERE user_id = :u AND reason_code = 'mission'", ['u' => $u]));
        check_same(1, (int) Database::fetchValue("SELECT COUNT(*) FROM notifications WHERE user_id = :u AND event_type = 'mission_done'", ['u' => $u]));
        check_same(false, M::walkProcessed(play_walk($u, 5000)), 'only once a day');
        check_throws(static fn () => M::reroll($u), HttpException::class, 'no re-draw once done');
        check_same(1, count(M::export($u)));
        M::purgeUser($u);
        check_same([], M::export($u));
    });

    T::test('mission: each check (time, loop, far, moment, place)', function () {
        $u = make_user('mis3');
        $walk = static fn (int $id): array => Database::fetch('SELECT * FROM walking_sessions WHERE id = :i', ['i' => $id]);
        check(M::meets('min30', $walk(play_walk($u, 900, 60, 1900))) && !M::meets('min30', $walk(play_walk($u, 900, 60, 1500))), '30 minutes');
        // A loop: 1 km out along a meridian and back, ending 50 m from the start.
        $loop = play_walk($u, 2000);
        play_points($loop, [[35.3387, 25.1442], [35.3432, 25.1442], [35.3477, 25.1442], [35.3432, 25.1442], [35.33915, 25.1442]]);
        check(M::meets('loop', $walk($loop)), 'ends where it began');
        check(M::meets('far', $walk($loop)), '1 km away at its farthest');
        $line = play_walk($u, 900);
        play_points($line, [[35.3387, 25.1442], [35.3420, 25.1442], [35.3450, 25.1442]]);
        check(!M::meets('loop', $walk($line)) && !M::meets('far', $walk($line)), 'a straight 700 m is neither');
        check(!M::meets('moment', $walk($line)) && !M::meets('place', $walk($line)), 'no moment, no card');
        check(!M::meets('nonsense', $walk($line)), 'unknown code');
    });

    T::test('mission over HTTP: today, draw, re-draw; signed in only', function () {
        $base = rtrim((string) (getenv('TEST_BASE_URL') ?: config('app.url')), '/') . '/api/v1';
        $u = make_user('mish', 'public', 'E2e-mission-pass-1');
        $login = http('POST', $base . '/auth/login', ['email' => user_email($u), 'password' => 'E2e-mission-pass-1', 'device_name' => 'test']);
        $h = ['Authorization' => 'Bearer ' . $login['json']['data']['tokens']['access_token']];
        $today = http('GET', $base . '/missions/today', null, $h);
        check_same(200, $today['status'], $today['body']);
        check_same([null, 15], [$today['json']['data']['mission'], $today['json']['data']['points']]);
        $drawn = http('POST', $base . '/missions/today', null, $h);
        check_same(200, $drawn['status'], $drawn['body']);
        check(in_array($drawn['json']['data']['mission']['code'], M::POOL, true), 'drawn');
        check_same(200, http('POST', $base . '/missions/today/reroll', null, $h)['status']);
        $again = http('POST', $base . '/missions/today/reroll', null, $h);
        check_same([409, 'MISSION_NO_REROLL'], [$again['status'], $again['json']['error']['code'] ?? null]);
        check_same(401, http('GET', $base . '/missions/today')['status']);
    });

    T::test('city battle nudge: the city close behind hears it once, not those who opted out or did not walk', function () use (&$plCityIds) {
        $mk = static function (string $tag) use (&$plCityIds): array {
            $tag .= ' ' . bin2hex(random_bytes(3));
            $id = (int) Database::insert(
                "INSERT INTO cities (country_code, name, name_en, slug, center_lat, center_lng, timezone, is_active, created_at)
                 SELECT country_code, :n, :n2, :slug, center_lat, center_lng, timezone, 1, UTC_TIMESTAMP() FROM cities WHERE id = 1",
                ['n' => 'E2E ' . $tag, 'n2' => 'E2E ' . $tag, 'slug' => 'e2e-pl-' . strtolower(str_replace(' ', '-', $tag))]
            );
            $plCityIds[] = $id;
            return CityService::find($id);
        };
        $lead = $mk('Lead');
        $chase = $mk('Chase');
        // Far above anything in the development database: 5 × 400 km and 5 × 380 km (5% behind).
        $walkers = [];
        foreach ([[$lead, 400000], [$chase, 380000]] as [$city, $m]) {
            for ($i = 0; $i < CR::MIN_WALKERS; $i++) {
                $u = make_user('nud');
                Database::execute('UPDATE user_profiles SET city_id = :c WHERE user_id = :u', ['c' => $city['id'], 'u' => $u]);
                play_walk($u, $m, 3600, 1800, (int) $city['id']);
                $walkers[(int) $city['id']][] = $u;
            }
        }
        $off = $walkers[(int) $chase['id']][0];
        Database::execute('UPDATE user_privacy_settings SET city_battle_nudges = 0 WHERE user_id = :u', ['u' => $off]);
        $idle = make_user('nudidle'); // lives there, never walked
        Database::execute('UPDATE user_profiles SET city_id = :c WHERE user_id = :u', ['c' => $chase['id'], 'u' => $idle]);
        CR::forget();
        Database::execute('DELETE FROM system_state WHERE state_key = :k', ['k' => CR::NUDGE_STATE]);
        $zone = CityService::zone(null);
        $now = new \DateTimeImmutable('now', $zone);
        $evening = $now->setTime(18, 0);
        check_same(0, CR::nudge($now->setTime(10, 0)), 'not in the morning');

        $sent = CR::nudge($evening);
        $got = static fn (int $u): int => (int) Database::fetchValue("SELECT COUNT(*) FROM notifications WHERE user_id = :u AND event_type = 'city_close'", ['u' => $u]);
        check($sent >= CR::MIN_WALKERS - 1, "sent {$sent}");
        check_same(1, $got($walkers[(int) $chase['id']][1]), 'a walker of the city behind');
        check_same(0, $got($off), 'turned off');
        check_same(0, $got($idle), 'did not walk lately');
        check_same(0, $got($walkers[(int) $lead['id']][0]), 'the leader is not nudged');
        $payload = json_decode((string) Database::fetchValue(
            "SELECT payload_json FROM notifications WHERE user_id = :u AND event_type = 'city_close'", ['u' => $walkers[(int) $chase['id']][1]]
        ), true);
        check_same([(string) $lead['name'], 100.0, (int) $chase['id']], [$payload['title'], (float) $payload['gap'], $payload['city']]);
        check_same(0, CR::nudge($evening), 'once a day');
        Database::execute('DELETE FROM system_state WHERE state_key = :k', ['k' => CR::NUDGE_STATE]);
        check_same(0, CR::nudge($evening), 'the next day: everyone was told within the last few days');
        check_same(1, $got($walkers[(int) $chase['id']][1]), 'at most every few days');
    });
} finally {
    cleanup_test_users();
    CR::forget();
    foreach ($plCityIds as $id) {
        Database::execute('DELETE FROM cities WHERE id = :c', ['c' => $id]);
    }
    if ($plState !== null) {
        Database::execute(
            'INSERT INTO system_state (state_key, state_value, updated_at) VALUES (:k, :v, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE state_value = VALUES(state_value)',
            ['k' => CR::NUDGE_STATE, 'v' => $plState]
        );
    } else {
        Database::execute('DELETE FROM system_state WHERE state_key = :k', ['k' => CR::NUDGE_STATE]);
    }
}
