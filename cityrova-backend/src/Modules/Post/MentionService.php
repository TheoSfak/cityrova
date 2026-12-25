<?php

declare(strict_types=1);

namespace Cityrova\Modules\Post;

use Cityrova\Core\Database;
use Cityrova\Core\RateLimiter;
use Cityrova\Modules\Notification\NotificationService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Social\UserCards;

/**
 * "@username" in a post or a comment. The text stays plain; who it names is kept beside it, and only for people the
 * writer has something to do with: Walking Buddies, members of a club they share, and whoever is already in that
 * thread. Anyone else, and anyone who may not see the post, stays plain text and hears nothing.
 */
final class MentionService
{
    public const MAX = 10;

    /** @return list<string> lower-case usernames written with @, in order; "@eleni." also gives "eleni" */
    public static function usernames(string $text): array
    {
        if (!preg_match_all('/(?<![\w@.])@([a-z0-9._]{3,30})/iu', $text, $m)) {
            return [];
        }
        $out = [];
        foreach ($m[1] as $name) {
            $name = strtolower($name);
            $out[] = $name;
            if (($bare = rtrim($name, '.')) !== $name && strlen($bare) >= 3) {
                $out[] = $bare;
            }
        }
        return array_slice(array_values(array_unique($out)), 0, self::MAX * 2);
    }

    /**
     * Brings the mentions of a post (or of one of its comments) in step with its text and tells the new ones.
     * @param list<int> $told people who already heard about this comment another way
     */
    public static function sync(int $authorId, array $post, ?int $commentId, string $text, array $told = []): void
    {
        $postId = (int) $post['id'];
        $wanted = [];
        $names = self::usernames($text);
        if ($names) {
            [$reach, $params] = self::reachSql('p.user_id', $authorId, $postId);
            [$in, $inParams] = Database::in($names, 'mn');
            foreach (Database::fetchAll(
                "SELECT p.user_id FROM user_profiles p JOIN users u ON u.id = p.user_id AND u.status = 'active'
                 WHERE p.username IN ({$in}) AND p.user_id <> :me AND {$reach}" . GraphService::notBlockedSql('p.user_id', $authorId)
                . ' LIMIT ' . self::MAX,
                $inParams + ['me' => $authorId] + $params + GraphService::notBlockedParams($authorId)
            ) as $r) {
                if (PostService::findVisible((int) $r['user_id'], $postId)) {
                    $wanted[] = (int) $r['user_id'];
                }
            }
        }
        $scope = $commentId === null ? 'comment_id IS NULL' : 'comment_id = :c';
        $key = ['p' => $postId] + ($commentId === null ? [] : ['c' => $commentId]);
        $had = array_map('intval', array_column(Database::fetchAll("SELECT user_id FROM mentions WHERE post_id = :p AND {$scope}", $key), 'user_id'));
        foreach (array_diff($had, $wanted) as $gone) {
            Database::execute("DELETE FROM mentions WHERE post_id = :p AND {$scope} AND user_id = :u", $key + ['u' => $gone]);
        }
        foreach (array_diff($wanted, $had) as $new) {
            Database::insert(
                'INSERT INTO mentions (post_id, comment_id, user_id, created_at) VALUES (:p, :c, :u, UTC_TIMESTAMP())',
                ['p' => $postId, 'c' => $commentId, 'u' => $new]
            );
            // Editing a text back and forth must not ring someone's phone again and again.
            if (!in_array($new, $told, true) && RateLimiter::hit("mention:{$authorId}:{$new}:{$postId}", 5, 86400) === 0) {
                NotificationService::notify($new, 'mention', $authorId, ['post_id' => $postId] + ($commentId === null ? [] : ['comment_id' => $commentId]));
            }
        }
    }

    /**
     * The people a text names, for the app to turn into links.
     * @param list<int> $ids post ids, or comment ids when $ofComments
     * @return array<int,list<array{id:int,username:string}>>
     */
    public static function of(array $ids, bool $ofComments, int $viewerId): array
    {
        if (!$ids || !$viewerId) {
            return [];
        }
        [$in, $params] = Database::in($ids, 'mo');
        $column = $ofComments ? 'm.comment_id' : 'm.post_id';
        $out = [];
        foreach (Database::fetchAll(
            "SELECT {$column} AS about, m.user_id, p.username FROM mentions m
             JOIN users u ON u.id = m.user_id AND u.status = 'active' JOIN user_profiles p ON p.user_id = m.user_id
             WHERE {$column} IN ({$in})" . ($ofComments ? '' : ' AND m.comment_id IS NULL') . GraphService::notBlockedSql('m.user_id', $viewerId),
            $params + GraphService::notBlockedParams($viewerId)
        ) as $r) {
            $out[(int) $r['about']][] = ['id' => (int) $r['user_id'], 'username' => $r['username']];
        }
        return $out;
    }

    /** GET /mentions/suggest: people the writer may mention, as they type. @return list<array> */
    public static function suggest(int $userId, string $q, ?int $postId): array
    {
        $q = trim(ltrim(trim($q), '@'));
        if ($postId !== null) {
            PostService::requireVisible($userId, $postId);
        }
        [$reach, $params] = self::reachSql('p.user_id', $userId, $postId);
        $where = '';
        if ($q !== '') {
            $like = addcslashes(mb_substr($q, 0, 30), '%_\\');
            $where = ' AND (p.username LIKE :q1 OR p.display_name LIKE :q2 OR p.display_name LIKE :q3)';
            $params += ['q1' => $like . '%', 'q2' => $like . '%', 'q3' => '% ' . $like . '%'];
        }
        $rows = Database::fetchAll(
            "SELECT p.user_id FROM user_profiles p JOIN users u ON u.id = p.user_id AND u.status = 'active'
             WHERE p.user_id <> :me AND {$reach}{$where}" . GraphService::notBlockedSql('p.user_id', $userId) . ' ORDER BY p.display_name LIMIT 8',
            ['me' => $userId] + $params + GraphService::notBlockedParams($userId)
        );
        $ids = array_map(static fn ($r) => (int) $r['user_id'], $rows);
        $cards = UserCards::load($ids);
        return array_values(array_filter(array_map(static fn (int $id) => $cards[$id] ?? null, $ids)));
    }

    /** SQL: $column is a Walking Buddy, shares an active club, or is already in the post's thread. */
    private static function reachSql(string $column, int $userId, ?int $postId): array
    {
        $sql = "((EXISTS (SELECT 1 FROM user_follows ra WHERE ra.follower_user_id = :r1 AND ra.followed_user_id = {$column} AND ra.status = 'accepted')
                  AND EXISTS (SELECT 1 FROM user_follows rb WHERE rb.follower_user_id = {$column} AND rb.followed_user_id = :r2 AND rb.status = 'accepted'))
                 OR EXISTS (SELECT 1 FROM walking_club_members rc
                            JOIN walking_club_members rd ON rd.club_id = rc.club_id AND rd.user_id = {$column} AND rd.status = 'active'
                            JOIN walking_clubs re ON re.id = rc.club_id AND re.status = 'active'
                            WHERE rc.user_id = :r3 AND rc.status = 'active')";
        $params = ['r1' => $userId, 'r2' => $userId, 'r3' => $userId];
        if ($postId !== null) {
            $sql .= " OR EXISTS (SELECT 1 FROM posts rp WHERE rp.id = :r4 AND rp.user_id = {$column})
                      OR EXISTS (SELECT 1 FROM comments rq WHERE rq.post_id = :r5 AND rq.user_id = {$column}
                                 AND rq.deleted_at IS NULL AND rq.moderation_status <> 'removed')";
            $params += ['r4' => $postId, 'r5' => $postId];
        }
        return [$sql . ')', $params];
    }
}
