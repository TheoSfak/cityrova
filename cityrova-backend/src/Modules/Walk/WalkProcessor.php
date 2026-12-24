<?php

declare(strict_types=1);

namespace Cityrova\Modules\Walk;

use Cityrova\Core\Database;
use Cityrova\Modules\Heatmap\HeatmapService;

/**
 * The GPS worker (spec §4.7, CR-009). Turns the raw points of a finished session into:
 *  - accepted/rejected flags on every point (low accuracy, jumps, jitter, out of the walk's time),
 *  - distance, active duration and pace, measured within segments only (never across a pause),
 *  - a private polyline (the owner's full path) and a shareable polyline with the first/last stretch
 *    and every active privacy zone cut out, both as Google Encoded Polylines, plus a bounding box
 *    computed from the shareable path only.
 * Processing is deterministic, so a session can be processed again (e.g. after zones change).
 */
final class WalkProcessor
{
    /** Points less accurate than this are discarded. */
    public const MAX_ACCURACY_M = 50.0;
    /** Faster than this between two fixes is a GPS jump, not walking or even running. */
    public const MAX_SPEED_MPS = 8.0;
    /** Moves shorter than this are GPS jitter around a standing walker. */
    public const MIN_STEP_M = 3.0;
    /** Consecutive "jumps" that agree with each other mean the anchor was the bad fix: re-anchor. */
    public const REANCHOR_AFTER = 3;
    /** The first and last stretch of a walk (along the path and as a circle) never become shareable. */
    public const TRIM_M = 200.0;
    public const SIMPLIFY_M = 3.0;
    /** How close together the points are put back when a saved path is masked again. */
    public const REMASK_STEP_M = 5.0;
    public const MIN_DISTANCE_M = 100.0;
    /** A "walk" averaging more than this (12.6 km/h) is flagged and kept private. */
    public const SUSPICIOUS_SPEED_MPS = 3.5;
    /**
     * Anti-cheat: any stretch of at least VEHICLE_WINDOW_S faster than this (10.8 km/h) is a car, a bike or
     * a motorbike, not a walk. It is cut out of the distance, the time and the route; the walking around it
     * still counts. Two minutes, so one quick dash across a road never trips it. It is judged on every usable
     * fix, the ones the jump check above rejected included: a car above MAX_SPEED_MPS leaves only rejected
     * fixes, so judging the accepted ones alone never saw it.
     */
    public const VEHICLE_MPS = 3.0;
    public const VEHICLE_WINDOW_S = 120;
    /** Faster than this between two fixes is not even a car: a GPS spike or a stale fix, never a drive. */
    public const TELEPORT_MPS = 70.0;
    /**
     * Standing still is not walking: STILL_S or more within STILL_R_M of one spot (a café, a bench, a walk
     * left running at home overnight) is cut from the time, and the GPS jitter there from the distance.
     */
    public const STILL_R_M = 50.0;
    public const STILL_S = 300;
    /**
     * Steps, when the phone counted them: a walk faster than this (8 km/h) with fewer than one step every
     * STEP_MAX_M metres is on wheels. Never applied at walking pace, so a wheelchair or a pushchair walk is never flagged.
     */
    public const STEP_CHECK_MPS = 2.2;
    public const STEP_MAX_M = 2.0;
    public const CITY_RADIUS_M = 30000.0;

    /** Worker entry point for 'walk.process'. */
    public static function process(int $sessionId): void
    {
        $session = WalkSessionService::find($sessionId);
        if (!$session || $session['status'] !== 'processing') {
            return;
        }
        self::persist($session, self::compute($session));
        // Buddies who confirmed while the walk was still recording get their co-walk post now.
        WalkPostService::sync($sessionId);
        // Points and achievements for the walk, its confirmed buddies and group walks it was part of.
        \Cityrova\Modules\Points\PointsService::walkProcessed($sessionId);
        // A walk that followed a drawn route ("Walk it") gets its time on that route.
        PlannedRouteService::recordAttempt($sessionId);
        // Any buddy whose own walk overlapped this one in time and stayed close enough, long enough.
        TogetherService::detect($sessionId);
    }

    /** Worker entry point for 'walk.remask': privacy zones changed, rebuild the shareable paths. */
    public static function remaskUser(int $userId): int
    {
        $sessions = Database::fetchAll(
            "SELECT s.* FROM walking_sessions s JOIN walking_routes r ON r.session_id = s.id
             WHERE s.user_id = :u AND s.status = 'completed'",
            ['u' => $userId]
        );
        foreach ($sessions as $session) {
            $result = $session['points_purged_at'] === null ? self::compute($session) : null;
            // Raw points are deleted some time after the walk. Never work a walk out again from missing points.
            if ($result === null || $result['point_count'] === 0 || $result['point_count'] < (int) $session['point_count']) {
                self::remaskSaved($session);
                continue;
            }
            self::persist($session, $result);
        }
        return count($sessions);
    }

    /**
     * Re-masks a walk whose raw points are gone, from its saved private path. Only what others may see
     * changes; the walk's distance, time and private path stay as they are.
     */
    private static function remaskSaved(array $session): void
    {
        $sessionId = (int) $session['id'];
        $route = Database::fetch('SELECT id, polyline_private FROM walking_routes WHERE session_id = :s', ['s' => $sessionId]);
        if (!$route) {
            return;
        }
        // The saved path has few points on straight stretches: put some back, so it is cut where a recorded one would be.
        $pieces = array_values(array_filter(array_map(
            static fn (string $line): array => Geo::densify(Geo::decode($line), self::REMASK_STEP_M),
            RouteService::pieces($route['polyline_private'])
        )));
        $masked = self::shareable($pieces, PrivacyZoneService::activeCircles((int) $session['user_id']));
        $shareable = array_map(static fn (array $p): array => Geo::simplify($p, self::SIMPLIFY_M), $masked);
        $box = Geo::bbox($shareable);
        Database::transaction(static function () use ($sessionId, $route, $masked, $shareable, $box): void {
            Database::execute(
                'UPDATE walking_routes SET polyline_shareable = :ps, min_lat = :a1, max_lat = :a2, min_lng = :o1, max_lng = :o2,
                    shareable_distance_meters = :sd, updated_at = UTC_TIMESTAMP() WHERE id = :id',
                [
                    'ps' => json_encode(array_map([Geo::class, 'encode'], $shareable)),
                    'a1' => $box['min_lat'] ?? null, 'a2' => $box['max_lat'] ?? null,
                    'o1' => $box['min_lng'] ?? null, 'o2' => $box['max_lng'] ?? null,
                    'sd' => (int) round(array_sum(array_map([Geo::class, 'length'], $masked))), 'id' => (int) $route['id'],
                ]
            );
            HeatmapService::reshareSession($sessionId, $masked);
        });
    }

    /** Reads the session's points and runs the pure pipeline. */
    public static function compute(array $session): array
    {
        $rows = Database::fetchAll(
            'SELECT id, segment_number, latitude, longitude, recorded_at, horizontal_accuracy_m
             FROM walking_points WHERE session_id = :s
             ORDER BY segment_number, recorded_at, sequence_number',
            ['s' => (int) $session['id']]
        );
        $points = array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'segment' => (int) $r['segment_number'],
            'lat' => (float) $r['latitude'],
            'lng' => (float) $r['longitude'],
            'ts' => self::ts((string) $r['recorded_at']),
            'accuracy' => $r['horizontal_accuracy_m'] !== null ? (float) $r['horizontal_accuracy_m'] : null,
        ], $rows);
        $start = strtotime($session['started_at'] . ' UTC');
        $end = $session['finished_at'] !== null ? strtotime($session['finished_at'] . ' UTC') : time();

        $result = self::filter($points, $start, $end);
        $result['shareable'] = self::shareable($result['pieces'], PrivacyZoneService::activeCircles((int) $session['user_id']));
        $result['point_count'] = count($points);
        return $result;
    }

    /**
     * Pure filtering step. Points: [id, segment, lat, lng, ts, accuracy], sorted by segment then time.
     * @return array{decisions:array<int,?string>,pieces:list<list<array{0:float,1:float}>>,distance:float,duration:int,accepted:int}
     *         decisions maps point id → null (accepted) or the filter reason.
     */
    public static function filter(array $points, int $startTs, int $endTs): array
    {
        $decisions = [];
        $pieces = [];
        $distance = 0.0;
        $duration = 0.0;

        $bySegment = [];
        foreach ($points as $p) {
            $bySegment[$p['segment']][] = $p;
        }
        $raw = [];   // per segment, every usable fix in time order: [lat, lng, ts, id]
        $spans = []; // per segment, its first and last fix time
        foreach ($bySegment as $segmentPoints) {
            $piece = [];
            $anchor = null;
            $jumps = [];
            $first = null;
            $last = null;
            $usable = [];
            foreach ($segmentPoints as $p) {
                if ($p['ts'] < $startTs - 60 || $p['ts'] > $endTs + 60) {
                    $decisions[$p['id']] = 'out_of_range';
                    continue;
                }
                $first ??= $p['ts'];
                $last = $p['ts'];
                if ($p['accuracy'] !== null && $p['accuracy'] > self::MAX_ACCURACY_M) {
                    $decisions[$p['id']] = 'low_accuracy';
                    continue;
                }
                if (!$usable || $p['ts'] > $usable[count($usable) - 1][2]) {
                    $usable[] = [$p['lat'], $p['lng'], $p['ts'], $p['id']];
                }
                if ($anchor === null) {
                    $decisions[$p['id']] = null;
                    $piece[] = [$p['lat'], $p['lng'], $p['ts'], $p['id']];
                    $anchor = $p;
                    continue;
                }
                $dt = $p['ts'] - $anchor['ts'];
                if ($dt <= 0) {
                    $decisions[$p['id']] = 'duplicate';
                    continue;
                }
                $d = Geo::distance($anchor['lat'], $anchor['lng'], $p['lat'], $p['lng']);
                if ($d / $dt > self::MAX_SPEED_MPS) {
                    $prev = $jumps ? end($jumps) : null;
                    $consistent = $prev === null || ($p['ts'] > $prev['ts']
                        && Geo::distance($prev['lat'], $prev['lng'], $p['lat'], $p['lng']) / ($p['ts'] - $prev['ts']) <= self::MAX_SPEED_MPS);
                    $jumps = $consistent ? [...$jumps, $p] : [$p];
                    $decisions[$p['id']] = 'jump';
                    if (count($jumps) >= self::REANCHOR_AFTER) {
                        // The old anchor was the outlier (or the walker really moved during a gap):
                        // start a new piece from the agreeing points, without bridging the gap.
                        if (count($piece) >= 2) {
                            $pieces[] = $piece;
                        } else {
                            $decisions[$anchor['id']] = 'jump'; // a lone fix that everything after disagrees with
                        }
                        $piece = [];
                        foreach ($jumps as $i => $j) {
                            $decisions[$j['id']] = null;
                            $piece[] = [$j['lat'], $j['lng'], $j['ts'], $j['id']];
                            if ($i > 0) {
                                $distance += Geo::distance($jumps[$i - 1]['lat'], $jumps[$i - 1]['lng'], $j['lat'], $j['lng']);
                            }
                        }
                        $anchor = end($jumps);
                        $jumps = [];
                    }
                    continue;
                }
                $jumps = [];
                if ($d < self::MIN_STEP_M) {
                    $decisions[$p['id']] = 'jitter';
                    continue;
                }
                $decisions[$p['id']] = null;
                $piece[] = [$p['lat'], $p['lng'], $p['ts'], $p['id']];
                $distance += $d;
                $anchor = $p;
            }
            if (count($piece) >= 2) {
                $pieces[] = $piece;
            } elseif (count($piece) === 1) {
                $pieces[] = $piece; // a lone fix still counts as accepted; dropped from polylines below
            }
            if ($first !== null) {
                $duration += $last - $first;
                $spans[] = [$first, $last];
            }
            $raw[] = $usable;
        }
        [$fast, $vehicleM] = self::vehicleSpans($raw);
        foreach ($raw as $usable) {
            foreach ($usable as $q) {
                if (self::within($q[2], $fast)) {
                    $decisions[$q[3]] = 'vehicle'; // accepted or rejected as a jump: it was the drive
                }
            }
        }
        [$pieces, $vehicleCut] = self::withoutVehicles($pieces, $fast);
        [$pieces, $stillCut, $still] = self::withoutStill($pieces, $decisions);
        $accepted = count(array_filter($decisions, static fn (?string $r): bool => $r === null));
        return [
            'decisions' => $decisions,
            'pieces' => array_values(array_map(
                static fn (array $p): array => array_map(static fn (array $q): array => [$q[0], $q[1]], $p),
                array_filter($pieces, static fn (array $p): bool => count($p) >= 2)
            )),
            'distance' => max(0.0, $distance - $vehicleCut - $stillCut),
            'duration' => (int) round(max(0.0, $duration - self::covered([...$fast, ...$still], $spans))),
            'accepted' => $accepted,
            'vehicle_meters' => (int) round($vehicleM),
        ];
    }

    /**
     * Anti-cheat: the times where the walker covered more than VEHICLE_MPS over VEHICLE_WINDOW_S, judged on
     * every usable fix (pieces of the segment's fixes split at teleports, single spikes dropped, each end of a
     * window the median of three fixes so one bad fix cannot fake a drive).
     * @param list<list<array>> $raw per segment, [lat, lng, ts, id] in time order
     * @return array{0:list<array{0:float,1:float}>,1:float} merged [from, to] times, and the metres driven in them
     */
    private static function vehicleSpans(array $raw): array
    {
        $runs = [];
        foreach ($raw as $usable) {
            array_push($runs, ...self::runs($usable));
        }
        $spans = [];
        foreach ($runs as $run) {
            $n = count($run);
            if ($n < 3) {
                continue;
            }
            $pos = self::smoothed($run);
            $windows = [];
            $j = 0;
            for ($i = 0; $i < $n; $i++) {
                $j = max($j, $i + 1);
                while ($j < $n && $run[$j][2] - $run[$i][2] < self::VEHICLE_WINDOW_S) {
                    $j++;
                }
                if ($j >= $n) {
                    break;
                }
                $dt = $run[$j][2] - $run[$i][2];
                if (Geo::distance($pos[$i][0], $pos[$i][1], $pos[$j][0], $pos[$j][1]) / $dt > self::VEHICLE_MPS) {
                    $windows[] = [$i, $j];
                }
            }
            // A window that only just turns fast still holds up to two minutes of walking at its edges: the
            // drive itself starts where the fixes first move faster than walking, and ends where they stop.
            foreach (self::merge($windows) as [$a, $b]) {
                $fastStep = static fn (int $k): bool => $k + 2 < $n && Geo::distance($pos[$k][0], $pos[$k][1], $pos[$k + 2][0], $pos[$k + 2][1])
                    / max(0.001, $run[$k + 2][2] - $run[$k][2]) > self::VEHICLE_MPS;
                while ($a + 2 <= $b && !$fastStep($a)) {
                    $a++;
                }
                while ($b - 2 >= $a && !$fastStep($b - 2)) {
                    $b--;
                }
                if ($b > $a) {
                    $spans[] = [$run[$a][2], $run[$b][2]];
                }
            }
        }
        $spans = self::merge($spans);
        $meters = 0.0;
        if ($spans) {
            foreach ($runs as $run) {
                for ($k = 1, $n = count($run); $k < $n; $k++) {
                    if (self::within($run[$k - 1][2], $spans) && self::within($run[$k][2], $spans)) {
                        $meters += Geo::distance($run[$k - 1][0], $run[$k - 1][1], $run[$k][0], $run[$k][1]);
                    }
                }
            }
        }
        return [$spans, $meters];
    }

    /** A segment's fixes without lone spikes, split where it teleports (a stale fix, the GPS waking up). */
    private static function runs(array $usable): array
    {
        $speed = static fn (array $a, array $b): float => Geo::distance($a[0], $a[1], $b[0], $b[1]) / max(0.001, $b[2] - $a[2]);
        $n = count($usable);
        $kept = [];
        for ($k = 0; $k < $n; $k++) {
            if ($k > 0 && $k < $n - 1 && $speed($usable[$k - 1], $usable[$k]) > self::TELEPORT_MPS
                && $speed($usable[$k], $usable[$k + 1]) > self::TELEPORT_MPS
                && $speed($usable[$k - 1], $usable[$k + 1]) <= self::TELEPORT_MPS) {
                continue;
            }
            $kept[] = $usable[$k];
        }
        $runs = [];
        $run = [];
        foreach ($kept as $q) {
            if ($run && $speed($run[count($run) - 1], $q) > self::TELEPORT_MPS) {
                $runs[] = $run;
                $run = [];
            }
            $run[] = $q;
        }
        if ($run) {
            $runs[] = $run;
        }
        return $runs;
    }

    /** Each fix's position as the median of it and its neighbours (three fixes, shifted inward at the ends). */
    private static function smoothed(array $run): array
    {
        $n = count($run);
        $out = [];
        for ($k = 0; $k < $n; $k++) {
            $lo = max(0, min($k - 1, $n - 3));
            $lats = [$run[$lo][0], $run[$lo + 1][0], $run[$lo + 2][0]];
            $lngs = [$run[$lo][1], $run[$lo + 1][1], $run[$lo + 2][1]];
            sort($lats);
            sort($lngs);
            $out[] = [$lats[1], $lngs[1]];
        }
        return $out;
    }

    /**
     * Cuts the accepted fixes inside the vehicle times out of the pieces, splitting them there so no line
     * bridges a drive. Pieces hold [lat, lng, ts, id].
     * @return array{0:list<list<array>>,1:float} the pieces left and the counted metres removed
     */
    private static function withoutVehicles(array $pieces, array $fast): array
    {
        if (!$fast) {
            return [$pieces, 0.0];
        }
        $out = [];
        $removedM = 0.0;
        foreach ($pieces as $piece) {
            $run = [];
            $prevFast = false;
            foreach ($piece as $k => $q) {
                $isFast = self::within($q[2], $fast);
                if ($k > 0 && ($isFast || $prevFast)) {
                    $removedM += Geo::distance($piece[$k - 1][0], $piece[$k - 1][1], $q[0], $q[1]);
                }
                $prevFast = $isFast;
                if ($isFast) {
                    if ($run) {
                        $out[] = $run;
                    }
                    $run = [];
                    continue;
                }
                $run[] = $q;
            }
            if ($run) {
                $out[] = $run;
            }
        }
        return [$out, $removedM];
    }

    /**
     * Standing still: a stretch of STILL_S or more that stays within STILL_R_M of where it began. Its first and
     * last fix stay in the piece (so the line goes on), the jitter in between is dropped as 'still', and its
     * metres and its time are not counted.
     * @return array{0:list<list<array>>,1:float,2:list<array{0:float,1:float}>} pieces, metres removed, still times
     */
    private static function withoutStill(array $pieces, array &$decisions): array
    {
        $out = [];
        $removedM = 0.0;
        $still = [];
        foreach ($pieces as $piece) {
            $n = count($piece);
            $keep = [];
            $i = 0;
            while ($i < $n) {
                $k = $i;
                while ($k + 1 < $n && Geo::distance($piece[$i][0], $piece[$i][1], $piece[$k + 1][0], $piece[$k + 1][1]) <= self::STILL_R_M) {
                    $k++;
                }
                $keep[] = $piece[$i];
                if ($k > $i && $piece[$k][2] - $piece[$i][2] >= self::STILL_S) {
                    for ($m = $i + 1; $m <= $k; $m++) {
                        $removedM += Geo::distance($piece[$m - 1][0], $piece[$m - 1][1], $piece[$m][0], $piece[$m][1]);
                        if ($m < $k) {
                            $decisions[$piece[$m][3]] = 'still';
                        }
                    }
                    $still[] = [$piece[$i][2], $piece[$k][2]];
                    $i = $k; // the fix where the walker moves on starts the next look
                    continue;
                }
                $i++;
            }
            $out[] = $keep;
        }
        return [$out, $removedM, $still];
    }

    /** @param list<array{0:float,1:float}> $spans sorted, merged */
    private static function within(float $ts, array $spans): bool
    {
        foreach ($spans as [$from, $to]) {
            if ($ts < $from) {
                return false;
            }
            if ($ts <= $to) {
                return true;
            }
        }
        return false;
    }

    /** Sorts [from, to] times and merges the ones that overlap. */
    private static function merge(array $spans): array
    {
        usort($spans, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $out = [];
        foreach ($spans as $s) {
            $last = count($out) - 1;
            if ($last >= 0 && $s[0] <= $out[$last][1]) {
                $out[$last][1] = max($out[$last][1], $s[1]);
            } else {
                $out[] = $s;
            }
        }
        return $out;
    }

    /** Seconds of the given times (vehicle and still) that fall inside the segments' own spans. */
    private static function covered(array $cut, array $spans): float
    {
        $total = 0.0;
        foreach (self::merge($cut) as [$from, $to]) {
            foreach ($spans as [$a, $b]) {
                $total += max(0.0, min($to, $b) - max($from, $a));
            }
        }
        return $total;
    }

    /**
     * Pure masking step: cuts TRIM_M off both ends (along the path and as a circle around the first
     * and last point) and every privacy circle, splitting the path where it is cut. A line between two
     * kept points that passes through a circle is cut too.
     * @param list<list<array{0:float,1:float}>> $pieces
     * @param list<array{lat:float,lng:float,radius:float}> $zones
     * @return list<list<array{0:float,1:float}>>
     */
    public static function shareable(array $pieces, array $zones): array
    {
        if (!$pieces) {
            return [];
        }
        $total = 0.0;
        foreach ($pieces as $piece) {
            $total += Geo::length($piece);
        }
        $firstPiece = $pieces[0];
        $lastPiece = $pieces[count($pieces) - 1];
        $startPoint = $firstPiece[0];
        $endPoint = $lastPiece[count($lastPiece) - 1];
        $circles = [
            ['lat' => $startPoint[0], 'lng' => $startPoint[1], 'radius' => self::TRIM_M],
            ['lat' => $endPoint[0], 'lng' => $endPoint[1], 'radius' => self::TRIM_M],
            ...$zones,
        ];

        $out = [];
        $walked = 0.0;
        foreach ($pieces as $piece) {
            $run = [];
            foreach ($piece as $i => $pt) {
                if ($i > 0) {
                    $walked += Geo::distance($piece[$i - 1][0], $piece[$i - 1][1], $pt[0], $pt[1]);
                }
                $hidden = $walked < self::TRIM_M || $walked > $total - self::TRIM_M || self::insideAny($pt, $circles);
                if ($hidden) {
                    $run = self::flush($run, $out);
                    continue;
                }
                if ($run && self::crossesAny($run[count($run) - 1], $pt, $circles)) {
                    $run = self::flush($run, $out);
                }
                $run[] = $pt;
            }
            self::flush($run, $out);
        }
        return $out;
    }

    /**
     * Pure step check: faster than walking pace with almost no steps is a bike or a scooter. Unknown steps
     * (no permission, an older phone) never flag a walk.
     */
    public static function rolling(float $distance, int $duration, ?int $steps): bool
    {
        return $steps !== null && $duration > 0 && $distance / $duration > self::STEP_CHECK_MPS
            && $steps * self::STEP_MAX_M < $distance;
    }

    /** Writes the result: point flags, session stats, route upsert. */
    private static function persist(array $session, array $r): void
    {
        $sessionId = (int) $session['id'];
        $distance = (int) round($r['distance']);
        $duration = $r['duration'];
        $steps = isset($session['step_count']) ? (int) $session['step_count'] : null;
        $validation = match (true) {
            $r['accepted'] < 2 || $r['distance'] < self::MIN_DISTANCE_M => 'too_short',
            $duration > 0 && $r['distance'] / $duration > self::SUSPICIOUS_SPEED_MPS => 'suspicious',
            self::rolling($r['distance'], $duration, $steps) => 'suspicious',
            default => 'valid',
        };
        $pace = $r['distance'] >= self::MIN_DISTANCE_M && $duration > 0 ? (int) round($duration / ($r['distance'] / 1000)) : null;
        $private = array_map(static fn (array $p): array => Geo::simplify($p, self::SIMPLIFY_M), $r['pieces']);
        $shareable = array_map(static fn (array $p): array => Geo::simplify($p, self::SIMPLIFY_M), $r['shareable']);
        $shareableDistance = 0.0;
        foreach ($r['shareable'] as $piece) {
            $shareableDistance += Geo::length($piece);
        }
        $box = Geo::bbox($shareable);
        $cityId = self::cityFor($r['pieces'], (int) $session['user_id']);

        Database::transaction(static function () use ($sessionId, $session, $r, $distance, $duration, $validation, $pace, $private, $shareable, $shareableDistance, $box, $cityId): void {
            self::flagPoints($sessionId, $r['decisions']);
            Database::execute(
                "UPDATE walking_sessions SET status = 'completed', distance_meters = :d, active_duration_seconds = :t,
                    average_pace_sec_per_km = :p, accepted_point_count = :a, point_count = :n, validation_status = :v,
                    vehicle_meters = :vm, city_id = :c, processed_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP()
                 WHERE id = :id",
                [
                    'd' => $distance, 't' => $duration, 'p' => $pace, 'a' => $r['accepted'], 'n' => $r['point_count'],
                    'v' => $validation, 'vm' => $r['vehicle_meters'] ?? 0, 'c' => $cityId, 'id' => $sessionId,
                ]
            );
            // Personal heatmap cells (private), flagged where the shareable path touches them.
            HeatmapService::recordSession(['city_id' => $cityId] + $session, $validation, $r['pieces'], $r['shareable']);
            $routeId = Database::fetchValue('SELECT id FROM walking_routes WHERE session_id = :s', ['s' => $sessionId]);
            if ($validation === 'too_short') {
                if ($routeId) {
                    Database::execute('DELETE FROM walking_routes WHERE id = :id', ['id' => (int) $routeId]);
                }
                return;
            }
            $geometry = [
                'pp' => json_encode(array_map([Geo::class, 'encode'], $private)),
                'ps' => json_encode(array_map([Geo::class, 'encode'], $shareable)),
                'a1' => $box['min_lat'] ?? null, 'a2' => $box['max_lat'] ?? null,
                'o1' => $box['min_lng'] ?? null, 'o2' => $box['max_lng'] ?? null,
                'd' => $distance, 'sd' => (int) round($shareableDistance), 't' => $duration, 'c' => $cityId,
            ];
            if ($routeId) {
                // Re-processing keeps the owner's title, description and visibility.
                Database::execute(
                    'UPDATE walking_routes SET polyline_private = :pp, polyline_shareable = :ps, min_lat = :a1, max_lat = :a2,
                        min_lng = :o1, max_lng = :o2, distance_meters = :d, shareable_distance_meters = :sd,
                        duration_seconds = :t, city_id = :c, updated_at = UTC_TIMESTAMP() WHERE id = :id',
                    $geometry + ['id' => (int) $routeId]
                );
                return;
            }
            Database::execute(
                'INSERT INTO walking_routes (session_id, user_id, slug, polyline_private, polyline_shareable, min_lat, max_lat,
                    min_lng, max_lng, distance_meters, shareable_distance_meters, duration_seconds, city_id, visibility, created_at, updated_at)
                 VALUES (:s, :u, :slug, :pp, :ps, :a1, :a2, :o1, :o2, :d, :sd, :t, :c, :vis, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
                $geometry + [
                    's' => $sessionId, 'u' => (int) $session['user_id'], 'slug' => bin2hex(random_bytes(8)),
                    'vis' => $validation === 'valid' ? $session['visibility'] : 'private',
                ]
            );
        });
    }

    /** @param array<int,?string> $decisions */
    private static function flagPoints(int $sessionId, array $decisions): void
    {
        $groups = [];
        foreach ($decisions as $id => $reason) {
            $groups[$reason ?? ''][] = $id;
        }
        foreach ($groups as $reason => $ids) {
            foreach (array_chunk($ids, 1000) as $chunk) {
                [$in, $p] = Database::in($chunk, 'pt');
                Database::execute(
                    "UPDATE walking_points SET is_accepted = :ok, filter_reason = :r WHERE session_id = :s AND id IN ({$in})",
                    $p + ['ok' => $reason === '' ? 1 : 0, 'r' => $reason === '' ? null : $reason, 's' => $sessionId]
                );
            }
        }
    }

    /** Nearest active city centre within CITY_RADIUS_M of where the walk started, else the profile city. */
    public static function cityFor(array $pieces, int $userId): ?int
    {
        if ($pieces) {
            [$lat, $lng] = $pieces[0][0];
            $best = null;
            // A box a little wider than the radius first: about 1,150 cities exist across Europe.
            $dLat = self::CITY_RADIUS_M / 111_000 * 1.1;
            $dLng = $dLat / max(0.2, cos(deg2rad($lat)));
            $near = Database::fetchAll(
                'SELECT id, center_lat, center_lng FROM cities
                 WHERE is_active = 1 AND center_lat BETWEEN :la1 AND :la2 AND center_lng BETWEEN :ln1 AND :ln2',
                ['la1' => $lat - $dLat, 'la2' => $lat + $dLat, 'ln1' => $lng - $dLng, 'ln2' => $lng + $dLng]
            );
            foreach ($near as $c) {
                $d = Geo::distance($lat, $lng, (float) $c['center_lat'], (float) $c['center_lng']);
                if ($d <= self::CITY_RADIUS_M && ($best === null || $d < $best[1])) {
                    $best = [(int) $c['id'], $d];
                }
            }
            if ($best) {
                return $best[0];
            }
        }
        $profile = Database::fetchValue('SELECT city_id FROM user_profiles WHERE user_id = :u', ['u' => $userId]);
        return $profile !== null && $profile !== false ? (int) $profile : null;
    }

    private static function flush(array $run, array &$out): array
    {
        if (count($run) >= 2) {
            $out[] = $run;
        }
        return [];
    }

    private static function insideAny(array $pt, array $circles): bool
    {
        foreach ($circles as $c) {
            if (Geo::distance($pt[0], $pt[1], $c['lat'], $c['lng']) < $c['radius']) {
                return true;
            }
        }
        return false;
    }

    /** Whether the straight line a→b passes within a circle (flat projection around the circle). */
    private static function crossesAny(array $a, array $b, array $circles): bool
    {
        foreach ($circles as $c) {
            $k = cos(deg2rad($c['lat'])) * 111320.0;
            $ax = ($a[1] - $c['lng']) * $k;
            $ay = ($a[0] - $c['lat']) * 110540.0;
            $bx = ($b[1] - $c['lng']) * $k;
            $by = ($b[0] - $c['lat']) * 110540.0;
            [$dx, $dy] = [$bx - $ax, $by - $ay];
            $len2 = $dx * $dx + $dy * $dy;
            $t = $len2 > 0 ? max(0.0, min(1.0, -($ax * $dx + $ay * $dy) / $len2)) : 0.0;
            if (hypot($ax + $t * $dx, $ay + $t * $dy) < $c['radius']) {
                return true;
            }
        }
        return false;
    }

    private static function ts(string $datetime): float
    {
        $frac = substr($datetime, 19);
        return (float) strtotime(substr($datetime, 0, 19) . ' UTC') + ($frac !== '' ? (float) ('0' . $frac) : 0.0);
    }
}
