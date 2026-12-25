<?php

declare(strict_types=1);

namespace Cityrova\Modules\Post;

use Cityrova\Core\Database;
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\Club\ClubService;
use Cityrova\Modules\Event\EventService;
use Cityrova\Modules\Social\GraphService;

/**
 * "From your city": what people of the viewer's own city share with it, and on the first page the next open group
 * walks and the new clubs there. So Home has life in it before someone follows anybody.
 */
final class CityFeed
{
    private const WALKS = 3;
    private const CLUBS = 2;
    private const NEW_CLUB_DAYS = 30;

    /** @return array{0:list<array>, 1:array} posts, and meta: next_cursor, city, extras (first page only) */
    public static function page(int $userId, mixed $cursor, mixed $limit): array
    {
        $cityId = Database::fetchValue('SELECT city_id FROM user_profiles WHERE user_id = :u', ['u' => $userId]);
        $city = $cityId !== null ? CityService::find((int) $cityId) : null;
        if (!$city) {
            return [[], ['next_cursor' => null, 'city' => null]];
        }
        [$posts, $next] = PostService::cityFeed($userId, (int) $cityId, $cursor, $limit);
        $first = $cursor === null || $cursor === '';
        return [$posts, ['next_cursor' => $next, 'city' => CityService::toApi($city)]
            + ($first ? ['extras' => ['walks' => self::walks($userId, (int) $cityId), 'clubs' => self::clubs($userId, (int) $cityId)]] : [])];
    }

    /** The next public group walks the viewer has nothing to do with yet. */
    private static function walks(int $userId, int $cityId): array
    {
        [$walks] = EventService::list($userId, ['scope' => 'upcoming', 'city_id' => (string) $cityId, 'limit' => '12']);
        $muted = self::muted($userId);
        $open = array_filter($walks, static fn (array $w): bool => $w['visibility'] === 'public' && $w['my_participation'] === null
            && !$w['is_full'] && $w['phase'] === 'upcoming' && !isset($muted[(int) ($w['organizer']['id'] ?? 0)]));
        return array_slice(array_values($open), 0, self::WALKS);
    }

    /** Public clubs opened there lately, that the viewer is not in. */
    private static function clubs(int $userId, int $cityId): array
    {
        return array_map(static fn (array $c): array => ClubService::toApi($c, $userId), Database::fetchAll(
            "SELECT c.* FROM walking_clubs c
             WHERE c.status = 'active' AND c.visibility = 'public' AND c.city_id = :c AND c.created_at > UTC_TIMESTAMP() - INTERVAL " . self::NEW_CLUB_DAYS . " DAY
               AND NOT EXISTS (SELECT 1 FROM walking_club_members m WHERE m.club_id = c.id AND m.user_id = :u1)
               AND NOT EXISTS (SELECT 1 FROM user_mutes mu WHERE mu.muter_user_id = :u2 AND mu.muted_user_id = c.creator_user_id)"
            . GraphService::notBlockedSql('c.creator_user_id', $userId) . ' ORDER BY c.id DESC LIMIT ' . self::CLUBS,
            ['c' => $cityId, 'u1' => $userId, 'u2' => $userId] + GraphService::notBlockedParams($userId)
        ));
    }

    /** @return array<int,true> */
    private static function muted(int $userId): array
    {
        $ids = array_column(Database::fetchAll('SELECT muted_user_id FROM user_mutes WHERE muter_user_id = :u', ['u' => $userId]), 'muted_user_id');
        return array_fill_keys(array_map('intval', $ids), true);
    }
}
