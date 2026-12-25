<?php

declare(strict_types=1);

namespace Cityrova\Modules\Post;

use Cityrova\Core\Database;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Social\UserCards;
use Cityrova\Support\Cursor;

/**
 * The people around a post: who reacted, the last comments under its card, and comment threads.
 *
 * Who reacted is named only for reactions made with an app that says so (post_reactions.named): earlier ones were
 * given when only the author could see them, so to everyone but the author they stay "and N others".
 */
final class PostSocial
{
    private const PREVIEW = 2;
    private const REPLIES_PER_CALL = 50;

    /**
     * The newest top-level comments of each post, oldest of them first.
     * @param list<int> $postIds
     * @return array<int,list<array>> post id => comment rows
     */
    public static function latestComments(array $postIds, int $viewerId): array
    {
        if (!$postIds || !$viewerId) {
            return [];
        }
        [$in, $params] = Database::in($postIds, 'lc');
        $rows = Database::fetchAll(
            "SELECT * FROM (
                SELECT c.*, ROW_NUMBER() OVER (PARTITION BY c.post_id ORDER BY c.id DESC) AS place
                FROM comments c JOIN users u ON u.id = c.user_id AND u.status = 'active'
                WHERE c.post_id IN ({$in}) AND c.parent_comment_id IS NULL AND c.deleted_at IS NULL AND c.moderation_status <> 'removed'
                  AND NOT EXISTS (SELECT 1 FROM user_mutes mu WHERE mu.muter_user_id = :mute AND mu.muted_user_id = c.user_id)"
            . GraphService::notBlockedSql('c.user_id', $viewerId) .
            ') latest WHERE place <= ' . self::PREVIEW . ' ORDER BY id',
            $params + ['mute' => $viewerId] + GraphService::notBlockedParams($viewerId)
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['post_id']][] = $r;
        }
        return $out;
    }

    /**
     * Up to two people who reacted, besides the viewer: those the viewer follows first, then the newest.
     * @param list<int> $postIds
     * @return array<int,list<int>> post id => user ids
     */
    public static function reactedBy(array $postIds, int $viewerId): array
    {
        if (!$postIds || !$viewerId) {
            return [];
        }
        [$in, $params] = Database::in($postIds, 'rb');
        $rows = Database::fetchAll(
            "SELECT post_id, user_id FROM (
                SELECT r.post_id, r.user_id, ROW_NUMBER() OVER (
                    PARTITION BY r.post_id ORDER BY (f.followed_user_id IS NOT NULL) DESC, r.id DESC) AS place
                FROM post_reactions r
                JOIN posts po ON po.id = r.post_id
                JOIN users u ON u.id = r.user_id AND u.status = 'active'
                LEFT JOIN user_follows f ON f.follower_user_id = :me1 AND f.followed_user_id = r.user_id AND f.status = 'accepted'
                WHERE r.post_id IN ({$in}) AND r.user_id <> :me2 AND (r.named = 1 OR po.user_id = :me3)"
            . GraphService::notBlockedSql('r.user_id', $viewerId) .
            ') named WHERE place <= ' . self::PREVIEW . ' ORDER BY post_id, place',
            $params + ['me1' => $viewerId, 'me2' => $viewerId, 'me3' => $viewerId] + GraphService::notBlockedParams($viewerId)
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['post_id']][] = (int) $r['user_id'];
        }
        return $out;
    }

    /**
     * GET /posts/{id}/reactions: who reacted, newest first, with how the viewer stands with each (for Follow).
     * `unnamed` counts the reactions whose people are not shown.
     * @return array{0:list<array>,1:?string,2:int}
     */
    public static function reactors(int $viewerId, int $postId, mixed $cursor, mixed $limit): array
    {
        $post = PostService::requireVisible($viewerId, $postId);
        $limit = Cursor::limit($limit, 30, 100);
        $from = "FROM post_reactions r JOIN users u ON u.id = r.user_id AND u.status = 'active'
                 WHERE r.post_id = :p AND (r.named = 1 OR r.user_id = :me OR :mine = 1)" . GraphService::notBlockedSql('r.user_id', $viewerId);
        $params = ['p' => $postId, 'me' => $viewerId, 'mine' => (int) $post['user_id'] === $viewerId ? 1 : 0] + GraphService::notBlockedParams($viewerId);
        $rows = Database::fetchAll(
            "SELECT r.id, r.user_id, r.reaction_type {$from} AND r.id < :c ORDER BY r.id DESC LIMIT " . ($limit + 1),
            $params + ['c' => Cursor::decode($cursor)]
        );
        [$rows, $next] = Cursor::page($rows, $limit);
        $people = [];
        foreach (GraphService::withStanding($viewerId, array_map(static fn ($r) => (int) $r['user_id'], $rows)) as $card) {
            $people[$card['id']] = $card;
        }
        $items = [];
        foreach ($rows as $r) {
            if (isset($people[(int) $r['user_id']])) {
                $items[] = $people[(int) $r['user_id']] + ['reaction' => $r['reaction_type']];
            }
        }
        $named = (int) Database::fetchValue("SELECT COUNT(*) {$from}", $params);
        return [$items, $next, max(0, (int) $post['reaction_count'] - $named)];
    }

    // ------------------------------------------------------------------ threads

    /**
     * GET /posts/{id}/comments?threads=1: top-level comments, newest first, each with its number of replies.
     * A comment that is gone (deleted, removed, or its author blocked) stays as an empty place while it has replies
     * the viewer may see, so the answers below it still make sense.
     * @return array{0:list<array>,1:?string}
     */
    public static function threads(int $viewerId, int $postId, mixed $cursor, mixed $limit): array
    {
        $post = PostService::requireVisible($viewerId, $postId);
        $limit = Cursor::limit($limit, 20, 50);
        [$here, $hereParams] = self::shown('c', $viewerId, 'th');
        [$below, $belowParams] = self::shown('r', $viewerId, 'tr');
        $rows = Database::fetchAll(
            "SELECT * FROM (
                SELECT c.*, ({$here}) AS shown,
                    (SELECT COUNT(*) FROM comments r WHERE r.parent_comment_id = c.id AND {$below}) AS reply_count
                FROM comments c WHERE c.post_id = :p AND c.parent_comment_id IS NULL AND c.id < :c
             ) t WHERE t.shown = 1 OR t.reply_count > 0 ORDER BY t.id DESC LIMIT " . ($limit + 1),
            ['p' => $postId, 'c' => Cursor::decode($cursor)] + $hereParams + $belowParams
        );
        [$rows, $next] = Cursor::page($rows, $limit);
        $shown = [];
        foreach (PostService::commentsToApi(array_values(array_filter($rows, static fn ($r) => (bool) (int) $r['shown'])), $viewerId, $post) as $c) {
            $shown[$c['id']] = $c;
        }
        return [array_map(static fn (array $r): array => ($shown[(int) $r['id']] ?? [
            'id' => (int) $r['id'],
            'post_id' => $postId,
            'gone' => true,
            'created_at' => iso8601($r['created_at']),
        ]) + ['reply_count' => (int) $r['reply_count']], $rows), $next];
    }

    /** GET /comments/{id}/replies: a thread's replies, oldest first. @return array{0:list<array>,1:?string} */
    public static function replies(int $viewerId, int $commentId, mixed $cursor): array
    {
        $root = Database::fetch('SELECT id, post_id FROM comments WHERE id = :id AND parent_comment_id IS NULL', ['id' => $commentId]);
        if (!$root) {
            throw \Cityrova\Core\Http\HttpException::notFound(__('posts.comment_not_found'));
        }
        $post = PostService::requireVisible($viewerId, (int) $root['post_id']);
        $after = Cursor::decode($cursor);
        [$shown, $params] = self::shown('r', $viewerId, 'rp');
        $rows = Database::fetchAll(
            "SELECT r.* FROM comments r WHERE r.parent_comment_id = :id AND r.id > :after AND {$shown} ORDER BY r.id LIMIT " . (self::REPLIES_PER_CALL + 1),
            ['id' => $commentId, 'after' => $after === PHP_INT_MAX ? 0 : $after] + $params
        );
        [$rows, $next] = Cursor::page($rows, self::REPLIES_PER_CALL);
        return [PostService::commentsToApi($rows, $viewerId, $post), $next];
    }

    /** SQL: this comment may be shown to the viewer. @return array{0:string,1:array<string,int>} */
    private static function shown(string $alias, int $viewerId, string $prefix): array
    {
        return [
            "({$alias}.deleted_at IS NULL AND {$alias}.moderation_status <> 'removed'
              AND EXISTS (SELECT 1 FROM users {$prefix}u WHERE {$prefix}u.id = {$alias}.user_id AND {$prefix}u.status = 'active')"
              . GraphService::notBlockedSql("{$alias}.user_id", $viewerId, $prefix . 'b') . ')',
            GraphService::notBlockedParams($viewerId, $prefix . 'b'),
        ];
    }

    // ------------------------------------------------------------------ a heart on a comment

    /** PUT/DELETE /comments/{id}/heart */
    public static function heart(int $userId, int $commentId, bool $on): array
    {
        [$shown, $params] = self::shown('c', $userId, 'hc');
        $comment = Database::fetch("SELECT c.* FROM comments c WHERE c.id = :id AND {$shown}", ['id' => $commentId] + $params);
        if (!$comment) {
            throw \Cityrova\Core\Http\HttpException::notFound(__('posts.comment_not_found'));
        }
        $post = PostService::requireVisible($userId, (int) $comment['post_id']);
        if ($on) {
            \Cityrova\Core\RateLimiter::enforce('react:' . $userId, 300, 3600);
            $new = Database::execute(
                'INSERT IGNORE INTO comment_reactions (comment_id, user_id, created_at) VALUES (:c, :u, UTC_TIMESTAMP())',
                ['c' => $commentId, 'u' => $userId]
            );
            if ($new > 0) {
                \Cityrova\Modules\Notification\NotificationService::notify((int) $comment['user_id'], 'comment_reaction', $userId, [
                    'post_id' => (int) $comment['post_id'], 'comment_id' => $commentId,
                ]);
            }
        } else {
            Database::execute('DELETE FROM comment_reactions WHERE comment_id = :c AND user_id = :u', ['c' => $commentId, 'u' => $userId]);
        }
        self::recountHearts($commentId);
        return PostService::commentsToApi([Database::fetch('SELECT * FROM comments WHERE id = :id', ['id' => $commentId])], $userId, $post)[0];
    }

    public static function recountHearts(int $commentId): void
    {
        Database::execute(
            'UPDATE comments SET reaction_count = (SELECT COUNT(*) FROM comment_reactions WHERE comment_id = :c) WHERE id = :id',
            ['c' => $commentId, 'id' => $commentId]
        );
    }

    /** @param list<int> $commentIds @return array<int,true> the ones the viewer gave a heart */
    public static function myHearts(array $commentIds, int $viewerId): array
    {
        if (!$commentIds || !$viewerId) {
            return [];
        }
        [$in, $params] = Database::in($commentIds, 'mh');
        $out = [];
        foreach (Database::fetchAll("SELECT comment_id FROM comment_reactions WHERE user_id = :v AND comment_id IN ({$in})", $params + ['v' => $viewerId]) as $r) {
            $out[(int) $r['comment_id']] = true;
        }
        return $out;
    }
}
