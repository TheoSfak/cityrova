<?php

declare(strict_types=1);

namespace Cityrova\Modules\Post;

/**
 * The one rule for "may this viewer see this post", as a SQL fragment so that single-post
 * reads and every feed use exactly the same logic. $viewerId = 0 means an anonymous visitor.
 *
 *   own posts ............ always (unless removed by moderation)
 *   blocked either way ... never
 *   walk_recap ........... also everyone who went on that group walk, whatever its audience
 *   club ................. active club, and public club or active member
 *   public ............... author's profile is public, or viewer is an accepted follower
 *   city ................. accepted followers, and signed-in people who declare the post's city.
 *                          Cities are self-declared, so this is not strong privacy (the app says so)
 *   followers ............ accepted followers
 *   buddies .............. mutual accepted follows
 *   private .............. owner only
 */
final class PostVisibility
{
    /** @return array{0:string,1:array<string,int>} */
    public static function where(int $viewerId, string $alias = 'p', string $prefix = 'pv'): array
    {
        $v = static fn (int $n): string => ':' . $prefix . $n;
        $follows = static fn (int $n): string =>
            "EXISTS (SELECT 1 FROM user_follows {$prefix}f{$n} WHERE {$prefix}f{$n}.follower_user_id = {$v($n)}
                     AND {$prefix}f{$n}.followed_user_id = {$alias}.user_id AND {$prefix}f{$n}.status = 'accepted')";

        $sql = "({$alias}.deleted_at IS NULL AND {$alias}.moderation_status <> 'removed'
            AND EXISTS (SELECT 1 FROM users {$prefix}u WHERE {$prefix}u.id = {$alias}.user_id AND {$prefix}u.status = 'active')
            AND ({$alias}.user_id = {$v(1)} OR (
                NOT EXISTS (SELECT 1 FROM user_blocks {$prefix}b
                    WHERE ({$prefix}b.blocker_user_id = {$alias}.user_id AND {$prefix}b.blocked_user_id = {$v(2)})
                       OR ({$prefix}b.blocker_user_id = {$v(3)} AND {$prefix}b.blocked_user_id = {$alias}.user_id))
                AND (
                    ({$alias}.club_id IS NOT NULL AND {$alias}.visibility = 'club' AND EXISTS (
                        SELECT 1 FROM walking_clubs {$prefix}c WHERE {$prefix}c.id = {$alias}.club_id AND {$prefix}c.status = 'active'
                          AND ({$prefix}c.visibility = 'public' OR EXISTS (
                              SELECT 1 FROM walking_club_members {$prefix}m WHERE {$prefix}m.club_id = {$prefix}c.id
                                AND {$prefix}m.user_id = {$v(4)} AND {$prefix}m.status = 'active'))))
                    OR ({$alias}.post_type = 'walk_recap' AND EXISTS (
                        SELECT 1 FROM walk_event_participants {$prefix}w WHERE {$prefix}w.event_id = {$alias}.walk_event_id
                          AND {$prefix}w.user_id = {$v(9)} AND {$prefix}w.status = 'going'))
                    OR ({$alias}.club_id IS NULL AND (
                        ({$alias}.visibility = 'public' AND (
                            EXISTS (SELECT 1 FROM user_profiles {$prefix}p WHERE {$prefix}p.user_id = {$alias}.user_id AND {$prefix}p.profile_visibility = 'public')
                            OR {$follows(5)}))
                        OR ({$alias}.visibility = 'followers' AND {$follows(6)})
                        OR ({$alias}.visibility = 'city' AND ({$follows(10)} OR EXISTS (
                            SELECT 1 FROM user_profiles {$prefix}h WHERE {$prefix}h.user_id = {$v(11)} AND {$prefix}h.city_id = {$alias}.city_id)))
                        OR ({$alias}.visibility = 'buddies' AND {$follows(7)} AND EXISTS (
                            SELECT 1 FROM user_follows {$prefix}r WHERE {$prefix}r.follower_user_id = {$alias}.user_id
                              AND {$prefix}r.followed_user_id = {$v(8)} AND {$prefix}r.status = 'accepted'))
                    ))
                )
            )))";

        $params = [];
        for ($i = 1; $i <= 11; $i++) {
            $params[$prefix . $i] = $viewerId;
        }
        return [$sql, $params];
    }
}
