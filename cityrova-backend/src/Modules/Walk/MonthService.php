<?php

declare(strict_types=1);

namespace Cityrova\Modules\Walk;

use Cityrova\Core\Database;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\City\LeaderboardService;
use Cityrova\Modules\Notification\NotificationService;

/**
 * "My month": a person's own month of walking, for them only (GET /me/month), and the notification
 * at the start of each month that points to it.
 *
 * Months follow the person's city's time zone (the home market's when they have none). Only finished,
 * validated walks count, like everywhere else. Nothing here is shown to anyone but the person; the
 * story card the app draws from it is theirs to share or not.
 */
final class MonthService
{
    private const STATE = 'month_recap.sent_month';
    /** Not before this hour on the 1st (home market's time): nobody gets a push at midnight. */
    private const SEND_FROM_HOUR = 10;

    /** The person's month ('Y-m', default the current one). */
    public static function recap(int $userId, ?string $month = null): array
    {
        $city = self::cityOf($userId);
        $zone = CityService::zone($city['timezone'] ?? null);
        $current = (new \DateTimeImmutable('now', $zone))->format('Y-m');
        if ($month !== null && (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) || $month > $current || $month < '2024-01')) {
            throw new ValidationException(['month' => __('validation.format')]);
        }
        $month ??= $current;
        [$from, $to] = self::range($month, $zone);
        $walks = Database::fetchAll(
            "SELECT distance_meters, active_duration_seconds, started_at, city_id FROM walking_sessions
             WHERE user_id = :u AND status = 'completed' AND validation_status = 'valid'
               AND started_at >= :a AND started_at < :b",
            ['u' => $userId, 'a' => $from, 'b' => $to]
        );
        $meters = 0;
        $seconds = 0;
        $longest = 0;
        $days = [];
        $cities = [];
        foreach ($walks as $w) {
            $m = (int) $w['distance_meters'];
            $meters += $m;
            $seconds += (int) $w['active_duration_seconds'];
            $longest = max($longest, $m);
            $day = (int) (new \DateTimeImmutable($w['started_at'], new \DateTimeZone('UTC')))->setTimezone($zone)->format('j');
            $days[$day] = ($days[$day] ?? 0) + $m;
            if ($w['city_id'] !== null) {
                $cities[(int) $w['city_id']] = true;
            }
        }
        ksort($days);
        $bestDay = $days ? array_search(max($days), $days, true) : null;

        $previousMonth = (new \DateTimeImmutable($month . '-01', $zone))->modify('-1 month')->format('Y-m');
        [$pFrom, $pTo] = self::range($previousMonth, $zone);
        $previous = Database::fetch(
            "SELECT COUNT(*) AS walks, COALESCE(SUM(distance_meters), 0) AS meters FROM walking_sessions
             WHERE user_id = :u AND status = 'completed' AND validation_status = 'valid' AND started_at >= :a AND started_at < :b",
            ['u' => $userId, 'a' => $pFrom, 'b' => $pTo]
        ) ?: ['walks' => 0, 'meters' => 0];

        $points = (int) Database::fetchValue(
            'SELECT COALESCE(SUM(points_delta), 0) FROM points_ledger WHERE user_id = :u AND created_at >= :a AND created_at < :b',
            ['u' => $userId, 'a' => $from, 'b' => $to]
        );
        $achievements = array_column(Database::fetchAll(
            'SELECT code FROM user_achievements WHERE user_id = :u AND unlocked_at >= :a AND unlocked_at < :b ORDER BY unlocked_at',
            ['u' => $userId, 'a' => $from, 'b' => $to]
        ), 'code');
        $groupWalks = (int) Database::fetchValue(
            "SELECT COUNT(*) FROM walk_event_participants p JOIN walk_events e ON e.id = p.event_id
             WHERE p.user_id = :u AND p.status = 'going' AND e.status IN ('scheduled','completed')
               AND e.starts_at >= :a AND e.starts_at < :b AND e.starts_at <= UTC_TIMESTAMP()",
            ['u' => $userId, 'a' => $from, 'b' => $to]
        );

        return [
            'month' => $month,
            'current' => $month === $current,
            'previous_month' => $previousMonth >= '2024-01' ? $previousMonth : null,
            'next_month' => $month < $current ? (new \DateTimeImmutable($month . '-01'))->modify('+1 month')->format('Y-m') : null,
            'walks' => count($walks),
            'km' => round($meters / 1000, 1),
            'active_minutes' => intdiv($seconds, 60),
            'days_walked' => array_keys($days),
            'days_in_month' => (int) (new \DateTimeImmutable($month . '-01'))->format('t'),
            'longest_km' => round($longest / 1000, 1),
            'best_day' => $bestDay !== null && $bestDay !== false ? ['day' => (int) $bestDay, 'km' => round($days[$bestDay] / 1000, 1)] : null,
            'cities' => count($cities),
            'group_walks' => $groupWalks,
            'points' => max(0, $points),
            'achievements' => $achievements,
            'ranking' => $city ? self::ranking($userId, $city, $month) : null,
            'before' => ['walks' => (int) $previous['walks'], 'km' => round((int) $previous['meters'] / 1000, 1)],
        ];
    }

    /** Housekeeping: once a month, from SEND_FROM_HOUR on the 1st, a notification to everyone who walked last month. */
    public static function sendRecaps(): int
    {
        $now = new \DateTimeImmutable('now', CityService::zone(null));
        if ((int) $now->format('G') < self::SEND_FROM_HOUR && (int) $now->format('j') === 1) {
            return 0;
        }
        $previous = $now->modify('first day of last month')->format('Y-m');
        if (Database::fetchValue('SELECT state_value FROM system_state WHERE state_key = :k', ['k' => self::STATE]) === $previous) {
            return 0;
        }
        Database::execute(
            'INSERT INTO system_state (state_key, state_value, updated_at) VALUES (:k, :v, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE state_value = VALUES(state_value), updated_at = UTC_TIMESTAMP()',
            ['k' => self::STATE, 'v' => $previous]
        );
        return self::sendMonth($previous);
    }

    /** Sends one month's recap notifications (each person at most once per month). Returns how many went out. */
    public static function sendMonth(string $month): int
    {
        // Everyone with a valid walk around that month (a day either side covers every time zone); the
        // exact month in their own zone is counted per person below.
        $roughFrom = (new \DateTimeImmutable($month . '-01'))->modify('-1 day')->format('Y-m-d');
        $roughTo = (new \DateTimeImmutable($month . '-01'))->modify('first day of next month')->modify('+1 day')->format('Y-m-d');
        $users = Database::fetchAll(
            "SELECT DISTINCT s.user_id FROM walking_sessions s
             JOIN users u ON u.id = s.user_id AND u.status = 'active'
             LEFT JOIN user_privacy_settings ps ON ps.user_id = s.user_id
             WHERE s.status = 'completed' AND s.validation_status = 'valid' AND s.started_at >= :a AND s.started_at < :b
               AND COALESCE(ps.monthly_recap, 1) = 1",
            ['a' => $roughFrom, 'b' => $roughTo]
        );
        $sent = 0;
        foreach ($users as $u) {
            $userId = (int) $u['user_id'];
            $already = Database::fetchValue(
                "SELECT 1 FROM notifications WHERE user_id = :u AND event_type = 'month_recap'
                 AND JSON_UNQUOTE(JSON_EXTRACT(payload_json, '$.month')) = :m LIMIT 1",
                ['u' => $userId, 'm' => $month]
            );
            if ($already) {
                continue;
            }
            $recap = self::recap($userId, $month);
            if ($recap['walks'] === 0) {
                continue;
            }
            NotificationService::notify($userId, 'month_recap', null, [
                'month' => $month,
                'km' => $recap['km'],
                'walks' => $recap['walks'],
            ]);
            $sent++;
        }
        return $sent;
    }

    /** Rank in the person's city that month, only when they are in the ranking and it was published. */
    private static function ranking(int $userId, array $city, string $month): ?array
    {
        $rank = LeaderboardService::rankOf($city, $month, $userId);
        return $rank === null ? null : ['rank' => $rank, 'city' => CityService::toApi($city)];
    }

    private static function cityOf(int $userId): ?array
    {
        $cityId = (int) (Database::fetchValue('SELECT city_id FROM user_profiles WHERE user_id = :u', ['u' => $userId]) ?: 0);
        return $cityId ? CityService::find($cityId) : null;
    }

    /** [start UTC, end UTC) of a month in a zone. */
    private static function range(string $month, \DateTimeZone $zone): array
    {
        $start = new \DateTimeImmutable($month . '-01 00:00:00', $zone);
        $utc = new \DateTimeZone('UTC');
        return [$start->setTimezone($utc)->format('Y-m-d H:i:s'), $start->modify('first day of next month')->setTimezone($utc)->format('Y-m-d H:i:s')];
    }
}
