<?php

declare(strict_types=1);

namespace Cityrova\Modules\Post;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\RateLimiter;
use Cityrova\Core\Validator;
use Cityrova\Modules\Club\ClubService;
use Cityrova\Modules\Event\EventService;
use Cityrova\Modules\Media\MediaService;
use Cityrova\Modules\Notification\NotificationService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Social\UserCards;
use Cityrova\Modules\Walk\WalkPostService;
use Cityrova\Support\Cursor;

/** Posts, reactions, comments, saved posts and feeds. Every read goes through PostVisibility. */
final class PostService
{
    public const VISIBILITIES = ['public', 'followers', 'buddies', 'private'];
    public const REACTIONS = ['like', 'kudos', 'fire', 'heart'];
    private const MAX_MEDIA = 10;

    public static function create(int $userId, array $input): array
    {
        $data = Validator::validate($input, [
            'text' => 'nullable|string|max:2000',
            'visibility' => 'in:' . implode(',', self::VISIBILITIES),
            'club_id' => 'nullable|int',
            'post_type' => 'in:text,photo,club_announcement',
        ]);
        $mediaIds = self::mediaIds($input['media_ids'] ?? []);
        $text = isset($data['text']) ? trim((string) $data['text']) : '';
        if ($text === '' && !$mediaIds) {
            throw new ValidationException(['text' => __('posts.empty')]);
        }

        $clubId = $data['club_id'] ?? null;
        $type = $mediaIds ? 'photo' : 'text';
        if ($clubId !== null) {
            $member = ClubService::membership($clubId, $userId);
            if (!$member || $member['status'] !== 'active' || !ClubService::isActive($clubId)) {
                throw HttpException::forbidden(__('clubs.members_only'));
            }
            if (($data['post_type'] ?? null) === 'club_announcement') {
                if (!in_array($member['role'], ['admin', 'moderator'], true)) {
                    throw HttpException::forbidden(__('clubs.staff_only'));
                }
                $type = 'club_announcement';
            }
            $visibility = 'club';
        } else {
            if (($data['post_type'] ?? null) === 'club_announcement') {
                throw new ValidationException(['post_type' => __('validation.in')]);
            }
            $visibility = $data['visibility'] ?? (string) (Database::fetchValue(
                'SELECT default_post_visibility FROM user_privacy_settings WHERE user_id = :u',
                ['u' => $userId]
            ) ?? 'followers');
        }

        foreach ($mediaIds as $mediaId) {
            MediaService::requireOwned($userId, $mediaId);
        }
        if (MediaService::attached($mediaIds)) {
            throw new ValidationException(['media_ids' => __('media.already_used')]);
        }
        RateLimiter::enforce('post-create:' . $userId, 30, 3600);

        $postId = Database::transaction(static function () use ($userId, $clubId, $type, $text, $visibility, $mediaIds): int {
            $postId = Database::insert(
                'INSERT INTO posts (user_id, club_id, post_type, text_content, visibility, created_at, updated_at)
                 VALUES (:u, :c, :t, :x, :v, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
                ['u' => $userId, 'c' => $clubId, 't' => $type, 'x' => $text !== '' ? $text : null, 'v' => $visibility]
            );
            foreach ($mediaIds as $i => $mediaId) {
                Database::insert(
                    'INSERT INTO post_media (post_id, media_id, sort_order) VALUES (:p, :m, :o)',
                    ['p' => $postId, 'm' => $mediaId, 'o' => $i]
                );
            }
            return $postId;
        });
        return self::show($userId, $postId);
    }

    public static function update(int $userId, int $postId, array $input): array
    {
        $post = self::requireOwn($userId, $postId);
        $data = Validator::validate($input, [
            'text' => 'nullable|string|max:2000',
            'visibility' => 'in:' . implode(',', self::VISIBILITIES),
        ]);
        $sets = [];
        $params = ['id' => $postId];
        if (array_key_exists('text', $data)) {
            $text = trim((string) $data['text']);
            $hasMedia = (bool) Database::fetchValue('SELECT 1 FROM post_media WHERE post_id = :p LIMIT 1', ['p' => $postId]);
            if ($text === '' && !$hasMedia) {
                throw new ValidationException(['text' => __('posts.empty')]);
            }
            $sets[] = 'text_content = :x';
            $params['x'] = $text !== '' ? $text : null;
        }
        if (isset($data['visibility'])) {
            if ($post['club_id'] !== null) {
                throw new ValidationException(['visibility' => __('posts.club_visibility_fixed')]);
            }
            $sets[] = 'visibility = :v';
            $params['v'] = $data['visibility'];
        }
        if ($sets) {
            Database::execute('UPDATE posts SET ' . implode(', ', $sets) . ', updated_at = UTC_TIMESTAMP() WHERE id = :id', $params);
        }
        return self::show($userId, $postId);
    }

    /** Owner deletes a post: soft-deletes the row and erases its photos for good. */
    public static function delete(int $userId, int $postId): void
    {
        self::requireOwn($userId, $postId);
        $mediaIds = array_map('intval', array_column(
            Database::fetchAll('SELECT media_id FROM post_media WHERE post_id = :p', ['p' => $postId]),
            'media_id'
        ));
        // Releasing session_id lets the owner share that walk again later.
        Database::execute('UPDATE posts SET deleted_at = UTC_TIMESTAMP(), session_id = NULL, updated_at = UTC_TIMESTAMP() WHERE id = :id', ['id' => $postId]);
        MediaService::purge($mediaIds);
    }

    /** A visible post row or null. */
    public static function findVisible(int $viewerId, int $postId): ?array
    {
        [$vis, $params] = PostVisibility::where($viewerId);
        return Database::fetch("SELECT p.* FROM posts p WHERE p.id = :id AND {$vis}", $params + ['id' => $postId]);
    }

    public static function requireVisible(int $viewerId, int $postId): array
    {
        return self::findVisible($viewerId, $postId) ?? throw HttpException::notFound(__('posts.not_found'));
    }

    public static function show(int $viewerId, int $postId): array
    {
        return self::hydrate([self::requireVisible($viewerId, $postId)], $viewerId)[0];
    }

    // ------------------------------------------------------------------ reactions

    public static function react(int $userId, int $postId, string $type): array
    {
        if (!in_array($type, self::REACTIONS, true)) {
            throw new ValidationException(['type' => __('validation.in')]);
        }
        $post = self::requireVisible($userId, $postId);
        RateLimiter::enforce('react:' . $userId, 300, 3600);
        $inserted = Database::execute(
            'INSERT INTO post_reactions (post_id, user_id, reaction_type, created_at) VALUES (:p, :u, :t, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE reaction_type = VALUES(reaction_type)',
            ['p' => $postId, 'u' => $userId, 't' => $type]
        );
        self::recountReactions($postId);
        if ($inserted === 1) { // 1 = new row, 2 = changed type
            NotificationService::notify((int) $post['user_id'], 'post_reaction', $userId, ['post_id' => $postId, 'reaction' => $type]);
        }
        return self::show($userId, $postId);
    }

    public static function unreact(int $userId, int $postId): array
    {
        self::requireVisible($userId, $postId);
        Database::execute('DELETE FROM post_reactions WHERE post_id = :p AND user_id = :u', ['p' => $postId, 'u' => $userId]);
        self::recountReactions($postId);
        return self::show($userId, $postId);
    }

    private static function recountReactions(int $postId): void
    {
        Database::execute(
            'UPDATE posts SET reaction_count = (SELECT COUNT(*) FROM post_reactions WHERE post_id = :p) WHERE id = :id',
            ['p' => $postId, 'id' => $postId]
        );
    }

    // ------------------------------------------------------------------ comments

    public static function comment(int $userId, int $postId, array $input): array
    {
        $post = self::requireVisible($userId, $postId);
        $data = Validator::validate($input, [
            'body' => 'required|string|min:1|max:1000',
            'parent_comment_id' => 'nullable|int',
        ]);
        $parent = null;
        if (!empty($data['parent_comment_id'])) {
            $parent = Database::fetch(
                'SELECT * FROM comments WHERE id = :id AND post_id = :p AND deleted_at IS NULL AND moderation_status <> \'removed\'',
                ['id' => $data['parent_comment_id'], 'p' => $postId]
            );
            if (!$parent) {
                throw new ValidationException(['parent_comment_id' => __('posts.comment_not_found')]);
            }
        }
        RateLimiter::enforce('comment:' . $userId, 60, 600);
        $commentId = Database::insert(
            'INSERT INTO comments (post_id, user_id, parent_comment_id, body, created_at) VALUES (:p, :u, :pc, :b, UTC_TIMESTAMP())',
            ['p' => $postId, 'u' => $userId, 'pc' => $parent ? (int) $parent['id'] : null, 'b' => $data['body']]
        );
        self::recountComments($postId);
        NotificationService::notify((int) $post['user_id'], 'post_comment', $userId, ['post_id' => $postId, 'comment_id' => $commentId]);
        if ($parent && (int) $parent['user_id'] !== (int) $post['user_id']) {
            NotificationService::notify((int) $parent['user_id'], 'comment_reply', $userId, ['post_id' => $postId, 'comment_id' => $commentId]);
        }
        $row = Database::fetch('SELECT * FROM comments WHERE id = :id', ['id' => $commentId]);
        return self::commentsToApi([$row], $userId, $post)[0];
    }

    /** Newest first. @return array{0:list<array>,1:?string} */
    public static function comments(int $viewerId, int $postId, mixed $cursor, mixed $limit): array
    {
        $post = self::requireVisible($viewerId, $postId);
        $limit = Cursor::limit($limit, 30, 100);
        $rows = Database::fetchAll(
            "SELECT c.* FROM comments c JOIN users u ON u.id = c.user_id AND u.status = 'active'
             WHERE c.post_id = :p AND c.id < :c AND c.deleted_at IS NULL AND c.moderation_status <> 'removed'"
            . GraphService::notBlockedSql('c.user_id', $viewerId) .
            ' ORDER BY c.id DESC LIMIT ' . ($limit + 1),
            ['p' => $postId, 'c' => Cursor::decode($cursor)] + GraphService::notBlockedParams($viewerId)
        );
        [$rows, $next] = Cursor::page($rows, $limit);
        return [self::commentsToApi($rows, $viewerId, $post), $next];
    }

    /**
     * Only the author may edit a comment, while they can still see the post. Editing sends no
     * notification; the comment shows "edited". A report keeps the text as it was (ReportService).
     */
    public static function editComment(int $userId, int $commentId, array $input): array
    {
        $comment = Database::fetch(
            "SELECT * FROM comments WHERE id = :id AND deleted_at IS NULL AND moderation_status <> 'removed'",
            ['id' => $commentId]
        );
        if (!$comment || (int) $comment['user_id'] !== $userId) {
            throw HttpException::notFound(__('posts.comment_not_found'));
        }
        $post = self::requireVisible($userId, (int) $comment['post_id']);
        $data = Validator::validate($input, ['body' => 'required|string|min:1|max:1000']);
        if ($data['body'] !== $comment['body']) {
            RateLimiter::enforce('comment-edit:' . $userId, 60, 600);
            Database::execute(
                'UPDATE comments SET body = :b, edited_at = UTC_TIMESTAMP() WHERE id = :id',
                ['b' => $data['body'], 'id' => $commentId]
            );
        }
        $row = Database::fetch('SELECT * FROM comments WHERE id = :id', ['id' => $commentId]);
        return self::commentsToApi([$row], $userId, $post)[0];
    }

    /** The comment author or the post owner may delete a comment. */
    public static function deleteComment(int $userId, int $commentId): void
    {
        $comment = Database::fetch(
            'SELECT c.*, p.user_id AS post_owner FROM comments c JOIN posts p ON p.id = c.post_id WHERE c.id = :id AND c.deleted_at IS NULL',
            ['id' => $commentId]
        );
        if (!$comment || ((int) $comment['user_id'] !== $userId && (int) $comment['post_owner'] !== $userId)) {
            throw HttpException::notFound(__('posts.comment_not_found'));
        }
        Database::execute('UPDATE comments SET deleted_at = UTC_TIMESTAMP() WHERE id = :id', ['id' => $commentId]);
        self::recountComments((int) $comment['post_id']);
    }

    public static function recountComments(int $postId): void
    {
        Database::execute(
            'UPDATE posts SET comment_count = (SELECT COUNT(*) FROM comments WHERE post_id = :p AND deleted_at IS NULL AND moderation_status <> \'removed\') WHERE id = :id',
            ['p' => $postId, 'id' => $postId]
        );
    }

    private static function commentsToApi(array $rows, int $viewerId, array $post): array
    {
        $authors = UserCards::load(array_map(static fn ($r) => (int) $r['user_id'], $rows));
        return array_map(static fn (array $c): array => [
            'id' => (int) $c['id'],
            'post_id' => (int) $c['post_id'],
            'parent_comment_id' => $c['parent_comment_id'] !== null ? (int) $c['parent_comment_id'] : null,
            'author' => $authors[(int) $c['user_id']] ?? UserCards::unknown((int) $c['user_id']),
            'body' => $c['body'],
            'created_at' => iso8601($c['created_at']),
            'edited_at' => iso8601($c['edited_at'] ?? null),
            'can_edit' => $viewerId === (int) $c['user_id'],
            'can_delete' => $viewerId === (int) $c['user_id'] || $viewerId === (int) $post['user_id'],
        ], $rows);
    }

    // ------------------------------------------------------------------ saved posts

    public static function save(int $userId, int $postId): void
    {
        self::requireVisible($userId, $postId);
        Database::execute(
            'INSERT IGNORE INTO saved_posts (user_id, post_id, created_at) VALUES (:u, :p, UTC_TIMESTAMP())',
            ['u' => $userId, 'p' => $postId]
        );
    }

    public static function unsave(int $userId, int $postId): void
    {
        Database::execute('DELETE FROM saved_posts WHERE user_id = :u AND post_id = :p', ['u' => $userId, 'p' => $postId]);
    }

    // ------------------------------------------------------------------ feeds

    /** Own posts, people I follow, and my clubs; muted users hidden. */
    public static function homeFeed(int $userId, mixed $cursor, mixed $limit): array
    {
        return self::feed($userId, '(p.user_id = :me1
                OR (p.club_id IS NULL AND p.user_id IN (SELECT followed_user_id FROM user_follows WHERE follower_user_id = :me2 AND status = \'accepted\'))
                OR p.club_id IN (SELECT club_id FROM walking_club_members WHERE user_id = :me3 AND status = \'active\'))
            AND p.user_id NOT IN (SELECT muted_user_id FROM user_mutes WHERE muter_user_id = :me4)',
            ['me1' => $userId, 'me2' => $userId, 'me3' => $userId, 'me4' => $userId], $cursor, $limit);
    }

    /** Public posts from public profiles (optionally of one city). Works for anonymous viewers. */
    public static function publicFeed(int $viewerId, ?int $cityId, mixed $cursor, mixed $limit): array
    {
        $where = 'p.club_id IS NULL AND p.visibility = \'public\'
            AND EXISTS (SELECT 1 FROM user_profiles ap WHERE ap.user_id = p.user_id AND ap.profile_visibility = \'public\''
            . ($cityId ? ' AND ap.city_id = :city' : '') . ')';
        $params = $cityId ? ['city' => $cityId] : [];
        if ($viewerId) {
            $where .= ' AND p.user_id NOT IN (SELECT muted_user_id FROM user_mutes WHERE muter_user_id = :me)';
            $params['me'] = $viewerId;
        }
        return self::feed($viewerId, $where, $params, $cursor, $limit);
    }

    public static function userFeed(int $viewerId, int $userId, mixed $cursor, mixed $limit): array
    {
        GraphService::requireTarget($viewerId, $userId);
        return self::feed($viewerId, 'p.user_id = :author AND p.club_id IS NULL', ['author' => $userId], $cursor, $limit);
    }

    public static function clubFeed(int $viewerId, int $clubId, mixed $cursor, mixed $limit): array
    {
        return self::feed($viewerId, 'p.club_id = :club', ['club' => $clubId], $cursor, $limit);
    }

    public static function savedFeed(int $userId, mixed $cursor, mixed $limit): array
    {
        return self::feed($userId, 'p.id IN (SELECT post_id FROM saved_posts WHERE user_id = :me)', ['me' => $userId], $cursor, $limit);
    }

    /** @return array{0:list<array>,1:?string} */
    private static function feed(int $viewerId, string $where, array $params, mixed $cursor, mixed $limit): array
    {
        $limit = Cursor::limit($limit, 20, 50);
        [$vis, $visParams] = PostVisibility::where($viewerId);
        $rows = Database::fetchAll(
            "SELECT p.* FROM posts p WHERE p.id < :cursor AND {$where} AND {$vis} ORDER BY p.id DESC LIMIT " . ($limit + 1),
            $params + $visParams + ['cursor' => Cursor::decode($cursor)]
        );
        [$rows, $next] = Cursor::page($rows, $limit);
        return [self::hydrate($rows, $viewerId), $next];
    }

    // ------------------------------------------------------------------ hydration

    /** Turns post rows into API objects with batched lookups (no N+1). */
    public static function hydrate(array $rows, int $viewerId): array
    {
        if (!$rows) {
            return [];
        }
        $postIds = array_map(static fn ($r) => (int) $r['id'], $rows);
        [$in, $inParams] = Database::in($postIds, 'hp');

        $authors = UserCards::load(array_map(static fn ($r) => (int) $r['user_id'], $rows));

        $media = [];
        foreach (Database::fetchAll(
            "SELECT pm.post_id, pm.added_by_user_id, m.* FROM post_media pm JOIN media_files m ON m.id = pm.media_id AND m.deleted_at IS NULL
             WHERE pm.post_id IN ({$in}) AND m.status <> 'failed' ORDER BY pm.post_id, pm.sort_order",
            $inParams
        ) as $m) {
            $media[(int) $m['post_id']][] = MediaService::toApi($m) + [
                'added_by' => $m['added_by_user_id'] !== null ? (int) $m['added_by_user_id'] : null,
            ];
        }

        $reactions = [];
        foreach (Database::fetchAll(
            "SELECT post_id, reaction_type, COUNT(*) AS n FROM post_reactions WHERE post_id IN ({$in}) GROUP BY post_id, reaction_type",
            $inParams
        ) as $r) {
            $reactions[(int) $r['post_id']][$r['reaction_type']] = (int) $r['n'];
        }

        $mine = [];
        $saved = [];
        if ($viewerId) {
            foreach (Database::fetchAll(
                "SELECT post_id, reaction_type FROM post_reactions WHERE user_id = :v AND post_id IN ({$in})",
                $inParams + ['v' => $viewerId]
            ) as $r) {
                $mine[(int) $r['post_id']] = $r['reaction_type'];
            }
            foreach (Database::fetchAll(
                "SELECT post_id FROM saved_posts WHERE user_id = :v AND post_id IN ({$in})",
                $inParams + ['v' => $viewerId]
            ) as $r) {
                $saved[(int) $r['post_id']] = true;
            }
        }

        $clubIds = array_values(array_filter(array_map(static fn ($r) => (int) $r['club_id'], $rows)));
        $clubs = [];
        if ($clubIds) {
            [$cin, $cparams] = Database::in($clubIds, 'hc');
            foreach (Database::fetchAll("SELECT id, slug, name FROM walking_clubs WHERE id IN ({$cin})", $cparams) as $c) {
                $clubs[(int) $c['id']] = ['id' => (int) $c['id'], 'slug' => $c['slug'], 'name' => $c['name']];
            }
        }

        $walks = EventService::summaries(array_map(static fn ($r) => (int) ($r['walk_event_id'] ?? 0), $rows), $viewerId);
        $recorded = WalkPostService::blocks($rows, $viewerId);

        return array_map(static function (array $p) use ($authors, $media, $reactions, $mine, $saved, $clubs, $walks, $recorded, $viewerId): array {
            $id = (int) $p['id'];
            return [
                'id' => $id,
                'type' => $p['post_type'],
                'author' => $authors[(int) $p['user_id']] ?? UserCards::unknown((int) $p['user_id']),
                'club' => $p['club_id'] !== null ? ($clubs[(int) $p['club_id']] ?? null) : null,
                'text' => $p['text_content'],
                'media' => $media[$id] ?? [],
                'walk_event' => $p['walk_event_id'] !== null ? ($walks[(int) $p['walk_event_id']] ?? null) : null,
                'walk' => $recorded[$id] ?? null,
                'achievement' => $p['achievement_code'] ?? null,
                'visibility' => $p['visibility'],
                'reaction_count' => (int) $p['reaction_count'],
                'reactions' => (object) ($reactions[$id] ?? []),
                'my_reaction' => $mine[$id] ?? null,
                'comment_count' => (int) $p['comment_count'],
                'saved' => isset($saved[$id]),
                'is_mine' => $viewerId === (int) $p['user_id'],
                'created_at' => iso8601($p['created_at']),
                'edited' => $p['updated_at'] !== $p['created_at'] && $p['updated_at'] > $p['created_at'],
            ];
        }, $rows);
    }

    // ------------------------------------------------------------------ helpers

    private static function requireOwn(int $userId, int $postId): array
    {
        $post = Database::fetch(
            'SELECT * FROM posts WHERE id = :id AND user_id = :u AND deleted_at IS NULL AND moderation_status <> \'removed\'',
            ['id' => $postId, 'u' => $userId]
        );
        return $post ?? throw HttpException::notFound(__('posts.not_found'));
    }

    /** @return list<int> */
    private static function mediaIds(mixed $value): array
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }
        if (!is_array($value)) {
            throw new ValidationException(['media_ids' => __('validation.format')]);
        }
        $ids = [];
        foreach ($value as $id) {
            if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
                throw new ValidationException(['media_ids' => __('validation.format')]);
            }
            $ids[] = (int) $id;
        }
        $ids = array_values(array_unique($ids));
        if (count($ids) > self::MAX_MEDIA) {
            throw new ValidationException(['media_ids' => __('posts.too_many_photos', ['max' => self::MAX_MEDIA])]);
        }
        return $ids;
    }
}
