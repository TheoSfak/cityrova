<?php

declare(strict_types=1);

namespace Cityrova\Modules\Walk;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\RateLimiter;
use Cityrova\Core\Validator;
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\Media\MediaService;
use Cityrova\Modules\Notification\NotificationService;
use Cityrova\Modules\Points\AchievementService;
use Cityrova\Modules\Points\PointsService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Social\UserCards;

/**
 * Walking tours: a guide's drawn route with 3 to 12 stops. A stop's title and place are on the tour's
 * page; its story, photo and question open only when the walker reaches it during a walk they are
 * recording. Reaching every stop completes the tour (points, an achievement, a rating), and the
 * route's leaderboard counts the walk as for any drawn route.
 *  - Guides are verified by the team (Admin → Users); only they write tours.
 *  - A draft is the guide's own. Publishing shares the route; a published tour lists in its city and
 *    opens from the route's link (/r/{slug}). Reports can remove a tour (moderation_status).
 *  - Blocked people never see each other's tours; suspended or deleted guides' tours disappear.
 */
final class TourService
{
    public const MIN_STOPS = 3;
    public const MAX_STOPS = 12;
    public const MAX_TOURS = 50;
    /** A stop must be this close to the route's line. */
    public const NEAR_ROUTE_M = 80.0;
    /** The server accepts a stop reached within this distance (the app opens it at 30 m). */
    public const UNLOCK_RADIUS_M = 45.0;
    public const MAX_STORY = 3000;
    public const MAX_INTRO = 2000;

    // ------------------------------------------------------------------ guides

    public static function isGuide(int $userId): bool
    {
        return Database::fetchValue('SELECT guide_since FROM user_profiles WHERE user_id = :u', ['u' => $userId]) !== null;
    }

    /** Admin → Users: verify (or stop verifying) a guide. Their tours stay; only new writing needs the badge. */
    public static function setGuide(int $userId, bool $guide): void
    {
        Database::execute(
            'UPDATE user_profiles SET guide_since = ' . ($guide ? 'COALESCE(guide_since, UTC_TIMESTAMP())' : 'NULL') . ' WHERE user_id = :u',
            ['u' => $userId]
        );
    }

    // ------------------------------------------------------------------ writing a tour (guides)

    /** POST /tours {route_id, title, intro?, cover_media_id?}: one of the guide's own drawn routes. */
    public static function create(int $userId, array $input): array
    {
        if (!self::isGuide($userId)) {
            throw HttpException::forbidden(__('tours.guides_only'));
        }
        RateLimiter::enforce('tour-create:' . $userId, 30, 3600);
        $data = Validator::validate($input, [
            'route_id' => 'required|int',
            'title' => 'required|string|min:1|max:120',
            'intro' => 'nullable|string|max:' . self::MAX_INTRO,
            'cover_media_id' => 'nullable|int',
        ]);
        $route = Database::fetch('SELECT * FROM planned_routes WHERE id = :id AND user_id = :u', ['id' => $data['route_id'], 'u' => $userId]);
        if (!$route) {
            throw new ValidationException(['route_id' => __('validation.in')]);
        }
        if (Database::fetchValue('SELECT 1 FROM tours WHERE route_id = :r', ['r' => $route['id']])) {
            throw new ValidationException(['route_id' => __('tours.route_taken')]);
        }
        if ((int) Database::fetchValue('SELECT COUNT(*) FROM tours WHERE user_id = :u', ['u' => $userId]) >= self::MAX_TOURS) {
            throw new HttpException(422, 'TOO_MANY_TOURS', __('tours.too_many', ['max' => self::MAX_TOURS]));
        }
        $cover = self::cover($userId, $data['cover_media_id'] ?? null);
        $id = Database::insert(
            'INSERT INTO tours (user_id, route_id, title, intro, cover_media_id, city_id, created_at, updated_at)
             VALUES (:u, :r, :t, :i, :c, :city, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
            ['u' => $userId, 'r' => (int) $route['id'], 't' => trim($data['title']), 'i' => self::text($data['intro'] ?? null),
             'c' => $cover, 'city' => $route['city_id']]
        );
        return self::show($userId, $id);
    }

    /** PATCH /tours/{id} {title?, intro?, cover_media_id?, published?} */
    public static function update(int $userId, int $tourId, array $input): array
    {
        $tour = self::owned($userId, $tourId);
        $data = Validator::validate($input, [
            'title' => 'nullable|string|min:1|max:120',
            'intro' => 'nullable|string|max:' . self::MAX_INTRO,
            'cover_media_id' => 'nullable|int',
            'published' => 'nullable|bool',
        ]);
        $sets = [];
        $params = ['id' => $tourId];
        if (array_key_exists('title', $input)) {
            if (trim((string) ($data['title'] ?? '')) === '') {
                throw new ValidationException(['title' => __('validation.required')]);
            }
            $sets[] = 'title = :t';
            $params['t'] = trim($data['title']);
        }
        if (array_key_exists('intro', $input)) {
            $sets[] = 'intro = :i';
            $params['i'] = self::text($data['intro'] ?? null);
        }
        if (array_key_exists('cover_media_id', $input)) {
            $sets[] = 'cover_media_id = :c';
            $params['c'] = self::cover($userId, $data['cover_media_id'] ?? null);
        }
        if (array_key_exists('published', $input) && $data['published'] !== null) {
            if ($data['published'] && $tour['status'] !== 'published') {
                $stops = (int) Database::fetchValue('SELECT COUNT(*) FROM tour_stops WHERE tour_id = :t', ['t' => $tourId]);
                if ($stops < self::MIN_STOPS) {
                    throw new ValidationException(['published' => __('tours.too_few_stops', ['min' => self::MIN_STOPS])]);
                }
                // Walkers need the line: the route becomes shared with the tour.
                Database::execute('UPDATE planned_routes SET shared_at = COALESCE(shared_at, UTC_TIMESTAMP()) WHERE id = :r', ['r' => (int) $tour['route_id']]);
                $sets[] = "status = 'published', published_at = COALESCE(published_at, UTC_TIMESTAMP())";
            } elseif (!$data['published']) {
                $sets[] = "status = 'draft'";
            }
        }
        if ($sets) {
            Database::execute('UPDATE tours SET ' . implode(', ', $sets) . ', updated_at = UTC_TIMESTAMP() WHERE id = :id', $params);
        }
        if (!empty($data['published'])) {
            AchievementService::check($userId);
        }
        return self::show($userId, $tourId);
    }

    /** DELETE /tours/{id}: the tour and its stops; the drawn route stays. */
    public static function delete(int $userId, int $tourId): void
    {
        self::owned($userId, $tourId);
        Database::execute('DELETE FROM tours WHERE id = :id', ['id' => $tourId]);
    }

    /** POST /tours/{id}/stops */
    public static function addStop(int $userId, int $tourId, array $input): array
    {
        $tour = self::owned($userId, $tourId);
        RateLimiter::enforce('tour-stop:' . $userId, 300, 3600);
        $count = (int) Database::fetchValue('SELECT COUNT(*) FROM tour_stops WHERE tour_id = :t', ['t' => $tourId]);
        if ($count >= self::MAX_STOPS) {
            throw new HttpException(422, 'TOO_MANY_STOPS', __('tours.too_many_stops', ['max' => self::MAX_STOPS]));
        }
        $stop = self::stopInput($userId, $tour, $input, true);
        Database::insert(
            'INSERT INTO tour_stops (tour_id, position, latitude, longitude, title, story, media_id, quiz_question, quiz_options_json, quiz_answer, created_at, updated_at)
             VALUES (:t, :p, :lat, :lng, :ti, :s, :m, :q, :o, :a, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
            ['t' => $tourId, 'p' => $count + 1] + $stop
        );
        self::touch($tourId);
        return self::show($userId, $tourId);
    }

    /** PATCH /tours/{id}/stops/{stopId}: any of the fields; quiz null removes the question. */
    public static function updateStop(int $userId, int $tourId, int $stopId, array $input): array
    {
        $tour = self::owned($userId, $tourId);
        $row = self::stopOf($tourId, $stopId);
        $merged = [
            'lat' => $input['lat'] ?? (float) $row['latitude'],
            'lng' => $input['lng'] ?? (float) $row['longitude'],
            'title' => $input['title'] ?? $row['title'],
            'story' => $input['story'] ?? $row['story'],
            'media_id' => array_key_exists('media_id', $input) ? $input['media_id'] : ($row['media_id'] !== null ? (int) $row['media_id'] : null),
            'quiz' => array_key_exists('quiz', $input) ? $input['quiz'] : self::quizOf($row),
        ];
        $stop = self::stopInput($userId, $tour, $merged, $row['media_id'] === null || (int) $row['media_id'] !== (int) ($merged['media_id'] ?? 0));
        Database::execute(
            'UPDATE tour_stops SET latitude = :lat, longitude = :lng, title = :ti, story = :s, media_id = :m, quiz_question = :q,
                quiz_options_json = :o, quiz_answer = :a, updated_at = UTC_TIMESTAMP() WHERE id = :id',
            ['id' => $stopId] + $stop
        );
        // A changed question starts again for everyone.
        if (array_key_exists('quiz', $input)) {
            Database::execute('UPDATE tour_stop_unlocks SET quiz_choice = NULL, quiz_correct = NULL, answered_at = NULL WHERE stop_id = :s', ['s' => $stopId]);
        }
        self::touch($tourId);
        return self::show($userId, $tourId);
    }

    /** DELETE /tours/{id}/stops/{stopId}: the others close the gap. A published tour keeps at least MIN_STOPS. */
    public static function deleteStop(int $userId, int $tourId, int $stopId): array
    {
        $tour = self::owned($userId, $tourId);
        self::stopOf($tourId, $stopId);
        $count = (int) Database::fetchValue('SELECT COUNT(*) FROM tour_stops WHERE tour_id = :t', ['t' => $tourId]);
        if ($tour['status'] === 'published' && $count <= self::MIN_STOPS) {
            throw new HttpException(422, 'TOO_FEW_STOPS', __('tours.too_few_stops', ['min' => self::MIN_STOPS]));
        }
        Database::execute('DELETE FROM tour_stops WHERE id = :id', ['id' => $stopId]);
        self::renumber($tourId, array_map('intval', array_column(
            Database::fetchAll('SELECT id FROM tour_stops WHERE tour_id = :t ORDER BY position, id', ['t' => $tourId]), 'id'
        )));
        self::touch($tourId);
        return self::show($userId, $tourId);
    }

    /** PUT /tours/{id}/stops/order {ids}: every stop of the tour, once, in the new order. */
    public static function reorder(int $userId, int $tourId, array $input): array
    {
        self::owned($userId, $tourId);
        $ids = $input['ids'] ?? null;
        $have = array_map('intval', array_column(Database::fetchAll('SELECT id FROM tour_stops WHERE tour_id = :t', ['t' => $tourId]), 'id'));
        if (!is_array($ids) || !array_is_list($ids) || count($ids) !== count($have)
            || count(array_unique(array_map('intval', $ids))) !== count($ids) || array_diff(array_map('intval', $ids), $have)) {
            throw new ValidationException(['ids' => __('validation.in')]);
        }
        self::renumber($tourId, array_map('intval', $ids));
        self::touch($tourId);
        return self::show($userId, $tourId);
    }

    // ------------------------------------------------------------------ reading

    /**
     * GET /tours?city={id}: published tours of a city (the viewer's own by default, all when they have
     * none), most walked first.
     */
    public static function list(int $viewerId, array $input): array
    {
        // ?user=ID: one guide's published tours, for their profile (every city).
        $authorId = isset($input['user']) && ctype_digit((string) $input['user']) ? (int) $input['user'] : null;
        $cityId = isset($input['city']) && ctype_digit((string) $input['city']) ? (int) $input['city'] : null;
        if ($authorId === null && $cityId === null && !isset($input['city'])) {
            $own = Database::fetchValue('SELECT city_id FROM user_profiles WHERE user_id = :u', ['u' => $viewerId]);
            $cityId = $own !== null ? (int) $own : null;
        }
        $where = $authorId !== null ? ' AND t.user_id = :author' : ($cityId !== null ? ' AND t.city_id = :city' : '');
        $rows = Database::fetchAll(
            "SELECT t.* FROM tours t JOIN users u ON u.id = t.user_id AND u.status = 'active'
             WHERE t.status = 'published' AND t.moderation_status = 'visible'{$where}" .
            ($viewerId > 0 ? GraphService::notBlockedSql('t.user_id', $viewerId) : '') .
            ' ORDER BY (SELECT COUNT(*) FROM tour_progress p WHERE p.tour_id = t.id AND p.completed_at IS NOT NULL) DESC, t.published_at DESC LIMIT 50',
            ($authorId !== null ? ['author' => $authorId] : ($cityId !== null ? ['city' => $cityId] : [])) + ($viewerId > 0 ? GraphService::notBlockedParams($viewerId) : [])
        );
        return array_map(static fn (array $t): array => self::toApi($t, $viewerId, false), $rows);
    }

    /** GET /tours/mine: the guide's own tours, drafts included. */
    public static function mine(int $userId): array
    {
        return array_map(
            static fn (array $t): array => self::toApi($t, $userId, false),
            Database::fetchAll('SELECT * FROM tours WHERE user_id = :u ORDER BY updated_at DESC', ['u' => $userId])
        );
    }

    /** GET /tours/{id}: the tour, its stops (locked ones without their story) and the route's leaderboard. */
    public static function show(int $viewerId, int $tourId): array
    {
        return self::toApi(self::visible($viewerId, $tourId), $viewerId, true);
    }

    /** The published tour on a drawn route, for its link; null when there is none the viewer may see. */
    public static function forRoute(int $viewerId, int $routeId): ?array
    {
        $id = Database::fetchValue("SELECT id FROM tours WHERE route_id = :r AND status = 'published'", ['r' => $routeId]);
        if ($id === null) {
            return null;
        }
        try {
            return self::toApi(self::visible($viewerId, (int) $id), $viewerId, false);
        } catch (HttpException) {
            return null;
        }
    }

    /** For the Play install referrer "tour:{id}". */
    public static function forLinkId(int $viewerId, int $tourId): ?array
    {
        try {
            return self::toApi(self::visible($viewerId, $tourId), $viewerId, false);
        } catch (HttpException) {
            return null;
        }
    }

    /** The web page of a shared route: its published tour, without anything that opens on the spot. */
    public static function publicForRoute(int $routeId): ?array
    {
        $row = Database::fetch(
            "SELECT t.* FROM tours t JOIN users u ON u.id = t.user_id AND u.status = 'active'
             WHERE t.route_id = :r AND t.status = 'published' AND t.moderation_status = 'visible'",
            ['r' => $routeId]
        );
        if (!$row) {
            return null;
        }
        $tour = self::toApi($row, 0, false);
        $tour['stops'] = array_map(static fn (array $s): array => ['position' => (int) $s['position'], 'title' => $s['title']],
            Database::fetchAll('SELECT position, title FROM tour_stops WHERE tour_id = :t ORDER BY position', ['t' => (int) $row['id']]));
        return $tour;
    }

    // ------------------------------------------------------------------ walking a tour

    /**
     * POST /tours/{id}/stops/{stopId}/unlock {lat, lng, session_id}: during a walk the person is
     * recording, within reach of the stop. Returns the stop with its story; the last one completes the tour.
     */
    public static function unlock(int $userId, int $tourId, int $stopId, array $input): array
    {
        $tour = self::visible($userId, $tourId);
        $stop = self::stopOf($tourId, $stopId);
        if ((int) $tour['user_id'] === $userId) {
            return ['stop' => self::stopApi($stop, $userId, true, null), 'completed' => false, 'points' => 0];
        }
        if ($tour['status'] !== 'published') {
            throw HttpException::notFound();
        }
        RateLimiter::enforce('tour-unlock:' . $userId, 240, 3600);
        [$lat, $lng] = self::coordinates($input);
        $sessionId = (int) ($input['session_id'] ?? 0);
        $session = $sessionId > 0 ? Database::fetch('SELECT id, status FROM walking_sessions WHERE id = :id AND user_id = :u', ['id' => $sessionId, 'u' => $userId]) : null;
        if (!$session || !in_array($session['status'], ['recording', 'paused'], true)) {
            throw new HttpException(422, 'NOT_WALKING', __('tours.start_walk'));
        }
        if (Geo::distance($lat, $lng, (float) $stop['latitude'], (float) $stop['longitude']) > self::UNLOCK_RADIUS_M) {
            throw new HttpException(422, 'TOO_FAR', __('tours.too_far'));
        }
        $completed = false;
        $points = 0;
        Database::transaction(static function () use ($userId, $tourId, $stopId, $sessionId, &$completed): void {
            Database::execute(
                'INSERT IGNORE INTO tour_progress (tour_id, user_id, started_at) VALUES (:t, :u, UTC_TIMESTAMP())',
                ['t' => $tourId, 'u' => $userId]
            );
            Database::execute(
                'INSERT IGNORE INTO tour_stop_unlocks (stop_id, user_id, session_id, unlocked_at) VALUES (:s, :u, :w, UTC_TIMESTAMP())',
                ['s' => $stopId, 'u' => $userId, 'w' => $sessionId]
            );
            $left = (int) Database::fetchValue(
                'SELECT COUNT(*) FROM tour_stops s LEFT JOIN tour_stop_unlocks k ON k.stop_id = s.id AND k.user_id = :u
                 WHERE s.tour_id = :t AND k.stop_id IS NULL',
                ['u' => $userId, 't' => $tourId]
            );
            if ($left === 0) {
                $completed = Database::execute(
                    'UPDATE tour_progress SET completed_at = UTC_TIMESTAMP() WHERE tour_id = :t AND user_id = :u AND completed_at IS NULL',
                    ['t' => $tourId, 'u' => $userId]
                ) > 0;
            }
        });
        if ($completed) {
            $points = (int) PointsService::award($userId, 'tour_completed', 'tour', $tourId, (string) $tourId);
            NotificationService::notify((int) $tour['user_id'], 'tour_completed', $userId, ['tour_id' => $tourId, 'title' => (string) $tour['title']]);
            AchievementService::check($userId);
        }
        return ['stop' => self::stopApi(self::stopOf($tourId, $stopId), $userId, false, self::unlockOf($stopId, $userId)), 'completed' => $completed, 'points' => $points];
    }

    /** POST /tours/{id}/stops/{stopId}/answer {choice}: once, after reaching the stop. A right answer earns points. */
    public static function answer(int $userId, int $tourId, int $stopId, array $input): array
    {
        self::visible($userId, $tourId);
        $stop = self::stopOf($tourId, $stopId);
        $quiz = self::quizOf($stop);
        if ($quiz === null) {
            throw HttpException::notFound();
        }
        $data = Validator::validate($input, ['choice' => 'required|int']);
        if ($data['choice'] < 0 || $data['choice'] >= count($quiz['options'])) {
            throw new ValidationException(['choice' => __('validation.in')]);
        }
        $unlock = self::unlockOf($stopId, $userId);
        if (!$unlock) {
            throw new HttpException(422, 'LOCKED', __('tours.locked'));
        }
        if ($unlock['answered_at'] !== null) {
            throw new HttpException(409, 'ANSWERED', __('tours.answered'));
        }
        $correct = $data['choice'] === $quiz['answer'];
        Database::execute(
            'UPDATE tour_stop_unlocks SET quiz_choice = :c, quiz_correct = :ok, answered_at = UTC_TIMESTAMP() WHERE stop_id = :s AND user_id = :u AND answered_at IS NULL',
            ['c' => $data['choice'], 'ok' => $correct ? 1 : 0, 's' => $stopId, 'u' => $userId]
        );
        $points = $correct ? (int) PointsService::award($userId, 'tour_quiz', 'tour_stop', $stopId, (string) $stopId) : 0;
        if ($correct) {
            AchievementService::check($userId);
        }
        return ['correct' => $correct, 'answer' => $quiz['answer'], 'points' => $points];
    }

    /** PUT /tours/{id}/rating {stars}: after completing the tour; can be changed. */
    public static function rate(int $userId, int $tourId, array $input): array
    {
        self::visible($userId, $tourId);
        $data = Validator::validate($input, ['stars' => 'required|int']);
        if ($data['stars'] < 1 || $data['stars'] > 5) {
            throw new ValidationException(['stars' => __('validation.in')]);
        }
        $n = Database::execute(
            'UPDATE tour_progress SET rating = :r, rated_at = UTC_TIMESTAMP() WHERE tour_id = :t AND user_id = :u AND completed_at IS NOT NULL',
            ['r' => $data['stars'], 't' => $tourId, 'u' => $userId]
        );
        if ($n === 0 && !Database::fetchValue('SELECT 1 FROM tour_progress WHERE tour_id = :t AND user_id = :u AND completed_at IS NOT NULL', ['t' => $tourId, 'u' => $userId])) {
            throw new HttpException(422, 'NOT_COMPLETED', __('tours.rate_after'));
        }
        return self::rating($tourId);
    }

    // ------------------------------------------------------------------ achievements, export, deletion

    /** @return array{tours_completed:int, tours_published:int} */
    public static function counts(int $userId): array
    {
        return [
            'tours_completed' => (int) Database::fetchValue('SELECT COUNT(*) FROM tour_progress WHERE user_id = :u AND completed_at IS NOT NULL', ['u' => $userId]),
            'tours_published' => (int) Database::fetchValue("SELECT COUNT(*) FROM tours WHERE user_id = :u AND status = 'published' AND moderation_status = 'visible'", ['u' => $userId]),
        ];
    }

    public static function export(int $userId): array
    {
        return [
            'written' => array_map(static fn (array $t): array => [
                'title' => $t['title'], 'intro' => $t['intro'], 'status' => $t['status'], 'route_id' => (int) $t['route_id'],
                'published_at' => iso8601($t['published_at']), 'created_at' => iso8601($t['created_at']),
                'stops' => array_map(static fn (array $s): array => [
                    'position' => (int) $s['position'], 'lat' => (float) $s['latitude'], 'lng' => (float) $s['longitude'],
                    'title' => $s['title'], 'story' => $s['story'], 'quiz' => self::quizOf($s),
                ], Database::fetchAll('SELECT * FROM tour_stops WHERE tour_id = :t ORDER BY position', ['t' => (int) $t['id']])),
            ], Database::fetchAll('SELECT * FROM tours WHERE user_id = :u ORDER BY id', ['u' => $userId])),
            'walked' => array_map(static fn (array $p): array => [
                'tour' => $p['title'], 'started_at' => iso8601($p['started_at']), 'completed_at' => iso8601($p['completed_at']),
                'rating' => $p['rating'] !== null ? (int) $p['rating'] : null,
                'stops_reached' => (int) $p['reached'], 'right_answers' => (int) $p['right'],
            ], Database::fetchAll(
                'SELECT p.*, t.title,
                    (SELECT COUNT(*) FROM tour_stop_unlocks k JOIN tour_stops s ON s.id = k.stop_id WHERE s.tour_id = p.tour_id AND k.user_id = p.user_id) AS reached,
                    (SELECT COUNT(*) FROM tour_stop_unlocks k JOIN tour_stops s ON s.id = k.stop_id WHERE s.tour_id = p.tour_id AND k.user_id = p.user_id AND k.quiz_correct = 1) AS `right`
                 FROM tour_progress p JOIN tours t ON t.id = p.tour_id WHERE p.user_id = :u ORDER BY p.id',
                ['u' => $userId]
            )),
        ];
    }

    public static function purgeUser(int $userId): void
    {
        Database::execute('DELETE FROM tour_stop_unlocks WHERE user_id = :u', ['u' => $userId]);
        Database::execute('DELETE FROM tour_progress WHERE user_id = :u', ['u' => $userId]);
        Database::execute('DELETE FROM tours WHERE user_id = :u', ['u' => $userId]);
    }

    // ------------------------------------------------------------------ internals

    private static function owned(int $userId, int $tourId): array
    {
        $row = Database::fetch('SELECT * FROM tours WHERE id = :id', ['id' => $tourId]);
        if (!$row || (int) $row['user_id'] !== $userId) {
            throw HttpException::notFound();
        }
        return $row;
    }

    /** The guide sees their own (drafts, removed ones); others a published, visible tour of an active guide, never across a block. */
    private static function visible(int $viewerId, int $tourId): array
    {
        $row = Database::fetch('SELECT * FROM tours WHERE id = :id', ['id' => $tourId]);
        if (!$row) {
            throw HttpException::notFound();
        }
        $ownerId = (int) $row['user_id'];
        if ($ownerId === $viewerId) {
            return $row;
        }
        if ($row['status'] !== 'published' || $row['moderation_status'] !== 'visible'
            || Database::fetchValue('SELECT status FROM users WHERE id = :u', ['u' => $ownerId]) !== 'active'
            || ($viewerId > 0 && GraphService::blockedEither($viewerId, $ownerId))) {
            throw HttpException::notFound();
        }
        return $row;
    }

    private static function stopOf(int $tourId, int $stopId): array
    {
        $row = Database::fetch('SELECT * FROM tour_stops WHERE id = :id AND tour_id = :t', ['id' => $stopId, 't' => $tourId]);
        if (!$row) {
            throw HttpException::notFound();
        }
        return $row;
    }

    private static function unlockOf(int $stopId, int $userId): ?array
    {
        return Database::fetch('SELECT * FROM tour_stop_unlocks WHERE stop_id = :s AND user_id = :u', ['s' => $stopId, 'u' => $userId]);
    }

    /** @return array{question:string, options:list<string>, answer:int}|null */
    private static function quizOf(array $stop): ?array
    {
        if ($stop['quiz_question'] === null) {
            return null;
        }
        return ['question' => $stop['quiz_question'], 'options' => json_decode((string) $stop['quiz_options_json'], true) ?: [], 'answer' => (int) $stop['quiz_answer']];
    }

    /** The stored columns of a stop, checked: near the route, a title and a story, the guide's own photo, a question with 2–4 options. */
    private static function stopInput(int $userId, array $tour, array $input, bool $checkMedia): array
    {
        [$lat, $lng] = self::coordinates($input);
        $data = Validator::validate($input, [
            'title' => 'required|string|min:1|max:120',
            'story' => 'required|string|min:1|max:' . self::MAX_STORY,
            'media_id' => 'nullable|int',
        ]);
        $line = Geo::decode((string) Database::fetchValue('SELECT polyline FROM planned_routes WHERE id = :r', ['r' => (int) $tour['route_id']]));
        if (count($line) < 2 || Geo::snap($lat, $lng, [$line], self::NEAR_ROUTE_M) === null) {
            throw new ValidationException(['lat' => __('tours.stop_off_route', ['m' => (int) self::NEAR_ROUTE_M])]);
        }
        $media = $data['media_id'] ?? null;
        if ($media !== null && $checkMedia) {
            MediaService::requireOwned($userId, (int) $media, 'media_id');
        }
        $quiz = $input['quiz'] ?? null;
        $q = $o = $a = null;
        if ($quiz !== null) {
            $question = is_array($quiz) && is_string($quiz['question'] ?? null) ? trim($quiz['question']) : '';
            $options = is_array($quiz) && is_array($quiz['options'] ?? null) && array_is_list($quiz['options']) ? $quiz['options'] : [];
            $options = array_map(static fn ($x): string => is_string($x) ? trim($x) : '', $options);
            $answer = is_array($quiz) && is_int($quiz['answer'] ?? null) ? $quiz['answer'] : -1;
            if ($question === '' || mb_strlen($question) > 200 || count($options) < 2 || count($options) > 4
                || in_array('', $options, true) || max(array_map('mb_strlen', $options)) > 80
                || count(array_unique($options)) !== count($options) || $answer < 0 || $answer >= count($options)) {
                throw new ValidationException(['quiz' => __('tours.quiz_invalid')]);
            }
            [$q, $o, $a] = [$question, json_encode($options, JSON_UNESCAPED_UNICODE), $answer];
        }
        return [
            'lat' => round($lat, 6), 'lng' => round($lng, 6), 'ti' => trim($data['title']), 's' => trim($data['story']),
            'm' => $media !== null ? (int) $media : null, 'q' => $q, 'o' => $o, 'a' => $a,
        ];
    }

    /** @return array{0:float,1:float} */
    private static function coordinates(array $input): array
    {
        $lat = $input['lat'] ?? null;
        $lng = $input['lng'] ?? null;
        if (!is_numeric($lat) || !is_numeric($lng) || abs((float) $lat) > 90 || abs((float) $lng) > 180) {
            throw new ValidationException(['lat' => __('validation.format')]);
        }
        return [(float) $lat, (float) $lng];
    }

    private static function cover(int $userId, mixed $mediaId): ?int
    {
        if ($mediaId === null) {
            return null;
        }
        MediaService::requireOwned($userId, (int) $mediaId, 'cover_media_id');
        return (int) $mediaId;
    }

    private static function text(?string $s): ?string
    {
        $s = $s !== null ? trim($s) : null;
        return $s === '' ? null : $s;
    }

    private static function renumber(int $tourId, array $ids): void
    {
        foreach ($ids as $i => $id) {
            Database::execute('UPDATE tour_stops SET position = :p WHERE id = :id AND tour_id = :t', ['p' => $i + 1, 'id' => $id, 't' => $tourId]);
        }
    }

    private static function touch(int $tourId): void
    {
        Database::execute('UPDATE tours SET updated_at = UTC_TIMESTAMP() WHERE id = :id', ['id' => $tourId]);
    }

    /** @return array{average:?float, count:int} */
    private static function rating(int $tourId): array
    {
        $r = Database::fetch('SELECT AVG(rating) AS a, COUNT(rating) AS n FROM tour_progress WHERE tour_id = :t AND rating IS NOT NULL', ['t' => $tourId]);
        return ['average' => $r && $r['a'] !== null ? round((float) $r['a'], 1) : null, 'count' => (int) ($r['n'] ?? 0)];
    }

    private static function photo(?int $mediaId): ?array
    {
        if ($mediaId === null) {
            return null;
        }
        $m = MediaService::find($mediaId);
        return $m && $m['status'] === 'ready' ? MediaService::toApi($m) : null;
    }

    /** A stop as the viewer may see it: the guide always all of it; a walker the story only once reached. */
    private static function stopApi(array $s, int $viewerId, bool $isGuide, ?array $unlock): array
    {
        $open = $isGuide || $unlock !== null;
        $out = [
            'id' => (int) $s['id'],
            'position' => (int) $s['position'],
            'lat' => (float) $s['latitude'],
            'lng' => (float) $s['longitude'],
            'title' => $s['title'],
            'unlocked' => $open,
            'unlocked_at' => $unlock ? iso8601($unlock['unlocked_at']) : null,
            'has_quiz' => $s['quiz_question'] !== null,
        ];
        if ($open) {
            $quiz = self::quizOf($s);
            $answered = $unlock && $unlock['answered_at'] !== null;
            $out['story'] = $s['story'];
            $out['photo'] = self::photo($s['media_id'] !== null ? (int) $s['media_id'] : null);
            $out['quiz'] = $quiz === null ? null : [
                'question' => $quiz['question'],
                'options' => $quiz['options'],
                'choice' => $answered ? (int) $unlock['quiz_choice'] : null,
                // The right answer once answered (or to the guide).
                'answer' => $isGuide || $answered ? $quiz['answer'] : null,
            ];
        }
        return $out;
    }

    private static function toApi(array $t, int $viewerId, bool $full): array
    {
        $tourId = (int) $t['id'];
        $mine = (int) $t['user_id'] === $viewerId;
        $route = Database::fetch('SELECT * FROM planned_routes WHERE id = :r', ['r' => (int) $t['route_id']]);
        $author = UserCards::one((int) $t['user_id']) ?? UserCards::unknown((int) $t['user_id']);
        $stops = Database::fetchAll('SELECT * FROM tour_stops WHERE tour_id = :t ORDER BY position, id', ['t' => $tourId]);
        $progress = $viewerId > 0 ? Database::fetch('SELECT * FROM tour_progress WHERE tour_id = :t AND user_id = :u', ['t' => $tourId, 'u' => $viewerId]) : null;
        $unlocks = [];
        if ($viewerId > 0 && $stops) {
            [$in, $params] = Database::in(array_map(static fn ($s): int => (int) $s['id'], $stops), 'ts');
            foreach (Database::fetchAll("SELECT * FROM tour_stop_unlocks WHERE user_id = :u AND stop_id IN ({$in})", ['u' => $viewerId] + $params) as $k) {
                $unlocks[(int) $k['stop_id']] = $k;
            }
        }
        $published = $t['status'] === 'published' && $t['moderation_status'] === 'visible';
        $out = [
            'id' => $tourId,
            'title' => $t['title'],
            'intro' => $t['intro'],
            'cover' => self::photo($t['cover_media_id'] !== null ? (int) $t['cover_media_id'] : null),
            'author' => $author,
            'mine' => $mine,
            'status' => $t['status'],
            'removed' => $t['moderation_status'] === 'removed',
            'city' => $t['city_id'] !== null && ($c = CityService::find((int) $t['city_id'])) ? CityService::toApi($c) : null,
            'route' => $route ? [
                'id' => (int) $route['id'],
                'polyline' => $route['polyline'],
                'distance_meters' => (int) $route['distance_meters'],
                'estimated_seconds' => (int) $route['estimated_seconds'],
                'ascent_meters' => $route['ascent_meters'] !== null ? (int) $route['ascent_meters'] : null,
                'follows_streets' => (bool) $route['follows_streets'],
            ] : null,
            'stop_count' => count($stops),
            'first_stop' => $stops ? ['lat' => (float) $stops[0]['latitude'], 'lng' => (float) $stops[0]['longitude']] : null,
            'rating' => self::rating($tourId),
            'walkers' => (int) Database::fetchValue('SELECT COUNT(*) FROM tour_progress WHERE tour_id = :t AND completed_at IS NOT NULL', ['t' => $tourId]),
            'progress' => [
                'reached' => count($unlocks),
                'started_at' => $progress ? iso8601($progress['started_at']) : null,
                'completed_at' => $progress ? iso8601($progress['completed_at']) : null,
                'rating' => $progress && $progress['rating'] !== null ? (int) $progress['rating'] : null,
            ],
            'web_url' => $published && $route && $route['shared_at'] !== null ? absolute_url('/r/' . $route['slug']) : null,
            'published_at' => iso8601($t['published_at']),
            'updated_at' => iso8601($t['updated_at']),
        ];
        if ($full) {
            $out['stops'] = array_map(static fn (array $s): array => self::stopApi($s, $viewerId, $mine, $unlocks[(int) $s['id']] ?? null), $stops);
            $board = null;
            if ($route) {
                try {
                    $shown = PlannedRouteService::show($viewerId, (int) $route['id']);
                    $board = ['leaderboard' => $shown['leaderboard'], 'my_best' => $shown['my_best']];
                } catch (HttpException) {
                    $board = null;
                }
            }
            $out['leaderboard'] = $board['leaderboard'] ?? [];
            $out['my_best'] = $board['my_best'] ?? null;
        }
        return $out;
    }
}
