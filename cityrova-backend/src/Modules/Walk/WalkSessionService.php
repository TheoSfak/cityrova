<?php

declare(strict_types=1);

namespace Cityrova\Modules\Walk;

use Cityrova\Core\AfterResponse;
use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\Queue;
use Cityrova\Core\RateLimiter;
use Cityrova\Core\Validator;
use Cityrova\Modules\City\CityService;
use Cityrova\Support\Cursor;
use Cityrova\Workers\Worker;

/**
 * Walking sessions recorded by the phone (spec §4.7, CR-008).
 *
 * The phone is offline-first: it keeps every GPS point in SQLite and uploads batches with a
 * client_point_id, so uploads are idempotent and can arrive late or twice. Segment numbers come
 * from the phone too (a pause made offline still splits the walk). Server states are
 * recording → paused → recording → processing → completed, or cancelled / failed.
 * Sessions and their points are visible to their owner only.
 */
final class WalkSessionService
{
    public const MAX_BATCH = 500;
    public const QUEUE = 'gps';
    /** A recording/paused session with no activity for this long is finished as interrupted. */
    public const STALE_HOURS = 24;
    /** Raw GPS points are deleted this many days after the walk (the privacy policy says so). The route stays. */
    public const KEEP_POINTS_DAYS = 90;
    /** How many walks one housekeeping sweep clears, so it never holds the table long. */
    private const PURGE_BATCH = 50;
    /** Points may be up to this many seconds ahead of the server clock (phone clock drift). */
    private const CLOCK_SKEW = 300;

    /** POST /walk-sessions — idempotent by client_session_id. Returns [session, created]. */
    public static function start(int $userId, array $input): array
    {
        $data = Validator::validate($input, [
            'client_session_id' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{8,64}$/'],
            'started_at' => 'nullable|string|max:40',
            'live_cheers_enabled' => 'nullable|bool',
        ]);
        $existing = Database::fetch(
            'SELECT * FROM walking_sessions WHERE user_id = :u AND client_session_id = :c',
            ['u' => $userId, 'c' => $data['client_session_id']]
        );
        if ($existing) {
            return [self::toApi($existing), false];
        }
        $active = self::activeFor($userId);
        if ($active) {
            throw new HttpException(409, 'SESSION_ACTIVE', __('walks.session_active'), ['session_id' => (int) $active['id']]);
        }
        $startedAt = isset($data['started_at']) ? self::parseTime($data['started_at'], 'started_at') : now_utc();
        $startTs = strtotime($startedAt . ' UTC');
        if ($startTs > time() + self::CLOCK_SKEW || $startTs < time() - self::STALE_HOURS * 3600) {
            throw new ValidationException(['started_at' => __('walks.bad_time')]);
        }
        RateLimiter::enforce('walk-start:' . $userId, 30, 86400);

        $settings = Database::fetch(
            'SELECT default_route_visibility, allow_live_cheers FROM user_privacy_settings WHERE user_id = :u',
            ['u' => $userId]
        );
        $cheers = ($data['live_cheers_enabled'] ?? false) && (int) ($settings['allow_live_cheers'] ?? 0) === 1;

        $id = Database::transaction(static function () use ($userId, $data, $startedAt, $settings, $cheers): int {
            $id = Database::insert(
                "INSERT INTO walking_sessions (user_id, client_session_id, status, started_at, last_activity_at,
                    live_cheers_enabled, visibility, created_at, updated_at)
                 VALUES (:u, :c, 'recording', :s, UTC_TIMESTAMP(), :ch, :v, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
                [
                    'u' => $userId, 'c' => $data['client_session_id'], 's' => $startedAt, 'ch' => $cheers ? 1 : 0,
                    'v' => $settings['default_route_visibility'] ?? 'private',
                ]
            );
            Database::execute(
                'INSERT INTO walking_session_segments (session_id, segment_number, started_at) VALUES (:s, 1, :t)',
                ['s' => $id, 't' => $startedAt]
            );
            return $id;
        });
        return [self::toApi(self::find($id)), true];
    }

    public static function show(int $userId, int $sessionId): array
    {
        return self::toApi(self::owned($userId, $sessionId), true);
    }

    /** GET /walk-sessions — the owner's walks, newest first. @return array{0:list<array>,1:?string} */
    public static function list(int $userId, mixed $cursor, mixed $limit): array
    {
        $limit = Cursor::limit($limit, 20, 50);
        $rows = Database::fetchAll(
            "SELECT * FROM walking_sessions
             WHERE user_id = :u AND id < :c AND status <> 'cancelled'
             ORDER BY id DESC LIMIT " . ($limit + 1),
            ['u' => $userId, 'c' => Cursor::decode($cursor)]
        );
        [$rows, $next] = Cursor::page($rows, $limit);
        return [array_map(static fn (array $s): array => self::toApi($s), $rows), $next];
    }

    /**
     * POST /walk-sessions/{id}/points:batch. Every point in the batch is accounted for in the answer
     * (new, already stored, or rejected with a reason), so the phone can drop the whole batch from SQLite.
     */
    public static function addPoints(int $userId, int $sessionId, array $input): array
    {
        $session = self::owned($userId, $sessionId);
        if (!in_array($session['status'], ['recording', 'paused'], true)) {
            throw new HttpException(409, 'SESSION_CLOSED', __('walks.session_closed'));
        }
        $points = $input['points'] ?? null;
        if (!is_array($points) || !array_is_list($points) || $points === []) {
            throw new ValidationException(['points' => __('validation.required')]);
        }
        if (count($points) > self::MAX_BATCH) {
            throw new ValidationException(['points' => __('walks.batch_too_large', ['max' => self::MAX_BATCH])]);
        }
        RateLimiter::enforce('walk-points:' . $userId, 1200, 3600);

        $earliest = strtotime($session['started_at'] . ' UTC') - 120;
        $latest = time() + self::CLOCK_SKEW;
        $rows = [];
        $rejected = [];
        foreach ($points as $i => $p) {
            $clean = self::cleanPoint($p, $i);
            $ts = (int) floor($clean['ts']);
            if ($ts < $earliest || $ts > $latest) {
                $rejected[] = ['client_point_id' => $clean['client_point_id'], 'reason' => 'out_of_range'];
                continue;
            }
            $rows[$clean['client_point_id']] = $clean;
        }

        $inserted = 0;
        if ($rows) {
            $values = [];
            $params = [];
            $n = 0;
            foreach ($rows as $row) {
                $values[] = "(:s{$n}, :g{$n}, :q{$n}, :c{$n}, :la{$n}, :lo{$n}, :t{$n}, :a{$n}, :sp{$n})";
                $params += [
                    "s{$n}" => $sessionId, "g{$n}" => $row['segment_number'], "q{$n}" => $row['sequence_number'], "c{$n}" => $row['client_point_id'],
                    "la{$n}" => $row['latitude'], "lo{$n}" => $row['longitude'], "t{$n}" => $row['recorded_at'],
                    "a{$n}" => $row['horizontal_accuracy_m'], "sp{$n}" => $row['speed_mps'],
                ];
                $n++;
            }
            $inserted = Database::execute(
                'INSERT IGNORE INTO walking_points (session_id, segment_number, sequence_number, client_point_id,
                    latitude, longitude, recorded_at, horizontal_accuracy_m, speed_mps)
                 VALUES ' . implode(', ', $values),
                $params
            );
        }
        $count = (int) Database::fetchValue('SELECT COUNT(*) FROM walking_points WHERE session_id = :s', ['s' => $sessionId]);
        // The phone's own running distance, shown (rounded) on buddies' Live Cheers banners.
        $live = $input['live_distance_meters'] ?? null;
        $liveSql = '';
        $liveParams = [];
        if ((is_int($live) || is_float($live)) && $live >= 0 && $live <= 1_000_000) {
            $liveSql = ', live_distance_meters = GREATEST(live_distance_meters, :ld), live_updated_at = UTC_TIMESTAMP()';
            $liveParams['ld'] = (int) $live;
        }
        Database::execute(
            "UPDATE walking_sessions SET point_count = :n, last_activity_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP(){$liveSql} WHERE id = :id",
            ['n' => $count, 'id' => $sessionId] + $liveParams
        );
        return [
            'received' => count($points),
            'stored' => $inserted,
            'duplicates' => count($rows) - $inserted,
            'rejected' => $rejected,
            'point_count' => $count,
        ];
    }

    public static function pause(int $userId, int $sessionId, array $input): array
    {
        $session = self::owned($userId, $sessionId);
        if ($session['status'] === 'paused') {
            return self::toApi($session);
        }
        if ($session['status'] !== 'recording') {
            throw new HttpException(409, 'SESSION_CLOSED', __('walks.session_closed'));
        }
        $at = self::eventTime($input, $session);
        Database::transaction(static function () use ($sessionId, $at): void {
            Database::execute(
                "UPDATE walking_sessions SET status = 'paused', last_activity_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = :id",
                ['id' => $sessionId]
            );
            self::closeSegment($sessionId, $at);
        });
        return self::toApi(self::find($sessionId));
    }

    public static function resume(int $userId, int $sessionId, array $input): array
    {
        $session = self::owned($userId, $sessionId);
        if ($session['status'] === 'recording') {
            return self::toApi($session);
        }
        if ($session['status'] !== 'paused') {
            throw new HttpException(409, 'SESSION_CLOSED', __('walks.session_closed'));
        }
        $active = self::activeFor($userId);
        if ($active && (int) $active['id'] !== $sessionId && $active['status'] === 'recording') {
            throw new HttpException(409, 'SESSION_ACTIVE', __('walks.session_active'), ['session_id' => (int) $active['id']]);
        }
        $at = self::eventTime($input, $session);
        Database::transaction(static function () use ($sessionId, $at): void {
            Database::execute(
                "UPDATE walking_sessions SET status = 'recording', last_activity_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = :id",
                ['id' => $sessionId]
            );
            $next = 1 + (int) Database::fetchValue(
                'SELECT COALESCE(MAX(segment_number), 0) FROM walking_session_segments WHERE session_id = :s',
                ['s' => $sessionId]
            );
            Database::execute(
                'INSERT INTO walking_session_segments (session_id, segment_number, started_at) VALUES (:s, :n, :t)',
                ['s' => $sessionId, 'n' => $next, 't' => $at]
            );
        });
        return self::toApi(self::find($sessionId));
    }

    /**
     * POST /walk-sessions/{id}/finish. Answers at once with status=processing and queues the worker.
     * When the phone says it recorded more points than the server holds, nothing changes and the
     * phone is told to upload the rest first (409 POINTS_MISSING).
     */
    public static function finish(int $userId, int $sessionId, array $input): array
    {
        $data = Validator::validate($input, [
            'point_count' => 'nullable|int',
            'finished_at' => 'nullable|string|max:40',
            'step_count' => 'nullable|int',
        ]);
        $session = self::owned($userId, $sessionId);
        if (in_array($session['status'], ['processing', 'completed', 'failed'], true)) {
            return self::toApi($session);
        }
        if ($session['status'] === 'cancelled') {
            throw new HttpException(409, 'SESSION_CLOSED', __('walks.session_closed'));
        }
        $held = (int) Database::fetchValue('SELECT COUNT(*) FROM walking_points WHERE session_id = :s', ['s' => $sessionId]);
        if (isset($data['point_count']) && $data['point_count'] > $held) {
            throw new HttpException(409, 'POINTS_MISSING', __('walks.points_missing'), ['point_count' => $held]);
        }
        $finishedAt = self::eventTime($data, $session, 'finished_at');
        if (isset($data['step_count']) && $data['step_count'] >= 0 && $data['step_count'] <= 1_000_000) {
            Database::execute('UPDATE walking_sessions SET step_count = :n WHERE id = :s', ['n' => (int) $data['step_count'], 's' => $sessionId]);
        }
        self::markFinished($sessionId, $finishedAt, 'user');
        return self::toApi(self::find($sessionId));
    }

    /** POST /walk-sessions/{id}/cancel — discards a walk in progress together with its points. */
    public static function cancel(int $userId, int $sessionId): void
    {
        $session = self::owned($userId, $sessionId);
        if ($session['status'] === 'cancelled') {
            return;
        }
        if (!in_array($session['status'], ['recording', 'paused'], true)) {
            throw new HttpException(409, 'SESSION_CLOSED', __('walks.session_closed'));
        }
        Database::transaction(static function () use ($sessionId): void {
            Database::execute(
                "UPDATE walking_sessions SET status = 'cancelled', finished_at = UTC_TIMESTAMP(), point_count = 0, updated_at = UTC_TIMESTAMP() WHERE id = :id",
                ['id' => $sessionId]
            );
            Database::execute('DELETE FROM walking_points WHERE session_id = :s', ['s' => $sessionId]);
            LiveLocationService::endForSession($sessionId);
        });
    }

    /** DELETE /walk-sessions/{id} — removes a finished walk, its points and its route for good. */
    public static function delete(int $userId, int $sessionId): void
    {
        $session = self::owned($userId, $sessionId);
        if ($session['status'] === 'processing') {
            throw new HttpException(409, 'SESSION_PROCESSING', __('walks.session_processing'));
        }
        self::purge([$sessionId]);
        \Cityrova\Modules\Challenge\ChallengeService::recomputeForUser($userId);
        \Cityrova\Modules\Squad\SquadService::walkChanged($userId);
        \Cityrova\Modules\Explore\ExploreService::userChanged($userId);
    }

    /** Deletes sessions with their points (no FK on the partitioned table) and routes (FK cascade). */
    public static function purge(array $sessionIds): void
    {
        $sessionIds = array_values(array_unique(array_map('intval', $sessionIds)));
        foreach (array_chunk($sessionIds, 200) as $chunk) {
            [$in, $p] = Database::in($chunk, 'ws');
            Database::execute("DELETE FROM walking_points WHERE session_id IN ({$in})", $p);
            Database::execute("DELETE FROM walking_sessions WHERE id IN ({$in})", $p);
        }
    }

    public static function purgeUser(int $userId): void
    {
        self::purge(array_map('intval', array_column(
            Database::fetchAll('SELECT id FROM walking_sessions WHERE user_id = :u', ['u' => $userId]),
            'id'
        )));
    }

    /** Worker housekeeping: finish walks the phone never closed, and keep point partitions ahead. */
    public static function housekeeping(): void
    {
        $stale = Database::fetchAll(
            "SELECT s.id, s.started_at, (SELECT MAX(p.recorded_at) FROM walking_points p WHERE p.session_id = s.id) AS last_point
             FROM walking_sessions s
             WHERE s.status IN ('recording','paused') AND s.last_activity_at < UTC_TIMESTAMP() - INTERVAL " . self::STALE_HOURS . ' HOUR
             LIMIT 200'
        );
        foreach ($stale as $s) {
            $end = $s['last_point'] !== null ? substr((string) $s['last_point'], 0, 19) : $s['started_at'];
            self::markFinished((int) $s['id'], $end, 'interrupted');
        }
        // A processing job that keeps failing must not leave the walk spinning forever in the app.
        Database::execute(
            "UPDATE walking_sessions SET status = 'failed', updated_at = UTC_TIMESTAMP()
             WHERE status = 'processing' AND finished_at < UTC_TIMESTAMP() - INTERVAL 6 HOUR"
        );
        PointPartitions::ensure(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        self::purgeOldPoints();
    }

    /**
     * Deletes the raw GPS points of walks older than KEEP_POINTS_DAYS. The walk keeps its distance, time and
     * route; WalkProcessor masks it again from the saved path when privacy zones change. A walk still open or
     * being processed is left alone. Returns how many walks were cleared.
     */
    public static function purgeOldPoints(int $limit = self::PURGE_BATCH): int
    {
        $ids = array_column(Database::fetchAll(
            "SELECT id FROM walking_sessions
             WHERE points_purged_at IS NULL AND started_at < UTC_TIMESTAMP() - INTERVAL " . self::KEEP_POINTS_DAYS . " DAY
               AND status IN ('completed','failed','cancelled')
             ORDER BY started_at LIMIT " . max(1, $limit)
        ), 'id');
        foreach ($ids as $id) {
            // Both or neither: whoever reads the points meanwhile sees all of them or none.
            Database::transaction(static function () use ($id): void {
                $marked = Database::execute(
                    "UPDATE walking_sessions SET points_purged_at = UTC_TIMESTAMP()
                     WHERE id = :id AND points_purged_at IS NULL AND status IN ('completed','failed','cancelled')",
                    ['id' => (int) $id]
                );
                if ($marked > 0) {
                    Database::execute('DELETE FROM walking_points WHERE session_id = :s', ['s' => (int) $id]);
                }
            });
        }
        return count($ids);
    }

    public static function find(int $sessionId): ?array
    {
        return Database::fetch('SELECT * FROM walking_sessions WHERE id = :id', ['id' => $sessionId]);
    }

    /** The owner's own view. Routes come with both polylines because only the owner ever sees this. */
    public static function toApi(array $s, bool $withRoute = false): array
    {
        $segment = (int) Database::fetchValue(
            'SELECT COALESCE(MAX(segment_number), 1) FROM walking_session_segments WHERE session_id = :s',
            ['s' => (int) $s['id']]
        );
        $out = [
            'id' => (int) $s['id'],
            'client_session_id' => $s['client_session_id'],
            'status' => $s['status'],
            'finish_reason' => $s['finish_reason'],
            'started_at' => iso8601($s['started_at']),
            'finished_at' => iso8601($s['finished_at']),
            'current_segment' => $segment,
            'active_duration_seconds' => (int) $s['active_duration_seconds'],
            'distance_meters' => (int) $s['distance_meters'],
            'vehicle_meters' => (int) ($s['vehicle_meters'] ?? 0),
            'average_pace_sec_per_km' => $s['average_pace_sec_per_km'] !== null ? (int) $s['average_pace_sec_per_km'] : null,
            'point_count' => (int) $s['point_count'],
            'accepted_point_count' => (int) $s['accepted_point_count'],
            'validation_status' => $s['validation_status'],
            'visibility' => $s['visibility'],
            'live_cheers_enabled' => (bool) $s['live_cheers_enabled'],
            'planned_route_id' => isset($s['planned_route_id']) ? (int) $s['planned_route_id'] : null,
            'live_distance_meters' => (int) $s['live_distance_meters'],
            'cheer_count' => (int) $s['cheer_count'],
            'city' => $s['city_id'] !== null && ($c = CityService::find((int) $s['city_id'])) ? CityService::toApi($c) : null,
            'processed_at' => iso8601($s['processed_at']),
        ];
        $route = Database::fetch('SELECT * FROM walking_routes WHERE session_id = :s', ['s' => (int) $s['id']]);
        $out['route'] = $route ? ($withRoute ? RouteService::toOwnerApi($route) : ['id' => (int) $route['id'], 'slug' => $route['slug']]) : null;
        if ($withRoute) {
            $out['cheers'] = CheerService::recent((int) $s['user_id'], (int) $s['id']);
            $out['post_id'] = WalkPostService::postIdFor((int) $s['id']);
            $out['planned_route'] = PlannedRouteService::forSession((int) $s['user_id'], (int) $s['id'], isset($s['planned_route_id']) ? (int) $s['planned_route_id'] : null);
        }
        return $out;
    }

    // ------------------------------------------------------------------ internals

    private static function markFinished(int $sessionId, string $finishedAt, string $reason): void
    {
        $jobId = null;
        Database::transaction(static function () use ($sessionId, $finishedAt, $reason, &$jobId): void {
            $changed = Database::execute(
                "UPDATE walking_sessions SET status = 'processing', finish_reason = :r, finished_at = :f,
                    last_activity_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP()
                 WHERE id = :id AND status IN ('recording','paused')",
                ['r' => $reason, 'f' => $finishedAt, 'id' => $sessionId]
            );
            if ($changed === 0) {
                return;
            }
            LiveLocationService::endForSession($sessionId);
            self::closeSegment($sessionId, $finishedAt);
            $jobId = Queue::push('walk.process', ['session_id' => $sessionId], self::QUEUE);
        });
        if ($jobId !== null) {
            // The phone waits on "Processing the route…": start now instead of at the worker's next minute.
            AfterResponse::add(static fn () => Worker::runNow($jobId));
        }
    }

    private static function closeSegment(int $sessionId, string $at): void
    {
        Database::execute(
            'UPDATE walking_session_segments SET finished_at = GREATEST(started_at, :t)
             WHERE session_id = :s AND finished_at IS NULL',
            ['t' => $at, 's' => $sessionId]
        );
    }

    public static function owned(int $userId, int $sessionId): array
    {
        $s = self::find($sessionId);
        if (!$s || (int) $s['user_id'] !== $userId) {
            throw HttpException::notFound();
        }
        return $s;
    }

    private static function activeFor(int $userId): ?array
    {
        return Database::fetch(
            "SELECT id, status FROM walking_sessions WHERE user_id = :u AND status IN ('recording','paused') ORDER BY id DESC LIMIT 1",
            ['u' => $userId]
        );
    }

    /** Time of a pause/resume/finish made on the phone (it may reach us late), clamped to the walk. */
    private static function eventTime(array $input, array $session, string $key = 'at'): string
    {
        if (!isset($input[$key]) || $input[$key] === '' || $input[$key] === null) {
            return now_utc();
        }
        if (!is_string($input[$key])) {
            throw new ValidationException([$key => __('walks.bad_time')]);
        }
        $at = self::parseTime($input[$key], $key);
        $ts = strtotime($at . ' UTC');
        $start = strtotime($session['started_at'] . ' UTC');
        return gmdate('Y-m-d H:i:s', max($start, min(time(), $ts)));
    }

    /** ISO-8601 with an explicit offset → UTC "Y-m-d H:i:s". */
    private static function parseTime(string $value, string $field): string
    {
        $d = self::parseIso($value);
        if ($d === null) {
            throw new ValidationException([$field => __('walks.bad_time')]);
        }
        return $d->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private static function parseIso(string $value): ?\DateTimeImmutable
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/', $value)) {
            return null;
        }
        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }

    /** @return array{client_point_id:string,segment_number:int,sequence_number:int,latitude:float,longitude:float,recorded_at:string,ts:float,horizontal_accuracy_m:?float,speed_mps:?float} */
    private static function cleanPoint(mixed $p, int $i): array
    {
        $bad = static fn (string $field) => new ValidationException(["points.{$i}.{$field}" => __('validation.format')]);
        if (!is_array($p)) {
            throw $bad('point');
        }
        $id = $p['client_point_id'] ?? null;
        if (!is_string($id) || !preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $id)) {
            throw $bad('client_point_id');
        }
        $lat = $p['lat'] ?? $p['latitude'] ?? null;
        $lng = $p['lng'] ?? $p['longitude'] ?? null;
        if ((!is_int($lat) && !is_float($lat)) || $lat < -90 || $lat > 90) {
            throw $bad('lat');
        }
        if ((!is_int($lng) && !is_float($lng)) || $lng < -180 || $lng > 180) {
            throw $bad('lng');
        }
        $time = is_string($p['recorded_at'] ?? null) ? self::parseIso($p['recorded_at']) : null;
        if ($time === null) {
            throw $bad('recorded_at');
        }
        $utc = $time->setTimezone(new \DateTimeZone('UTC'));
        $seq = $p['sequence_number'] ?? null;
        if (!is_int($seq) || $seq < 0 || $seq > 4294967295) {
            throw $bad('sequence_number');
        }
        $segment = $p['segment_number'] ?? 1;
        if (!is_int($segment) || $segment < 1 || $segment > 1000) {
            throw $bad('segment_number');
        }
        $num = static function (mixed $v, float $max, string $field) use ($bad): ?float {
            if ($v === null) {
                return null;
            }
            if ((!is_int($v) && !is_float($v)) || $v < 0 || $v > $max) {
                throw $bad($field);
            }
            return (float) $v;
        };
        $accuracy = $num($p['accuracy'] ?? $p['horizontal_accuracy_m'] ?? null, 10000, 'accuracy');
        $speed = $num($p['speed'] ?? $p['speed_mps'] ?? null, 1000, 'speed');
        return [
            'client_point_id' => $id,
            'segment_number' => $segment,
            'sequence_number' => $seq,
            'latitude' => (float) $lat,
            'longitude' => (float) $lng,
            'recorded_at' => $utc->format('Y-m-d H:i:s.v'),
            'ts' => (float) $utc->format('U.u'),
            'horizontal_accuracy_m' => $accuracy,
            'speed_mps' => $speed,
        ];
    }
}
