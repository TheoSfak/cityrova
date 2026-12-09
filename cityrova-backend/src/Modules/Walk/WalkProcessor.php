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
    public const MIN_DISTANCE_M = 100.0;
    /** A "walk" averaging more than this (12.6 km/h) is flagged and kept private. */
    public const SUSPICIOUS_SPEED_MPS = 3.5;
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
            self::persist($session, self::compute($session));
        }
        return count($sessions);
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
        foreach ($bySegment as $segmentPoints) {
            $piece = [];
            $anchor = null;
            $jumps = [];
            $first = null;
            $last = null;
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
                if ($anchor === null) {
                    $decisions[$p['id']] = null;
                    $piece[] = [$p['lat'], $p['lng']];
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
                            $piece[] = [$j['lat'], $j['lng']];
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
                $piece[] = [$p['lat'], $p['lng']];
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
            }
        }
        $accepted = count(array_filter($decisions, static fn (?string $r): bool => $r === null));
        return [
            'decisions' => $decisions,
            'pieces' => array_values(array_filter($pieces, static fn (array $p): bool => count($p) >= 2)),
            'distance' => $distance,
            'duration' => (int) round($duration),
            'accepted' => $accepted,
        ];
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

    /** Writes the result: point flags, session stats, route upsert. */
    private static function persist(array $session, array $r): void
    {
        $sessionId = (int) $session['id'];
        $distance = (int) round($r['distance']);
        $duration = $r['duration'];
        $validation = match (true) {
            $r['accepted'] < 2 || $r['distance'] < self::MIN_DISTANCE_M => 'too_short',
            $duration > 0 && $r['distance'] / $duration > self::SUSPICIOUS_SPEED_MPS => 'suspicious',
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
                    city_id = :c, processed_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP()
                 WHERE id = :id",
                [
                    'd' => $distance, 't' => $duration, 'p' => $pace, 'a' => $r['accepted'], 'n' => $r['point_count'],
                    'v' => $validation, 'c' => $cityId, 'id' => $sessionId,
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
