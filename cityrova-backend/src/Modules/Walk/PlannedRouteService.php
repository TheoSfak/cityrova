<?php

declare(strict_types=1);

namespace Cityrova\Modules\Walk;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\RateLimiter;
use Cityrova\Core\Validator;
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\Notification\NotificationService;
use Cityrova\Modules\Points\AchievementService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Social\UserCards;
use Cityrova\Support\Cursor;

/**
 * Stage C: routes drawn on the map before they are walked.
 *  - Private to the author until shared; a shared route opens for anyone with its link (/r/{slug}),
 *    in the app and on the web. Blocked people never see each other's routes or times.
 *  - "Walk it" ties a recording walk to the route. When the walk is processed, a walk that covered
 *    the route gets a time, from leaving its start to reaching its end, on the route's leaderboard.
 *  - A challenge sends the route, and the sender's best time, to chosen Walking Buddies.
 * A drawn route is a plan, not a track: it shows exactly what the author drew, start and end included.
 */
final class PlannedRouteService
{
    public const MAX_ROUTES = 200;
    public const MAX_LINE_POINTS = 20000;
    /** How close a tapped point must be to the line saved with it. */
    public const NEAR_LINE_M = 120.0;
    /** A walk point this close to the line covers it. */
    public const MATCH_RADIUS_M = 35.0;
    public const SAMPLE_M = 20.0;
    /** Share of the route a walk must cover to count. */
    public const COVERAGE = 0.9;
    public const LEADERBOARD = 20;
    public const MAX_CHALLENGED = 10;

    // ------------------------------------------------------------------ the author's routes

    /** POST /planned-routes */
    public static function create(int $userId, array $input): array
    {
        $data = self::validate($input, true);
        RateLimiter::enforce('planned-create:' . $userId, 60, 3600);
        if ((int) Database::fetchValue('SELECT COUNT(*) FROM planned_routes WHERE user_id = :u', ['u' => $userId]) >= self::MAX_ROUTES) {
            throw new HttpException(422, 'TOO_MANY_ROUTES', __('routes.too_many', ['max' => self::MAX_ROUTES]));
        }
        $geo = self::geometry($data, $userId);
        $id = Database::insert(
            'INSERT INTO planned_routes (user_id, slug, title, waypoints_json, polyline, distance_meters, ascent_meters, descent_meters,
                estimated_seconds, follows_streets, min_lat, max_lat, min_lng, max_lng, city_id, shared_at, created_at, updated_at)
             VALUES (:u, :slug, :t, :w, :p, :d, :a, :de, :e, :f, :a1, :a2, :o1, :o2, :c, :sh, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
            $geo + [
                'u' => $userId, 'slug' => self::newSlug(), 't' => $data['title'],
                'sh' => !empty($data['shared']) ? now_utc() : null,
            ]
        );
        AchievementService::check($userId);
        return self::show($userId, $id);
    }

    /** PATCH /planned-routes/{id}: title, shared, and (all together) a new drawing. */
    public static function update(int $userId, int $routeId, array $input): array
    {
        $route = self::owned($userId, $routeId);
        $data = self::validate($input, false);
        $sets = [];
        $params = ['id' => $routeId];
        if (array_key_exists('title', $data)) {
            $sets[] = 'title = :t';
            $params['t'] = $data['title'];
        }
        if (array_key_exists('shared', $data)) {
            if (!$data['shared'] && Database::fetchValue("SELECT 1 FROM tours WHERE route_id = :r AND status = 'published'", ['r' => $routeId])) {
                throw new ValidationException(['shared' => __('tours.route_is_tour')]);
            }
            $sets[] = 'shared_at = :sh';
            $params['sh'] = $data['shared'] ? ($route['shared_at'] ?? now_utc()) : null;
        }
        if (array_key_exists('waypoints', $data)) {
            $geo = self::geometry($data, $userId);
            foreach (['w' => 'waypoints_json', 'p' => 'polyline', 'd' => 'distance_meters', 'a' => 'ascent_meters',
                'de' => 'descent_meters', 'e' => 'estimated_seconds', 'f' => 'follows_streets', 'a1' => 'min_lat',
                'a2' => 'max_lat', 'o1' => 'min_lng', 'o2' => 'max_lng', 'c' => 'city_id'] as $key => $column) {
                $sets[] = "{$column} = :{$key}";
                $params[$key] = $geo[$key];
            }
            // Times on a line that changed would compare different routes.
            Database::execute('DELETE FROM planned_route_attempts WHERE route_id = :r', ['r' => $routeId]);
        }
        if ($sets) {
            Database::execute('UPDATE planned_routes SET ' . implode(', ', $sets) . ', updated_at = UTC_TIMESTAMP() WHERE id = :id', $params);
        }
        return self::show($userId, $routeId);
    }

    /** DELETE /planned-routes/{id} (its times go with it; walks that followed it keep their own record). */
    public static function delete(int $userId, int $routeId): void
    {
        self::owned($userId, $routeId);
        Database::execute('DELETE FROM planned_routes WHERE id = :id', ['id' => $routeId]);
    }

    /**
     * GET /planned-routes: the author's own routes, newest change first, then the routes they walked
     * ("Walk it") from others, each once.
     * @return array{0:list<array>,1:?string}
     */
    public static function mine(int $userId, mixed $cursor, mixed $limit): array
    {
        $limit = Cursor::limit($limit, 30, 100);
        $rows = Database::fetchAll(
            'SELECT * FROM planned_routes WHERE user_id = :u AND id < :c ORDER BY id DESC LIMIT ' . ($limit + 1),
            ['u' => $userId, 'c' => Cursor::decode($cursor)]
        );
        [$rows, $next] = Cursor::page($rows, $limit);
        return [self::cards($rows, $userId), $next];
    }

    /** GET /planned-routes/walked: other people's routes the viewer has a time on. */
    public static function walked(int $userId): array
    {
        $rows = Database::fetchAll(
            "SELECT r.* FROM planned_routes r
             JOIN (SELECT route_id, MAX(id) AS last FROM planned_route_attempts WHERE user_id = :u GROUP BY route_id) a ON a.route_id = r.id
             JOIN users o ON o.id = r.user_id AND o.status = 'active'
             WHERE r.user_id <> :u2 AND r.shared_at IS NOT NULL" . GraphService::notBlockedSql('r.user_id', $userId) .
            ' ORDER BY a.last DESC LIMIT 50',
            ['u' => $userId, 'u2' => $userId] + GraphService::notBlockedParams($userId)
        );
        return self::cards($rows, $userId);
    }

    // ------------------------------------------------------------------ viewing

    /** GET /planned-routes/{id}: the route with its leaderboard. */
    public static function show(int $viewerId, int $routeId): array
    {
        $route = self::visibleRow($viewerId, Database::fetch('SELECT * FROM planned_routes WHERE id = :id', ['id' => $routeId]));
        return self::toApi($route, $viewerId, true);
    }

    /** A shared link /r/{slug} opened in the app; null when it is not a drawn route the viewer may see. */
    public static function forLink(int $viewerId, string $slug): ?array
    {
        $row = Database::fetch('SELECT * FROM planned_routes WHERE slug = :s', ['s' => $slug]);
        try {
            return $row ? self::toApi(self::visibleRow($viewerId, $row), $viewerId, false) : null;
        } catch (HttpException) {
            return null;
        }
    }

    /** The same by id (the Play Install Referrer's "plan:{id}"). */
    public static function forLinkId(int $viewerId, int $id): ?array
    {
        $slug = Database::fetchValue('SELECT slug FROM planned_routes WHERE id = :id', ['id' => $id]);
        return $slug ? self::forLink($viewerId, (string) $slug) : null;
    }

    /** The web page /r/{slug} for anyone: shared routes of active authors only, no times. */
    public static function publicBySlug(string $slug): ?array
    {
        $row = Database::fetch(
            "SELECT r.* FROM planned_routes r JOIN users u ON u.id = r.user_id AND u.status = 'active'
             WHERE r.slug = :s AND r.shared_at IS NOT NULL",
            ['s' => $slug]
        );
        return $row ? self::toApi($row, 0, false) : null;
    }

    public static function publicById(int $id): ?array
    {
        $slug = Database::fetchValue('SELECT slug FROM planned_routes WHERE id = :id', ['id' => $id]);
        return $slug ? self::publicBySlug((string) $slug) : null;
    }

    // ------------------------------------------------------------------ walking it

    /** PUT /walk-sessions/{id}/planned-route {route_id|null}: the route a recording walk follows. */
    public static function follow(int $userId, int $sessionId, array $input): array
    {
        $session = WalkSessionService::owned($userId, $sessionId);
        if (!in_array($session['status'], ['recording', 'paused'], true)) {
            throw new HttpException(409, 'SESSION_CLOSED', __('walks.session_closed'));
        }
        $routeId = $input['route_id'] ?? null;
        if ($routeId !== null && !(is_int($routeId) || (is_string($routeId) && ctype_digit($routeId)))) {
            throw new ValidationException(['route_id' => __('validation.int')]);
        }
        if ($routeId !== null) {
            self::show($userId, (int) $routeId); // 404 unless the walker may see it
        }
        Database::execute(
            'UPDATE walking_sessions SET planned_route_id = :r, updated_at = UTC_TIMESTAMP() WHERE id = :id',
            ['r' => $routeId !== null ? (int) $routeId : null, 'id' => $sessionId]
        );
        return ['session_id' => $sessionId, 'planned_route_id' => $routeId !== null ? (int) $routeId : null];
    }

    /**
     * Worker, after a walk is processed: a valid walk that followed a route and covered it gets a time.
     * The author hears about it when it is someone else.
     */
    public static function recordAttempt(int $sessionId): void
    {
        $session = Database::fetch(
            "SELECT s.* FROM walking_sessions s
             WHERE s.id = :id AND s.status = 'completed' AND s.validation_status = 'valid' AND s.planned_route_id IS NOT NULL",
            ['id' => $sessionId]
        );
        if (!$session) {
            return;
        }
        $userId = (int) $session['user_id'];
        $route = Database::fetch('SELECT * FROM planned_routes WHERE id = :id', ['id' => (int) $session['planned_route_id']]);
        try {
            $route = self::visibleRow($userId, $route);
        } catch (HttpException) {
            return; // unshared, deleted or blocked in the meantime
        }
        $points = array_map(static fn (array $r): array => [
            (float) $r['latitude'], (float) $r['longitude'], (float) strtotime(substr((string) $r['recorded_at'], 0, 19) . ' UTC'),
        ], Database::fetchAll(
            'SELECT latitude, longitude, recorded_at FROM walking_points
             WHERE session_id = :s AND is_accepted = 1 ORDER BY recorded_at, sequence_number',
            ['s' => $sessionId]
        ));
        $line = Geo::decode((string) $route['polyline']);
        $seconds = self::match($line, $points);
        if ($seconds === null || $seconds < (int) $route['distance_meters'] / WalkProcessor::SUSPICIOUS_SPEED_MPS) {
            Database::execute('DELETE FROM planned_route_attempts WHERE session_id = :s', ['s' => $sessionId]);
            return;
        }
        $isNew = !Database::fetchValue('SELECT 1 FROM planned_route_attempts WHERE session_id = :s', ['s' => $sessionId]);
        Database::execute(
            'INSERT INTO planned_route_attempts (route_id, user_id, session_id, seconds, walked_at, created_at)
             VALUES (:r, :u, :s, :sec, :w, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE route_id = VALUES(route_id), seconds = VALUES(seconds), walked_at = VALUES(walked_at)',
            ['r' => (int) $route['id'], 'u' => $userId, 's' => $sessionId, 'sec' => $seconds, 'w' => $session['started_at']]
        );
        if ($isNew && (int) $route['user_id'] !== $userId) {
            NotificationService::notify((int) $route['user_id'], 'route_walked', $userId, [
                'route_id' => (int) $route['id'], 'title' => (string) $route['title'], 'seconds' => $seconds,
            ]);
        }
        AchievementService::check($userId);
    }

    /** DELETE /planned-route-attempts/{id}: walkers take their own time off a leaderboard. */
    public static function removeAttempt(int $userId, int $attemptId): void
    {
        $n = Database::execute('DELETE FROM planned_route_attempts WHERE id = :id AND user_id = :u', ['id' => $attemptId, 'u' => $userId]);
        if ($n === 0) {
            throw HttpException::notFound();
        }
    }

    /** For the walk's own screen: the route it followed and the time it got, if any. */
    public static function forSession(int $userId, int $sessionId, ?int $routeId): ?array
    {
        if ($routeId === null) {
            return null;
        }
        try {
            $route = self::show($userId, $routeId);
        } catch (HttpException) {
            return null;
        }
        $attempt = Database::fetch('SELECT id, seconds FROM planned_route_attempts WHERE session_id = :s', ['s' => $sessionId]);
        $rank = null;
        if ($attempt) {
            foreach ($route['leaderboard'] as $i => $entry) {
                if ($entry['user']['id'] === $userId) {
                    $rank = $i + 1;
                    break;
                }
            }
        }
        return [
            'id' => $route['id'], 'title' => $route['title'], 'distance_meters' => $route['distance_meters'],
            'attempt' => $attempt ? ['id' => (int) $attempt['id'], 'seconds' => (int) $attempt['seconds'], 'rank' => $rank] : null,
        ];
    }

    /**
     * Pure: the seconds a walk took over a route, or null when it did not cover it. The time runs from
     * the last moment at the start (before covering half the route) to the first moment at the end with
     * the route covered; either direction counts, and a loop works the same way.
     * @param list<array{0:float,1:float}> $line
     * @param list<array{0:float,1:float,2:float}> $walk [lat, lng, unix time], in time order
     */
    public static function match(array $line, array $walk): ?int
    {
        $samples = self::samples($line, self::SAMPLE_M);
        $n = count($samples);
        if ($n < 2 || count($walk) < 2) {
            return null;
        }
        $cellLat = 0.0005;
        $cellLng = 0.0005 / max(0.2, cos(deg2rad($samples[0][0])));
        $grid = [];
        foreach ($samples as $i => [$lat, $lng]) {
            $grid[(int) floor($lat / $cellLat) . ':' . (int) floor($lng / $cellLng)][] = $i;
        }
        $near = static function (array $a, array $b): bool {
            return Geo::distance($a[0], $a[1], $b[0], $b[1]) <= self::MATCH_RADIUS_M;
        };
        $best = null;
        foreach ([[$samples[0], $samples[$n - 1]], [$samples[$n - 1], $samples[0]]] as [$start, $finish]) {
            $covered = [];
            $startTs = null;
            foreach ($walk as $p) {
                if ($near($p, $start) && ($startTs === null || count($covered) < $n * 0.5)) {
                    $startTs = $p[2];
                    $covered = [];
                }
                if ($startTs === null) {
                    continue;
                }
                $gy = (int) floor($p[0] / $cellLat);
                $gx = (int) floor($p[1] / $cellLng);
                for ($dy = -1; $dy <= 1; $dy++) {
                    for ($dx = -1; $dx <= 1; $dx++) {
                        foreach ($grid[($gy + $dy) . ':' . ($gx + $dx)] ?? [] as $i) {
                            if (!isset($covered[$i]) && $near($p, $samples[$i])) {
                                $covered[$i] = true;
                            }
                        }
                    }
                }
                if (count($covered) >= $n * self::COVERAGE && $near($p, $finish)) {
                    $seconds = (int) round($p[2] - $startTs);
                    if ($seconds > 0 && ($best === null || $seconds < $best)) {
                        $best = $seconds;
                    }
                    break;
                }
            }
        }
        return $best;
    }

    /**
     * Points every $step metres along the line, its first and last included.
     * @return list<array{0:float,1:float}>
     */
    public static function samples(array $line, float $step): array
    {
        if (!$line) {
            return [];
        }
        $out = [$line[0]];
        $carry = 0.0;
        for ($i = 1, $c = count($line); $i < $c; $i++) {
            [$aLat, $aLng] = $line[$i - 1];
            [$bLat, $bLng] = $line[$i];
            $seg = Geo::distance($aLat, $aLng, $bLat, $bLng);
            $at = $step - $carry;
            while ($seg > 0 && $at <= $seg) {
                $t = $at / $seg;
                $out[] = [$aLat + ($bLat - $aLat) * $t, $aLng + ($bLng - $aLng) * $t];
                $at += $step;
            }
            $carry = $seg > 0 ? $seg - ($at - $step) : $carry;
        }
        $last = $line[count($line) - 1];
        $tail = $out[count($out) - 1];
        if (Geo::distance($tail[0], $tail[1], $last[0], $last[1]) > 1.0) {
            $out[] = $last;
        }
        return $out;
    }

    // ------------------------------------------------------------------ challenges

    /**
     * POST /planned-routes/{id}/challenge {user_ids}: "Walk this route, can you beat my time?" to chosen
     * Walking Buddies. The author's own route is shared by it; someone else's must already be shared.
     */
    public static function challenge(int $userId, int $routeId, array $input): array
    {
        $route = self::visibleRow($userId, Database::fetch('SELECT * FROM planned_routes WHERE id = :id', ['id' => $routeId]));
        $ids = $input['user_ids'] ?? null;
        if (!is_array($ids) || !$ids || count($ids) > self::MAX_CHALLENGED) {
            throw new ValidationException(['user_ids' => __('routes.challenge_who', ['max' => self::MAX_CHALLENGED])]);
        }
        $ids = array_values(array_unique(array_map('intval', array_filter($ids, static fn ($v) => is_int($v) || (is_string($v) && ctype_digit($v))))));
        foreach ($ids as $id) {
            if ($id === $userId || !GraphService::areBuddies($userId, $id) || GraphService::blockedEither($userId, $id)) {
                throw new ValidationException(['user_ids' => __('walks.not_buddy')]);
            }
        }
        if (!$ids) {
            throw new ValidationException(['user_ids' => __('routes.challenge_who', ['max' => self::MAX_CHALLENGED])]);
        }
        RateLimiter::enforce('route-challenge:' . $userId, 40, 86400);
        if ($route['shared_at'] === null) {
            Database::execute('UPDATE planned_routes SET shared_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = :id', ['id' => $routeId]);
        }
        $best = Database::fetchValue('SELECT MIN(seconds) FROM planned_route_attempts WHERE route_id = :r AND user_id = :u', ['r' => $routeId, 'u' => $userId]);
        foreach ($ids as $id) {
            NotificationService::notify($id, 'route_challenge', $userId, array_filter([
                'route_id' => $routeId, 'title' => (string) $route['title'],
                'seconds' => $best !== null && $best !== false ? (int) $best : null,
            ], static fn ($v) => $v !== null));
        }
        return ['sent' => count($ids), 'shared' => true];
    }

    // ------------------------------------------------------------------ account lifecycle

    public static function purgeUser(int $userId): void
    {
        Database::execute('DELETE FROM planned_route_attempts WHERE user_id = :u', ['u' => $userId]);
        Database::execute('DELETE FROM planned_routes WHERE user_id = :u', ['u' => $userId]);
    }

    /** For the data export: the routes they drew (with their points) and their times. */
    public static function export(int $userId): array
    {
        return [
            'routes' => array_map(static fn (array $r): array => [
                'title' => $r['title'], 'waypoints' => json_decode((string) $r['waypoints_json'], true),
                'polyline' => $r['polyline'], 'distance_meters' => (int) $r['distance_meters'],
                'estimated_seconds' => (int) $r['estimated_seconds'], 'shared_at' => iso8601($r['shared_at']),
                'created_at' => iso8601($r['created_at']), 'updated_at' => iso8601($r['updated_at']),
            ], Database::fetchAll('SELECT * FROM planned_routes WHERE user_id = :u ORDER BY id', ['u' => $userId])),
            'times' => array_map(static fn (array $a): array => [
                'route' => $a['title'], 'seconds' => (int) $a['seconds'], 'walked_at' => iso8601($a['walked_at']),
            ], Database::fetchAll(
                'SELECT a.seconds, a.walked_at, r.title FROM planned_route_attempts a JOIN planned_routes r ON r.id = a.route_id
                 WHERE a.user_id = :u ORDER BY a.id',
                ['u' => $userId]
            )),
        ];
    }

    // ------------------------------------------------------------------ internals

    private static function validate(array $input, bool $creating): array
    {
        $data = Validator::validate($input, [
            'title' => ($creating ? 'required' : 'nullable') . '|string|min:1|max:120',
            'shared' => 'nullable|bool',
            'follows_streets' => 'nullable|bool',
            'ascent_meters' => 'nullable|int',
            'descent_meters' => 'nullable|int',
        ]);
        if (!$creating && array_key_exists('title', $input) && ($data['title'] ?? '') === '') {
            throw new ValidationException(['title' => __('validation.required')]);
        }
        if ($creating || array_key_exists('waypoints', $input) || array_key_exists('polyline', $input)) {
            $data['waypoints'] = RoutingService::points($input['waypoints'] ?? null);
            $poly = $input['polyline'] ?? null;
            $line = is_string($poly) && strlen($poly) <= 400000 && self::wellFormed($poly) ? Geo::decode($poly) : [];
            if (count($line) < 2 || count($line) > self::MAX_LINE_POINTS) {
                throw new ValidationException(['polyline' => __('validation.format')]);
            }
            // The saved line must be the one drawn through the tapped points.
            foreach ([[$data['waypoints'][0], $line[0]], [$data['waypoints'][count($data['waypoints']) - 1], $line[count($line) - 1]]] as [$a, $b]) {
                if (Geo::distance($a[0], $a[1], $b[0], $b[1]) > self::NEAR_LINE_M) {
                    throw new ValidationException(['polyline' => __('validation.format')]);
                }
            }
            foreach ($data['waypoints'] as $w) {
                if (Geo::snap($w[0], $w[1], [$line], self::NEAR_LINE_M) === null) {
                    throw new ValidationException(['polyline' => __('validation.format')]);
                }
            }
            if (Geo::length($line) > RoutingService::MAX_SPAN_M * 2) {
                throw new ValidationException(['polyline' => __('routes.too_long', ['km' => (int) (RoutingService::MAX_SPAN_M / 1000)])]);
            }
            $data['line'] = $line;
        }
        return $data;
    }

    /**
     * An encoded polyline the decoder can read to the end: only its characters, every value closed
     * (a chunk below 0x20), and values in pairs.
     */
    private static function wellFormed(string $poly): bool
    {
        if ($poly === '' || !preg_match('/^[?-~]+$/', $poly) || ord($poly[strlen($poly) - 1]) - 63 >= 0x20) {
            return false;
        }
        $values = 0;
        for ($i = 0, $n = strlen($poly); $i < $n; $i++) {
            if (ord($poly[$i]) - 63 < 0x20) {
                $values++;
            }
        }
        return $values % 2 === 0;
    }

    /** The stored columns for a drawing (named as the SQL above expects). */
    private static function geometry(array $data, int $userId): array
    {
        $line = $data['line'];
        $distance = Geo::length($line);
        $streets = !empty($data['follows_streets']);
        // Climbs come from the routing service; a straight-line drawing has none. Capped at a sane slope.
        $cap = (int) ceil($distance * 0.35);
        $ascent = $streets && isset($data['ascent_meters']) ? max(0, min($cap, (int) $data['ascent_meters'], 65535)) : null;
        $descent = $streets && isset($data['descent_meters']) ? max(0, min($cap, (int) $data['descent_meters'], 65535)) : null;
        $box = Geo::bbox([$line]);
        return [
            'w' => json_encode($data['waypoints']),
            'p' => Geo::encode($line),
            'd' => (int) round($distance),
            'a' => $ascent,
            'de' => $descent,
            'e' => RoutingService::estimate($distance, $ascent),
            'f' => $streets ? 1 : 0,
            'a1' => $box['min_lat'], 'a2' => $box['max_lat'], 'o1' => $box['min_lng'], 'o2' => $box['max_lng'],
            'c' => WalkProcessor::cityFor([$line], $userId),
        ];
    }

    /** A slug no walked route or drawn route uses: both live under /r/. */
    private static function newSlug(): string
    {
        do {
            $slug = bin2hex(random_bytes(8));
        } while (
            Database::fetchValue('SELECT 1 FROM walking_routes WHERE slug = :s', ['s' => $slug])
            || Database::fetchValue('SELECT 1 FROM planned_routes WHERE slug = :s', ['s' => $slug])
        );
        return $slug;
    }

    private static function owned(int $userId, int $routeId): array
    {
        $row = Database::fetch('SELECT * FROM planned_routes WHERE id = :id', ['id' => $routeId]);
        if (!$row || (int) $row['user_id'] !== $userId) {
            throw HttpException::notFound();
        }
        return $row;
    }

    /** The author sees their own; others only a shared route of an active author, and never across a block. */
    private static function visibleRow(int $viewerId, ?array $row): array
    {
        if (!$row) {
            throw HttpException::notFound();
        }
        $ownerId = (int) $row['user_id'];
        if ($ownerId === $viewerId) {
            return $row;
        }
        if ($row['shared_at'] === null
            || Database::fetchValue('SELECT status FROM users WHERE id = :u', ['u' => $ownerId]) !== 'active'
            || ($viewerId > 0 && GraphService::blockedEither($viewerId, $ownerId))) {
            throw HttpException::notFound();
        }
        return $row;
    }

    /** @param list<array> $rows */
    private static function cards(array $rows, int $viewerId): array
    {
        return array_map(static fn (array $r): array => self::toApi($r, $viewerId, false), $rows);
    }

    private static function toApi(array $r, int $viewerId, bool $full): array
    {
        $routeId = (int) $r['id'];
        $mine = (int) $r['user_id'] === $viewerId;
        $board = self::leaderboard($routeId, $viewerId, $full ? self::LEADERBOARD : 1);
        $out = [
            'id' => $routeId,
            'slug' => $r['slug'],
            'title' => $r['title'],
            'author' => UserCards::one((int) $r['user_id']) ?? UserCards::unknown((int) $r['user_id']),
            'mine' => $mine,
            'polyline' => $r['polyline'],
            'distance_meters' => (int) $r['distance_meters'],
            'ascent_meters' => $r['ascent_meters'] !== null ? (int) $r['ascent_meters'] : null,
            'descent_meters' => $r['descent_meters'] !== null ? (int) $r['descent_meters'] : null,
            'estimated_seconds' => (int) $r['estimated_seconds'],
            'follows_streets' => (bool) $r['follows_streets'],
            'bbox' => ['min_lat' => (float) $r['min_lat'], 'max_lat' => (float) $r['max_lat'], 'min_lng' => (float) $r['min_lng'], 'max_lng' => (float) $r['max_lng']],
            'city' => $r['city_id'] !== null && ($c = CityService::find((int) $r['city_id'])) ? CityService::toApi($c) : null,
            'shared' => $r['shared_at'] !== null,
            'web_url' => $r['shared_at'] !== null ? absolute_url('/r/' . $r['slug']) : null,
            'best' => $board[0] ?? null,
            // Its walking tour: any (draft too) for the author, a published, visible one for others.
            'tour' => self::tourOf($routeId, $mine),
            'created_at' => iso8601($r['created_at']),
            'updated_at' => iso8601($r['updated_at']),
        ];
        if ($mine) {
            $out['waypoints'] = json_decode((string) $r['waypoints_json'], true);
        }
        if ($full) {
            $out['leaderboard'] = $board;
            $mineBest = $viewerId > 0 ? Database::fetch(
                'SELECT id, seconds, walked_at FROM planned_route_attempts WHERE route_id = :r AND user_id = :u ORDER BY seconds, id LIMIT 1',
                ['r' => $routeId, 'u' => $viewerId]
            ) : null;
            $out['my_best'] = $mineBest ? ['id' => (int) $mineBest['id'], 'seconds' => (int) $mineBest['seconds'], 'walked_at' => iso8601($mineBest['walked_at'])] : null;
        }
        return $out;
    }

    /** @return array{id:int, status:string}|null */
    private static function tourOf(int $routeId, bool $mine): ?array
    {
        $t = Database::fetch('SELECT id, status, moderation_status FROM tours WHERE route_id = :r', ['r' => $routeId]);
        if (!$t || (!$mine && ($t['status'] !== 'published' || $t['moderation_status'] !== 'visible'))) {
            return null;
        }
        return ['id' => (int) $t['id'], 'status' => $t['status']];
    }

    /** Each walker's best time, fastest first: active walkers, none blocked either way with the viewer. */
    private static function leaderboard(int $routeId, int $viewerId, int $limit): array
    {
        $vis = $viewerId > 0 ? GraphService::notBlockedSql('a.user_id', $viewerId) : '';
        $rows = Database::fetchAll(
            "SELECT a.id, a.user_id, a.seconds, a.walked_at FROM planned_route_attempts a
             JOIN users u ON u.id = a.user_id AND u.status = 'active'
             WHERE a.route_id = :r{$vis}
             ORDER BY a.seconds, a.id",
            ['r' => $routeId] + ($viewerId > 0 ? GraphService::notBlockedParams($viewerId) : [])
        );
        $seen = [];
        $best = [];
        foreach ($rows as $row) {
            $uid = (int) $row['user_id'];
            if (isset($seen[$uid])) {
                continue;
            }
            $seen[$uid] = true;
            $best[] = $row;
            if (count($best) >= $limit) {
                break;
            }
        }
        $cards = UserCards::load(array_map(static fn (array $r): int => (int) $r['user_id'], $best));
        return array_map(static fn (array $r): array => [
            'attempt_id' => (int) $r['id'],
            'user' => $cards[(int) $r['user_id']] ?? UserCards::unknown((int) $r['user_id']),
            'seconds' => (int) $r['seconds'],
            'walked_at' => iso8601($r['walked_at']),
        ], $best);
    }
}
