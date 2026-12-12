<?php

declare(strict_types=1);

namespace Cityrova\Modules\Explore;

use Cityrova\Core\Database;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\Lang;
use Cityrova\Core\Logger;
use Cityrova\Core\Queue;
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\Heatmap\HeatmapService;
use Cityrova\Modules\Notification\NotificationService;
use Cityrova\Modules\Points\AchievementService;
use Cityrova\Modules\Points\PointsService;
use Cityrova\Modules\Notification\GraphGuard;
use Cityrova\Modules\Walk\Geo;
use Cityrova\Support\H3;

/**
 * Fog of war and neighbourhood turf.
 *
 *  - The fog: the city is covered until the person walks it. What clears it is their own resolution-10 cells
 *    (about 70 m across) from user_heatmap_visits, every walk ever, private to them like the personal heatmap.
 *  - Neighbourhoods: a city's resolution-7 cells (about 5 km², 343 resolution-10 cells each) whose centre is
 *    within a radius of the city's centre that grows with its population. Named after OpenStreetMap's place
 *    labels inside them when there is one (fetched once per city by a job), else by direction from the centre.
 *    "Explored" is the share of all their resolution-10 cells the person has walked.
 *  - Turf: each month the walker who walked a neighbourhood most holds it: the most cells walked there that
 *    month, counted once per walk, at least MIN_SCORE. Only people in the city ranking take part, shown by its
 *    pseudonym and never their name, and only the privacy-masked path counts (privacy zones and the ends of a
 *    walk never do). A tie leaves it with whoever held it. A month closes 12 hours after it ends: holders get
 *    points and a notice.
 */
final class ExploreService
{
    public const AREA_RES = 7;
    public const CELLS_PER_AREA = 343;
    /** Cells walked in a month (once per walk) to hold a neighbourhood: roughly a kilometre of walking there. */
    public const MIN_SCORE = 15;
    /** New cells in one walk that earn the explore_new points. */
    public const NEW_CELLS_FOR_POINTS = 25;
    /** Cells sent for the fog in one answer; the newest kept past it. */
    public const MAX_CELLS = 6000;
    /** Walked cells this far beyond the neighbourhoods still clear the fog on the city's map. */
    public const MARGIN_M = 3000;
    public const CLOSE_GRACE_HOURS = 12;
    private const SAMPLE_M = 300.0;
    private const STATE_CLOSED = 'explore.turf.closed';
    private const DIRECTIONS = ['n', 'ne', 'e', 'se', 's', 'sw', 'w', 'nw'];
    /** Streets and paths (OpenStreetMap highway ways) a neighbourhood needs to stay: fewer is sea or empty land. */
    public const MIN_STREETS = 15;
    /** OpenStreetMap place kinds that name a neighbourhood, best first. */
    private const PLACES = ['suburb' => 0, 'quarter' => 1, 'neighbourhood' => 2];

    /** Tests: replaces the HTTP call to Overpass. fn(string $url, string $body): array{status:int, body:string} */
    public static $transport = null;

    // ------------------------------------------------------------------ neighbourhoods

    /**
     * The neighbourhood a resolution-10 cell counts for: the resolution-7 cell its centre lies in, so a walk
     * always counts where it shows on the map (H3's own parent can be a neighbouring hexagon near the edges).
     */
    public static function areaOf(int $cell): int
    {
        [$lat, $lng] = H3::cellToLatLng($cell);
        return H3::latLngToCell($lat, $lng, self::AREA_RES);
    }

    /** The radius around the centre that holds a city's neighbourhoods. */
    public static function radiusFor(?int $population): int
    {
        $p = (int) $population;
        return match (true) {
            $p < 30000 => 2000,
            $p < 100000 => 3000,
            $p < 300000 => 4500,
            $p < 1000000 => 6000,
            default => 8000,
        };
    }

    /** A city's neighbourhoods, made the first time they are needed (none for a city without a centre). */
    public static function districts(array $city): array
    {
        $rows = self::districtRows((int) $city['id']);
        if ($rows || $city['center_lat'] === null || $city['center_lng'] === null) {
            return $rows;
        }
        self::build($city);
        return self::districtRows((int) $city['id']);
    }

    private static function districtRows(int $cityId): array
    {
        return Database::fetchAll('SELECT * FROM city_districts WHERE city_id = :c ORDER BY distance_m, area_cell_id', ['c' => $cityId]);
    }

    private static function build(array $city): void
    {
        $lat0 = (float) $city['center_lat'];
        $lng0 = (float) $city['center_lng'];
        $radius = self::radiusFor(isset($city['population']) ? (int) $city['population'] : null);
        // Sample the disc closely enough to meet every cell whose centre is inside it.
        $reach = $radius + 1300;
        $dLat = self::SAMPLE_M / 111320;
        $dLng = self::SAMPLE_M / (111320 * max(0.2, cos(deg2rad($lat0))));
        $spanLat = $reach / 111320;
        $spanLng = $reach / (111320 * max(0.2, cos(deg2rad($lat0))));
        $found = [H3::latLngToCell($lat0, $lng0, self::AREA_RES) => true];
        for ($lat = $lat0 - $spanLat; $lat <= $lat0 + $spanLat; $lat += $dLat) {
            for ($lng = $lng0 - $spanLng; $lng <= $lng0 + $spanLng; $lng += $dLng) {
                if (Geo::distance($lat0, $lng0, $lat, $lng) <= $reach) {
                    $found[H3::latLngToCell($lat, $lng, self::AREA_RES)] = true;
                }
            }
        }
        $centre = H3::latLngToCell($lat0, $lng0, self::AREA_RES);
        $cells = [];
        foreach (array_keys($found) as $cell) {
            [$lat, $lng] = H3::cellToLatLng($cell);
            $d = Geo::distance($lat0, $lng0, $lat, $lng);
            if ($cell === $centre || $d <= $radius) {
                $cells[] = ['cell' => $cell, 'lat' => $lat, 'lng' => $lng, 'd' => $d, 'dir' => self::direction($lat0, $lng0, $lat, $lng)];
            }
        }
        usort($cells, static fn (array $a, array $b): int => $a['d'] <=> $b['d']);
        $seen = [];
        Database::transaction(static function () use ($cells, $centre, $city, $radius, &$seen): void {
            foreach ($cells as $c) {
                if ($c['cell'] === $centre) {
                    $label = 'c';
                } else {
                    $n = $seen[$c['dir']] = ($seen[$c['dir']] ?? 0) + 1;
                    $label = $c['dir'] . ($n > 1 ? ':' . $n : '');
                }
                Database::execute(
                    'INSERT IGNORE INTO city_districts (city_id, area_cell_id, label, center_lat, center_lng, distance_m)
                     VALUES (:c, :a, :l, :lat, :lng, :d)',
                    ['c' => $city['id'], 'a' => $c['cell'], 'l' => $label, 'lat' => round($c['lat'], 6), 'lng' => round($c['lng'], 6), 'd' => (int) round($c['d'])]
                );
            }
            Database::execute(
                'INSERT IGNORE INTO explore_cities (city_id, radius_m, built_at) VALUES (:c, :r, UTC_TIMESTAMP())',
                ['c' => $city['id'], 'r' => $radius]
            );
        });
        if ((string) config('maps.overpass_url', '') !== '') {
            Queue::push('explore.names', ['city_id' => (int) $city['id']]);
        }
    }

    /** One of eight compass directions from the centre to a point. */
    private static function direction(float $lat0, float $lng0, float $lat, float $lng): string
    {
        $y = sin(deg2rad($lng - $lng0)) * cos(deg2rad($lat));
        $x = cos(deg2rad($lat0)) * sin(deg2rad($lat)) - sin(deg2rad($lat0)) * cos(deg2rad($lat)) * cos(deg2rad($lng - $lng0));
        $bearing = fmod(rad2deg(atan2($y, $x)) + 360, 360);
        return self::DIRECTIONS[(int) round($bearing / 45) % 8];
    }

    /** A neighbourhood's name in the request's language: OpenStreetMap's, else its direction from the centre. */
    public static function name(array $d): string
    {
        $osm = Lang::locale() === 'en' ? ($d['name_en'] ?: $d['name']) : ($d['name_el'] ?: $d['name']);
        if (is_string($osm) && $osm !== '') {
            return $osm;
        }
        [$dir, $n] = array_pad(explode(':', (string) $d['label']), 2, '1');
        return __('explore.dir.' . $dir) . ((int) $n > 1 ? ' ' . (int) $n : '');
    }

    /**
     * Job: one Overpass API call per city (only the city's box and the neighbourhoods' outlines are sent).
     * Neighbourhoods with fewer than MIN_STREETS streets and paths are dropped: sea, a port, empty land. The
     * rest are named after OpenStreetMap's suburb, quarter and neighbourhood labels inside each one; the centre
     * stays "Centre". Throws on a failed call, so the queue tries again later.
     */
    public static function fetchNames(int $cityId): void
    {
        $url = (string) config('maps.overpass_url', '');
        $districts = self::districtRows($cityId);
        if ($url === '' || !$districts) {
            return;
        }
        $bounds = [];
        foreach ($districts as $d) {
            $bounds[(int) $d['area_cell_id']] = H3::cellToBoundary((int) $d['area_cell_id']);
        }
        $all = array_merge(...array_values($bounds));
        $lats = array_column($all, 0);
        $lngs = array_column($all, 1);
        $box = sprintf('%.5f,%.5f,%.5f,%.5f', min($lats), min($lngs), max($lats), max($lngs));
        $query = '[out:json][timeout:90];node["place"~"^(suburb|quarter|neighbourhood)$"]["name"](' . $box . ');out body;';
        foreach ($districts as $d) {
            $poly = implode(' ', array_map(static fn (array $v): string => sprintf('%.5f %.5f', $v[0], $v[1]), $bounds[(int) $d['area_cell_id']]));
            $query .= 'way["highway"](poly:"' . $poly . '");out count;';
        }
        $res = self::$transport !== null ? (self::$transport)($url, 'data=' . rawurlencode($query)) : self::post($url, 'data=' . rawurlencode($query));
        if ($res['status'] !== 200) {
            throw new \RuntimeException('Overpass answered ' . $res['status']);
        }
        $places = [];
        $counts = [];
        foreach ((array) (json_decode($res['body'], true)['elements'] ?? []) as $e) {
            $tags = (array) ($e['tags'] ?? []);
            if (($e['type'] ?? '') === 'count') {
                $counts[] = (int) ($tags['ways'] ?? $tags['total'] ?? 0);
                continue;
            }
            if (!isset($e['lat'], $e['lon'], $tags['name'], self::PLACES[$tags['place'] ?? ''])) {
                continue;
            }
            $places[] = [
                'lat' => (float) $e['lat'], 'lng' => (float) $e['lon'], 'rank' => self::PLACES[$tags['place']],
                'name' => mb_substr((string) $tags['name'], 0, 120),
                'el' => isset($tags['name:el']) ? mb_substr((string) $tags['name:el'], 0, 120) : null,
                'en' => isset($tags['name:en']) ? mb_substr((string) $tags['name:en'], 0, 120) : null,
            ];
        }
        if (count($counts) !== count($districts)) {
            throw new \RuntimeException('Overpass gave ' . count($counts) . ' street counts for ' . count($districts) . ' neighbourhoods');
        }
        $used = [];
        foreach (array_values($districts) as $i => $d) {
            if ($d['label'] === 'c') {
                continue;
            }
            if ($counts[$i] < self::MIN_STREETS) {
                Database::execute('DELETE FROM city_districts WHERE city_id = :c AND area_cell_id = :a', ['c' => $cityId, 'a' => $d['area_cell_id']]);
                continue;
            }
            $lat = (float) $d['center_lat'];
            $lng = (float) $d['center_lng'];
            $inside = array_values(array_filter($places, static fn (array $p): bool => self::inside($p['lat'], $p['lng'], $bounds[(int) $d['area_cell_id']])));
            usort($inside, static fn (array $a, array $b): int => [$a['rank'], Geo::distance($lat, $lng, $a['lat'], $a['lng'])]
                <=> [$b['rank'], Geo::distance($lat, $lng, $b['lat'], $b['lng'])]);
            $pick = null;
            foreach ($inside as $p) {
                if (!isset($used[$p['name']])) {
                    $pick = $p;
                    break;
                }
            }
            if ($pick === null) {
                continue;
            }
            $used[$pick['name']] = true;
            Database::execute(
                'UPDATE city_districts SET name = :n, name_el = :el, name_en = :en WHERE city_id = :c AND area_cell_id = :a',
                ['n' => $pick['name'], 'el' => $pick['el'], 'en' => $pick['en'], 'c' => $cityId, 'a' => $d['area_cell_id']]
            );
        }
        Database::execute('UPDATE explore_cities SET names_at = UTC_TIMESTAMP() WHERE city_id = :c', ['c' => $cityId]);
        // With the sea and empty land gone, the city's landmarks can become place cards.
        PlaceService::ensure($cityId);
    }

    /** Whether a point is inside a polygon of [lat, lng] vertices. */
    public static function inside(float $lat, float $lng, array $polygon): bool
    {
        $in = false;
        $n = count($polygon);
        for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
            [$yi, $xi] = $polygon[$i];
            [$yj, $xj] = $polygon[$j];
            if ((($yi > $lat) !== ($yj > $lat)) && ($lng < ($xj - $xi) * ($lat - $yi) / (($yj - $yi) ?: 1e-12) + $xi)) {
                $in = !$in;
            }
        }
        return $in;
    }

    /** @return array{status:int, body:string} */
    public static function post(string $url, string $body): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'User-Agent: CITYROVA/1.0 (+https://cityrova.gr)'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 40,
        ]);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($response === false) {
            throw new \RuntimeException($error ?: 'no response');
        }
        return ['status' => $status, 'body' => (string) $response];
    }

    // ------------------------------------------------------------------ the person's map (owner only)

    /** The city to show: the one asked for, else the profile's, else the latest walk's. */
    public static function cityFor(int $userId, ?string $slug): ?array
    {
        if ($slug !== null && $slug !== '') {
            $city = CityService::findActiveBySlug($slug);
            if (!$city) {
                throw new ValidationException(['city' => __('validation.city')]);
            }
            return $city;
        }
        $id = Database::fetchValue('SELECT city_id FROM user_profiles WHERE user_id = :u', ['u' => $userId]);
        if ($id === null || $id === false) {
            $id = Database::fetchValue(
                "SELECT city_id FROM walking_sessions WHERE user_id = :u AND status = 'completed' AND validation_status = 'valid' AND city_id IS NOT NULL
                 ORDER BY started_at DESC LIMIT 1",
                ['u' => $userId]
            );
        }
        return $id !== null && $id !== false ? CityService::find((int) $id) : null;
    }

    /** The month in a city's time and its first day and the next month's first day. */
    private static function month(array $city, ?string $month = null): array
    {
        $tz = CityService::zone($city['timezone'] ?? null);
        $month ??= (new \DateTimeImmutable('now', $tz))->format('Y-m');
        $from = $month . '-01';
        return [$month, $from, (new \DateTimeImmutable($from))->modify('first day of next month')->format('Y-m-d')];
    }

    /** @return array<int,int> neighbourhood => cells walked in it, ever */
    private static function exploredBy(int $userId, array $areaIds): array
    {
        if (!$areaIds) {
            return [];
        }
        [$in, $p] = Database::in($areaIds, 'ea');
        $out = [];
        foreach (Database::fetchAll(
            "SELECT area_cell_id, COUNT(DISTINCT h3_cell_id) AS n FROM user_heatmap_visits WHERE user_id = :u AND area_cell_id IN ({$in}) GROUP BY area_cell_id",
            ['u' => $userId] + $p
        ) as $r) {
            $out[(int) $r['area_cell_id']] = (int) $r['n'];
        }
        return $out;
    }

    /** @return array<int,int> neighbourhood => the person's score there in the month */
    private static function scoresOf(int $userId, array $areaIds, string $from, string $to): array
    {
        if (!$areaIds) {
            return [];
        }
        [$in, $p] = Database::in($areaIds, 'sa');
        $out = [];
        foreach (Database::fetchAll(
            "SELECT area_cell_id, COUNT(*) AS n FROM user_heatmap_visits
             WHERE user_id = :u AND is_shareable = 1 AND visit_date >= :f AND visit_date < :t AND area_cell_id IN ({$in}) GROUP BY area_cell_id",
            ['u' => $userId, 'f' => $from, 't' => $to] + $p
        ) as $r) {
            $out[(int) $r['area_cell_id']] = (int) $r['n'];
        }
        return $out;
    }

    /** Holders who still take part (in the ranking, with a pseudonym, active). @return array<int,array> */
    private static function holders(array $areaIds, string $month): array
    {
        if (!$areaIds) {
            return [];
        }
        [$in, $p] = Database::in($areaIds, 'ha');
        $out = [];
        foreach (Database::fetchAll(
            "SELECT t.area_cell_id, t.user_id, t.score, ps.leaderboard_name FROM turf_holds t
             JOIN user_privacy_settings ps ON ps.user_id = t.user_id AND ps.leaderboard_opt_in = 1 AND ps.leaderboard_name IS NOT NULL
             JOIN users u ON u.id = t.user_id AND u.status = 'active'
             WHERE t.month = :m AND t.area_cell_id IN ({$in})",
            ['m' => $month] + $p
        ) as $r) {
            $out[(int) $r['area_cell_id']] = $r;
        }
        return $out;
    }

    private static function takesPart(int $userId): array
    {
        $row = Database::fetch('SELECT leaderboard_opt_in, leaderboard_name FROM user_privacy_settings WHERE user_id = :u', ['u' => $userId]);
        $in = (bool) ($row['leaderboard_opt_in'] ?? false) && ($row['leaderboard_name'] ?? null) !== null;
        return ['opted_in' => $in, 'pseudonym' => $in ? $row['leaderboard_name'] : null];
    }

    /** New cells this month: walked this month and never before it. */
    private static function newCells(int $userId, array $areaIds, string $from): int
    {
        if (!$areaIds) {
            return 0;
        }
        [$in, $p] = Database::in($areaIds, 'na');
        return (int) Database::fetchValue(
            "SELECT COUNT(DISTINCT v.h3_cell_id) FROM user_heatmap_visits v
             WHERE v.user_id = :u1 AND v.visit_date >= :f1 AND v.area_cell_id IN ({$in})
               AND NOT EXISTS (SELECT 1 FROM user_heatmap_visits o WHERE o.user_id = :u2 AND o.h3_cell_id = v.h3_cell_id AND o.visit_date < :f2)",
            ['u1' => $userId, 'u2' => $userId, 'f1' => $from, 'f2' => $from] + $p
        );
    }

    private static function pct(int $cells, int $total): float
    {
        return $total > 0 ? round(min(100, $cells * 100 / $total), 1) : 0.0;
    }

    /** GET /explore?city=: the person's fog, how much of the city they explored, and its neighbourhoods. */
    public static function show(int $userId, ?string $slug): array
    {
        $city = self::cityFor($userId, $slug);
        if (!$city) {
            return ['city' => null];
        }
        $districts = self::districts($city);
        $ids = array_map(static fn (array $d): int => (int) $d['area_cell_id'], $districts);
        [$month, $from, $to] = self::month($city);
        $explored = self::exploredBy($userId, $ids);
        $scores = self::scoresOf($userId, $ids, $from, $to);
        $holders = self::holders($ids, $month);
        $part = self::takesPart($userId);
        $blocked = self::blockedAmong($userId, array_map(static fn (array $h): int => (int) $h['user_id'], $holders));
        $total = self::CELLS_PER_AREA * count($ids);
        $walked = array_sum($explored);
        $held = 0;
        $out = [];
        foreach ($districts as $d) {
            $id = (int) $d['area_cell_id'];
            $h = $holders[$id] ?? null;
            $isMe = $h !== null && (int) $h['user_id'] === $userId;
            $held += $isMe ? 1 : 0;
            $out[] = [
                'id' => H3::toString($id),
                'name' => self::name($d),
                'center' => ['lat' => (float) $d['center_lat'], 'lng' => (float) $d['center_lng']],
                'boundary' => HeatmapService::boundary($id),
                'explored_cells' => $explored[$id] ?? 0,
                'pct' => self::pct($explored[$id] ?? 0, self::CELLS_PER_AREA),
                'my_score' => $scores[$id] ?? 0,
                // Holders appear only by their ranking pseudonym; someone blocked either way, as nobody named.
                'holder' => $h === null ? null : [
                    'is_me' => $isMe,
                    'name' => $isMe || isset($blocked[(int) $h['user_id']]) ? null : $h['leaderboard_name'],
                    'score' => (int) $h['score'],
                ],
            ];
        }
        [$cells, $truncated] = self::fogCells($userId, $city);
        return [
            'city' => CityService::toApi($city) + ['center' => ['lat' => (float) $city['center_lat'], 'lng' => (float) $city['center_lng']]],
            'explored' => ['cells' => $walked, 'total' => $total, 'pct' => self::pct($walked, $total)],
            'month' => $month,
            'month_new_cells' => self::newCells($userId, $ids, $from),
            'turf' => $part + ['held' => $held, 'min_score' => self::MIN_SCORE],
            'districts' => $out,
            'cells' => $cells,
            'truncated' => $truncated,
            // Place cards on the map: unlocked ones by name, locked ones as a question mark to walk to.
            'places' => PlaceService::pins($userId, $city),
        ];
    }

    /** GET /explore/brief: the Feed's line. */
    public static function brief(int $userId): array
    {
        $city = self::cityFor($userId, null);
        if (!$city) {
            return ['city' => null];
        }
        $districts = self::districts($city);
        $ids = array_map(static fn (array $d): int => (int) $d['area_cell_id'], $districts);
        [$month, $from] = self::month($city);
        $walked = array_sum(self::exploredBy($userId, $ids));
        $held = 0;
        foreach (self::holders($ids, $month) as $h) {
            $held += (int) $h['user_id'] === $userId ? 1 : 0;
        }
        return [
            'city' => ['slug' => $city['slug'], 'name' => CityService::label($city)],
            'pct' => self::pct($walked, self::CELLS_PER_AREA * count($ids)),
            'cells' => $walked,
            'held' => $held,
            'neighbourhoods' => count($ids),
            'month_new_cells' => self::newCells($userId, $ids, $from),
        ];
    }

    /** @return array<int,true> those of the ids who blocked the person or whom they blocked */
    private static function blockedAmong(int $userId, array $ids): array
    {
        $out = [];
        foreach (array_unique($ids) as $id) {
            if ($id !== $userId && GraphGuard::blockedEither($userId, $id)) {
                $out[$id] = true;
            }
        }
        return $out;
    }

    /**
     * The person's own cells around a city (its neighbourhoods and MARGIN_M beyond), each as its outline:
     * the holes in the fog. @return array{0:list<list<array{0:float,1:float}>>,1:bool}
     */
    private static function fogCells(int $userId, array $city): array
    {
        $lat0 = (float) $city['center_lat'];
        $lng0 = (float) $city['center_lng'];
        $reach = self::radiusFor(isset($city['population']) ? (int) $city['population'] : null) + self::MARGIN_M;
        $areas = [];
        foreach (Database::fetchAll('SELECT DISTINCT area_cell_id FROM user_heatmap_visits WHERE user_id = :u AND area_cell_id <> 0', ['u' => $userId]) as $r) {
            [$lat, $lng] = H3::cellToLatLng((int) $r['area_cell_id']);
            if (Geo::distance($lat0, $lng0, $lat, $lng) <= $reach) {
                $areas[] = (int) $r['area_cell_id'];
            }
        }
        if (!$areas) {
            return [[], false];
        }
        [$in, $p] = Database::in($areas, 'fa');
        $rows = Database::fetchAll(
            "SELECT h3_cell_id, MAX(visit_date) AS last FROM user_heatmap_visits WHERE user_id = :u AND area_cell_id IN ({$in})
             GROUP BY h3_cell_id ORDER BY last DESC LIMIT " . (self::MAX_CELLS + 1),
            ['u' => $userId] + $p
        );
        $cells = [];
        foreach (array_slice($rows, 0, self::MAX_CELLS) as $r) {
            $cells[] = array_map(static fn (array $v): array => [round($v[0], 5), round($v[1], 5)], H3::cellToBoundary((int) $r['h3_cell_id']));
        }
        return [$cells, count($rows) > self::MAX_CELLS];
    }

    // ------------------------------------------------------------------ turf

    /** Neighbourhoods in any city, from a list of resolution-7 cells. @return array<int,true> */
    private static function known(array $areaIds): array
    {
        if (!$areaIds) {
            return [];
        }
        [$in, $p] = Database::in(array_values(array_unique($areaIds)), 'ka');
        $out = [];
        foreach (Database::fetchAll("SELECT DISTINCT area_cell_id FROM city_districts WHERE area_cell_id IN ({$in})", $p) as $r) {
            $out[(int) $r['area_cell_id']] = true;
        }
        return $out;
    }

    private static function closedMonth(): ?string
    {
        $v = Database::fetchValue('SELECT state_value FROM system_state WHERE state_key = :k', ['k' => self::STATE_CLOSED]);
        return is_string($v) ? $v : null;
    }

    /**
     * Works out who holds a neighbourhood in a month and stores it. A month already closed is left alone
     * unless $closing. Returns [previous holder, holder now], either null.
     */
    public static function recompute(int $areaId, string $month, bool $closing = false): array
    {
        $closed = self::closedMonth();
        if (!$closing && $closed !== null && strcmp($month, $closed) <= 0) {
            return [null, null];
        }
        $from = $month . '-01';
        $to = (new \DateTimeImmutable($from))->modify('first day of next month')->format('Y-m-d');
        $current = Database::fetch('SELECT user_id, score FROM turf_holds WHERE area_cell_id = :a AND month = :m', ['a' => $areaId, 'm' => $month]);
        $prev = $current ? (int) $current['user_id'] : null;
        $top = Database::fetchAll(
            'SELECT v.user_id, COUNT(*) AS score, MIN(v.id) AS first_id FROM user_heatmap_visits v
             JOIN user_privacy_settings ps ON ps.user_id = v.user_id AND ps.leaderboard_opt_in = 1 AND ps.leaderboard_name IS NOT NULL
             JOIN users u ON u.id = v.user_id AND u.status = \'active\'
             WHERE v.area_cell_id = :a AND v.is_shareable = 1 AND v.visit_date >= :f AND v.visit_date < :t
             GROUP BY v.user_id HAVING score >= :min ORDER BY score DESC, first_id ASC LIMIT 10',
            ['a' => $areaId, 'f' => $from, 't' => $to, 'min' => self::MIN_SCORE]
        );
        if (!$top) {
            if ($current) {
                Database::execute('DELETE FROM turf_holds WHERE area_cell_id = :a AND month = :m', ['a' => $areaId, 'm' => $month]);
            }
            return [$prev, null];
        }
        $best = (int) $top[0]['score'];
        $winner = $top[0];
        foreach ($top as $t) {
            // A tie leaves the neighbourhood with whoever held it.
            if ((int) $t['score'] === $best && (int) $t['user_id'] === $prev) {
                $winner = $t;
                break;
            }
        }
        $now = (int) $winner['user_id'];
        if ($current && $prev === $now) {
            Database::execute('UPDATE turf_holds SET score = :s WHERE area_cell_id = :a AND month = :m', ['s' => $winner['score'], 'a' => $areaId, 'm' => $month]);
        } else {
            Database::execute(
                'INSERT INTO turf_holds (area_cell_id, month, user_id, score, taken_at) VALUES (:a, :m, :u, :s, UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), score = VALUES(score), taken_at = VALUES(taken_at)',
                ['a' => $areaId, 'm' => $month, 'u' => $now, 's' => $winner['score']]
            );
        }
        return [$prev, $now];
    }

    /**
     * A walk was processed (or processed again): its new cells may pay points, and the neighbourhoods it went
     * through may change hands. Those who take or lose one this month hear about it.
     */
    public static function walkProcessed(int $sessionId): void
    {
        $s = Database::fetch('SELECT id, user_id, city_id, status, validation_status FROM walking_sessions WHERE id = :s', ['s' => $sessionId]);
        if (!$s) {
            return;
        }
        $userId = (int) $s['user_id'];
        if ($s['city_id'] !== null && ($city = CityService::find((int) $s['city_id']))) {
            self::districts($city);
        }
        $pairs = Database::fetchAll(
            "SELECT DISTINCT area_cell_id, DATE_FORMAT(visit_date, '%Y-%m') AS month FROM user_heatmap_visits WHERE session_id = :s AND area_cell_id <> 0",
            ['s' => $sessionId]
        );
        if (!$pairs) {
            return;
        }
        if (self::walkNewCells($sessionId, $userId) >= self::NEW_CELLS_FOR_POINTS) {
            PointsService::award($userId, 'explore_new', 'walk_session', $sessionId, 'walk:' . $sessionId);
        }
        self::settle($pairs, true);
    }

    /** How many fog cells a walk cleared that the person had never walked before it. */
    public static function walkNewCells(int $sessionId, int $userId): int
    {
        return (int) Database::fetchValue(
            'SELECT COUNT(DISTINCT v.h3_cell_id) FROM user_heatmap_visits v
             WHERE v.session_id = :s1 AND NOT EXISTS (
                SELECT 1 FROM user_heatmap_visits o WHERE o.user_id = :u AND o.h3_cell_id = v.h3_cell_id AND o.session_id <> :s2
                  AND (o.visit_date < v.visit_date OR (o.visit_date = v.visit_date AND o.session_id < :s3)))',
            ['s1' => $sessionId, 's2' => $sessionId, 's3' => $sessionId, 'u' => $userId]
        );
    }

    /**
     * Something changed a person's walks (one deleted, privacy zones or the ranking setting changed):
     * the neighbourhoods they walked or hold in the open months are worked out again, quietly.
     */
    public static function userChanged(int $userId): void
    {
        $closed = self::closedMonth() ?? '0000-00';
        $since = (new \DateTimeImmutable('first day of last month'))->format('Y-m-01');
        $pairs = array_merge(
            Database::fetchAll(
                "SELECT DISTINCT area_cell_id, DATE_FORMAT(visit_date, '%Y-%m') AS month FROM user_heatmap_visits
                 WHERE user_id = :u AND visit_date >= :d AND area_cell_id <> 0",
                ['u' => $userId, 'd' => $since]
            ),
            Database::fetchAll('SELECT area_cell_id, month FROM turf_holds WHERE user_id = :u AND month > :c AND closed_at IS NULL', ['u' => $userId, 'c' => $closed])
        );
        self::settle($pairs, false);
    }

    /** Recomputes each (neighbourhood, month) pair and, when $notify, tells this month's winners and losers. */
    private static function settle(array $pairs, bool $notify): void
    {
        $known = self::known(array_map(static fn (array $p): int => (int) $p['area_cell_id'], $pairs));
        $thisMonth = (new \DateTimeImmutable('now', CityService::zone(null)))->format('Y-m');
        $taken = [];
        $lost = [];
        $done = [];
        foreach ($pairs as $p) {
            $area = (int) $p['area_cell_id'];
            $key = $area . '|' . $p['month'];
            if (!isset($known[$area]) || isset($done[$key])) {
                continue;
            }
            $done[$key] = true;
            [$prev, $now] = self::recompute($area, (string) $p['month']);
            if (!$notify || $prev === $now || $p['month'] !== $thisMonth) {
                continue;
            }
            if ($now !== null) {
                $taken[$now][] = $area;
            }
            if ($prev !== null) {
                $lost[$prev][] = $area;
            }
        }
        foreach ($taken as $userId => $areas) {
            self::notify($userId, 'turf_taken', $areas);
        }
        foreach ($lost as $userId => $areas) {
            // At most one "lost" notice a day: losing ground should spur a walk, not nag.
            if (Database::fetchValue(
                "SELECT 1 FROM notifications WHERE user_id = :u AND event_type = 'turf_lost' AND created_at >= UTC_TIMESTAMP() - INTERVAL 1 DAY",
                ['u' => $userId]
            ) === null) {
                self::notify($userId, 'turf_lost', $areas);
            }
        }
    }

    /** A turf notice naming the first neighbourhood in the recipient's language, and how many there were. */
    private static function notify(int $userId, string $type, array $areas, array $extra = []): void
    {
        $locale = (string) (Database::fetchValue('SELECT locale FROM users WHERE id = :u', ['u' => $userId]) ?: 'el');
        $d = Database::fetch('SELECT d.*, c.slug FROM city_districts d JOIN cities c ON c.id = d.city_id WHERE d.area_cell_id = :a LIMIT 1', ['a' => $areas[0]]);
        if (!$d) {
            return;
        }
        NotificationService::notify($userId, $type, null, [
            'area' => H3::toString((int) $areas[0]),
            'city' => $d['slug'],
            'area_name' => Lang::using($locale, static fn (): string => self::name($d)),
            'count' => count($areas),
        ] + $extra);
    }

    /**
     * Housekeeping: from 12:00 on the 1st (home market's time), the month just ended is settled once: every
     * neighbourhood walked in it is worked out with its late walks counted, holders get points for each one
     * and a notice, and their achievements are checked.
     */
    public static function housekeeping(): void
    {
        $now = new \DateTimeImmutable('now', CityService::zone(null));
        if ((int) $now->format('j') === 1 && (int) $now->format('G') < self::CLOSE_GRACE_HOURS) {
            return;
        }
        $previous = $now->modify('first day of last month')->format('Y-m');
        if (self::closedMonth() !== null && strcmp($previous, (string) self::closedMonth()) <= 0) {
            return;
        }
        self::closeMonth($previous);
        Database::execute(
            'INSERT INTO system_state (state_key, state_value, updated_at) VALUES (:k, :v, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE state_value = VALUES(state_value), updated_at = UTC_TIMESTAMP()',
            ['k' => self::STATE_CLOSED, 'v' => $previous]
        );
    }

    /** Settles one month (idempotent: points are paid once and a closed hold is not paid again). */
    public static function closeMonth(string $month): void
    {
        $from = $month . '-01';
        $to = (new \DateTimeImmutable($from))->modify('first day of next month')->format('Y-m-d');
        $areas = array_merge(
            Database::fetchAll(
                'SELECT DISTINCT v.area_cell_id FROM user_heatmap_visits v JOIN city_districts d ON d.area_cell_id = v.area_cell_id
                 WHERE v.visit_date >= :f AND v.visit_date < :t AND v.is_shareable = 1',
                ['f' => $from, 't' => $to]
            ),
            Database::fetchAll('SELECT area_cell_id FROM turf_holds WHERE month = :m AND closed_at IS NULL', ['m' => $month])
        );
        $done = [];
        foreach ($areas as $a) {
            $area = (int) $a['area_cell_id'];
            if (!isset($done[$area])) {
                $done[$area] = true;
                self::recompute($area, $month, true);
            }
        }
        $won = [];
        foreach (Database::fetchAll('SELECT area_cell_id, user_id FROM turf_holds WHERE month = :m AND closed_at IS NULL', ['m' => $month]) as $h) {
            $userId = (int) $h['user_id'];
            PointsService::award($userId, 'turf_month', 'neighbourhood', null, $month . ':' . H3::toString((int) $h['area_cell_id']));
            Database::execute('UPDATE turf_holds SET closed_at = UTC_TIMESTAMP() WHERE area_cell_id = :a AND month = :m', ['a' => $h['area_cell_id'], 'm' => $month]);
            $won[$userId][] = (int) $h['area_cell_id'];
        }
        foreach ($won as $userId => $list) {
            self::notify($userId, 'turf_month', $list, ['month' => $month]);
        }
        AchievementService::checkMany(array_keys($won));
        if ($won) {
            Logger::info('Neighbourhood turf settled', ['month' => $month, 'holders' => count($won)]);
        }
    }

    // ------------------------------------------------------------------ achievements, export, deletion

    /** For achievements: the most of any city explored (whole percent) and neighbourhood-months held. */
    public static function stats(int $userId): array
    {
        $ids = array_map('intval', array_column(Database::fetchAll(
            "SELECT DISTINCT city_id FROM walking_sessions WHERE user_id = :u AND status = 'completed' AND validation_status = 'valid' AND city_id IS NOT NULL",
            ['u' => $userId]
        ), 'city_id'));
        $best = 0.0;
        foreach (array_slice($ids, 0, 20) as $cityId) {
            $city = CityService::find($cityId);
            if (!$city) {
                continue;
            }
            $areas = array_map(static fn (array $d): int => (int) $d['area_cell_id'], self::districts($city));
            $best = max($best, self::pct(array_sum(self::exploredBy($userId, $areas)), self::CELLS_PER_AREA * count($areas)));
        }
        return [
            'explored_pct' => (int) floor($best),
            'turf_months' => (int) Database::fetchValue('SELECT COUNT(*) FROM turf_holds WHERE user_id = :u AND closed_at IS NOT NULL', ['u' => $userId]),
        ];
    }

    public static function export(int $userId): array
    {
        return array_map(static function (array $r): array {
            return [
                'month' => $r['month'],
                'neighbourhood' => H3::toString((int) $r['area_cell_id']),
                'score' => (int) $r['score'],
                'taken_at' => iso8601($r['taken_at']),
                'settled' => $r['closed_at'] !== null,
            ];
        }, Database::fetchAll('SELECT * FROM turf_holds WHERE user_id = :u ORDER BY month, area_cell_id', ['u' => $userId]));
    }

    public static function purgeUser(int $userId): void
    {
        Database::execute('DELETE FROM turf_holds WHERE user_id = :u', ['u' => $userId]);
    }
}
