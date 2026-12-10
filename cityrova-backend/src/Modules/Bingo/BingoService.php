<?php

declare(strict_types=1);

namespace Cityrova\Modules\Bingo;

use Cityrova\Core\Database;
use Cityrova\Modules\Challenge\ChallengeService;
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\Notification\NotificationService;
use Cityrova\Modules\Points\AchievementService;
use Cityrova\Modules\Points\PointsService;
use Cityrova\Modules\Social\UserCards;

/**
 * Weekly bingo ("Μπίνγκο της εβδομάδας"): every week everyone gets the same 3×3 card of nine small tasks,
 * all measured from what CITYROVA already records. The centre is always "a walk"; the other eight are
 * picked for the week from the pool below, three about walking, three about company, two about exploring,
 * so the card leads people to parts of the app they have not tried.
 *
 *  - The week runs Monday to Monday in the person's city's time zone.
 *  - Walks count when completed and validated, started inside the week; the other tasks count what the
 *    person did inside the week (a cheer sent, a Moment, an invitation, a post, a drawn route…).
 *  - A square, once done, stays done that week. Each full line (row, column, diagonal) gives bingo_line
 *    points; the full card gives bingo_card points, a notification, and that season's stamp.
 *  - Walking Buddies see how many squares and lines someone has this week, never which ones, unless the
 *    person turns that off (user_privacy_settings.bingo_buddies).
 */
final class BingoService
{
    public const CENTER = 'walk_1';
    /**
     * code => [category, goal, first week]. Distances in metres. Codes are stored nowhere but the app's texts:
     * keep them. A task added later names the first Monday it can appear, so cards already dealt stay the same.
     */
    public const TASKS = [
        'walks_3' => ['walk', 3],
        'km_10' => ['walk', 10000],
        'long_5' => ['walk', 5000],
        'days_3' => ['walk', 3],
        'early' => ['walk', 1],
        'evening' => ['walk', 1],
        'weekend' => ['walk', 2],
        'streak_3' => ['walk', 3],
        'cowalk' => ['social', 1],
        'cheers_3' => ['social', 3],
        'invite' => ['social', 1],
        'group_walk' => ['social', 1],
        'post' => ['social', 1],
        'squad_walk' => ['social', 1],
        'moment' => ['explore', 1],
        'new_area' => ['explore', 1],
        'route' => ['explore', 1],
        'plan' => ['explore', 1],
        'tour_stop' => ['explore', 1],
        'cards_2' => ['explore', 2, '2026-12-14'],
    ];
    public const PICK = ['walk' => 3, 'social' => 3, 'explore' => 2];
    /** The eight lines of a 3×3 card, by square (0 1 2 / 3 4 5 / 6 7 8). */
    public const LINES = [[0, 1, 2], [3, 4, 5], [6, 7, 8], [0, 3, 6], [1, 4, 7], [2, 5, 8], [0, 4, 8], [2, 4, 6]];
    public const FULL = 0x1FF;
    /** A walk counts for "early" and "evening" from this distance; early 04:00–07:59, evening 19:00–23:59. */
    public const TIMED_MIN_METERS = 1000;

    /** The week's card: nine task codes in square order, the same for everyone that week. */
    public static function card(string $week): array
    {
        $picked = [];
        foreach (self::PICK as $category => $n) {
            $codes = array_keys(array_filter(self::TASKS, static fn ($t) => $t[0] === $category && ($t[2] ?? '') <= $week));
            usort($codes, static fn ($a, $b) => strcmp(md5("cityrova-bingo:{$week}:{$a}"), md5("cityrova-bingo:{$week}:{$b}")));
            $picked = array_merge($picked, array_slice($codes, 0, $n));
        }
        usort($picked, static fn ($a, $b) => strcmp(md5("cityrova-square:{$week}:{$a}"), md5("cityrova-square:{$week}:{$b}")));
        array_splice($picked, 4, 0, [self::CENTER]);
        return $picked;
    }

    /**
     * Works out the person's card for the week now and stores it. New lines and a full card are paid
     * (once each); a full card sends one notification. Returns the card with progress, or null for an
     * account that is not active.
     */
    public static function refresh(int $userId, bool $notify = true, ?int $at = null): ?array
    {
        if (Database::fetchValue("SELECT 1 FROM users WHERE id = :u AND status = 'active'", ['u' => $userId]) === null) {
            return null;
        }
        $zone = CityService::zoneOfUser($userId);
        $week = self::weekStart($zone, $at);
        $codes = self::card($week);
        $values = self::measure($userId, $week, $zone, $codes);
        $old = Database::fetch('SELECT * FROM bingo_cards WHERE user_id = :u AND week_start = :w', ['u' => $userId, 'w' => $week]);
        $done = (int) ($old['done_mask'] ?? 0);
        foreach ($codes as $i => $code) {
            if ($values[$code] >= self::goal($code)) {
                $done |= 1 << $i;
            }
        }
        $lines = self::lines($done);
        Database::execute(
            'INSERT INTO bingo_cards (user_id, week_start, done_mask, lines_mask, updated_at) VALUES (:u, :w, :d, :l, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE done_mask = done_mask | VALUES(done_mask), lines_mask = lines_mask | VALUES(lines_mask), updated_at = UTC_TIMESTAMP()',
            ['u' => $userId, 'w' => $week, 'd' => $done, 'l' => $lines]
        );
        $before = (int) ($old['lines_mask'] ?? 0);
        $paid = false;
        foreach (self::LINES as $i => $_) {
            if (($lines & (1 << $i)) && !($before & (1 << $i))) {
                PointsService::award($userId, 'bingo_line', 'bingo', null, $week . ':' . $i);
                $paid = true;
            }
        }
        if ($done === self::FULL && Database::execute(
            'UPDATE bingo_cards SET full_at = UTC_TIMESTAMP() WHERE user_id = :u AND week_start = :w AND full_at IS NULL',
            ['u' => $userId, 'w' => $week]
        ) > 0) {
            PointsService::award($userId, 'bingo_card', 'bingo', null, $week);
            $paid = true;
            if ($notify) {
                NotificationService::notify($userId, 'bingo_full', null, ['week' => $week, 'season' => self::season($week)['key']]);
            }
        }
        return ['week' => $week, 'zone' => $zone, 'codes' => $codes, 'values' => $values, 'done' => $done, 'lines' => $lines, 'paid' => $paid];
    }

    /** GET /bingo: this week's card with progress, what is new to celebrate, the season stamps and buddies' counts. */
    public static function show(int $userId): array
    {
        $card = self::refresh($userId);
        // New lines and full cards are points that can unlock achievements. Bingo is fresh already.
        if ($card['paid']) {
            AchievementService::check($userId, true, false);
        }
        $row = Database::fetch('SELECT * FROM bingo_cards WHERE user_id = :u AND week_start = :w', ['u' => $userId, 'w' => $card['week']]);
        $done = (int) $row['done_mask'];
        $lines = (int) $row['lines_mask'];
        $end = (new \DateTimeImmutable($card['week'] . ' 00:00:00', $card['zone']))->modify('+7 days');
        $squares = [];
        foreach ($card['codes'] as $i => $code) {
            $goal = self::goal($code);
            $squares[] = [
                'code' => $code,
                'category' => $code === self::CENTER ? 'walk' : self::TASKS[$code][0],
                'goal' => $goal,
                'progress' => ($done & (1 << $i)) ? $goal : min($goal, (int) $card['values'][$code]),
                'done' => (bool) ($done & (1 << $i)),
            ];
        }
        $previous = (new \DateTimeImmutable($card['week']))->modify('-7 days')->format('Y-m-d');
        $last = Database::fetch('SELECT done_mask, lines_mask, full_at FROM bingo_cards WHERE user_id = :u AND week_start = :w', ['u' => $userId, 'w' => $previous]);
        return [
            'week_start' => $card['week'],
            'ends_at' => iso8601($end->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')),
            'days_left' => max(1, (int) ceil(($end->getTimestamp() - time()) / 86400)),
            'squares' => $squares,
            'lines' => self::bits($lines),
            'new_lines' => self::bits($lines & ~(int) $row['seen_lines_mask']),
            'full' => $row['full_at'] !== null,
            'full_new' => $row['full_at'] !== null && !(int) $row['seen_full'],
            'points' => ['line' => PointsService::RULES['bingo_line'][0], 'card' => PointsService::RULES['bingo_card'][0]],
            'season' => self::season($card['week']),
            'stamps' => self::stamps($userId),
            'last_week' => $last ? ['squares' => self::count((int) $last['done_mask']), 'lines' => self::count((int) $last['lines_mask']), 'full' => $last['full_at'] !== null] : null,
            'buddies' => self::buddies($userId, $card['week']),
            'show_to_buddies' => (bool) Database::fetchValue('SELECT bingo_buddies FROM user_privacy_settings WHERE user_id = :u', ['u' => $userId]),
        ];
    }

    /** GET /bingo?brief=1: the Feed's small card, how far the week's card is, without the buddies and the stamps. */
    public static function brief(int $userId): array
    {
        $card = self::refresh($userId);
        if ($card['paid']) {
            AchievementService::check($userId, true, false);
        }
        $row = Database::fetch('SELECT * FROM bingo_cards WHERE user_id = :u AND week_start = :w', ['u' => $userId, 'w' => $card['week']]);
        $end = (new \DateTimeImmutable($card['week'] . ' 00:00:00', $card['zone']))->modify('+7 days');
        return [
            'week_start' => $card['week'],
            'days_left' => max(1, (int) ceil(($end->getTimestamp() - time()) / 86400)),
            'squares' => self::count((int) $row['done_mask']),
            'lines' => self::count((int) $row['lines_mask']),
            'full' => $row['full_at'] !== null,
            'to_celebrate' => ((int) $row['lines_mask'] & ~(int) $row['seen_lines_mask']) !== 0 || ($row['full_at'] !== null && !(int) $row['seen_full']),
            'done' => array_map(static fn (int $i): bool => (bool) ((int) $row['done_mask'] & (1 << $i)), range(0, 8)),
        ];
    }

    /** POST /bingo/seen: the app celebrated this week's lines (and full card). */
    public static function markSeen(int $userId): array
    {
        $week = self::weekStart(CityService::zoneOfUser($userId));
        $n = Database::execute(
            'UPDATE bingo_cards SET seen_lines_mask = lines_mask, seen_full = (full_at IS NOT NULL) WHERE user_id = :u AND week_start = :w',
            ['u' => $userId, 'w' => $week]
        );
        return ['seen' => $n > 0];
    }

    /**
     * The value of each task for the person's week. Walk tasks come from one read of the week's validated
     * walks; the rest from what the person did in the week.
     * @param list<string> $codes
     */
    public static function measure(int $userId, string $week, \DateTimeZone $zone, array $codes): array
    {
        $start = new \DateTimeImmutable($week . ' 00:00:00', $zone);
        $utc = new \DateTimeZone('UTC');
        $a = $start->setTimezone($utc)->format('Y-m-d H:i:s');
        $b = $start->modify('+7 days')->setTimezone($utc)->format('Y-m-d H:i:s');
        $range = ['u' => $userId, 'a' => $a, 'b' => $b];
        $walks = Database::fetchAll(
            "SELECT id, started_at, distance_meters, active_duration_seconds FROM walking_sessions
             WHERE user_id = :u AND status = 'completed' AND validation_status = 'valid' AND started_at >= :a AND started_at < :b",
            $range
        );
        $local = array_map(static fn ($w) => (new \DateTimeImmutable($w['started_at'] . ' UTC'))->setTimezone($zone), $walks);
        $count = static fn (string $sql, array $p = []): int => (int) Database::fetchValue($sql, $p + $range);
        $out = [];
        foreach ($codes as $code) {
            $out[$code] = match ($code) {
                'walk_1', 'walks_3' => count($walks),
                'km_10' => ChallengeService::measure('distance', $walks),
                'long_5' => $walks ? max(array_map(static fn ($w) => (int) $w['distance_meters'], $walks)) : 0,
                'days_3' => ChallengeService::measure('active_days', $walks, $zone),
                'streak_3' => ChallengeService::measure('streak_days', $walks, $zone),
                'early' => self::timed($walks, $local, 4, 8),
                'evening' => self::timed($walks, $local, 19, 24),
                'weekend' => count(array_unique(array_filter(array_map(static fn ($t) => (int) $t->format('N') >= 6 ? $t->format('Y-m-d') : null, $local)))),
                'cowalk' => $count(
                    "SELECT COUNT(*) FROM walk_session_companions c JOIN walking_sessions s ON s.id = c.session_id
                     WHERE c.status = 'accepted' AND s.status = 'completed' AND s.validation_status = 'valid'
                       AND (s.user_id = :u OR c.companion_user_id = :u2) AND s.started_at >= :a AND s.started_at < :b",
                    ['u2' => $userId]
                ),
                'cheers_3' => $count('SELECT COUNT(*) FROM walk_cheers WHERE sender_user_id = :u AND created_at >= :a AND created_at < :b'),
                'invite' => $count("SELECT COUNT(*) FROM walk_pings WHERE user_id = :u AND status <> 'removed' AND created_at >= :a AND created_at < :b"),
                'group_walk' => $count("SELECT COUNT(*) FROM points_ledger WHERE user_id = :u AND reason_code = 'group_walk' AND created_at >= :a AND created_at < :b"),
                'post' => $count("SELECT COUNT(*) FROM posts WHERE user_id = :u AND deleted_at IS NULL AND moderation_status <> 'removed' AND created_at >= :a AND created_at < :b"),
                // A walk this week while in a squad.
                'squad_walk' => $walks ? (int) Database::fetchValue(
                    "SELECT COUNT(*) FROM squad_members m JOIN squads q ON q.id = m.squad_id AND q.status = 'active'
                     WHERE m.user_id = :u AND m.status = 'active' AND m.joined_at < :b",
                    ['u' => $userId, 'b' => $b]
                ) : 0,
                'moment' => $count('SELECT COUNT(*) FROM walk_moments WHERE user_id = :u AND created_at >= :a AND created_at < :b'),
                // A city area (res-9 cell) walked this week that the person had never walked before it.
                'new_area' => (int) Database::fetchValue(
                    'SELECT COUNT(DISTINCT v.city_cell_id) FROM user_heatmap_visits v
                     WHERE v.user_id = :u AND v.visit_date >= :d1 AND v.visit_date < :d2
                       AND NOT EXISTS (SELECT 1 FROM user_heatmap_visits o WHERE o.user_id = :u2 AND o.city_cell_id = v.city_cell_id AND o.visit_date < :d3)',
                    ['u' => $userId, 'u2' => $userId, 'd1' => $week, 'd2' => $start->modify('+7 days')->format('Y-m-d'), 'd3' => $week]
                ),
                'route' => $count('SELECT COUNT(*) FROM planned_route_attempts WHERE user_id = :u AND walked_at >= :a AND walked_at < :b'),
                'plan' => $count('SELECT COUNT(*) FROM planned_routes WHERE user_id = :u AND created_at >= :a AND created_at < :b'),
                'tour_stop' => $count('SELECT COUNT(*) FROM tour_stop_unlocks WHERE user_id = :u AND unlocked_at >= :a AND unlocked_at < :b'),
                // Place cards a walk unlocked this week (not those added from walks made before a city's places came).
                'cards_2' => $count('SELECT COUNT(*) FROM user_place_cards WHERE user_id = :u AND session_id IS NOT NULL AND unlocked_at >= :a AND unlocked_at < :b'),
                default => 0,
            };
        }
        return $out;
    }

    /** Monday of the week in the zone ('Y-m-d'). */
    public static function weekStart(\DateTimeZone $zone, ?int $at = null): string
    {
        return (new \DateTimeImmutable('@' . ($at ?? time())))->setTimezone($zone)->modify('monday this week')->format('Y-m-d');
    }

    /** The season a week belongs to (by its Monday): winter is December to February, named by both years. */
    public static function season(string $week): array
    {
        $year = (int) substr($week, 0, 4);
        $month = (int) substr($week, 5, 2);
        $name = ['winter', 'winter', 'spring', 'spring', 'spring', 'summer', 'summer', 'summer', 'autumn', 'autumn', 'autumn', 'winter'][$month - 1];
        if ($name === 'winter' && $month <= 2) {
            $year--;
        }
        return ['key' => $year . '-' . $name, 'name' => $name, 'year' => $year];
    }

    /** Season stamps: each season the person filled at least one card in, newest first, with how many. */
    public static function stamps(int $userId): array
    {
        $out = [];
        foreach (Database::fetchAll(
            'SELECT week_start FROM bingo_cards WHERE user_id = :u AND full_at IS NOT NULL ORDER BY week_start DESC',
            ['u' => $userId]
        ) as $r) {
            $s = self::season($r['week_start']);
            $out[$s['key']] ??= $s + ['cards' => 0];
            $out[$s['key']]['cards']++;
        }
        return array_values($out);
    }

    /** Buddies who show their bingo: how many squares and lines this week, never which ones. */
    public static function buddies(int $viewerId, string $week): array
    {
        $rows = Database::fetchAll(
            "SELECT b.user_id, b.done_mask, b.lines_mask, b.full_at FROM bingo_cards b
             JOIN user_follows f1 ON f1.follower_user_id = :v1 AND f1.followed_user_id = b.user_id AND f1.status = 'accepted'
             JOIN user_follows f2 ON f2.follower_user_id = b.user_id AND f2.followed_user_id = :v2 AND f2.status = 'accepted'
             JOIN user_privacy_settings p ON p.user_id = b.user_id AND p.bingo_buddies = 1
             JOIN users u ON u.id = b.user_id AND u.status = 'active'
             WHERE b.week_start = :w AND b.done_mask > 0
             ORDER BY b.full_at IS NULL, b.updated_at DESC LIMIT 100",
            ['v1' => $viewerId, 'v2' => $viewerId, 'w' => $week]
        );
        $cards = UserCards::load(array_map(static fn ($r) => (int) $r['user_id'], $rows));
        $out = array_map(static fn (array $r): array => [
            'user' => $cards[(int) $r['user_id']] ?? UserCards::unknown((int) $r['user_id']),
            'squares' => self::count((int) $r['done_mask']),
            'lines' => self::count((int) $r['lines_mask']),
            'full' => $r['full_at'] !== null,
        ], $rows);
        usort($out, static fn ($x, $y) => [$y['full'], $y['lines'], $y['squares']] <=> [$x['full'], $x['lines'], $x['squares']]);
        return array_slice($out, 0, 20);
    }

    public static function export(int $userId): array
    {
        return array_map(static fn (array $r): array => [
            'week_start' => $r['week_start'],
            'squares' => self::count((int) $r['done_mask']),
            'lines' => self::count((int) $r['lines_mask']),
            'full_at' => iso8601($r['full_at']),
        ], Database::fetchAll('SELECT * FROM bingo_cards WHERE user_id = :u ORDER BY week_start', ['u' => $userId]));
    }

    public static function purgeUser(int $userId): void
    {
        Database::execute('DELETE FROM bingo_cards WHERE user_id = :u', ['u' => $userId]);
    }

    public static function goal(string $code): int
    {
        return $code === self::CENTER ? 1 : self::TASKS[$code][1];
    }

    /** The lines a set of done squares makes, as a bit mask. */
    public static function lines(int $done): int
    {
        $mask = 0;
        foreach (self::LINES as $i => $squares) {
            if (array_reduce($squares, static fn (bool $all, int $s): bool => $all && ($done & (1 << $s)), true)) {
                $mask |= 1 << $i;
            }
        }
        return $mask;
    }

    /** @param list<\DateTimeImmutable> $local the walks' local start times, in the same order */
    private static function timed(array $walks, array $local, int $from, int $to): int
    {
        $n = 0;
        foreach ($walks as $i => $w) {
            $hour = (int) $local[$i]->format('G');
            if ((int) $w['distance_meters'] >= self::TIMED_MIN_METERS && $hour >= $from && $hour < $to) {
                $n++;
            }
        }
        return $n;
    }

    private static function bits(int $mask): array
    {
        return array_values(array_filter(array_keys(self::LINES), static fn (int $i): bool => (bool) ($mask & (1 << $i))));
    }

    private static function count(int $mask): int
    {
        return substr_count(decbin($mask), '1');
    }
}
