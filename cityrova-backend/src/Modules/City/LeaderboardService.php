<?php

declare(strict_types=1);

namespace Cityrova\Modules\City;

use Cityrova\Core\Database;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Modules\Points\AchievementService;
use Cityrova\Modules\Walk\TourService;

/**
 * The city page's ranking and "this month" numbers.
 *
 * Ranking: the month's (or all-time) kilometres of validated walks walked in the city, by people who
 * opted in (Settings or Discover) under a pseudonym that is never their name or username. It is
 * published only once at least MIN_WALKERS people are in it, so a lone walker is never on show.
 * Months follow the city's time zone. Suspended and deleted accounts drop out at once.
 *
 * City numbers (all walkers, opted in or not): total kilometres and walkers this month, shown only
 * with MIN_WALKERS distinct walkers, and the tour completed most this month (from MIN_TOUR walkers).
 *
 * At the start of each month the top 3 of every city whose ranking was published are recorded
 * (city_leaderboard_winners), which unlocks the "City ambassador" achievement.
 *
 * Cities against each other: CityRankingService.
 */
final class LeaderboardService
{
    public const MIN_WALKERS = 5;
    public const TOP = 20;
    public const MIN_TOUR = 3;
    /** 3–20 characters: letters and digits of any script, with spaces, dots, dashes or underscores inside. */
    private const NAME = '/^[\p{L}\p{N}](?:[\p{L}\p{N} ._-]{1,18})[\p{L}\p{N}]$/u';
    private const STATE = 'leaderboard.winners_month';

    /** [start UTC, end UTC, 'Y-m'] of a month in the city's time zone; $month null means the current one. */
    public static function monthRange(array $city, ?string $month = null): array
    {
        $zone = CityService::zone($city['timezone'] ?? null);
        $start = $month !== null
            ? new \DateTimeImmutable($month . '-01 00:00:00', $zone)
            : (new \DateTimeImmutable('now', $zone))->modify('first day of this month')->setTime(0, 0);
        $end = $start->modify('first day of next month');
        $utc = new \DateTimeZone('UTC');
        return [$start->setTimezone($utc)->format('Y-m-d H:i:s'), $end->setTimezone($utc)->format('Y-m-d H:i:s'), $start->format('Y-m')];
    }

    /**
     * The ranking of a city. $period: month | all.
     * @return array{period:string, month:?string, published:bool, top:list<array{rank:int,name:string,km:float,walks:int,points:int}>}
     */
    public static function city(array $city, string $period = 'month'): array
    {
        $period = $period === 'all' ? 'all' : 'month';
        [$from, $to, $month] = $period === 'month' ? self::monthRange($city) : ['2000-01-01 00:00:00', '9999-12-31 00:00:00', null];
        $rows = self::rows((int) $city['id'], $from, $to);
        $published = count($rows) >= self::MIN_WALKERS;
        $top = $published ? array_slice($rows, 0, self::TOP) : [];
        $points = self::points(array_column($top, 'user_id'), $from, $to);
        return [
            'period' => $period,
            'month' => $month,
            'published' => $published,
            'min_walkers' => self::MIN_WALKERS,
            'top' => array_map(static fn (array $r): array => [
                'rank' => $r['rank'],
                'name' => $r['name'],
                'km' => round($r['meters'] / 1000, 1),
                'walks' => $r['walks'],
                'points' => $points[$r['user_id']] ?? 0,
            ], $top),
        ];
    }

    /** GET /leaderboard: the city's ranking this month plus where the signed-in person stands. */
    public static function forUser(int $userId, ?int $cityId): array
    {
        $cityId ??= (int) (Database::fetchValue('SELECT city_id FROM user_profiles WHERE user_id = :u', ['u' => $userId]) ?: 0);
        $city = $cityId ? CityService::find($cityId) : null;
        if (!$city) {
            return ['city' => null, 'ranking' => null, 'me' => self::settings($userId) + ['rank' => null, 'km' => 0.0], 'web_url' => null,
                'city_rank' => null, 'cities_url' => absolute_url('/explore/ranking')];
        }
        [$from, $to] = self::monthRange($city);
        $rows = self::rows((int) $city['id'], $from, $to);
        $mine = null;
        foreach ($rows as $r) {
            if ($r['user_id'] === $userId) {
                $mine = $r;
                break;
            }
        }
        // My own kilometres this month count even when I am not in the ranking.
        $meters = $mine['meters'] ?? (int) Database::fetchValue(
            "SELECT COALESCE(SUM(distance_meters), 0) FROM walking_sessions WHERE user_id = :u AND city_id = :c
             AND status = 'completed' AND validation_status = 'valid' AND started_at >= :a AND started_at < :b",
            ['u' => $userId, 'c' => $city['id'], 'a' => $from, 'b' => $to]
        );
        return [
            'city' => CityService::toApi($city),
            'ranking' => self::city($city),
            'me' => self::settings($userId) + [
                'rank' => $mine !== null && count($rows) >= self::MIN_WALKERS ? $mine['rank'] : null,
                'km' => round($meters / 1000, 1),
            ],
            'web_url' => absolute_url('/explore/' . $city['slug']) . '#ranking',
            // City vs city: where the person's city stands this month (null under MIN_WALKERS walkers).
            'city_rank' => CityRankingService::positionOf((int) $city['id']),
            'cities_url' => absolute_url('/explore/ranking'),
        ];
    }

    /** @return array{opted_in:bool, name:?string} */
    public static function settings(int $userId): array
    {
        $row = Database::fetch('SELECT leaderboard_opt_in, leaderboard_name FROM user_privacy_settings WHERE user_id = :u', ['u' => $userId]);
        return ['opted_in' => (bool) ($row['leaderboard_opt_in'] ?? false), 'name' => $row['leaderboard_name'] ?? null];
    }

    /**
     * The checked columns for UserService::updatePrivacy: a pseudonym of 3–20 characters, not taken by
     * someone else as a pseudonym or a username; joining needs one (given now or saved before).
     * @return array<string, int|string|null>
     */
    public static function validate(int $userId, array $input): array
    {
        $out = [];
        if (array_key_exists('leaderboard_name', $input)) {
            $name = trim(preg_replace('/\s+/u', ' ', (string) ($input['leaderboard_name'] ?? '')) ?? '');
            if ($name === '') {
                $out['leaderboard_name'] = null;
            } elseif (!preg_match(self::NAME, $name)) {
                throw new ValidationException(['leaderboard_name' => __('leaderboard.name_invalid')]);
            } elseif (
                Database::fetchValue('SELECT 1 FROM user_privacy_settings WHERE leaderboard_name = :n AND user_id <> :u', ['n' => $name, 'u' => $userId])
                || Database::fetchValue('SELECT 1 FROM user_profiles WHERE username = :n AND user_id <> :u', ['n' => mb_strtolower($name), 'u' => $userId])
            ) {
                throw new ValidationException(['leaderboard_name' => __('leaderboard.name_taken')]);
            } else {
                $out['leaderboard_name'] = $name;
            }
        }
        if (array_key_exists('leaderboard_opt_in', $input)) {
            $on = filter_var($input['leaderboard_opt_in'], FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
            if ($on === null) {
                throw new ValidationException(['leaderboard_opt_in' => __('validation.bool')]);
            }
            $name = array_key_exists('leaderboard_name', $out) ? $out['leaderboard_name'] : self::settings($userId)['name'];
            if ($on && $name === null) {
                throw new ValidationException(['leaderboard_name' => __('leaderboard.name_required')]);
            }
            $out['leaderboard_opt_in'] = $on ? 1 : 0;
        } elseif (array_key_exists('leaderboard_name', $out) && $out['leaderboard_name'] === null && self::settings($userId)['opted_in']) {
            $out['leaderboard_opt_in'] = 0; // no pseudonym, no ranking
        }
        return $out;
    }

    /**
     * This month in the city, for everyone: kilometres and walkers (with at least MIN_WALKERS walkers),
     * public group walks, and the tour completed most (from MIN_TOUR walkers).
     */
    public static function cityMonth(array $city): array
    {
        [$from, $to, $month] = self::monthRange($city);
        $totals = Database::fetch(
            "SELECT COUNT(DISTINCT s.user_id) AS walkers, COALESCE(SUM(s.distance_meters), 0) AS meters
             FROM walking_sessions s JOIN users u ON u.id = s.user_id AND u.status = 'active'
             WHERE s.city_id = :c AND s.status = 'completed' AND s.validation_status = 'valid'
               AND s.started_at >= :a AND s.started_at < :b",
            ['c' => $city['id'], 'a' => $from, 'b' => $to]
        ) ?: ['walkers' => 0, 'meters' => 0];
        $enough = (int) $totals['walkers'] >= self::MIN_WALKERS;
        $groupWalks = (int) Database::fetchValue(
            "SELECT COUNT(*) FROM walk_events WHERE city_id = :c AND visibility = 'public' AND status IN ('scheduled','completed')
             AND starts_at >= :a AND starts_at < :b",
            ['c' => $city['id'], 'a' => $from, 'b' => $to]
        );
        return [
            'month' => $month,
            'walkers' => $enough ? (int) $totals['walkers'] : null,
            'km' => $enough ? (int) round((int) $totals['meters'] / 1000) : null,
            'group_walks' => $groupWalks,
            'tour' => self::tourOfMonth($city, $from, $to),
        ];
    }

    /** The published tour of the city completed by the most people this month, with how many. */
    private static function tourOfMonth(array $city, string $from, string $to): ?array
    {
        $best = Database::fetch(
            'SELECT p.tour_id, COUNT(*) AS n FROM tour_progress p JOIN tours t ON t.id = p.tour_id
             WHERE t.city_id = :c AND p.completed_at >= :a AND p.completed_at < :b
             GROUP BY p.tour_id HAVING COUNT(*) >= :min ORDER BY n DESC, p.tour_id LIMIT 1',
            ['c' => $city['id'], 'a' => $from, 'b' => $to, 'min' => self::MIN_TOUR]
        );
        if (!$best) {
            return null;
        }
        foreach (TourService::list(0, ['city' => (string) $city['id']]) as $t) {
            if ((int) $t['id'] === (int) $best['tour_id'] && $t['web_url'] !== null) {
                return $t + ['completed_this_month' => (int) $best['n']];
            }
        }
        return null;
    }

    /**
     * Housekeeping: once a month (from the 1st, in the home market's time), record the top 3 of the month
     * just ended in every city whose ranking was published, then check those walkers' achievements.
     */
    public static function recordWinners(): void
    {
        $now = new \DateTimeImmutable('now', CityService::zone(null));
        $previous = $now->modify('first day of last month')->format('Y-m');
        if (Database::fetchValue('SELECT state_value FROM system_state WHERE state_key = :k', ['k' => self::STATE]) === $previous) {
            return;
        }
        Database::execute(
            'INSERT INTO system_state (state_key, state_value, updated_at) VALUES (:k, :v, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE state_value = VALUES(state_value), updated_at = UTC_TIMESTAMP()',
            ['k' => self::STATE, 'v' => $previous]
        );
        self::recordMonth($previous);
    }

    /** Records one month's winners (idempotent). Returns the users who made a top 3. */
    public static function recordMonth(string $month): array
    {
        // Cities with any valid walk around that month (a day either side covers every time zone).
        $roughFrom = (new \DateTimeImmutable($month . '-01'))->modify('-1 day')->format('Y-m-d');
        $roughTo = (new \DateTimeImmutable($month . '-01'))->modify('first day of next month')->modify('+1 day')->format('Y-m-d');
        $cityIds = Database::fetchAll(
            "SELECT DISTINCT city_id FROM walking_sessions WHERE city_id IS NOT NULL AND status = 'completed'
             AND validation_status = 'valid' AND started_at >= :a AND started_at < :b",
            ['a' => $roughFrom, 'b' => $roughTo]
        );
        $winners = [];
        foreach ($cityIds as $c) {
            $city = CityService::find((int) $c['city_id']);
            if (!$city) {
                continue;
            }
            [$from, $to] = self::monthRange($city, $month);
            $rows = self::rows((int) $city['id'], $from, $to);
            if (count($rows) < self::MIN_WALKERS) {
                continue;
            }
            foreach (array_slice($rows, 0, 3) as $r) {
                Database::execute(
                    'INSERT IGNORE INTO city_leaderboard_winners (city_id, month, user_id, `rank`, distance_meters, created_at)
                     VALUES (:c, :m, :u, :r, :d, UTC_TIMESTAMP())',
                    ['c' => $city['id'], 'm' => $month, 'u' => $r['user_id'], 'r' => $r['rank'], 'd' => $r['meters']]
                );
                $winners[] = $r['user_id'];
            }
        }
        AchievementService::checkMany($winners);
        return array_values(array_unique($winners));
    }

    /** Someone's rank in a city's month, when they are in the ranking and it was published (MIN_WALKERS). */
    public static function rankOf(array $city, string $month, int $userId): ?int
    {
        [$from, $to] = self::monthRange($city, $month);
        $rows = self::rows((int) $city['id'], $from, $to);
        if (count($rows) < self::MIN_WALKERS) {
            return null;
        }
        foreach ($rows as $r) {
            if ($r['user_id'] === $userId) {
                return $r['rank'];
            }
        }
        return null;
    }

    /** Times someone finished a month in a city's top 3 (the "City ambassador" achievement). */
    public static function podiums(int $userId): int
    {
        return (int) Database::fetchValue('SELECT COUNT(*) FROM city_leaderboard_winners WHERE user_id = :u', ['u' => $userId]);
    }

    /**
     * Opted-in walkers of a city in [from, to), most kilometres first; equal distances share a rank.
     * @return list<array{user_id:int, name:string, meters:int, walks:int, rank:int}>
     */
    private static function rows(int $cityId, string $from, string $to): array
    {
        $rows = Database::fetchAll(
            "SELECT s.user_id, ps.leaderboard_name AS name, SUM(s.distance_meters) AS meters, COUNT(*) AS walks
             FROM walking_sessions s
             JOIN user_privacy_settings ps ON ps.user_id = s.user_id AND ps.leaderboard_opt_in = 1 AND ps.leaderboard_name IS NOT NULL
             JOIN users u ON u.id = s.user_id AND u.status = 'active'
             WHERE s.city_id = :c AND s.status = 'completed' AND s.validation_status = 'valid'
               AND s.started_at >= :a AND s.started_at < :b
             GROUP BY s.user_id, ps.leaderboard_name
             HAVING SUM(s.distance_meters) > 0
             ORDER BY meters DESC, walks DESC, s.user_id",
            ['c' => $cityId, 'a' => $from, 'b' => $to]
        );
        $out = [];
        $rank = 0;
        $last = null;
        foreach ($rows as $i => $r) {
            $meters = (int) $r['meters'];
            if ($meters !== $last) {
                $rank = $i + 1;
                $last = $meters;
            }
            $out[] = ['user_id' => (int) $r['user_id'], 'name' => (string) $r['name'], 'meters' => $meters, 'walks' => (int) $r['walks'], 'rank' => $rank];
        }
        return $out;
    }

    /** @param list<int> $userIds @return array<int,int> user => points credited in [from, to) */
    private static function points(array $userIds, string $from, string $to): array
    {
        if (!$userIds) {
            return [];
        }
        [$in, $params] = Database::in($userIds, 'lb');
        $out = [];
        foreach (Database::fetchAll(
            "SELECT user_id, SUM(points_delta) AS p FROM points_ledger WHERE user_id IN ({$in}) AND created_at >= :a AND created_at < :b GROUP BY user_id",
            $params + ['a' => $from, 'b' => $to]
        ) as $r) {
            $out[(int) $r['user_id']] = max(0, (int) $r['p']);
        }
        return $out;
    }
}
