<?php

declare(strict_types=1);

/*
 * Phase 4 (GPS engine) against the development database, calling the services directly:
 * sessions (idempotent start, one active walk, owner only), idempotent point batches, pause/resume
 * segments, finish with missing points, the worker (filtering, distance, pace, private/shareable
 * polylines, privacy zones, bbox, city), re-masking when zones change, too-short / cancelled /
 * interrupted walks, partitions, export and account deletion.
 */

use Cityrova\Core\Database;
use Cityrova\Core\Queue;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Modules\Account\AccountDeletionService;
use Cityrova\Modules\Export\ExportService;
use Cityrova\Modules\Walk\Geo;
use Cityrova\Modules\Walk\PointPartitions;
use Cityrova\Modules\Walk\PrivacyZoneService;
use Cityrova\Modules\Walk\RouteService;
use Cityrova\Modules\Walk\WalkProcessor;
use Cityrova\Modules\Walk\WalkSessionService;
use Cityrova\Workers\Worker;

require_once dirname(__DIR__) . '/Support/fixtures.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: integration tests run only with APP_ENV=development)\n";
    return;
}

Database::execute('DELETE FROM rate_limits');
cleanup_test_users();
$jobsBefore = (int) Database::fetchValue('SELECT COALESCE(MAX(id), 0) FROM jobs');

/** Heraklion, Lions Square area; walking east. */
const GI_LAT = 35.3387;
const GI_LNG = 25.1342;

function gi_east(float $meters): float
{
    return GI_LNG + $meters / (111195.08 * cos(deg2rad(GI_LAT)));
}

function gi_iso(float $ts): string
{
    return gmdate('Y-m-d\TH:i:s', (int) floor($ts)) . sprintf('.%03dZ', (int) round(($ts - floor($ts)) * 1000)) ;
}

/** API points from metre offsets east of the start, $dt seconds apart from $t0. */
function gi_points(string $prefix, array $meters, float $t0, float $dt, int $seq0, int $segment): array
{
    $out = [];
    foreach (array_values($meters) as $i => $m) {
        $out[] = [
            'client_point_id' => $prefix . '-' . ($seq0 + $i),
            'lat' => GI_LAT,
            'lng' => gi_east($m),
            'recorded_at' => gi_iso($t0 + $dt * $i),
            'accuracy' => 5,
            'speed' => 1.25,
            'sequence_number' => $seq0 + $i,
            'segment_number' => $segment,
        ];
    }
    return $out;
}

function gi_throws(callable $fn, int $status, string $code): HttpException
{
    try {
        $fn();
    } catch (HttpException $e) {
        check_same([$status, $code], [$e->status, $e->errorCode]);
        return $e;
    }
    throw new RuntimeException("expected {$status} {$code}");
}

function gi_jobs(string $job, int $after): array
{
    return Database::fetchAll('SELECT * FROM jobs WHERE job = :j AND id > :id ORDER BY id', ['j' => $job, 'id' => $after]);
}

$a = make_user('gpsa');
$b = make_user('gpsb');
Database::execute("UPDATE user_privacy_settings SET default_route_visibility = 'followers' WHERE user_id = :u", ['u' => $a]);
$t0 = (float) (time() - 1800);
$s = [];

T::test('sessions: idempotent start, one active walk, owner only, validation', function () use ($a, $b, $t0, &$s) {
    $cid = 'e2e-' . bin2hex(random_bytes(6));
    [$session, $created] = WalkSessionService::start($a, ['client_session_id' => $cid, 'started_at' => gi_iso($t0 - 10), 'live_cheers_enabled' => true]);
    check($created, 'created');
    check_same(['recording', 'followers', 1, true], [$session['status'], $session['visibility'], $session['current_segment'], $session['live_cheers_enabled']]);
    [$again, $created2] = WalkSessionService::start($a, ['client_session_id' => $cid]);
    check(!$created2, 'second start with the same id is a replay');
    check_same($session['id'], $again['id']);
    $e = gi_throws(fn () => WalkSessionService::start($a, ['client_session_id' => 'e2e-other-session']), 409, 'SESSION_ACTIVE');
    check_same(['session_id' => $session['id']], $e->fields);
    gi_throws(fn () => WalkSessionService::show($b, $session['id']), 404, 'NOT_FOUND');
    check_throws(fn () => WalkSessionService::start($b, ['client_session_id' => 'short']), ValidationException::class);
    check_throws(fn () => WalkSessionService::start($b, ['client_session_id' => 'e2e-too-old-1', 'started_at' => gi_iso(time() - 2 * 86400)]), ValidationException::class);
    check_throws(fn () => WalkSessionService::start($b, ['client_session_id' => 'e2e-no-zone-1', 'started_at' => '2026-12-01T08:00:00']), ValidationException::class);
    $s['id'] = $session['id'];
});

// 1200 m in 5 m steps every 4 s: segment 1 covers 0–600 m, a pause, segment 2 covers 605–1200 m.
$seg1 = gi_points('p', range(0, 600, 5), $t0, 4, 0, 1);
$seg2 = gi_points('p', range(605, 1200, 5), $t0 + 600, 4, 121, 2);

T::test('points:batch: idempotent replays, out-of-range points reported, strict validation', function () use ($a, $b, $seg1, $seg2, $t0, &$s) {
    $first = array_slice($seg1, 0, 100);
    $r = WalkSessionService::addPoints($a, $s['id'], ['points' => $first]);
    check_same([100, 100, 0, [], 100], [$r['received'], $r['stored'], $r['duplicates'], $r['rejected'], $r['point_count']]);
    $replay = WalkSessionService::addPoints($a, $s['id'], ['points' => $first]);
    check_same([0, 100, 100], [$replay['stored'], $replay['duplicates'], $replay['point_count']]);

    $future = gi_points('future', [10], time() + 3600, 1, 9000, 1);
    $noisy = [
        ['accuracy' => 90] + gi_points('noise', [250], $t0 + 50 * 4 + 1, 1, 5000, 1)[0],                       // low accuracy
        ['lat' => GI_LAT + 500 / 111195.08] + gi_points('noise', [300], $t0 + 60 * 4 + 1, 1, 5001, 1)[0],    // 500 m jump north
    ];
    $r = WalkSessionService::addPoints($a, $s['id'], ['points' => [...array_slice($seg1, 100), ...$noisy, ...$future]]);
    check_same([[['client_point_id' => 'future-9000', 'reason' => 'out_of_range']], 21 + 2, 123], [$r['rejected'], $r['stored'], $r['point_count']]);

    $bad = $seg2[0];
    $bad['lat'] = '35.3';
    try {
        WalkSessionService::addPoints($a, $s['id'], ['points' => [$bad]]);
        throw new RuntimeException('expected 422');
    } catch (ValidationException $e) {
        check_same(['points.0.lat'], array_keys($e->fields));
    }
    check_throws(fn () => WalkSessionService::addPoints($a, $s['id'], ['points' => array_fill(0, 501, $seg2[0])]), ValidationException::class);
    check_throws(fn () => WalkSessionService::addPoints($a, $s['id'], ['points' => []]), ValidationException::class);
    gi_throws(fn () => WalkSessionService::addPoints($b, $s['id'], ['points' => [$seg2[0]]]), 404, 'NOT_FOUND');
});

T::test('pause/resume/finish: segments, missing points, processing job on the gps queue', function () use ($a, $seg2, $t0, $jobsBefore, &$s) {
    $p = WalkSessionService::pause($a, $s['id'], ['at' => gi_iso($t0 + 481)]);
    check_same('paused', $p['status']);
    check_same('paused', WalkSessionService::pause($a, $s['id'], [])['status'], 'pause is idempotent');
    $r = WalkSessionService::resume($a, $s['id'], ['at' => gi_iso($t0 + 599)]);
    check_same(['recording', 2], [$r['status'], $r['current_segment']]);
    check_same([[1, 1], [2, 0]], array_map(static fn (array $g): array => [(int) $g['segment_number'], (int) $g['closed']], Database::fetchAll('SELECT segment_number, finished_at IS NOT NULL AS closed FROM walking_session_segments WHERE session_id = :s ORDER BY segment_number', ['s' => $s['id']])), 'segment 1 closed by the pause, segment 2 open');

    WalkSessionService::addPoints($a, $s['id'], ['points' => $seg2]);
    $e = gi_throws(fn () => WalkSessionService::finish($a, $s['id'], ['point_count' => 999]), 409, 'POINTS_MISSING');
    check_same(['point_count' => 243], $e->fields);
    check_same('recording', WalkSessionService::find($s['id'])['status'], 'nothing changed');

    $f = WalkSessionService::finish($a, $s['id'], ['point_count' => 243, 'finished_at' => gi_iso($t0 + 600 + 119 * 4 + 2)]);
    check_same(['processing', 'user'], [$f['status'], $f['finish_reason']]);
    $jobs = gi_jobs('walk.process', $jobsBefore);
    check_same(1, count($jobs));
    check_same(['gps', ['session_id' => $s['id']]], [$jobs[0]['queue'], json_decode($jobs[0]['payload_json'], true)]);
    check_same('processing', WalkSessionService::finish($a, $s['id'], [])['status'], 'finish is idempotent');
    check_same(1, count(gi_jobs('walk.process', $jobsBefore)), 'no second job');
    gi_throws(fn () => WalkSessionService::addPoints($a, $s['id'], ['points' => [$seg2[0]]]), 409, 'SESSION_CLOSED');
    gi_throws(fn () => WalkSessionService::delete($a, $s['id']), 409, 'SESSION_PROCESSING');
});

T::test('worker: filtering, distance, pace, private and privacy-masked polylines, bbox, city', function () use ($a, $b, $jobsBefore, &$s) {
    // A home zone at 800 m along the walk, added before processing.
    $zone = PrivacyZoneService::create($a, ['zone_type' => 'home', 'label' => 'Σπίτι', 'center' => ['lat' => GI_LAT, 'lng' => gi_east(800)], 'radius_meters' => 100]);
    check_same(['home', 100], [$zone['zone_type'], $zone['radius_meters']]);

    // The finish request runs the walk's job itself once the phone has its answer (on LiteSpeed / PHP-FPM).
    $job = (int) gi_jobs('walk.process', $jobsBefore)[0]['id'];
    check(Worker::runNow($job), 'the finished walk is processed at once');
    check(!Worker::runNow($job), 'and only once: the job is done');
    $held = Queue::push('walk.process', ['session_id' => 0], 'gps');
    check(Queue::reserveId($held, 'cron:test') !== null, 'a worker claims a job');
    check(!Worker::runNow($held), 'a job a worker already holds is left to it');
    Queue::complete($held);
    $done = WalkSessionService::show($a, $s['id']);
    check_same(['completed', 'valid', 243, 241], [$done['status'], $done['validation_status'], $done['point_count'], $done['accepted_point_count']]);
    check(abs($done['distance_meters'] - 1195) <= 2, 'distance excludes the 5 m across the pause: ' . $done['distance_meters']);
    check_same(480 + 476, $done['active_duration_seconds']);
    check_same((int) round(956 / 1.195), $done['average_pace_sec_per_km']);
    check_same(1, $done['city']['id'], 'Heraklion');
    $reasons = Database::fetchAll('SELECT client_point_id, filter_reason FROM walking_points WHERE session_id = :s AND is_accepted = 0 ORDER BY client_point_id', ['s' => $s['id']]);
    check_same([['client_point_id' => 'noise-5000', 'filter_reason' => 'low_accuracy'], ['client_point_id' => 'noise-5001', 'filter_reason' => 'jump']], $reasons);
    check_same(0, (int) Database::fetchValue('SELECT COUNT(*) FROM walking_points WHERE session_id = :s AND is_accepted IS NULL', ['s' => $s['id']]));

    $route = $done['route'];
    check_same('followers', $route['visibility'], 'the user\'s default route visibility');
    check_same(2, count($route['polyline_private']), 'one private piece per segment');
    $private = array_merge(...array_map([Geo::class, 'decode'], $route['polyline_private']));
    check(abs($private[0][1] - GI_LNG) < 1e-5 && abs(end($private)[1] - gi_east(1200)) < 1e-5, 'the private path keeps the true ends');

    $shareable = array_map([Geo::class, 'decode'], $route['polyline_shareable']);
    check_same(3, count($shareable), 'one piece before the pause, then split around the home zone');
    foreach (array_merge(...$shareable) as [$lat, $lng]) {
        check(Geo::distance($lat, $lng, GI_LAT, GI_LNG) >= 199, 'nothing near the start');
        check(Geo::distance($lat, $lng, GI_LAT, gi_east(1200)) >= 199, 'nothing near the end');
        check(Geo::distance($lat, $lng, GI_LAT, gi_east(800)) >= 99, 'nothing in the home zone');
    }
    check($route['bbox']['min_lng'] >= gi_east(199) && $route['bbox']['max_lng'] <= gi_east(1001), 'bbox from the shareable path only');
    check($route['shareable_distance_meters'] > 550 && $route['shareable_distance_meters'] < 620, (string) $route['shareable_distance_meters']);
    check(strlen($route['slug']) === 16, 'unguessable slug');

    gi_throws(fn () => RouteService::show($b, $route['id']), 404, 'NOT_FOUND');
    $renamed = RouteService::update($a, $route['id'], ['title' => 'Λιοντάρια → Κούλες']);
    check_same('Λιοντάρια → Κούλες', $renamed['title']);
    gi_throws(fn () => RouteService::update($b, $route['id'], ['title' => 'x']), 404, 'NOT_FOUND');
    [$list] = WalkSessionService::list($a, null, 10);
    check_same([$s['id']], array_column($list, 'id'));
    check_same(['id' => $route['id'], 'slug' => $route['slug']], $list[0]['route'], 'lists carry no geometry');
    $s['route'] = $route;
    $s['zone'] = $zone['id'];
});

T::test('privacy zones: limits, owner only, changing them re-masks shareable routes', function () use ($a, $b, &$s) {
    $base = ['zone_type' => 'other', 'center' => ['lat' => 35.30, 'lng' => 25.10]];
    check_throws(fn () => PrivacyZoneService::create($a, ['radius_meters' => 50] + $base), ValidationException::class);
    check_throws(fn () => PrivacyZoneService::create($a, ['radius_meters' => 2000] + $base), ValidationException::class);
    check_throws(fn () => PrivacyZoneService::create($a, ['center' => ['lat' => 95, 'lng' => 25.1]] + $base), ValidationException::class);
    check_throws(fn () => PrivacyZoneService::create($a, ['zone_type' => 'gym'] + $base), ValidationException::class);
    $before = (int) Database::fetchValue('SELECT COALESCE(MAX(id), 0) FROM jobs');
    $extra = [];
    for ($i = 0; $i < 4; $i++) {
        $extra[] = PrivacyZoneService::create($a, $base)['id'];
    }
    gi_throws(fn () => PrivacyZoneService::create($a, $base), 409, 'ZONE_LIMIT');
    check_same(4, count(gi_jobs('walk.remask', $before)), 'every change queues a re-mask');
    check_same([], PrivacyZoneService::list($b), 'zones are per user');
    gi_throws(fn () => PrivacyZoneService::delete($b, $extra[0]), 404, 'NOT_FOUND');
    foreach ($extra as $id) {
        PrivacyZoneService::delete($a, $id);
    }

    // A work zone over the middle of the shareable path.
    PrivacyZoneService::create($a, ['zone_type' => 'work', 'center' => ['lat' => GI_LAT, 'lng' => gi_east(450)], 'radius_meters' => 150]);
    check_same(1, WalkProcessor::remaskUser($a));
    $route = RouteService::show($a, $s['route']['id']);
    check_same('Λιοντάρια → Κούλες', $route['title'], 'the owner\'s title survives');
    check_same($s['route']['slug'], $route['slug']);
    foreach (array_merge(...array_map([Geo::class, 'decode'], $route['polyline_shareable'])) as [$lat, $lng]) {
        check(Geo::distance($lat, $lng, GI_LAT, gi_east(450)) >= 149, 'nothing in the work zone');
    }
    check($route['shareable_distance_meters'] < $s['route']['shareable_distance_meters'], 'less is shareable');
    check_same($s['route']['polyline_private'], $route['polyline_private'], 'the private path is unchanged');
    Database::execute("DELETE FROM jobs WHERE job = 'walk.remask' AND id > :id", ['id' => $before]);
});

T::test('too short, cancelled, deleted and interrupted walks; point partitions', function () use ($b, $jobsBefore) {
    $t = (float) (time() - 600);
    [$short] = WalkSessionService::start($b, ['client_session_id' => 'e2e-short-' . bin2hex(random_bytes(3)), 'started_at' => gi_iso($t)]);
    WalkSessionService::addPoints($b, $short['id'], ['points' => gi_points('s', range(0, 45, 5), $t, 4, 0, 1)]);
    WalkSessionService::finish($b, $short['id'], []);
    WalkProcessor::process($short['id']);
    $done = WalkSessionService::show($b, $short['id']);
    check_same(['completed', 'too_short', null, null], [$done['status'], $done['validation_status'], $done['route'], $done['average_pace_sec_per_km']]);

    [$c] = WalkSessionService::start($b, ['client_session_id' => 'e2e-cancel-' . bin2hex(random_bytes(3)), 'started_at' => gi_iso($t)]);
    WalkSessionService::addPoints($b, $c['id'], ['points' => gi_points('c', range(0, 45, 5), $t, 4, 0, 1)]);
    WalkSessionService::cancel($b, $c['id']);
    WalkSessionService::cancel($b, $c['id']);
    check_same('cancelled', WalkSessionService::find($c['id'])['status']);
    check_same(0, (int) Database::fetchValue('SELECT COUNT(*) FROM walking_points WHERE session_id = :s', ['s' => $c['id']]), 'points discarded');
    gi_throws(fn () => WalkSessionService::finish($b, $c['id'], []), 409, 'SESSION_CLOSED');
    gi_throws(fn () => WalkSessionService::cancel($b, $short['id']), 409, 'SESSION_CLOSED');
    [$list] = WalkSessionService::list($b, null, 10);
    check_same([$short['id']], array_column($list, 'id'), 'cancelled walks are not listed');
    WalkSessionService::delete($b, $short['id']);
    check_same(null, WalkSessionService::find($short['id']));
    check_same(0, (int) Database::fetchValue('SELECT COUNT(*) FROM walking_points WHERE session_id = :s', ['s' => $short['id']]));

    // The phone died mid-walk: housekeeping finishes it as interrupted at the last point.
    [$i] = WalkSessionService::start($b, ['client_session_id' => 'e2e-stale-' . bin2hex(random_bytes(3)), 'started_at' => gi_iso($t)]);
    WalkSessionService::addPoints($b, $i['id'], ['points' => gi_points('i', range(0, 500, 5), $t, 4, 0, 1)]);
    Database::execute('UPDATE walking_sessions SET last_activity_at = UTC_TIMESTAMP() - INTERVAL 25 HOUR WHERE id = :id', ['id' => $i['id']]);
    WalkSessionService::housekeeping();
    $stale = WalkSessionService::find($i['id']);
    check_same(['processing', 'interrupted'], [$stale['status'], $stale['finish_reason']]);
    check_same(gmdate('Y-m-d H:i:s', (int) ($t + 100 * 4)), $stale['finished_at'], 'finished at the last point');
    WalkProcessor::process($i['id']);
    check_same('completed', WalkSessionService::find($i['id'])['status']);

    // Partitions: months ahead are split off p_future, once.
    $names = static fn (): array => array_column(Database::fetchAll(
        "SELECT PARTITION_NAME FROM information_schema.PARTITIONS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'walking_points' ORDER BY PARTITION_ORDINAL_POSITION"
    ), 'PARTITION_NAME');
    check_same([], PointPartitions::ensure(new DateTimeImmutable('2026-12-05 10:00:00', new DateTimeZone('UTC'))), 'already ahead');
    $added = PointPartitions::ensure(new DateTimeImmutable('2027-02-10 10:00:00', new DateTimeZone('UTC')));
    check(in_array('p202704', $names(), true), 'two months ahead exist');
    $all = $names();
    check_same('p_future', end($all));
    check_same([], PointPartitions::ensure(new DateTimeImmutable('2027-02-10 10:00:00', new DateTimeZone('UTC'))), 'idempotent');
    check(count($added) <= 2, implode(',', $added));
});

T::test('raw points go after 90 days; the walk stays, and changed zones still re-mask it', function () use ($a, $b, $seg1, $seg2, $t0, &$s) {
    // Two walks of B's over the same path as A's; the second is a day short of the limit.
    $record = function (string $tag, int $daysAgo) use ($b, $seg1, $seg2, $t0): int {
        [$w] = WalkSessionService::start($b, ['client_session_id' => "e2e-{$tag}-" . bin2hex(random_bytes(3)), 'started_at' => gi_iso($t0)]);
        WalkSessionService::addPoints($b, $w['id'], ['points' => $seg1]);
        WalkSessionService::addPoints($b, $w['id'], ['points' => $seg2]);
        WalkSessionService::finish($b, $w['id'], ['finished_at' => gi_iso($t0 + 600 + 119 * 4 + 2)]);
        WalkProcessor::process($w['id']);
        Database::execute('UPDATE walking_sessions SET started_at = UTC_TIMESTAMP() - INTERVAL :d DAY WHERE id = :id', ['d' => $daysAgo, 'id' => $w['id']]);
        return $w['id'];
    };
    $points = static fn (int $id): int => (int) Database::fetchValue('SELECT COUNT(*) FROM walking_points WHERE session_id = :s', ['s' => $id]);
    $route = static fn (int $id): array => Database::fetch('SELECT * FROM walking_routes WHERE session_id = :s', ['s' => $id]);
    $cells = static fn (int $id): array => Database::fetchAll('SELECT h3_cell_id, visit_count, is_shareable FROM user_heatmap_visits WHERE session_id = :s ORDER BY h3_cell_id', ['s' => $id]);
    $open = static fn (int $id): int => count(array_filter($cells($id), static fn (array $c): bool => (int) $c['is_shareable'] === 1));
    $old = $record('old', WalkSessionService::KEEP_POINTS_DAYS + 1);
    $recent = $record('recent', WalkSessionService::KEEP_POINTS_DAYS - 1);
    $zoneAt = static fn (float $m): array => ['zone_type' => 'work', 'center' => ['lat' => GI_LAT, 'lng' => gi_east($m)], 'radius_meters' => 150];

    // What the raw points give with a zone in the middle, to compare with later.
    $zone = PrivacyZoneService::create($b, $zoneAt(450));
    WalkProcessor::remaskUser($b);
    [$rawRoute, $rawCells] = [$route($old), $cells($old)];
    PrivacyZoneService::delete($b, $zone['id']);
    WalkProcessor::remaskUser($b);
    [$before, $beforeCells, $session] = [$route($old), $cells($old), WalkSessionService::show($b, $old)];

    Database::execute("UPDATE walking_sessions SET status = 'processing' WHERE id = :id", ['id' => $old]);
    WalkSessionService::purgeOldPoints();
    check($points($old) > 200, 'a walk still being worked out keeps its points');
    Database::execute("UPDATE walking_sessions SET status = 'completed' WHERE id = :id", ['id' => $old]);
    WalkSessionService::purgeOldPoints();
    check_same(0, $points($old), 'raw points deleted');
    check($points($recent) > 200, 'a newer walk keeps them');
    check($points((int) $s['id']) === 243, 'and so does everyone else\'s');
    check(WalkSessionService::find($old)['points_purged_at'] !== null);
    check_same(null, WalkSessionService::find($recent)['points_purged_at']);
    check_same(0, WalkSessionService::purgeOldPoints(), 'once is enough');
    check_same([$before, $beforeCells], [$route($old), $cells($old)], 'the route and the map stay');
    check_same($session, WalkSessionService::show($b, $old), 'the owner sees the same walk');

    // A zone added now still hides that part of the old walk, as the raw points would have.
    $zone = PrivacyZoneService::create($b, $zoneAt(450));
    check_same(3, WalkProcessor::remaskUser($b), 'with the interrupted walk of the test above');
    $now = $route($old);
    $pieces = array_map([Geo::class, 'decode'], json_decode($now['polyline_shareable'], true));
    check(count($pieces) >= 2 && count($pieces) === count(json_decode($rawRoute['polyline_shareable'], true)), 'cut in the same places');
    foreach (array_merge(...$pieces) as [$lat, $lng]) {
        check(Geo::distance($lat, $lng, GI_LAT, gi_east(450)) >= 149, 'nothing in the zone');
        check(Geo::distance($lat, $lng, GI_LAT, GI_LNG) >= 199 && Geo::distance($lat, $lng, GI_LAT, gi_east(1200)) >= 199, 'nothing near the ends');
    }
    check(abs((int) $now['shareable_distance_meters'] - (int) $rawRoute['shareable_distance_meters']) <= 15, "{$now['shareable_distance_meters']} vs {$rawRoute['shareable_distance_meters']}");
    check_same(array_column($rawCells, 'is_shareable', 'h3_cell_id'), array_column($cells($old), 'is_shareable', 'h3_cell_id'), 'the same cells count for the city');
    check($open($old) < count(array_filter($beforeCells, static fn (array $c): bool => (int) $c['is_shareable'] === 1)), 'fewer than before');
    check_same([$before['polyline_private'], $before['distance_meters'], $before['duration_seconds']], [$now['polyline_private'], $now['distance_meters'], $now['duration_seconds']]);
    $after = WalkSessionService::show($b, $old);
    check_same([$session['distance_meters'], $session['validation_status'], $session['point_count']], [$after['distance_meters'], $after['validation_status'], $after['point_count']], 'the walk itself is untouched');

    // Without the zone the part shows again.
    PrivacyZoneService::delete($b, $zone['id']);
    WalkProcessor::remaskUser($b);
    check(abs((int) $route($old)['shareable_distance_meters'] - (int) $before['shareable_distance_meters']) <= 15, 'and back');
    check_same($beforeCells, $cells($old));

    $walks = array_column((new ReflectionMethod(ExportService::class, 'collect'))->invoke(null, $b)['walks'], null, 'id');
    check_same([[], true], [$walks[$old]['points'], $walks[$old]['points_deleted_at'] !== null], 'the export says so');
});

T::test('GDPR: export lists walks with raw points, routes and zones; deletion erases them', function () use ($a, $b, &$s) {
    $collect = new ReflectionMethod(ExportService::class, 'collect');
    $data = $collect->invoke(null, $a);
    check_same([$s['id']], array_map('intval', array_column($data['walks'], 'id')));
    check_same(243, count($data['walks'][0]['points']));
    check_same([$s['route']['id']], array_column($data['routes'], 'id'));
    check_same(['home', 'work'], array_column($data['privacy_zones'], 'zone_type'));

    Database::execute(
        "INSERT INTO guide_applications (user_id, status, pitch, created_at, updated_at) VALUES (:a, 'pending', 'E2E my own words', UTC_TIMESTAMP(), UTC_TIMESTAMP()), (:b, 'declined', 'E2E someone else', UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        ['a' => $a, 'b' => $b]
    );
    AccountDeletionService::purgeContent($a);
    check_same([$b], array_map('intval', array_column(Database::fetchAll('SELECT user_id FROM guide_applications WHERE user_id IN (:a, :b)', ['a' => $a, 'b' => $b]), 'user_id')), 'the guide application goes, only theirs');
    check_same(null, WalkSessionService::find($s['id']));
    check_same(0, (int) Database::fetchValue('SELECT COUNT(*) FROM walking_points WHERE session_id = :s', ['s' => $s['id']]), 'raw points erased');
    check_same(0, (int) Database::fetchValue('SELECT COUNT(*) FROM walking_routes WHERE user_id = :u', ['u' => $a]));
    check_same([], PrivacyZoneService::list($a));
});

Database::execute("DELETE FROM jobs WHERE id > :id AND job IN ('walk.process', 'walk.remask')", ['id' => $jobsBefore]);
cleanup_test_users();
Database::execute('DELETE FROM rate_limits');
