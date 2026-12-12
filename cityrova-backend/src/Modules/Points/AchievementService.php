<?php

declare(strict_types=1);

namespace Cityrova\Modules\Points;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\RateLimiter;
use Cityrova\Core\Validator;
use Cityrova\Modules\Challenge\ChallengeService;
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\Notification\NotificationService;
use Cityrova\Modules\Post\PostService;

/**
 * Achievements: a fixed list, each unlocked once and never taken back (deleting a walk later
 * does not lock one again). Walk-based ones count completed, validated walks; the rest count
 * events in the points ledger (capped ones included), cheers, companions and drawn routes.
 * Others see a person's achievements only when the person turned on show_achievements and may
 * see their profile; the person can share one as an Achievement post, pin up to three to the
 * front of the profile, and the app celebrates each new one once (seen_at).
 *
 * Achievements 2.0: tiers (bronze, silver, gold, platinum), groups for the screen, and secret
 * ones whose name and goal stay hidden from the owner until they are unlocked. Hours, days and
 * seasons are counted in the person's city time zone.
 */
final class AchievementService
{
    /**
     * code => [metric, goal, tier, group, secret]. Distance in metres. Order is the display order;
     * codes never change (they are stored, posted and pushed).
     */
    public const CATALOG = [
        'first_walk' => ['walks', 1, 'bronze', 'walking', false],
        'walks_10' => ['walks', 10, 'silver', 'walking', false],
        'walks_50' => ['walks', 50, 'gold', 'walking', false],
        'walks_100' => ['walks', 100, 'platinum', 'walking', false],
        'km_10' => ['distance', 10000, 'bronze', 'distance', false],
        'km_50' => ['distance', 50000, 'silver', 'distance', false],
        'km_100' => ['distance', 100000, 'gold', 'distance', false],
        'km_500' => ['distance', 500000, 'platinum', 'distance', false],
        'long_10' => ['longest', 10000, 'silver', 'distance', false],
        'half_marathon' => ['longest', 21097, 'gold', 'distance', false],
        'streak_3' => ['streak_days', 3, 'bronze', 'streaks', false],
        'streak_7' => ['streak_days', 7, 'silver', 'streaks', false],
        'streak_30' => ['streak_days', 30, 'gold', 'streaks', false],
        'first_co_walk' => ['co_walk', 1, 'bronze', 'company', false],
        'co_walks_10' => ['co_walk', 10, 'silver', 'company', false],
        'buddies_5' => ['buddies', 5, 'gold', 'company', false],
        'cheers_given_10' => ['cheers_given', 10, 'bronze', 'company', false],
        'cheers_got_25' => ['cheers_got', 25, 'silver', 'company', false],
        'first_group_walk' => ['group_walk', 1, 'bronze', 'groups', false],
        'group_walks_10' => ['group_walk', 10, 'silver', 'groups', false],
        'first_hosted' => ['group_walk_host', 1, 'bronze', 'groups', false],
        'hosted_5' => ['group_walk_host', 5, 'gold', 'groups', false],
        'first_challenge' => ['challenge_completed', 1, 'bronze', 'challenges', false],
        'challenges_5' => ['challenge_completed', 5, 'silver', 'challenges', false],
        'together_first' => ['walk_together', 1, 'bronze', 'company', false],
        'together_10' => ['walk_together', 10, 'silver', 'company', false],
        'squad_first_week' => ['squad_weeks', 1, 'bronze', 'squads', false],
        'squad_streak_4' => ['squad_streak', 4, 'silver', 'squads', false],
        'squad_streak_12' => ['squad_streak', 12, 'gold', 'squads', false],
        'bingo_first_line' => ['bingo_line', 1, 'bronze', 'bingo', false],
        'bingo_full' => ['bingo_card', 1, 'silver', 'bingo', false],
        'bingo_full_4' => ['bingo_card', 4, 'gold', 'bingo', false],
        'explore_5' => ['explored_pct', 5, 'bronze', 'fog', false],
        'explore_15' => ['explored_pct', 15, 'silver', 'fog', false],
        'explore_30' => ['explored_pct', 30, 'gold', 'fog', false],
        'turf_first' => ['turf_months', 1, 'silver', 'fog', false],
        'turf_5' => ['turf_months', 5, 'gold', 'fog', false],
        'cards_10' => ['place_cards', 10, 'bronze', 'cards', false],
        'cards_50' => ['place_cards', 50, 'silver', 'cards', false],
        'cards_rare_5' => ['place_cards_rare', 5, 'silver', 'cards', false],
        'cards_set' => ['place_sets', 1, 'gold', 'cards', false],
        'first_plan' => ['plans_drawn', 1, 'bronze', 'routes', false],
        'first_route_done' => ['routes_done', 1, 'bronze', 'routes', false],
        'routes_done_5' => ['routes_done', 5, 'silver', 'routes', false],
        'route_first' => ['route_first', 1, 'gold', 'routes', false],
        'cities_3' => ['cities', 3, 'silver', 'explorer', false],
        'four_seasons' => ['seasons', 4, 'gold', 'explorer', false],
        'city_ambassador' => ['ambassador', 1, 'gold', 'explorer', false],
        'first_tour' => ['tours_completed', 1, 'bronze', 'tours', false],
        'tours_5' => ['tours_completed', 5, 'gold', 'tours', false],
        'quiz_10' => ['tour_quiz', 10, 'silver', 'tours', false],
        'tour_guide' => ['tours_published', 1, 'gold', 'tours', false],
        'early_bird' => ['early_bird', 1, 'silver', 'secret', true],
        'night_owl' => ['night_owl', 1, 'silver', 'secret', true],
        'new_year' => ['new_year', 1, 'gold', 'secret', true],
    ];

    public const MAX_PINS = 3;
    /** A walk counts for the hour-of-day achievements from this distance. */
    public const TIMED_MIN_METERS = 1000;
    /** Top of a drawn route's leaderboard counts with at least this many walkers on it. */
    public const ROUTE_FIRST_MIN_WALKERS = 3;

    /** @param list<int> $userIds */
    public static function checkMany(array $userIds): void
    {
        foreach (array_unique($userIds) as $userId) {
            self::check((int) $userId);
        }
    }

    /**
     * Unlocks what the person has reached. Returns the codes unlocked now. The week's bingo card is brought
     * up to date first ($bingo), since whatever just happened may have filled a square and lines pay points.
     */
    public static function check(int $userId, bool $notify = true, bool $bingo = true): array
    {
        if (Database::fetchValue("SELECT 1 FROM users WHERE id = :u AND status = 'active'", ['u' => $userId]) === null) {
            return [];
        }
        if ($bingo) {
            \Cityrova\Modules\Bingo\BingoService::refresh($userId, $notify);
        }
        $have = self::unlocked($userId);
        $stats = null;
        $new = [];
        foreach (self::CATALOG as $code => [$metric, $goal]) {
            // Every one reached at once (a first walk at dawn, or older walks counted now) unlocks together.
            if (isset($have[$code])) {
                continue;
            }
            $stats ??= self::stats($userId);
            if (($stats[$metric] ?? 0) < $goal) {
                continue;
            }
            if (Database::execute(
                'INSERT IGNORE INTO user_achievements (user_id, code, unlocked_at) VALUES (:u, :c, UTC_TIMESTAMP())',
                ['u' => $userId, 'c' => $code]
            ) > 0) {
                $new[] = $code;
                if ($notify) {
                    NotificationService::notify($userId, 'achievement_unlocked', null, ['achievement' => $code]);
                }
                // A partner shop gives a gift for this one, in the person's city: its coupon (and its own notice).
                \Cityrova\Modules\Rewards\RewardService::achievementUnlocked($userId, $code);
            }
        }
        return $new;
    }

    /** GET /achievements: every achievement with the owner's progress. */
    public static function list(int $userId): array
    {
        // Walks recorded before achievements existed count too. The person is looking: no notice.
        self::check($userId, false);
        $have = self::unlocked($userId);
        $stats = self::stats($userId);
        $items = [];
        foreach (self::CATALOG as $code => [$metric, $goal, $tier, $group, $secret]) {
            $row = $have[$code] ?? null;
            $hidden = $secret && !$row;
            $items[] = [
                'code' => $code,
                'tier' => $tier,
                'group' => $group,
                'secret' => $secret,
                // A locked secret one says nothing about what it takes.
                'metric' => $hidden ? null : $metric,
                'goal' => $hidden ? null : $goal,
                // An unlocked one stays full even if walks were deleted since.
                'progress' => $hidden ? null : ($row ? $goal : min($goal, (int) ($stats[$metric] ?? 0))),
                'unlocked_at' => $row ? iso8601($row['unlocked_at']) : null,
                'new' => $row !== null && $row['seen_at'] === null,
                'pinned' => $row && $row['pinned_rank'] !== null ? (int) $row['pinned_rank'] : null,
                'post_id' => $row && $row['live_post_id'] !== null ? (int) $row['live_post_id'] : null,
            ];
        }
        return [
            'items' => $items,
            'gifts' => \Cityrova\Modules\Rewards\RewardService::achievementGifts($userId),
            'show_on_profile' => (bool) Database::fetchValue('SELECT show_achievements FROM user_privacy_settings WHERE user_id = :u', ['u' => $userId]),
        ];
    }

    /** What a profile shows: all to the owner; to others only when shown and the profile is visible to them. */
    public static function forProfile(int $viewerId, int $userId, bool $canSeeContent): ?array
    {
        if ($viewerId !== $userId) {
            $shown = (bool) Database::fetchValue('SELECT show_achievements FROM user_privacy_settings WHERE user_id = :u', ['u' => $userId]);
            if (!$shown || !$canSeeContent) {
                return null;
            }
        }
        return array_map(static fn (array $r): array => [
            'code' => $r['code'],
            'tier' => self::CATALOG[$r['code']][2],
            'unlocked_at' => iso8601($r['unlocked_at']),
            'pinned' => $r['pinned_rank'] !== null,
        ], self::ordered($userId));
    }

    /** Unlocked ones, the pinned first (in their order), then in catalogue order. */
    private static function ordered(int $userId): array
    {
        $order = array_flip(array_keys(self::CATALOG));
        $rows = array_values(array_filter(self::unlocked($userId), static fn (array $r): bool => isset($order[$r['code']])));
        usort($rows, static fn (array $a, array $b): int => [$a['pinned_rank'] === null ? 1 : 0, (int) $a['pinned_rank'], $order[$a['code']]]
            <=> [$b['pinned_rank'] === null ? 1 : 0, (int) $b['pinned_rank'], $order[$b['code']]]);
        return $rows;
    }

    /** PUT /achievements/pins {codes}: up to three unlocked ones, in the order given; [] unpins all. */
    public static function pin(int $userId, array $input): array
    {
        $codes = $input['codes'] ?? null;
        $have = self::unlocked($userId);
        if (!is_array($codes) || !array_is_list($codes) || count($codes) > self::MAX_PINS
            || count(array_unique(array_map('strval', $codes))) !== count($codes)) {
            throw new \Cityrova\Core\Http\ValidationException(['codes' => __('achievements.pins_invalid', ['n' => self::MAX_PINS])]);
        }
        foreach ($codes as $code) {
            if (!is_string($code) || !isset(self::CATALOG[$code], $have[$code])) {
                throw new \Cityrova\Core\Http\ValidationException(['codes' => __('achievements.pins_invalid', ['n' => self::MAX_PINS])]);
            }
        }
        Database::transaction(static function () use ($userId, $codes): void {
            Database::execute('UPDATE user_achievements SET pinned_rank = NULL WHERE user_id = :u', ['u' => $userId]);
            foreach ($codes as $i => $code) {
                Database::execute('UPDATE user_achievements SET pinned_rank = :r WHERE user_id = :u AND code = :c', ['r' => $i + 1, 'u' => $userId, 'c' => $code]);
            }
        });
        return ['pinned' => array_values($codes)];
    }

    /** GET /achievements/new: unlocked and not celebrated yet, in catalogue order. */
    public static function fresh(int $userId): array
    {
        $order = array_flip(array_keys(self::CATALOG));
        $rows = array_values(array_filter(self::unlocked($userId), static fn (array $r): bool => $r['seen_at'] === null && isset($order[$r['code']])));
        usort($rows, static fn (array $a, array $b): int => $order[$a['code']] <=> $order[$b['code']]);
        return array_map(static fn (array $r): array => [
            'code' => $r['code'],
            'tier' => self::CATALOG[$r['code']][2],
            'secret' => self::CATALOG[$r['code']][4],
            'unlocked_at' => iso8601($r['unlocked_at']),
        ], $rows);
    }

    /** POST /achievements/seen {codes?}: the app showed them (all new ones when no codes are given). */
    public static function markSeen(int $userId, array $input): array
    {
        $codes = $input['codes'] ?? null;
        if ($codes === null) {
            $n = Database::execute('UPDATE user_achievements SET seen_at = UTC_TIMESTAMP() WHERE user_id = :u AND seen_at IS NULL', ['u' => $userId]);
            return ['seen' => $n];
        }
        if (!is_array($codes) || count($codes) > count(self::CATALOG)) {
            throw new \Cityrova\Core\Http\ValidationException(['codes' => __('achievements.not_found')]);
        }
        $n = 0;
        foreach (array_unique(array_filter($codes, 'is_string')) as $code) {
            $n += Database::execute('UPDATE user_achievements SET seen_at = UTC_TIMESTAMP() WHERE user_id = :u AND code = :c AND seen_at IS NULL', ['u' => $userId, 'c' => $code]);
        }
        return ['seen' => $n];
    }

    /** POST /achievements/{code}/post: an Achievement post, once while it exists. */
    public static function share(int $userId, string $code, array $input): array
    {
        $row = self::unlocked($userId)[$code] ?? null;
        if (!isset(self::CATALOG[$code]) || $row === null) {
            throw HttpException::notFound(__('achievements.not_found'));
        }
        if ($row['live_post_id'] !== null) {
            throw new HttpException(409, 'ALREADY_SHARED', __('achievements.already_shared'));
        }
        $data = Validator::validate($input, [
            'text' => 'nullable|string|max:2000',
            'visibility' => 'in:' . implode(',', PostService::VISIBILITIES),
        ]);
        $text = isset($data['text']) ? trim((string) $data['text']) : '';
        $visibility = $data['visibility'] ?? (string) (Database::fetchValue(
            'SELECT default_post_visibility FROM user_privacy_settings WHERE user_id = :u',
            ['u' => $userId]
        ) ?? 'followers');
        RateLimiter::enforce('post-create:' . $userId, 30, 3600);
        $postId = Database::transaction(static function () use ($userId, $code, $text, $visibility): int {
            $postId = Database::insert(
                "INSERT INTO posts (user_id, post_type, text_content, achievement_code, visibility, created_at, updated_at)
                 VALUES (:u, 'achievement', :x, :c, :v, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
                ['u' => $userId, 'x' => $text !== '' ? $text : null, 'c' => $code, 'v' => $visibility]
            );
            Database::execute('UPDATE user_achievements SET post_id = :p WHERE user_id = :u AND code = :c', ['p' => $postId, 'u' => $userId, 'c' => $code]);
            return $postId;
        });
        return PostService::show($userId, $postId);
    }

    public static function export(int $userId): array
    {
        return array_map(static fn (array $r): array => [
            'code' => $r['code'],
            'unlocked_at' => iso8601($r['unlocked_at']),
            'pinned' => $r['pinned_rank'] !== null,
        ], array_values(self::unlocked($userId)));
    }

    /** @return array<string,array{code:string,unlocked_at:string,seen_at:?string,pinned_rank:?string,live_post_id:?string}> */
    private static function unlocked(int $userId): array
    {
        $out = [];
        foreach (Database::fetchAll(
            "SELECT a.code, a.unlocked_at, a.seen_at, a.pinned_rank,
                    CASE WHEN p.id IS NOT NULL AND p.deleted_at IS NULL AND p.moderation_status <> 'removed' THEN p.id END AS live_post_id
             FROM user_achievements a LEFT JOIN posts p ON p.id = a.post_id
             WHERE a.user_id = :u ORDER BY a.unlocked_at, a.code",
            ['u' => $userId]
        ) as $r) {
            $out[$r['code']] = $r;
        }
        return $out;
    }

    /**
     * Every metric of the catalogue: walk-based ones from validated walks (hours, days and seasons in
     * the person's city time zone), ledger counts, companions, cheers and drawn routes.
     */
    private static function stats(int $userId): array
    {
        $walks = Database::fetchAll(
            "SELECT started_at, distance_meters, active_duration_seconds, city_id FROM walking_sessions
             WHERE user_id = :u AND status = 'completed' AND validation_status = 'valid'",
            ['u' => $userId]
        );
        $zone = CityService::zoneOfUser($userId);
        $timed = self::timed($walks, $zone);
        $where = "s.status = 'completed' AND s.validation_status = 'valid'";
        return [
            'walks' => count($walks),
            'distance' => ChallengeService::measure('distance', $walks),
            'streak_days' => ChallengeService::measure('streak_days', $walks, $zone),
            'longest' => $walks ? max(array_map(static fn ($w) => (int) $w['distance_meters'], $walks)) : 0,
            'cities' => count(array_unique(array_filter(array_column($walks, 'city_id'), static fn ($c) => $c !== null))),
            // People walked with: tags I made that they confirmed, and tags of theirs I confirmed.
            'buddies' => (int) Database::fetchValue(
                "SELECT COUNT(DISTINCT other) FROM (
                    SELECT c.companion_user_id AS other FROM walk_session_companions c JOIN walking_sessions s ON s.id = c.session_id
                     WHERE s.user_id = :u1 AND c.status = 'accepted' AND {$where}
                    UNION
                    SELECT s.user_id FROM walk_session_companions c JOIN walking_sessions s ON s.id = c.session_id
                     WHERE c.companion_user_id = :u2 AND c.status = 'accepted' AND {$where}
                 ) x",
                ['u1' => $userId, 'u2' => $userId]
            ),
            'cheers_given' => (int) Database::fetchValue('SELECT COUNT(*) FROM walk_cheers WHERE sender_user_id = :u', ['u' => $userId]),
            'cheers_got' => (int) Database::fetchValue(
                'SELECT COUNT(*) FROM walk_cheers ch JOIN walking_sessions s ON s.id = ch.session_id WHERE s.user_id = :u',
                ['u' => $userId]
            ),
            'plans_drawn' => (int) Database::fetchValue('SELECT COUNT(*) FROM planned_routes WHERE user_id = :u', ['u' => $userId]),
            'routes_done' => (int) Database::fetchValue('SELECT COUNT(DISTINCT route_id) FROM planned_route_attempts WHERE user_id = :u', ['u' => $userId]),
            // Fastest on someone else's drawn route that at least three people have walked.
            'route_first' => (int) Database::fetchValue(
                "SELECT COUNT(*) FROM (
                    SELECT a.route_id, MIN(a.seconds) AS best FROM planned_route_attempts a
                    JOIN planned_routes r ON r.id = a.route_id AND r.user_id <> :u1
                    WHERE a.user_id = :u2 GROUP BY a.route_id
                 ) m
                 WHERE (SELECT COUNT(DISTINCT b.user_id) FROM planned_route_attempts b WHERE b.route_id = m.route_id) >= :min
                   AND NOT EXISTS (SELECT 1 FROM planned_route_attempts c WHERE c.route_id = m.route_id AND c.user_id <> :u3 AND c.seconds < m.best)",
                ['u1' => $userId, 'u2' => $userId, 'u3' => $userId, 'min' => self::ROUTE_FIRST_MIN_WALKERS]
            ),
            // Months finished in a city's top 3 of the public ranking.
            'ambassador' => \Cityrova\Modules\City\LeaderboardService::podiums($userId),
        ] + $timed + \Cityrova\Modules\Walk\TourService::counts($userId) + \Cityrova\Modules\Squad\SquadService::stats($userId)
            + \Cityrova\Modules\Explore\ExploreService::stats($userId)
            + \Cityrova\Modules\Explore\PlaceService::stats($userId)
            + PointsService::counts($userId);
    }

    /**
     * Hour, day and season counts in the city's time zone: early_bird (starts 05:00–06:59) and
     * night_owl (22:00–01:59) from 1 km, new_year (1 January), seasons (distinct seasons walked in).
     * @param list<array{started_at:string,distance_meters:int|string}> $walks
     */
    public static function timed(array $walks, \DateTimeZone $zone): array
    {
        $out = ['early_bird' => 0, 'night_owl' => 0, 'new_year' => 0];
        $seasons = [];
        foreach ($walks as $w) {
            $at = (new \DateTimeImmutable($w['started_at'] . ' UTC'))->setTimezone($zone);
            $hour = (int) $at->format('G');
            $month = (int) $at->format('n');
            $seasons[intdiv($month % 12, 3)] = true; // Dec–Feb, Mar–May, Jun–Aug, Sep–Nov
            if ($at->format('m-d') === '01-01') {
                $out['new_year']++;
            }
            if ((int) $w['distance_meters'] < self::TIMED_MIN_METERS) {
                continue;
            }
            if ($hour >= 5 && $hour < 7) {
                $out['early_bird']++;
            } elseif ($hour >= 22 || $hour < 2) {
                $out['night_owl']++;
            }
        }
        return $out + ['seasons' => count($seasons)];
    }
}
