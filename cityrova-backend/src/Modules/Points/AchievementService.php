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
 * events in the points ledger, capped ones included. Others see a person's achievements only
 * when the person turned on show_achievements and may see their profile; the person can also
 * share one as an Achievement post.
 */
final class AchievementService
{
    /** code => [metric, goal]. Distance in metres. Order is the display order. */
    public const CATALOG = [
        'first_walk' => ['walks', 1],
        'walks_10' => ['walks', 10],
        'walks_50' => ['walks', 50],
        'km_10' => ['distance', 10000],
        'km_50' => ['distance', 50000],
        'km_100' => ['distance', 100000],
        'streak_7' => ['streak_days', 7],
        'first_co_walk' => ['co_walk', 1],
        'first_group_walk' => ['group_walk', 1],
        'first_hosted' => ['group_walk_host', 1],
        'first_challenge' => ['challenge_completed', 1],
    ];

    /** @param list<int> $userIds */
    public static function checkMany(array $userIds): void
    {
        foreach (array_unique($userIds) as $userId) {
            self::check((int) $userId);
        }
    }

    /** Unlocks what the person has reached. Returns the codes unlocked now. */
    public static function check(int $userId, bool $notify = true): array
    {
        if (Database::fetchValue("SELECT 1 FROM users WHERE id = :u AND status = 'active'", ['u' => $userId]) === null) {
            return [];
        }
        $have = self::unlocked($userId);
        $stats = null;
        $new = [];
        foreach (self::CATALOG as $code => [$metric, $goal]) {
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
        foreach (self::CATALOG as $code => [$metric, $goal]) {
            $row = $have[$code] ?? null;
            $items[] = [
                'code' => $code,
                'metric' => $metric,
                'goal' => $goal,
                // An unlocked one stays full even if walks were deleted since.
                'progress' => $row ? $goal : min($goal, (int) ($stats[$metric] ?? 0)),
                'unlocked_at' => $row ? iso8601($row['unlocked_at']) : null,
                'post_id' => $row && $row['live_post_id'] !== null ? (int) $row['live_post_id'] : null,
            ];
        }
        return [
            'items' => $items,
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
        $order = array_flip(array_keys(self::CATALOG));
        $rows = array_values(array_filter(self::unlocked($userId), static fn (array $r): bool => isset($order[$r['code']])));
        usort($rows, static fn (array $a, array $b): int => $order[$a['code']] <=> $order[$b['code']]);
        return array_map(static fn (array $r): array => ['code' => $r['code'], 'unlocked_at' => iso8601($r['unlocked_at'])], $rows);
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
        ], array_values(self::unlocked($userId)));
    }

    /** @return array<string,array{code:string,unlocked_at:string,live_post_id:?string}> */
    private static function unlocked(int $userId): array
    {
        $out = [];
        foreach (Database::fetchAll(
            "SELECT a.code, a.unlocked_at,
                    CASE WHEN p.id IS NOT NULL AND p.deleted_at IS NULL AND p.moderation_status <> 'removed' THEN p.id END AS live_post_id
             FROM user_achievements a LEFT JOIN posts p ON p.id = a.post_id
             WHERE a.user_id = :u ORDER BY a.unlocked_at, a.code",
            ['u' => $userId]
        ) as $r) {
            $out[$r['code']] = $r;
        }
        return $out;
    }

    /** walks, distance, streak_days (days in the person's city) from validated walks; the rest from the ledger. */
    private static function stats(int $userId): array
    {
        $walks = Database::fetchAll(
            "SELECT started_at, distance_meters, active_duration_seconds FROM walking_sessions
             WHERE user_id = :u AND status = 'completed' AND validation_status = 'valid'",
            ['u' => $userId]
        );
        return [
            'walks' => count($walks),
            'distance' => ChallengeService::measure('distance', $walks),
            'streak_days' => ChallengeService::measure('streak_days', $walks, CityService::zoneOfUser($userId)),
        ] + PointsService::counts($userId);
    }
}
