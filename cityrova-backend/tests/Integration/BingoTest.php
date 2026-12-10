<?php

declare(strict_types=1);

/*
 * Weekly bingo: the card (the same for everyone in a week, the walk in the centre, three walking, three
 * company and two exploring squares), the lines, the seasons; each task measured from what was recorded
 * in the week, in the person's time zone; a square once done stays done; lines and the full card paid once,
 * the full card announced; what is new to celebrate; buddies see counts only, and only when the person
 * allows it; export and deletion. Over HTTP: the card, seen, the setting, signed in only.
 */

use Cityrova\Core\Database;
use Cityrova\Modules\Bingo\BingoService as B;
use Cityrova\Modules\Points\AchievementService;
use Cityrova\Modules\Social\GraphService;

require_once dirname(__DIR__) . '/Support/fixtures.php';
require_once dirname(__DIR__) . '/Support/http.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: integration tests run only with APP_ENV=development)\n";
    return;
}

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();

/** A finished walk at a UTC time ('Y-m-d H:i:s'). */
function bg_walk(int $userId, int $metres, string $utc, string $validation = 'valid'): int
{
    return Database::insert(
        "INSERT INTO walking_sessions (user_id, client_session_id, status, finish_reason, started_at, finished_at, last_activity_at,
            active_duration_seconds, distance_meters, visibility, validation_status, city_id, created_at, updated_at)
         VALUES (:u, :c, 'completed', 'user', :s, :s2, :s3, 1800, :d, 'private', :v, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        ['u' => $userId, 'c' => 'e2e-bg-' . bin2hex(random_bytes(6)), 's' => $utc, 's2' => $utc, 's3' => $utc, 'd' => $metres, 'v' => $validation]
    );
}

$points = static fn (int $u, string $reason): array => array_map('intval', array_column(Database::fetchAll(
    'SELECT points_delta FROM points_ledger WHERE user_id = :u AND reason_code = :r ORDER BY id', ['u' => $u, 'r' => $reason]
), 'points_delta'));

try {
    T::test('the card: the same all week, the walk in the centre, 3 walking + 3 company + 2 exploring; lines and seasons', function () {
        $card = B::card('2026-12-07');
        check_same($card, B::card('2026-12-07'), 'the same for everyone');
        check_same(9, count(array_unique($card)));
        check_same('walk_1', $card[4]);
        $by = array_count_values(array_map(static fn ($c) => B::TASKS[$c][0], array_values(array_diff($card, ['walk_1']))));
        ksort($by);
        check_same(['explore' => 2, 'social' => 3, 'walk' => 3], $by);
        $differs = false;
        foreach (['2026-12-14', '2026-12-21', '2026-12-28'] as $w) {
            $differs = $differs || B::card($w) !== $card;
        }
        check($differs, 'the card changes from week to week');

        check_same(0, B::lines(0b000010000));
        check_same(1 << 0, B::lines(0b000000111), 'top row');
        check_same((1 << 1) | (1 << 4) | (1 << 6), B::lines(0b000111000 | 0b010010010 | 0b100010001), 'middle row, middle column, one diagonal');
        check_same(0xFF, B::lines(B::FULL), 'a full card has all eight');

        check_same('2026-winter', B::season('2026-12-07')['key']);
        check_same('2026-winter', B::season('2027-02-22')['key'], 'January and February belong to the winter that began in December');
        check_same('2027-spring', B::season('2027-03-01')['key']);
        check_same('2027-autumn', B::season('2027-11-29')['key']);
    });

    T::test('tasks: measured inside the week in the person\'s zone, valid walks only', function () {
        $u = make_user('bga');
        $other = make_user('bgb');
        $zone = new DateTimeZone('Europe/Athens');
        // The week of Monday 2 November 2026; Athens is UTC+2 then.
        $w1 = bg_walk($u, 1500, '2026-11-02 04:30:00');   // Mon 06:30: early
        bg_walk($u, 800, '2026-11-02 18:00:00');           // Mon 20:00: too short for "evening"
        bg_walk($u, 5200, '2026-11-03 18:30:00');          // Tue 20:30: evening, a long one
        bg_walk($u, 2000, '2026-11-07 08:00:00');          // Sat
        bg_walk($u, 1500, '2026-11-08 21:30:00');          // Sun 23:30: evening, weekend
        bg_walk($u, 9000, '2026-11-04 10:00:00', 'suspicious');
        bg_walk($u, 3000, '2026-11-08 22:30:00');          // Mon 9 Nov 00:30 in Athens: next week
        bg_walk($u, 3000, '2026-11-01 21:59:00');          // Sun 1 Nov 23:59 in Athens: last week

        // Company and exploring, inside and outside the week.
        $theirs = bg_walk($other, 2000, '2026-11-04 08:00:00');
        foreach (['2026-11-04 09:00:00', '2026-11-05 09:00:00', '2026-11-10 09:00:00'] as $at) {
            Database::execute("INSERT INTO walk_cheers (session_id, sender_user_id, cheer_type, created_at) VALUES (:s, :u, 'clap', :t)", ['s' => $theirs, 'u' => $u, 't' => $at]);
        }
        Database::execute(
            "INSERT INTO walk_session_companions (session_id, companion_user_id, status, created_at) VALUES (:s, :u, 'accepted', '2026-11-04 08:00:00')",
            ['s' => $theirs, 'u' => $u]
        );
        Database::execute(
            "INSERT INTO walk_pings (user_id, message, status, expires_at, created_at) VALUES (:u, 'E2E', 'cancelled', '2026-11-06 10:00:00', '2026-11-06 08:00:00')",
            ['u' => $u]
        );
        Database::execute(
            "INSERT INTO walk_moments (session_id, user_id, taken_at, created_at) VALUES (:s, :u, '2026-11-02 05:00:00', '2026-11-02 05:00:00')",
            ['s' => $w1, 'u' => $u]
        );
        // Cell 7 was walked before the week, cell 8 for the first time in it.
        foreach ([[7, '2026-10-20'], [7, '2026-11-03'], [8, '2026-11-03'], [8, '2026-11-07']] as $i => [$cell, $day]) {
            Database::execute(
                'INSERT INTO user_heatmap_visits (user_id, session_id, h3_cell_id, city_cell_id, visit_date, visit_count, is_shareable) VALUES (:u, :s, :h, :c, :d, 1, 0)',
                ['u' => $u, 's' => $w1, 'h' => 900000 + $i, 'c' => 99000 + $cell, 'd' => $day]
            );
        }

        $codes = array_merge(['walk_1'], array_keys(B::TASKS));
        $v = B::measure($u, '2026-11-02', $zone, $codes);
        check_same(
            ['walk_1' => 5, 'walks_3' => 5, 'km_10' => 11000, 'long_5' => 5200, 'days_3' => 4, 'early' => 1, 'evening' => 2, 'weekend' => 2, 'streak_3' => 2],
            array_intersect_key($v, array_flip(['walk_1', 'walks_3', 'km_10', 'long_5', 'days_3', 'early', 'evening', 'weekend', 'streak_3']))
        );
        check_same(
            ['cowalk' => 1, 'cheers_3' => 2, 'invite' => 1, 'group_walk' => 0, 'post' => 0, 'squad_walk' => 0, 'moment' => 1, 'new_area' => 1, 'route' => 0, 'plan' => 0, 'tour_stop' => 0],
            array_intersect_key($v, array_flip(['cowalk', 'cheers_3', 'invite', 'group_walk', 'post', 'squad_walk', 'moment', 'new_area', 'route', 'plan', 'tour_stop']))
        );
        check_same(1, B::measure($other, '2026-11-02', $zone, ['cowalk'])['cowalk'], 'the walker had company too');
    });

    T::test('this week: squares stay done, lines and the full card paid once, announced, celebrated once', function () use ($points) {
        $u = make_user('bgc');
        $week = B::weekStart(new DateTimeZone('Europe/Athens'));
        $card = B::card($week);
        // Everything but the centre already done this week; then one walk fills the card.
        Database::execute(
            'INSERT INTO bingo_cards (user_id, week_start, done_mask, lines_mask, updated_at) VALUES (:u, :w, :d, :l, UTC_TIMESTAMP())',
            ['u' => $u, 'w' => $week, 'd' => B::FULL & ~(1 << 4), 'l' => B::lines(B::FULL & ~(1 << 4))]
        );
        $before = B::lines(B::FULL & ~(1 << 4));
        $first = B::show($u);
        check_same(false, $first['squares'][4]['done']);
        check_same(substr_count(decbin($before), '1'), count($first['lines']));

        bg_walk($u, 1200, gmdate('Y-m-d H:i:s', time() - 60));
        $full = B::show($u);
        check_same(true, $full['full']);
        check_same(true, $full['full_new']);
        check_same(8, count($full['lines']));
        check_same(8 - count($first['lines']), count(array_diff($full['new_lines'], $first['new_lines'])), 'the new lines are to celebrate');
        check_same($card, array_column($full['squares'], 'code'));
        check_same(true, $full['squares'][4]['done']);
        $newLines = 8 - substr_count(decbin($before), '1');
        check_same(array_fill(0, $newLines, 10), $points($u, 'bingo_line'), 'each new line once');
        check_same([50], $points($u, 'bingo_card'));
        check_same(1, (int) Database::fetchValue("SELECT COUNT(*) FROM notifications WHERE user_id = :u AND event_type = 'bingo_full'", ['u' => $u]));
        check_same($full['season']['key'], $full['stamps'][0]['key']);
        check_same(1, $full['stamps'][0]['cards']);
        check((bool) Database::fetchValue("SELECT 1 FROM user_achievements WHERE user_id = :u AND code = 'bingo_full'", ['u' => $u]), 'bingo badge');

        // Again: nothing paid twice, nothing announced twice. Deleting the walk takes nothing back.
        Database::execute('DELETE FROM walking_sessions WHERE user_id = :u', ['u' => $u]);
        AchievementService::check($u);
        $again = B::show($u);
        check_same(true, $again['full']);
        check_same([50], $points($u, 'bingo_card'));
        check_same($newLines, count($points($u, 'bingo_line')));
        B::markSeen($u);
        $seen = B::show($u);
        check_same([[], false], [$seen['new_lines'], $seen['full_new']]);
    });

    T::test('buddies: counts only, only Walking Buddies, only when the person allows it; export and deletion', function () {
        $a = make_user('bgd');
        $b = make_user('bge');
        $c = make_user('bgf');
        $stranger = make_user('bgg');
        foreach ([[$a, $b], [$a, $c]] as [$x, $y]) {
            GraphService::follow($x, $y);
            GraphService::follow($y, $x);
        }
        GraphService::follow($a, $stranger); // one way: not a buddy
        $week = B::weekStart(new DateTimeZone('Europe/Athens'));
        foreach ([[$b, 0b000000111], [$c, 0b000010000], [$stranger, 0b111111111]] as [$u, $mask]) {
            Database::execute(
                'INSERT INTO bingo_cards (user_id, week_start, done_mask, lines_mask, updated_at) VALUES (:u, :w, :d, :l, UTC_TIMESTAMP())',
                ['u' => $u, 'w' => $week, 'd' => $mask, 'l' => B::lines($mask)]
            );
        }
        $list = B::buddies($a, $week);
        check_same([$b, $c], array_map(static fn ($r) => $r['user']['id'], $list), 'buddies only, most lines first');
        check_same(['squares' => 3, 'lines' => 1, 'full' => false], array_diff_key($list[0], ['user' => 1]));
        check(!isset($list[0]['squares_done']) && !isset($list[0]['codes']), 'never which squares');
        Database::execute('UPDATE user_privacy_settings SET bingo_buddies = 0 WHERE user_id = :u', ['u' => $b]);
        check_same([$c], array_map(static fn ($r) => $r['user']['id'], B::buddies($a, $week)), 'B hid it');
        GraphService::block($a, $c);
        check_same([], B::buddies($a, $week), 'a block ends the buddy link');

        check_same(3, B::export($b)[0]['squares']);
        B::purgeUser($b);
        check_same([], B::export($b));
    });

    T::test('bingo over HTTP: the card, seen, the privacy setting; signed in only', function () {
        $base = rtrim((string) (getenv('TEST_BASE_URL') ?: config('app.url')), '/') . '/api/v1';
        $u = make_user('bgh', 'public', 'E2e-bingo-pass-1');
        $login = http('POST', $base . '/auth/login', ['email' => user_email($u), 'password' => 'E2e-bingo-pass-1', 'device_name' => 'test']);
        $h = ['Authorization' => 'Bearer ' . $login['json']['data']['tokens']['access_token']];
        $card = http('GET', $base . '/bingo', null, $h);
        check_same(200, $card['status'], $card['body']);
        check_same(9, count($card['json']['data']['squares']));
        check_same(true, $card['json']['data']['show_to_buddies']);
        $brief = http('GET', $base . '/bingo?brief=1', null, $h)['json']['data'];
        check_same([0, 0, false, 9], [$brief['squares'], $brief['lines'], $brief['full'], count($brief['done'])]);
        check_same(200, http('POST', $base . '/bingo/seen', [], $h)['status']);
        $p = http('PATCH', $base . '/profile/me/privacy', ['bingo_buddies' => false], $h);
        check_same(200, $p['status'], $p['body']);
        check_same(false, http('GET', $base . '/bingo', null, $h)['json']['data']['show_to_buddies']);
        check_same(401, http('GET', $base . '/bingo')['status']);
    });
} finally {
    cleanup_test_users();
}
