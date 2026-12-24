<?php

declare(strict_types=1);

namespace Cityrova\Modules\Heatmap;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\Queue;
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\Walk\Geo;
use Cityrova\Modules\Walk\RouteService;
use Cityrova\Support\H3;

/**
 * Heatmaps (spec §4.6, §6.1, CR-010), on H3 cells computed by the PHP worker.
 *
 * Personal heatmap: private to its owner. Every valid walk records the resolution-10 cells its
 * accepted path passed through (user_heatmap_visits). Only the owner's own API calls read them.
 *
 * City heatmap: a separate derived dataset (city_heatmap_aggregates) rebuilt by the 'heatmap.city'
 * job. It counts only cells touched by the privacy-masked shareable path (start, end and privacy
 * zones cut out), only walks processed at least 24 hours before the rebuild, only walkers who did not
 * opt out, and publishes a resolution-9 cell only when at least k = 5 distinct walkers passed through
 * it. The public side gets a 1–5 activity level per cell: no counts, no people, no routes.
 */
final class HeatmapService
{
    public const PERSONAL_RES = 10;
    public const CITY_RES = 9;
    /** Sampling step along the path when listing the cells it passes through. */
    public const STEP_M = 10.0;
    public const PERIODS = ['day', 'week', 'month', 'year', 'all'];
    public const MAX_CELLS = 5000;
    public const MAX_ROUTES = 150;
    /** How far back the city heatmap keeps monthly periods. */
    public const CITY_MONTHS = 24;
    public const ALL_START = '1970-01-01';
    private const STATE_SCHEDULED = 'heatmap.city.scheduled_for';
    private const STATE_COMPUTED = 'heatmap.city.computed_at';

    // ------------------------------------------------------------------ pure helpers

    /**
     * The cells a path passes through, sampled every STEP_M metres, with the number of separate
     * passes through each (entering a cell again later in the walk counts as another pass).
     * @param list<list<array{0:float,1:float}>> $pieces
     * @return array<int,int> cell id → passes
     */
    public static function cellsForPieces(array $pieces, int $res = self::PERSONAL_RES, float $step = self::STEP_M): array
    {
        $cells = [];
        foreach ($pieces as $piece) {
            $last = null;
            $n = count($piece);
            for ($i = 0; $i < $n; $i++) {
                $samples = [$piece[$i]];
                if ($i + 1 < $n) {
                    $d = Geo::distance($piece[$i][0], $piece[$i][1], $piece[$i + 1][0], $piece[$i + 1][1]);
                    $parts = (int) ceil($d / $step);
                    for ($s = 1; $s < $parts; $s++) {
                        $t = $s / $parts;
                        $samples[] = [
                            $piece[$i][0] + ($piece[$i + 1][0] - $piece[$i][0]) * $t,
                            $piece[$i][1] + ($piece[$i + 1][1] - $piece[$i][1]) * $t,
                        ];
                    }
                }
                foreach ($samples as [$lat, $lng]) {
                    $cell = H3::latLngToCell($lat, $lng, $res);
                    if ($cell !== $last) {
                        $cells[$cell] = ($cells[$cell] ?? 0) + 1;
                        $last = $cell;
                    }
                }
            }
        }
        return $cells;
    }

    /**
     * Local date window [start, end) for a period around a date (weeks start on Monday).
     * @return array{0:string,1:string} Y-m-d
     */
    public static function periodRange(string $type, string $date): array
    {
        $d = new \DateTimeImmutable($date);
        return match ($type) {
            'day' => [$d->format('Y-m-d'), $d->modify('+1 day')->format('Y-m-d')],
            'week' => [$s = $d->modify('-' . ((int) $d->format('N') - 1) . ' days')->format('Y-m-d'), (new \DateTimeImmutable($s))->modify('+7 days')->format('Y-m-d')],
            'month' => [$d->format('Y-m-01'), $d->modify('first day of next month')->format('Y-m-d')],
            'year' => [$d->format('Y-01-01'), ((int) $d->format('Y') + 1) . '-01-01'],
            default => [self::ALL_START, '9999-12-31'],
        };
    }

    /** The public 1–5 level from a cell's cumulative share of activity in its city and period. */
    public static function level(float $activityScore): int
    {
        return max(1, min(5, (int) ceil($activityScore * 5 - 1e-9)));
    }

    /** @return list<array{0:float,1:float}> */
    public static function boundary(int $cell): array
    {
        return array_map(static fn (array $v): array => [round($v[0], 6), round($v[1], 6)], H3::cellToBoundary($cell));
    }

    // ------------------------------------------------------------------ recording (worker)

    /**
     * Rebuilds a processed walk's cells. Called by the GPS worker inside its transaction, also on
     * re-masking (privacy zones changed, so the shareable flags change). Walks that are not 'valid'
     * (too short, or too fast to be walking) leave no cells.
     * @param list<list<array{0:float,1:float}>> $pieces the accepted path
     * @param list<list<array{0:float,1:float}>> $shareable the privacy-masked path
     */
    public static function recordSession(array $session, string $validation, array $pieces, array $shareable): int
    {
        $sessionId = (int) $session['id'];
        Database::execute('DELETE FROM user_heatmap_visits WHERE session_id = :s', ['s' => $sessionId]);
        if ($validation !== 'valid' || !$pieces) {
            return 0;
        }
        $cells = self::cellsForPieces($pieces);
        $public = [];
        foreach (array_keys(self::cellsForPieces($shareable)) as $c) {
            $public[$c] = true;
        }
        $tz = self::timezoneFor(isset($session['city_id']) ? (int) $session['city_id'] : null);
        $date = (new \DateTimeImmutable($session['started_at'], new \DateTimeZone('UTC')))->setTimezone($tz)->format('Y-m-d');
        $rows = [];
        foreach ($cells as $cell => $passes) {
            $parent = H3::cellToParent($cell, self::CITY_RES);
            $rows[] = [$cell, $parent, \Cityrova\Modules\Explore\ExploreService::areaOf($cell), min(65535, $passes), isset($public[$cell]) ? 1 : 0];
        }
        $userId = (int) $session['user_id'];
        foreach (array_chunk($rows, 250) as $chunk) {
            $values = [];
            $params = [];
            foreach ($chunk as $i => [$cell, $parent, $area, $passes, $isPublic]) {
                $values[] = "(:u{$i}, :s{$i}, :c{$i}, :p{$i}, :a{$i}, :d{$i}, :n{$i}, :x{$i})";
                $params += [
                    "u{$i}" => $userId, "s{$i}" => $sessionId, "c{$i}" => $cell, "p{$i}" => $parent, "a{$i}" => $area,
                    "d{$i}" => $date, "n{$i}" => $passes, "x{$i}" => $isPublic,
                ];
            }
            Database::execute(
                'INSERT INTO user_heatmap_visits (user_id, session_id, h3_cell_id, city_cell_id, area_cell_id, visit_date, visit_count, is_shareable) VALUES '
                . implode(', ', $values),
                $params
            );
        }
        return count($rows);
    }

    /**
     * Flags again which of a walk's cells its masked path touches, when its raw points are gone (the cells stay).
     * @param list<list<array{0:float,1:float}>> $shareable
     */
    public static function reshareSession(int $sessionId, array $shareable): void
    {
        Database::execute('UPDATE user_heatmap_visits SET is_shareable = 0 WHERE session_id = :s', ['s' => $sessionId]);
        foreach (array_chunk(array_keys(self::cellsForPieces($shareable)), 500) as $chunk) {
            [$in, $p] = Database::in($chunk, 'c');
            Database::execute("UPDATE user_heatmap_visits SET is_shareable = 1 WHERE session_id = :s AND h3_cell_id IN ({$in})", $p + ['s' => $sessionId]);
        }
    }

    // ------------------------------------------------------------------ personal heatmap (owner)

    /** GET /heatmap/personal?period=&date=&res= */
    public static function personal(int $userId, array $input): array
    {
        $period = (string) ($input['period'] ?? 'month');
        if (!in_array($period, self::PERIODS, true)) {
            throw new ValidationException(['period' => __('validation.in')]);
        }
        $res = (int) ($input['res'] ?? self::PERSONAL_RES);
        if (!in_array($res, [8, 9, 10], true)) {
            throw new ValidationException(['res' => __('validation.in')]);
        }
        $profileCity = Database::fetchValue('SELECT city_id FROM user_profiles WHERE user_id = :u', ['u' => $userId]);
        $tz = self::timezoneFor($profileCity !== null && $profileCity !== false ? (int) $profileCity : null);
        $date = (string) ($input['date'] ?? (new \DateTimeImmutable('now', $tz))->format('Y-m-d'));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
            throw new ValidationException(['date' => __('validation.date')]);
        }
        [$start, $end] = self::periodRange($period, $date);

        $rows = Database::fetchAll(
            'SELECT h3_cell_id, session_id, visit_count FROM user_heatmap_visits
             WHERE user_id = :u AND visit_date >= :s AND visit_date < :e',
            ['u' => $userId, 's' => $start, 'e' => $end]
        );
        $agg = [];
        foreach ($rows as $r) {
            $cell = (int) $r['h3_cell_id'];
            if ($res !== self::PERSONAL_RES) {
                $cell = H3::cellToParent($cell, $res);
            }
            $agg[$cell]['walks'][(int) $r['session_id']] = true;
            $agg[$cell]['passes'] = ($agg[$cell]['passes'] ?? 0) + (int) $r['visit_count'];
        }
        uasort($agg, static fn (array $a, array $b): int => count($b['walks']) <=> count($a['walks']));
        $truncated = count($agg) > self::MAX_CELLS;
        $cells = [];
        $max = 0;
        foreach (array_slice($agg, 0, self::MAX_CELLS, true) as $cell => $a) {
            $walks = count($a['walks']);
            $max = max($max, $walks);
            $cells[] = ['id' => H3::toString($cell), 'walks' => $walks, 'passes' => $a['passes'], 'boundary' => self::boundary($cell)];
        }

        // The owner's own walks in the period, with the full (private) line: this is their own map.
        [$from, $to] = [self::utc($start, $tz), self::utc($end, $tz)];
        $sessionWhere = "s.user_id = :u AND s.status = 'completed' AND s.validation_status = 'valid'"
            . ($period === 'all' ? '' : ' AND s.started_at >= :f AND s.started_at < :t');
        $params = ['u' => $userId] + ($period === 'all' ? [] : ['f' => $from, 't' => $to]);
        $stats = Database::fetch(
            "SELECT COUNT(*) AS walks, COALESCE(SUM(s.distance_meters), 0) AS distance, COALESCE(SUM(s.active_duration_seconds), 0) AS duration
             FROM walking_sessions s WHERE {$sessionWhere}",
            $params
        );
        $routes = Database::fetchAll(
            "SELECT r.id, r.session_id, r.title, r.polyline_private, s.started_at, s.distance_meters
             FROM walking_sessions s JOIN walking_routes r ON r.session_id = s.id
             WHERE {$sessionWhere} ORDER BY s.started_at DESC LIMIT " . self::MAX_ROUTES,
            $params
        );
        return [
            'period' => ['type' => $period, 'start' => $start, 'end' => $period === 'all' ? null : $end, 'timezone' => $tz->getName()],
            'resolution' => $res,
            'cells' => $cells,
            'max_walks' => $max,
            'truncated' => $truncated,
            'routes' => array_map(static fn (array $r): array => [
                'route_id' => (int) $r['id'],
                'session_id' => (int) $r['session_id'],
                'title' => $r['title'],
                'started_at' => iso8601($r['started_at']),
                'distance_meters' => (int) $r['distance_meters'],
                'polyline' => RouteService::pieces($r['polyline_private']),
            ], $routes),
            'stats' => [
                'walks' => (int) $stats['walks'],
                'distance_meters' => (int) $stats['distance'],
                'duration_seconds' => (int) $stats['duration'],
                'cells' => count($agg),
            ],
        ];
    }

    // ------------------------------------------------------------------ city heatmap (public)

    /**
     * The published city heatmap for a period: 'all' or 'month' (month = YYYY-MM, default the latest
     * published month). Only publishable cells, each with a 1–5 level. Shared by the API and the web
     * City Explorer.
     */
    public static function city(array $city, array $input): array
    {
        $period = (string) ($input['period'] ?? 'all');
        if (!in_array($period, ['all', 'month'], true)) {
            throw new ValidationException(['period' => __('validation.in')]);
        }
        $cityId = (int) $city['id'];
        $months = array_column(Database::fetchAll(
            "SELECT DISTINCT period_start FROM city_heatmap_aggregates
             WHERE city_id = :c AND period_type = 'month' AND is_publishable = 1 ORDER BY period_start DESC",
            ['c' => $cityId]
        ), 'period_start');
        $start = self::ALL_START;
        if ($period === 'month') {
            $month = $input['month'] ?? null;
            if ($month !== null && !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $month)) {
                throw new ValidationException(['month' => __('validation.date')]);
            }
            $start = $month !== null ? $month . '-01' : ($months[0] ?? date('Y-m-01'));
        }
        $rows = Database::fetchAll(
            'SELECT h3_cell_id, activity_score, published_at FROM city_heatmap_aggregates
             WHERE city_id = :c AND period_type = :p AND period_start = :s AND is_publishable = 1',
            ['c' => $cityId, 'p' => $period, 's' => $start]
        );
        $published = null;
        foreach ($rows as $r) {
            $published = max($published ?? '', (string) $r['published_at']);
        }
        return [
            'city' => CityService::toApi($city),
            'center' => $city['center_lat'] !== null ? ['lat' => (float) $city['center_lat'], 'lng' => (float) $city['center_lng']] : null,
            'period' => ['type' => $period, 'start' => $start],
            'available_months' => array_map(static fn (string $m): string => substr($m, 0, 7), $months),
            'resolution' => self::CITY_RES,
            'k_anonymity' => (int) config('maps.heatmap_k', 5),
            'delay_hours' => (int) config('maps.heatmap_delay_hours', 24),
            'published_at' => $published !== null ? iso8601($published) : null,
            'cells' => array_map(static fn (array $r): array => [
                'id' => H3::toString((int) $r['h3_cell_id']),
                'level' => self::level((float) $r['activity_score']),
                'boundary' => self::boundary((int) $r['h3_cell_id']),
            ], $rows),
        ];
    }

    public static function cityBySlug(string $slug, array $input): array
    {
        $city = CityService::findActiveBySlug($slug);
        if (!$city) {
            throw HttpException::notFound();
        }
        return self::city($city, $input);
    }

    /**
     * Rebuilds one city's derived dataset from scratch (so deleted walks and accounts disappear from
     * it): the all-time period and each of the last CITY_MONTHS months.
     */
    public static function rebuildCity(int $cityId): int
    {
        $k = max(5, (int) config('maps.heatmap_k', 5));
        $delay = max(24, (int) config('maps.heatmap_delay_hours', 24));
        $since = (new \DateTimeImmutable('first day of this month'))->modify('-' . (self::CITY_MONTHS - 1) . ' months')->format('Y-m-01');
        $source = "FROM user_heatmap_visits v
             JOIN walking_sessions s ON s.id = v.session_id AND s.status = 'completed' AND s.validation_status = 'valid'
             JOIN users u ON u.id = v.user_id AND u.status = 'active'
             JOIN user_privacy_settings ps ON ps.user_id = v.user_id AND ps.contribute_city_heatmap = 1
             WHERE v.is_shareable = 1 AND s.city_id = %s
               AND COALESCE(s.processed_at, s.finished_at) <= UTC_TIMESTAMP() - INTERVAL {$delay} HOUR";
        return Database::transaction(static function () use ($cityId, $k, $since, $source): int {
            Database::execute('DELETE FROM city_heatmap_aggregates WHERE city_id = :c', ['c' => $cityId]);
            Database::execute(
                "INSERT INTO city_heatmap_aggregates (city_id, h3_cell_id, period_type, period_start, distinct_user_count, session_count, is_publishable, published_at, computed_at)
                 SELECT :c1, v.city_cell_id, 'all', :all_start, COUNT(DISTINCT v.user_id), COUNT(DISTINCT v.session_id),
                        COUNT(DISTINCT v.user_id) >= :k1, IF(COUNT(DISTINCT v.user_id) >= :k2, UTC_TIMESTAMP(), NULL), UTC_TIMESTAMP() "
                . sprintf($source, ':c2') . ' GROUP BY v.city_cell_id',
                ['c1' => $cityId, 'c2' => $cityId, 'all_start' => self::ALL_START, 'k1' => $k, 'k2' => $k]
            );
            Database::execute(
                "INSERT INTO city_heatmap_aggregates (city_id, h3_cell_id, period_type, period_start, distinct_user_count, session_count, is_publishable, published_at, computed_at)
                 SELECT :c1, v.city_cell_id, 'month', DATE_FORMAT(v.visit_date, '%Y-%m-01'), COUNT(DISTINCT v.user_id), COUNT(DISTINCT v.session_id),
                        COUNT(DISTINCT v.user_id) >= :k1, IF(COUNT(DISTINCT v.user_id) >= :k2, UTC_TIMESTAMP(), NULL), UTC_TIMESTAMP() "
                . sprintf($source, ':c2') . ' AND v.visit_date >= :since GROUP BY v.city_cell_id, DATE_FORMAT(v.visit_date, \'%Y-%m-01\')',
                ['c1' => $cityId, 'c2' => $cityId, 'k1' => $k, 'k2' => $k, 'since' => $since]
            );
            // Activity level: the cell's cumulative share among publishable cells of the same period.
            Database::execute(
                'UPDATE city_heatmap_aggregates a JOIN (
                    SELECT id, CUME_DIST() OVER (PARTITION BY period_type, period_start ORDER BY session_count, distinct_user_count) AS cd
                    FROM city_heatmap_aggregates WHERE city_id = :c1 AND is_publishable = 1
                 ) x ON x.id = a.id SET a.activity_score = x.cd',
                ['c1' => $cityId]
            );
            return (int) Database::fetchValue('SELECT COUNT(*) FROM city_heatmap_aggregates WHERE city_id = :c AND is_publishable = 1', ['c' => $cityId]);
        });
    }

    /** Worker entry point for 'heatmap.city': one city, or every active city. */
    public static function rebuild(?int $cityId = null): void
    {
        $ids = $cityId !== null ? [$cityId] : self::citiesWithData();
        foreach ($ids as $id) {
            self::rebuildCity($id);
        }
        if ($cityId === null) {
            self::setState(self::STATE_COMPUTED, gmdate('Y-m-d H:i:s'));
        }
    }

    /** Queues a rebuild of every city (account deletion, admin request). */
    public static function queueRebuild(): void
    {
        $pending = Database::fetchValue("SELECT 1 FROM jobs WHERE job = 'heatmap.city' AND reserved_at IS NULL AND failed_at IS NULL LIMIT 1");
        if (!$pending) {
            Queue::push('heatmap.city', [], 'default');
        }
    }

    /** Housekeeping: queue the daily rebuild once per local day, after the rebuild hour. */
    public static function schedule(): void
    {
        // One schedule for the whole server, in the home market's time; each city's periods use its own zone.
        $now = new \DateTimeImmutable('now', CityService::zone(null));
        if ((int) $now->format('G') < (int) config('maps.heatmap_rebuild_hour', 3)) {
            return;
        }
        $today = $now->format('Y-m-d');
        if (self::state(self::STATE_SCHEDULED) === $today) {
            return;
        }
        self::setState(self::STATE_SCHEDULED, $today);
        self::queueRebuild();
    }

    /** Admin overview per active city. */
    public static function status(): array
    {
        $rows = Database::fetchAll(
            "SELECT c.id, c.slug, c.name,
                    (SELECT COUNT(*) FROM city_heatmap_aggregates a WHERE a.city_id = c.id AND a.period_type = 'all') AS cells,
                    (SELECT COUNT(*) FROM city_heatmap_aggregates a WHERE a.city_id = c.id AND a.period_type = 'all' AND a.is_publishable = 1) AS publishable,
                    (SELECT MAX(computed_at) FROM city_heatmap_aggregates a WHERE a.city_id = c.id) AS computed_at
             FROM cities c WHERE c.is_active = 1 AND c.id IN (" . (implode(',', self::citiesWithData()) ?: '0') . ") ORDER BY c.name"
        );
        return [
            'cities' => $rows,
            'computed_at' => self::state(self::STATE_COMPUTED),
            'queued' => (bool) Database::fetchValue("SELECT 1 FROM jobs WHERE job = 'heatmap.city' AND failed_at IS NULL LIMIT 1"),
            'k' => (int) config('maps.heatmap_k', 5),
            'delay_hours' => (int) config('maps.heatmap_delay_hours', 24),
        ];
    }

    // ------------------------------------------------------------------ internals

    public static function timezoneFor(?int $cityId): \DateTimeZone
    {
        return CityService::zoneOfCity($cityId);
    }

    /**
     * Active cities with walks or with aggregates left from before: about 1,150 cities exist, and
     * rebuilding one nobody walked in finds nothing. One with old aggregates is rebuilt so they can go.
     *
     * @return list<int>
     */
    private static function citiesWithData(): array
    {
        return array_map('intval', array_column(Database::fetchAll(
            'SELECT c.id FROM cities c WHERE c.is_active = 1 AND (
                 EXISTS (SELECT 1 FROM walking_sessions s WHERE s.city_id = c.id)
                 OR EXISTS (SELECT 1 FROM city_heatmap_aggregates a WHERE a.city_id = c.id))'
        ), 'id'));
    }

    private static function utc(string $localDate, \DateTimeZone $tz): string
    {
        return (new \DateTimeImmutable($localDate . ' 00:00:00', $tz))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private static function state(string $key): ?string
    {
        $v = Database::fetchValue('SELECT state_value FROM system_state WHERE state_key = :k', ['k' => $key]);
        return $v === false || $v === null ? null : (string) $v;
    }

    private static function setState(string $key, string $value): void
    {
        Database::execute(
            'INSERT INTO system_state (state_key, state_value, updated_at) VALUES (:k, :v, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE state_value = VALUES(state_value), updated_at = UTC_TIMESTAMP()',
            ['k' => $key, 'v' => $value]
        );
    }
}
