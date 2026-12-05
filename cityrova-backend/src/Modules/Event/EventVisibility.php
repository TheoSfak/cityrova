<?php

declare(strict_types=1);

namespace Cityrova\Modules\Event;

/**
 * The one rule for "may this viewer see this group walk", as a SQL fragment (like PostVisibility).
 * $viewerId = 0 is an anonymous visitor.
 *
 *   organizer ........... always (unless removed by moderation)
 *   blocked either way .. never (a block overrides every other relationship)
 *   participants ........ going / pending / invited always see it
 *   public .............. everyone
 *   buddies ............. mutual accepted follows of the organizer
 *   club ................ active members of an active club
 *   private ............. invited people only
 */
final class EventVisibility
{
    /** @return array{0:string,1:array<string,int>} */
    public static function where(int $viewerId, string $alias = 'e', string $prefix = 'ev'): array
    {
        $v = static fn (int $n): string => ':' . $prefix . $n;
        $sql = "({$alias}.status <> 'removed'
            AND EXISTS (SELECT 1 FROM users {$prefix}u WHERE {$prefix}u.id = {$alias}.organizer_user_id AND {$prefix}u.status = 'active')
            AND ({$alias}.organizer_user_id = {$v(1)} OR (
                NOT EXISTS (SELECT 1 FROM user_blocks {$prefix}b
                    WHERE ({$prefix}b.blocker_user_id = {$alias}.organizer_user_id AND {$prefix}b.blocked_user_id = {$v(2)})
                       OR ({$prefix}b.blocker_user_id = {$v(3)} AND {$prefix}b.blocked_user_id = {$alias}.organizer_user_id))
                AND (
                    EXISTS (SELECT 1 FROM walk_event_participants {$prefix}p WHERE {$prefix}p.event_id = {$alias}.id
                            AND {$prefix}p.user_id = {$v(4)} AND {$prefix}p.status IN ('going','pending','invited'))
                    OR {$alias}.visibility = 'public'
                    OR ({$alias}.visibility = 'buddies'
                        AND EXISTS (SELECT 1 FROM user_follows {$prefix}f1 WHERE {$prefix}f1.follower_user_id = {$v(5)}
                                    AND {$prefix}f1.followed_user_id = {$alias}.organizer_user_id AND {$prefix}f1.status = 'accepted')
                        AND EXISTS (SELECT 1 FROM user_follows {$prefix}f2 WHERE {$prefix}f2.follower_user_id = {$alias}.organizer_user_id
                                    AND {$prefix}f2.followed_user_id = {$v(6)} AND {$prefix}f2.status = 'accepted'))
                    OR ({$alias}.visibility = 'club' AND EXISTS (
                        SELECT 1 FROM walking_club_members {$prefix}m JOIN walking_clubs {$prefix}c ON {$prefix}c.id = {$prefix}m.club_id
                        WHERE {$prefix}m.club_id = {$alias}.club_id AND {$prefix}m.user_id = {$v(7)}
                          AND {$prefix}m.status = 'active' AND {$prefix}c.status = 'active'))
                )
            )))";
        $params = [];
        for ($i = 1; $i <= 7; $i++) {
            $params[$prefix . $i] = $viewerId;
        }
        return [$sql, $params];
    }
}
