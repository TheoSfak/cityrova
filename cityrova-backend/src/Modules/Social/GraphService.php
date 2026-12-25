<?php

declare(strict_types=1);

namespace Cityrova\Modules\Social;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\RateLimiter;
use Cityrova\Modules\Notification\GraphGuard;
use Cityrova\Modules\Notification\NotificationService;
use Cityrova\Modules\Walk\CompanionService;
use Cityrova\Support\Cursor;

/**
 * Follow graph. Following a private profile creates a request; mutual accepted
 * follows are "Walking Buddies". Blocking removes follows in both directions and
 * hides each user from the other everywhere.
 */
final class GraphService
{
    public static function blockedEither(int $a, int $b): bool
    {
        return GraphGuard::blockedEither($a, $b);
    }

    public static function followStatus(int $follower, int $followed): ?string
    {
        $status = Database::fetchValue(
            'SELECT status FROM user_follows WHERE follower_user_id = :a AND followed_user_id = :b',
            ['a' => $follower, 'b' => $followed]
        );
        return $status === null ? null : (string) $status;
    }

    public static function isFollowing(int $follower, int $followed): bool
    {
        return self::followStatus($follower, $followed) === 'accepted';
    }

    public static function areBuddies(int $a, int $b): bool
    {
        return (int) Database::fetchValue(
            'SELECT COUNT(*) FROM user_follows
             WHERE status = \'accepted\'
               AND ((follower_user_id = :a AND followed_user_id = :b) OR (follower_user_id = :b2 AND followed_user_id = :a2))',
            ['a' => $a, 'b' => $b, 'b2' => $b, 'a2' => $a]
        ) === 2;
    }

    /** Resolves an active, visible-to-viewer target user or throws 404 (blocked users look nonexistent). */
    public static function requireTarget(int $viewerId, int $targetId): array
    {
        $row = Database::fetch(
            'SELECT u.id, u.status, p.profile_visibility FROM users u JOIN user_profiles p ON p.user_id = u.id WHERE u.id = :id',
            ['id' => $targetId]
        );
        if (!$row || $row['status'] !== 'active' || ($viewerId && self::blockedEither($viewerId, $targetId))) {
            throw HttpException::notFound(__('social.user_not_found'));
        }
        return $row;
    }

    /** @return string "accepted" or "pending" */
    public static function follow(int $viewerId, int $targetId): string
    {
        if ($viewerId === $targetId) {
            throw new HttpException(422, 'CANNOT_FOLLOW_SELF', __('social.cannot_follow_self'));
        }
        $target = self::requireTarget($viewerId, $targetId);
        $existing = self::followStatus($viewerId, $targetId);
        if ($existing !== null) {
            return $existing;
        }
        RateLimiter::enforce('follow:' . $viewerId, 100, 3600);
        $status = $target['profile_visibility'] === 'public' ? 'accepted' : 'pending';
        Database::execute(
            'INSERT IGNORE INTO user_follows (follower_user_id, followed_user_id, status, created_at, accepted_at)
             VALUES (:a, :b, :s, UTC_TIMESTAMP(), IF(:s2 = \'accepted\', UTC_TIMESTAMP(), NULL))',
            ['a' => $viewerId, 'b' => $targetId, 's' => $status, 's2' => $status]
        );
        NotificationService::notify($targetId, $status === 'accepted' ? 'new_follower' : 'follow_request', $viewerId);
        return $status;
    }

    /** Unfollows, or withdraws a pending request. */
    public static function unfollow(int $viewerId, int $targetId): void
    {
        Database::execute(
            'DELETE FROM user_follows WHERE follower_user_id = :a AND followed_user_id = :b',
            ['a' => $viewerId, 'b' => $targetId]
        );
    }

    public static function acceptRequest(int $userId, int $followerId): void
    {
        $updated = Database::execute(
            'UPDATE user_follows SET status = \'accepted\', accepted_at = UTC_TIMESTAMP()
             WHERE follower_user_id = :f AND followed_user_id = :u AND status = \'pending\'',
            ['f' => $followerId, 'u' => $userId]
        );
        if ($updated === 0) {
            throw HttpException::notFound(__('social.request_not_found'));
        }
        NotificationService::notify($followerId, 'follow_accepted', $userId);
    }

    public static function declineRequest(int $userId, int $followerId): void
    {
        $deleted = Database::execute(
            'DELETE FROM user_follows WHERE follower_user_id = :f AND followed_user_id = :u AND status = \'pending\'',
            ['f' => $followerId, 'u' => $userId]
        );
        if ($deleted === 0) {
            throw HttpException::notFound(__('social.request_not_found'));
        }
    }

    public static function removeFollower(int $userId, int $followerId): void
    {
        Database::execute(
            'DELETE FROM user_follows WHERE follower_user_id = :f AND followed_user_id = :u',
            ['f' => $followerId, 'u' => $userId]
        );
    }

    /** Called when a profile becomes public: pending requests no longer need approval. */
    public static function acceptAllPending(int $userId): int
    {
        return Database::execute(
            'UPDATE user_follows SET status = \'accepted\', accepted_at = UTC_TIMESTAMP() WHERE followed_user_id = :u AND status = \'pending\'',
            ['u' => $userId]
        );
    }

    public static function block(int $userId, int $targetId): void
    {
        if ($userId === $targetId) {
            throw new HttpException(422, 'CANNOT_BLOCK_SELF', __('social.cannot_block_self'));
        }
        if (!Database::fetchValue('SELECT 1 FROM users WHERE id = :id AND status <> \'deleted\'', ['id' => $targetId])) {
            throw HttpException::notFound(__('social.user_not_found'));
        }
        Database::transaction(static function () use ($userId, $targetId): void {
            Database::execute(
                'INSERT IGNORE INTO user_blocks (blocker_user_id, blocked_user_id, created_at) VALUES (:a, :b, UTC_TIMESTAMP())',
                ['a' => $userId, 'b' => $targetId]
            );
            Database::execute(
                'DELETE FROM user_follows WHERE (follower_user_id = :a AND followed_user_id = :b) OR (follower_user_id = :b2 AND followed_user_id = :a2)',
                ['a' => $userId, 'b' => $targetId, 'b2' => $targetId, 'a2' => $userId]
            );
            // Leave each other's walk pings.
            Database::execute(
                'DELETE i FROM walk_ping_invitees i JOIN walk_pings p ON p.id = i.ping_id
                 WHERE (p.user_id = :a AND i.user_id = :b) OR (p.user_id = :b2 AND i.user_id = :a2)',
                ['a' => $userId, 'b' => $targetId, 'b2' => $targetId, 'a2' => $userId]
            );
            Database::execute(
                'DELETE r FROM walk_ping_responses r JOIN walk_pings p ON p.id = r.ping_id
                 WHERE (p.user_id = :a AND r.user_id = :b) OR (p.user_id = :b2 AND r.user_id = :a2)',
                ['a' => $userId, 'b' => $targetId, 'b2' => $targetId, 'a2' => $userId]
            );
        });
        // Co-walk tags between them go too (their shared post updates accordingly).
        CompanionService::forgetBetween($userId, $targetId);
        // So does any live location either was sharing with the other.
        \Cityrova\Modules\Walk\LiveLocationService::endBetween($userId, $targetId);
        \Cityrova\Modules\Walk\LocationShareService::endBetween($userId, $targetId);
        // And they are not left in one squad: the blocked person leaves it.
        \Cityrova\Modules\Squad\SquadService::forgetBetween($userId, $targetId);
        // Any "walked together" shared card between them goes too.
        \Cityrova\Modules\Walk\TogetherService::forgetBetween($userId, $targetId);
    }

    public static function unblock(int $userId, int $targetId): void
    {
        Database::execute('DELETE FROM user_blocks WHERE blocker_user_id = :a AND blocked_user_id = :b', ['a' => $userId, 'b' => $targetId]);
    }

    public static function mute(int $userId, int $targetId): void
    {
        if ($userId === $targetId) {
            throw new HttpException(422, 'CANNOT_MUTE_SELF', __('social.cannot_mute_self'));
        }
        self::requireTarget($userId, $targetId);
        Database::execute(
            'INSERT IGNORE INTO user_mutes (muter_user_id, muted_user_id, created_at) VALUES (:a, :b, UTC_TIMESTAMP())',
            ['a' => $userId, 'b' => $targetId]
        );
    }

    public static function unmute(int $userId, int $targetId): void
    {
        Database::execute('DELETE FROM user_mutes WHERE muter_user_id = :a AND muted_user_id = :b', ['a' => $userId, 'b' => $targetId]);
    }

    /** How $viewerId relates to $targetId (shown on profiles). */
    public static function relationship(int $viewerId, int $targetId): array
    {
        $row = Database::fetch(
            'SELECT
                (SELECT status FROM user_follows WHERE follower_user_id = :v1 AND followed_user_id = :t1) AS following,
                (SELECT status FROM user_follows WHERE follower_user_id = :t2 AND followed_user_id = :v2) AS followed_by,
                EXISTS(SELECT 1 FROM user_blocks WHERE blocker_user_id = :v3 AND blocked_user_id = :t3) AS blocked,
                EXISTS(SELECT 1 FROM user_mutes WHERE muter_user_id = :v4 AND muted_user_id = :t4) AS muted',
            ['v1' => $viewerId, 't1' => $targetId, 't2' => $targetId, 'v2' => $viewerId, 'v3' => $viewerId, 't3' => $targetId, 'v4' => $viewerId, 't4' => $targetId]
        ) ?? [];
        return [
            'is_self' => $viewerId === $targetId,
            'following' => $row['following'] ?? 'none',
            'follows_you' => ($row['followed_by'] ?? null) === 'accepted',
            'requested_to_follow_you' => ($row['followed_by'] ?? null) === 'pending',
            'is_buddy' => ($row['following'] ?? null) === 'accepted' && ($row['followed_by'] ?? null) === 'accepted',
            'blocked' => (bool) ($row['blocked'] ?? false),
            'muted' => (bool) ($row['muted'] ?? false),
        ];
    }

    /** Whether the viewer may see the target's follower lists, posts tab etc. */
    public static function canSeeContent(int $viewerId, int $targetId, string $profileVisibility): bool
    {
        return $viewerId === $targetId || $profileVisibility === 'public' || ($viewerId && self::isFollowing($viewerId, $targetId));
    }

    /**
     * Accepted followers (direction "followers") or followed users ("following").
     * @return array{0:list<array>,1:?string}
     */
    public static function connections(int $viewerId, int $userId, string $direction, mixed $cursor, mixed $limit): array
    {
        $target = self::requireTarget($viewerId, $userId);
        if (!self::canSeeContent($viewerId, $userId, $target['profile_visibility'])) {
            throw HttpException::forbidden(__('social.private_profile'));
        }
        [$self, $other] = $direction === 'followers'
            ? ['followed_user_id', 'follower_user_id']
            : ['follower_user_id', 'followed_user_id'];
        return self::userList(
            "SELECT f.{$other} AS id FROM user_follows f JOIN users u ON u.id = f.{$other} AND u.status = 'active'
             WHERE f.{$self} = :u AND f.status = 'accepted' AND f.{$other} < :c" . self::notBlockedSql("f.{$other}", $viewerId),
            ['u' => $userId, 'c' => Cursor::decode($cursor)] + self::notBlockedParams($viewerId),
            $limit
        );
    }

    /** @return array{0:list<array>,1:?string} */
    public static function pendingRequests(int $userId, mixed $cursor, mixed $limit): array
    {
        return self::userList(
            "SELECT f.follower_user_id AS id FROM user_follows f JOIN users u ON u.id = f.follower_user_id AND u.status = 'active'
             WHERE f.followed_user_id = :u AND f.status = 'pending' AND f.follower_user_id < :c",
            ['u' => $userId, 'c' => Cursor::decode($cursor)],
            $limit
        );
    }

    /** @return array{0:list<array>,1:?string} */
    public static function buddies(int $userId, mixed $cursor, mixed $limit): array
    {
        return self::userList(
            "SELECT f.followed_user_id AS id FROM user_follows f
             JOIN user_follows back ON back.follower_user_id = f.followed_user_id AND back.followed_user_id = f.follower_user_id AND back.status = 'accepted'
             JOIN users u ON u.id = f.followed_user_id AND u.status = 'active'
             WHERE f.follower_user_id = :u AND f.status = 'accepted' AND f.followed_user_id < :c",
            ['u' => $userId, 'c' => Cursor::decode($cursor)],
            $limit
        );
    }

    /**
     * People who follow me and whom I do not follow yet (or asked to and wait): one tap back makes each a
     * Walking Buddy. Newest followers first; muted and blocked people are left out.
     * @return list<array>
     */
    public static function followBack(int $userId, mixed $limit): array
    {
        $rows = Database::fetchAll(
            "SELECT f.follower_user_id AS id FROM user_follows f JOIN users u ON u.id = f.follower_user_id AND u.status = 'active'
             WHERE f.followed_user_id = :u AND f.status = 'accepted'
               AND NOT EXISTS (SELECT 1 FROM user_follows mf WHERE mf.follower_user_id = :u2 AND mf.followed_user_id = f.follower_user_id AND mf.status = 'accepted')
               AND NOT EXISTS (SELECT 1 FROM user_mutes mm WHERE mm.muter_user_id = :u3 AND mm.muted_user_id = f.follower_user_id)"
            . self::notBlockedSql('f.follower_user_id', $userId) .
            ' ORDER BY f.accepted_at DESC LIMIT ' . Cursor::limit($limit, 20, 50),
            ['u' => $userId, 'u2' => $userId, 'u3' => $userId] + self::notBlockedParams($userId)
        );
        return self::withStanding($userId, array_map(static fn ($r) => (int) $r['id'], $rows));
    }

    /** @return array{0:list<array>,1:?string} */
    public static function blocked(int $userId, mixed $cursor, mixed $limit): array
    {
        return self::userList(
            'SELECT blocked_user_id AS id FROM user_blocks WHERE blocker_user_id = :u AND blocked_user_id < :c',
            ['u' => $userId, 'c' => Cursor::decode($cursor)],
            $limit
        );
    }

    /** @return array{0:list<array>,1:?string} */
    public static function muted(int $userId, mixed $cursor, mixed $limit): array
    {
        return self::userList(
            'SELECT muted_user_id AS id FROM user_mutes WHERE muter_user_id = :u AND muted_user_id < :c',
            ['u' => $userId, 'c' => Cursor::decode($cursor)],
            $limit
        );
    }

    /**
     * People search: each word of the query must start a word of the person's name or username, with
     * accents and case ignored and Greek names also found by their Latin spellings (PeopleSearch).
     * Order: the exact username, then people with a word that is exactly the first query word, then
     * by username. Blocked users in either direction are excluded.
     */
    public static function search(int $viewerId, string $query, mixed $limit): array
    {
        $query = ltrim(trim($query), '@');
        $words = PeopleSearch::queryWords($query);
        if (mb_strlen($query) < 2 || !$words) {
            return [];
        }
        [$match, $params] = PeopleSearch::matchSql($words);
        [$exactIn, $exactParams] = Database::in($words[0], 'sx');
        $rows = Database::fetchAll(
            "SELECT p.user_id FROM user_profiles p JOIN users u ON u.id = p.user_id AND u.status = 'active'
             WHERE {$match}"
            . self::notBlockedSql('p.user_id', $viewerId) .
            " ORDER BY (p.username = :exact) DESC,
                EXISTS (SELECT 1 FROM user_search_terms x WHERE x.user_id = p.user_id AND x.term IN ({$exactIn})) DESC,
                p.username LIMIT " . Cursor::limit($limit, 20, 30),
            $params + $exactParams + ['exact' => PeopleSearch::normalise($query)] + self::notBlockedParams($viewerId)
        );
        return self::withStanding($viewerId, array_map(static fn ($r) => (int) $r['user_id'], $rows));
    }

    /**
     * People the viewer may want to follow, for Discover: who follows them and is not followed back, who went
     * on a group walk with them, and who is followed by people they follow (lists they can already see).
     * Never themselves, anyone they follow or asked to follow, muted, blocked either way, or inactive.
     * Each comes with `reason` (follows_you, walked_together, mutual) and, for mutual, `mutual_count`.
     * @return list<array>
     */
    public static function suggested(int $viewerId, mixed $limit): array
    {
        $limit = Cursor::limit($limit, 10, 20);
        $why = [];
        $add = static function (array $rows, string $reason) use (&$why): void {
            foreach ($rows as $r) {
                $why[(int) $r['id']] ??= ['reason' => $reason, 'n' => (int) ($r['n'] ?? 0)];
            }
        };
        $add(Database::fetchAll(
            "SELECT follower_user_id AS id FROM user_follows WHERE followed_user_id = :v AND status = 'accepted'
             ORDER BY accepted_at DESC LIMIT 30",
            ['v' => $viewerId]
        ), 'follows_you');
        $add(Database::fetchAll(
            "SELECT o.user_id AS id, MAX(e.ends_at) AS last_walk FROM walk_event_participants me
             JOIN walk_events e ON e.id = me.event_id AND e.status NOT IN ('cancelled', 'removed') AND e.ends_at <= UTC_TIMESTAMP()
             JOIN walk_event_participants o ON o.event_id = me.event_id AND o.user_id <> me.user_id AND o.status = 'going'
             WHERE me.user_id = :v AND me.status = 'going'
             GROUP BY o.user_id ORDER BY last_walk DESC LIMIT 30",
            ['v' => $viewerId]
        ), 'walked_together');
        $add(Database::fetchAll(
            "SELECT f2.followed_user_id AS id, COUNT(*) AS n FROM user_follows f1
             JOIN user_follows f2 ON f2.follower_user_id = f1.followed_user_id AND f2.status = 'accepted'
             WHERE f1.follower_user_id = :v AND f1.status = 'accepted'
             GROUP BY f2.followed_user_id ORDER BY n DESC LIMIT 30",
            ['v' => $viewerId]
        ), 'mutual');
        unset($why[$viewerId]);
        if (!$why) {
            return [];
        }
        [$in, $params] = Database::in(array_keys($why), 'sg');
        $allowed = Database::fetchAll(
            "SELECT p.user_id FROM user_profiles p JOIN users u ON u.id = p.user_id AND u.status = 'active'
             WHERE p.user_id IN ({$in})
               AND NOT EXISTS (SELECT 1 FROM user_follows mf WHERE mf.follower_user_id = :v1 AND mf.followed_user_id = p.user_id)
               AND NOT EXISTS (SELECT 1 FROM user_mutes mm WHERE mm.muter_user_id = :v2 AND mm.muted_user_id = p.user_id)"
            . self::notBlockedSql('p.user_id', $viewerId),
            $params + ['v1' => $viewerId, 'v2' => $viewerId] + self::notBlockedParams($viewerId)
        );
        $rank = ['follows_you' => 0, 'walked_together' => 1, 'mutual' => 2];
        $ids = array_map(static fn ($r) => (int) $r['user_id'], $allowed);
        usort($ids, static fn (int $a, int $b) => [$rank[$why[$a]['reason']], -$why[$a]['n'], $a] <=> [$rank[$why[$b]['reason']], -$why[$b]['n'], $b]);
        $out = [];
        foreach (self::withStanding($viewerId, array_slice($ids, 0, $limit)) as $card) {
            $w = $why[$card['id']];
            $out[] = $card + ['reason' => $w['reason'], 'mutual_count' => $w['reason'] === 'mutual' ? $w['n'] : null];
        }
        return $out;
    }

    /**
     * "Followed by Eleni and 2 others you follow". Only from lists the viewer can already open: a person's following
     * list is open to whoever follows them.
     * @return null|array{people:list<array>, count:int}
     */
    public static function followedByMine(int $viewerId, int $userId): ?array
    {
        $rows = Database::fetchAll(
            "SELECT f1.followed_user_id AS id FROM user_follows f1
             JOIN user_follows f2 ON f2.follower_user_id = f1.followed_user_id AND f2.followed_user_id = :t AND f2.status = 'accepted'
             JOIN users u ON u.id = f1.followed_user_id AND u.status = 'active'
             WHERE f1.follower_user_id = :v AND f1.status = 'accepted'" . self::notBlockedSql('f1.followed_user_id', $viewerId) . '
             ORDER BY f1.accepted_at DESC, f1.followed_user_id LIMIT 500',
            ['t' => $userId, 'v' => $viewerId] + self::notBlockedParams($viewerId)
        );
        if (!$rows) {
            return null;
        }
        $ids = array_map(static fn ($r) => (int) $r['id'], array_slice($rows, 0, 2));
        $cards = UserCards::load($ids);
        return ['people' => array_values(array_filter(array_map(static fn (int $id) => $cards[$id] ?? null, $ids))), 'count' => count($rows)];
    }

    /**
     * People cards, in the given order, with how the viewer stands with each person, so a row can say
     * Follow, Requested or Following without opening the profile.
     * @param list<int> $ids
     * @return list<array>
     */
    public static function withStanding(int $viewerId, array $ids): array
    {
        $cards = UserCards::load($ids);
        $following = $followsYou = $visibility = [];
        if ($ids) {
            [$in, $params] = Database::in($ids, 'sr');
            foreach (Database::fetchAll("SELECT user_id, profile_visibility FROM user_profiles WHERE user_id IN ({$in})", $params) as $p) {
                $visibility[(int) $p['user_id']] = $p['profile_visibility'];
            }
            if ($viewerId) {
                foreach (Database::fetchAll("SELECT followed_user_id AS id, status FROM user_follows WHERE follower_user_id = :v AND followed_user_id IN ({$in})", ['v' => $viewerId] + $params) as $f) {
                    $following[(int) $f['id']] = $f['status'];
                }
                foreach (Database::fetchAll("SELECT follower_user_id AS id FROM user_follows WHERE followed_user_id = :v AND status = 'accepted' AND follower_user_id IN ({$in})", ['v' => $viewerId] + $params) as $f) {
                    $followsYou[(int) $f['id']] = true;
                }
            }
        }
        $out = [];
        foreach ($ids as $id) {
            if (!isset($cards[$id])) {
                continue;
            }
            $out[] = $cards[$id] + [
                'profile_visibility' => $visibility[$id] ?? 'private',
                'is_self' => $id === $viewerId,
                'following' => $following[$id] ?? 'none',
                'follows_you' => isset($followsYou[$id]),
            ];
        }
        return $out;
    }

    /** SQL "AND <col> not blocked either way with viewer" (no-op for anonymous viewers). */
    public static function notBlockedSql(string $column, int $viewerId, string $prefix = 'nb'): string
    {
        if (!$viewerId) {
            return '';
        }
        return " AND NOT EXISTS (SELECT 1 FROM user_blocks {$prefix}
                 WHERE ({$prefix}.blocker_user_id = :{$prefix}v1 AND {$prefix}.blocked_user_id = {$column})
                    OR ({$prefix}.blocker_user_id = {$column} AND {$prefix}.blocked_user_id = :{$prefix}v2))";
    }

    public static function notBlockedParams(int $viewerId, string $prefix = 'nb'): array
    {
        return $viewerId ? [$prefix . 'v1' => $viewerId, $prefix . 'v2' => $viewerId] : [];
    }

    /** @return array{0:list<array>,1:?string} */
    private static function userList(string $sql, array $params, mixed $limit): array
    {
        $limit = Cursor::limit($limit, 30, 100);
        $rows = Database::fetchAll($sql . ' ORDER BY id DESC LIMIT ' . ($limit + 1), $params);
        [$rows, $next] = Cursor::page($rows, $limit);
        $cards = UserCards::load(array_map(static fn ($r) => (int) $r['id'], $rows));
        return [array_values(array_filter(array_map(static fn ($r) => $cards[(int) $r['id']] ?? null, $rows))), $next];
    }
}
