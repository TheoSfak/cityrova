<?php

declare(strict_types=1);

namespace Cityrova\Modules\City;

use Cityrova\Core\Database;
use Cityrova\Core\Lang;
use Cityrova\Modules\Notification\NotificationService;

/**
 * City vs city: which city walks most this month.
 *
 * A city's score is the kilometres of every validated walk in it during the month (its own time zone),
 * by all its walkers, joined to the people ranking or not. These are the same totals the city page
 * already shows under "This month", so a city takes part only with at least MIN_WALKERS walkers in the
 * month and no single person's walking is ever on show. Two orders: total kilometres, and kilometres per
 * walker (so a small city can beat a big one). Equal scores share a rank. Each month starts a new round;
 * last month's winner is worked out on the fly, nothing is stored.
 */
final class CityRankingService
{
    public const MIN_WALKERS = LeaderboardService::MIN_WALKERS;
    public const SORTS = ['km', 'avg'];

    /** @var array<string, list<array>> month => ranked cities by total km, for this request */
    private static array $memo = [];

    /** The current month, 'Y-m', in the home market's time zone. */
    public static function currentMonth(): string
    {
        return (new \DateTimeImmutable('now', CityService::zone(null)))->format('Y-m');
    }

    public static function previousMonth(): string
    {
        return (new \DateTimeImmutable('now', CityService::zone(null)))->modify('first day of last month')->format('Y-m');
    }

    /**
     * The ranking of one month (default: this one). $sort km | avg; $country an ISO code to rank only
     * that country's cities (ranks then count within it).
     * @return array{month:string, sort:string, country:?string, min_walkers:int,
     *     cities:list<array{rank:int, city:array, km:float, walkers:int, km_per_walker:float}>, countries:list<string>}
     */
    public static function ranking(?string $month = null, string $sort = 'km', ?string $country = null): array
    {
        $month ??= self::currentMonth();
        $sort = in_array($sort, self::SORTS, true) ? $sort : 'km';
        $country = $country !== null && preg_match('/^[A-Za-z]{2}$/', $country) ? strtoupper($country) : null;
        $rows = self::rows($month);
        $countries = array_values(array_unique(array_map(static fn (array $r): string => (string) $r['city']['country_code'], $rows)));
        sort($countries);
        if ($country !== null) {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => $r['city']['country_code'] === $country));
        }
        return [
            'month' => $month,
            'sort' => $sort,
            'country' => $country,
            'min_walkers' => self::MIN_WALKERS,
            'cities' => self::ranked($rows, $sort),
            'countries' => $countries,
        ];
    }

    /**
     * Where one city stands this month among all cities, by total km: rank, of how many, and its numbers.
     * Null while it has fewer than MIN_WALKERS walkers this month.
     * @return ?array{rank:int, of:int, km:float, walkers:int, km_per_walker:float}
     */
    public static function positionOf(int $cityId, ?string $month = null): ?array
    {
        $all = self::ranked(self::rows($month ?? self::currentMonth()), 'km');
        foreach ($all as $r) {
            if ((int) $r['city']['id'] === $cityId) {
                return ['rank' => $r['rank'], 'of' => count($all), 'km' => $r['km'], 'walkers' => $r['walkers'], 'km_per_walker' => $r['km_per_walker']];
            }
        }
        return null;
    }

    /**
     * Last month's winner by total km, or null when no city had MIN_WALKERS walkers.
     * @return ?array{month:string, city:array, km:float, walkers:int}
     */
    public static function lastWinner(): ?array
    {
        $month = self::previousMonth();
        $first = self::ranked(self::rows($month), 'km')[0] ?? null;
        return $first ? ['month' => $month, 'city' => $first['city'], 'km' => $first['km'], 'walkers' => $first['walkers']] : null;
    }

    /** The API shape of a ranking (cities as CityService::toApi). */
    public static function toApi(array $ranking): array
    {
        $ranking['cities'] = array_map(static fn (array $r): array => ['city' => CityService::toApi($r['city'])] + $r, $ranking['cities']);
        return $ranking;
    }

    /**
     * @param list<array{city:array, meters:int, walkers:int}> $rows
     * @return list<array{rank:int, city:array, km:float, walkers:int, km_per_walker:float}>
     */
    private static function ranked(array $rows, string $sort): array
    {
        $score = static fn (array $r): int => $sort === 'avg' ? intdiv($r['meters'], max(1, $r['walkers'])) : $r['meters'];
        usort($rows, static fn (array $a, array $b): int => [$score($b), $b['walkers'], city_name($a['city'])] <=> [$score($a), $a['walkers'], city_name($b['city'])]);
        $out = [];
        $rank = 0;
        $last = null;
        foreach ($rows as $i => $r) {
            $s = $score($r);
            if ($s !== $last) {
                $rank = $i + 1;
                $last = $s;
            }
            $out[] = [
                'rank' => $rank,
                'city' => $r['city'],
                'km' => round($r['meters'] / 1000, 1),
                'walkers' => $r['walkers'],
                'km_per_walker' => round($r['meters'] / max(1, $r['walkers']) / 1000, 1),
            ];
        }
        return $out;
    }

    /**
     * Every active city with at least MIN_WALKERS walkers in the month, with its kilometres and walkers.
     * @return list<array{city:array, meters:int, walkers:int}>
     */
    private static function rows(string $month): array
    {
        if (isset(self::$memo[$month])) {
            return self::$memo[$month];
        }
        // First the cities that might qualify: walkers within a day either side of the month, which covers
        // every time zone. Then each one's own month, in its time zone.
        $start = new \DateTimeImmutable($month . '-01');
        $candidates = Database::fetchAll(
            "SELECT s.city_id FROM walking_sessions s JOIN users u ON u.id = s.user_id AND u.status = 'active'
             WHERE s.started_at >= :a AND s.started_at < :b AND s.city_id IS NOT NULL
               AND s.status = 'completed' AND s.validation_status = 'valid'
             GROUP BY s.city_id HAVING COUNT(DISTINCT s.user_id) >= :min",
            ['a' => $start->modify('-1 day')->format('Y-m-d'), 'b' => $start->modify('first day of next month')->modify('+1 day')->format('Y-m-d'), 'min' => self::MIN_WALKERS]
        );
        $rows = [];
        foreach ($candidates as $c) {
            $city = CityService::find((int) $c['city_id']);
            if (!$city || !(int) $city['is_active']) {
                continue;
            }
            [$from, $to] = LeaderboardService::monthRange($city, $month);
            $t = Database::fetch(
                "SELECT COUNT(DISTINCT s.user_id) AS walkers, COALESCE(SUM(s.distance_meters), 0) AS meters
                 FROM walking_sessions s JOIN users u ON u.id = s.user_id AND u.status = 'active'
                 WHERE s.city_id = :c AND s.status = 'completed' AND s.validation_status = 'valid'
                   AND s.started_at >= :a AND s.started_at < :b",
                ['c' => $city['id'], 'a' => $from, 'b' => $to]
            );
            if ($t && (int) $t['walkers'] >= self::MIN_WALKERS && (int) $t['meters'] > 0) {
                $rows[] = ['city' => $city, 'meters' => (int) $t['meters'], 'walkers' => (int) $t['walkers']];
            }
        }
        return self::$memo[$month] = $rows;
    }

    // ------------------------------------------------------------------ nudges

    public const NUDGE_STATE = 'city_battle.nudged_day';
    public const NUDGE_HOUR = 17;          // late afternoon, when an evening walk is still possible
    public const NUDGE_FROM_DAY = 3;       // the first days of a month are too noisy to call anything close
    public const NUDGE_SHARE = 0.10;       // close: within 10% of the city just above
    public const NUDGE_MIN_GAP_KM = 1.0;   // …or within this many km, for small totals
    public const NUDGE_EVERY_DAYS = 3;     // one nudge per person every few days at most
    public const NUDGE_ACTIVE_DAYS = 30;   // only people who walked lately

    /**
     * Housekeeping, once a day after NUDGE_HOUR: a city close behind the one above it in this month's battle
     * (by total km) tells its recent walkers, "Chania is only 3 km ahead". Only people whose home city it is,
     * who walked in the last NUDGE_ACTIVE_DAYS days and kept the setting on, and at most every NUDGE_EVERY_DAYS.
     * Returns the notifications sent.
     */
    public static function nudge(?\DateTimeImmutable $now = null): int
    {
        $now ??= new \DateTimeImmutable('now', CityService::zone(null));
        if ((int) $now->format('G') < self::NUDGE_HOUR || (int) $now->format('j') < self::NUDGE_FROM_DAY) {
            return 0;
        }
        $day = $now->format('Y-m-d');
        if (Database::fetchValue('SELECT state_value FROM system_state WHERE state_key = :k', ['k' => self::NUDGE_STATE]) === $day) {
            return 0;
        }
        Database::execute(
            'INSERT INTO system_state (state_key, state_value, updated_at) VALUES (:k, :v, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE state_value = VALUES(state_value), updated_at = UTC_TIMESTAMP()',
            ['k' => self::NUDGE_STATE, 'v' => $day]
        );
        $all = self::ranked(self::rows($now->format('Y-m')), 'km');
        $sent = 0;
        for ($i = 1, $n = count($all); $i < $n; $i++) {
            [$above, $me] = [$all[$i - 1], $all[$i]];
            $gap = round($above['km'] - $me['km'], 1);
            if ($above['rank'] >= $me['rank'] || $gap <= 0 || $gap > max(self::NUDGE_MIN_GAP_KM, $above['km'] * self::NUDGE_SHARE)) {
                continue;
            }
            $people = Database::fetchAll(
                "SELECT u.id, u.locale FROM users u
                 JOIN user_profiles p ON p.user_id = u.id AND p.city_id = :c
                 LEFT JOIN user_privacy_settings ps ON ps.user_id = u.id
                 WHERE u.status = 'active' AND COALESCE(ps.city_battle_nudges, 1) = 1
                   AND EXISTS (SELECT 1 FROM walking_sessions s WHERE s.user_id = u.id AND s.status = 'completed'
                               AND s.validation_status = 'valid' AND s.finished_at >= UTC_TIMESTAMP() - INTERVAL :a DAY)
                   AND NOT EXISTS (SELECT 1 FROM notifications x WHERE x.user_id = u.id AND x.event_type = 'city_close'
                               AND x.created_at >= UTC_TIMESTAMP() - INTERVAL :e DAY)",
                ['c' => (int) $me['city']['id'], 'a' => self::NUDGE_ACTIVE_DAYS, 'e' => self::NUDGE_EVERY_DAYS]
            );
            foreach ($people as $u) {
                $rival = Lang::using((string) $u['locale'], static fn (): string => city_name($above['city']));
                NotificationService::notify((int) $u['id'], 'city_close', null, [
                    'title' => $rival, 'gap' => $gap, 'rank' => $me['rank'], 'city' => (int) $me['city']['id'], 'rival' => (int) $above['city']['id'],
                ]);
                $sent++;
            }
        }
        return $sent;
    }

    /** Tests add walks between calls. */
    public static function forget(): void
    {
        self::$memo = [];
    }
}
