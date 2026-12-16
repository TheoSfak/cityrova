<?php

declare(strict_types=1);

namespace Cityrova\Modules\Club;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\RateLimiter;
use Cityrova\Core\Validator;
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\Media\MediaService;
use Cityrova\Modules\Media\MediaUrl;
use Cityrova\Modules\Notification\NotificationService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Social\UserCards;
use Cityrova\Modules\User\UserService;
use Cityrova\Support\Cursor;

/**
 * Walking clubs. Public clubs are open to join and their posts are public; private clubs
 * need approval and only active members see posts and members. Roles: admin, moderator, member.
 */
final class ClubService
{
    public static function find(int $clubId): ?array
    {
        return Database::fetch('SELECT * FROM walking_clubs WHERE id = :id', ['id' => $clubId]);
    }

    public static function findBySlug(string $slug): ?array
    {
        return Database::fetch('SELECT * FROM walking_clubs WHERE slug = :s', ['s' => $slug]);
    }

    public static function isActive(int $clubId): bool
    {
        return (bool) Database::fetchValue('SELECT 1 FROM walking_clubs WHERE id = :id AND status = \'active\'', ['id' => $clubId]);
    }

    public static function membership(int $clubId, int $userId): ?array
    {
        if (!$userId) {
            return null;
        }
        return Database::fetch(
            'SELECT * FROM walking_club_members WHERE club_id = :c AND user_id = :u',
            ['c' => $clubId, 'u' => $userId]
        );
    }

    /** Active club visible to the viewer, or 404. */
    public static function requireActive(int $clubId): array
    {
        $club = self::find($clubId);
        if (!$club || $club['status'] !== 'active') {
            throw HttpException::notFound(__('clubs.not_found'));
        }
        return $club;
    }

    public static function create(int $userId, array $input): array
    {
        $data = Validator::validate($input, [
            'name' => 'required|string|min:3|max:80',
            'description' => 'nullable|string|max:1000',
            'city_id' => 'required|int',
            'visibility' => 'in:public,private',
            'avatar_media_id' => 'nullable|int',
        ]);
        if (!CityService::isActive($data['city_id'])) {
            throw new ValidationException(['city_id' => __('validation.city')]);
        }
        if (!empty($data['avatar_media_id'])) {
            MediaService::requireOwned($userId, $data['avatar_media_id'], 'avatar_media_id');
        }
        \Cityrova\Modules\Account\EligibilityService::requireForClub($userId);
        RateLimiter::enforce('club-create:' . $userId, 5, 86400);
        $clubId = Database::transaction(static function () use ($userId, $data): int {
            $clubId = Database::insert(
                'INSERT INTO walking_clubs (slug, name, description, city_id, creator_user_id, avatar_media_id, visibility, status, member_count, created_at, updated_at)
                 VALUES (:s, :n, :d, :c, :u, :a, :v, \'active\', 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
                [
                    's' => self::uniqueSlug($data['name']),
                    'n' => $data['name'],
                    'd' => $data['description'] ?? null,
                    'c' => $data['city_id'],
                    'u' => $userId,
                    'a' => $data['avatar_media_id'] ?? null,
                    'v' => $data['visibility'] ?? 'public',
                ]
            );
            Database::insert(
                'INSERT INTO walking_club_members (club_id, user_id, role, status, requested_at, joined_at)
                 VALUES (:c, :u, \'admin\', \'active\', UTC_TIMESTAMP(), UTC_TIMESTAMP())',
                ['c' => $clubId, 'u' => $userId]
            );
            return $clubId;
        });
        return self::toApi(self::find($clubId), $userId);
    }

    public static function update(int $userId, int $clubId, array $input): array
    {
        $club = self::requireActive($clubId);
        self::requireRole($clubId, $userId, ['admin']);
        $data = Validator::validate($input, [
            'name' => 'string|min:3|max:80',
            'description' => 'nullable|string|max:1000',
            'visibility' => 'in:public,private',
            'avatar_media_id' => 'nullable|int',
        ]);
        if (!empty($data['avatar_media_id'])) {
            MediaService::requireOwned($userId, $data['avatar_media_id'], 'avatar_media_id');
        }
        if ($data) {
            $sets = [];
            $params = ['id' => $clubId];
            foreach ($data as $column => $value) {
                $sets[] = "{$column} = :{$column}";
                $params[$column] = $value;
            }
            Database::execute('UPDATE walking_clubs SET ' . implode(', ', $sets) . ', updated_at = UTC_TIMESTAMP() WHERE id = :id', $params);
            // Opening a private club admits everyone who was waiting.
            if (($data['visibility'] ?? null) === 'public' && $club['visibility'] === 'private') {
                Database::execute(
                    'UPDATE walking_club_members SET status = \'active\', joined_at = UTC_TIMESTAMP() WHERE club_id = :c AND status = \'pending\'',
                    ['c' => $clubId]
                );
                self::recount($clubId);
            }
        }
        return self::toApi(self::find($clubId), $userId);
    }

    /** @return array{0:list<array>,1:?string} */
    public static function list(int $viewerId, array $query): array
    {
        $limit = Cursor::limit($query['limit'] ?? null, 20, 50);
        // "popular": most members first; otherwise the newest first.
        $popular = ($query['sort'] ?? null) === 'popular';
        $where = ['c.status = \'active\''];
        $params = [];
        if (!$popular) {
            $where[] = 'c.id < :cursor';
            $params['cursor'] = Cursor::decode($query['cursor'] ?? null);
        } elseif ($pc = self::popularCursor($query['cursor'] ?? null)) {
            $where[] = '(c.member_count < :pc OR (c.member_count = :pc2 AND c.id < :pi))';
            $params += ['pc' => $pc[0], 'pc2' => $pc[0], 'pi' => $pc[1]];
        }
        if (!empty($query['city_id']) && ctype_digit((string) $query['city_id'])) {
            $where[] = 'c.city_id = :city';
            $params['city'] = (int) $query['city_id'];
        }
        if (!empty($query['q']) && is_string($query['q']) && mb_strlen(trim($query['q'])) >= 2) {
            $where[] = 'c.name LIKE :q';
            $params['q'] = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($query['q'])) . '%';
        }
        if (!empty($query['mine']) && $viewerId) {
            $where[] = 'EXISTS (SELECT 1 FROM walking_club_members m WHERE m.club_id = c.id AND m.user_id = :me AND m.status = \'active\')';
            $params['me'] = $viewerId;
        }
        $rows = Database::fetchAll(
            'SELECT c.* FROM walking_clubs c WHERE ' . implode(' AND ', $where)
            . ($popular ? ' ORDER BY c.member_count DESC, c.id DESC' : ' ORDER BY c.id DESC') . ' LIMIT ' . ($limit + 1),
            $params
        );
        if (!$popular) {
            [$rows, $next] = Cursor::page($rows, $limit);
        } else {
            $more = count($rows) > $limit;
            $rows = array_slice($rows, 0, $limit);
            $last = end($rows);
            $next = $more && $last ? rtrim(strtr(base64_encode('p:' . (int) $last['member_count'] . ':' . (int) $last['id']), '+/', '-_'), '=') : null;
        }
        return [array_map(static fn ($c) => self::toApi($c, $viewerId), $rows), $next];
    }

    /** @return null|array{0:int,1:int} the member count and id of the last club on the page before */
    private static function popularCursor(mixed $cursor): ?array
    {
        if (!is_string($cursor) || $cursor === '' || strlen($cursor) > 40) {
            return null;
        }
        $raw = base64_decode(strtr($cursor, '-_', '+/'), true);
        return $raw !== false && preg_match('/^p:(\d{1,10}):(\d{1,19})$/', $raw, $m) ? [(int) $m[1], (int) $m[2]] : null;
    }

    public static function show(int $viewerId, int $clubId): array
    {
        return self::toApi(self::requireActive($clubId), $viewerId);
    }

    /** @return string "active" or "pending" */
    public static function join(int $userId, int $clubId): string
    {
        $club = self::requireActive($clubId);
        $member = self::membership($clubId, $userId);
        if ($member) {
            if ($member['status'] === 'banned') {
                throw HttpException::forbidden(__('clubs.banned'));
            }
            return $member['status'];
        }
        RateLimiter::enforce('club-join:' . $userId, 30, 3600);
        $status = $club['visibility'] === 'public' ? 'active' : 'pending';
        Database::execute(
            'INSERT IGNORE INTO walking_club_members (club_id, user_id, role, status, requested_at, joined_at)
             VALUES (:c, :u, \'member\', :s, UTC_TIMESTAMP(), IF(:s2 = \'active\', UTC_TIMESTAMP(), NULL))',
            ['c' => $clubId, 'u' => $userId, 's' => $status, 's2' => $status]
        );
        if ($status === 'active') {
            self::recount($clubId);
        } else {
            foreach (self::staffIds($clubId) as $staffId) {
                NotificationService::notify($staffId, 'club_join_request', $userId, ['club_id' => $clubId, 'club_slug' => $club['slug']]);
            }
        }
        return $status;
    }

    /** Leaving as the last admin requires promoting someone first; the last member archives the club. */
    public static function leave(int $userId, int $clubId): void
    {
        $member = self::membership($clubId, $userId);
        if (!$member || $member['status'] === 'banned') {
            throw HttpException::notFound(__('clubs.not_member'));
        }
        if ($member['status'] === 'active' && $member['role'] === 'admin') {
            $otherAdmins = (int) Database::fetchValue(
                'SELECT COUNT(*) FROM walking_club_members WHERE club_id = :c AND role = \'admin\' AND status = \'active\' AND user_id <> :u',
                ['c' => $clubId, 'u' => $userId]
            );
            $others = (int) Database::fetchValue(
                'SELECT COUNT(*) FROM walking_club_members WHERE club_id = :c AND status = \'active\' AND user_id <> :u',
                ['c' => $clubId, 'u' => $userId]
            );
            if ($otherAdmins === 0 && $others > 0) {
                throw new HttpException(409, 'LAST_ADMIN', __('clubs.promote_first'));
            }
            if ($others === 0) {
                Database::execute('UPDATE walking_clubs SET status = \'archived\', updated_at = UTC_TIMESTAMP() WHERE id = :id', ['id' => $clubId]);
            }
        }
        Database::execute('DELETE FROM walking_club_members WHERE club_id = :c AND user_id = :u', ['c' => $clubId, 'u' => $userId]);
        self::recount($clubId);
    }

    /** A private club's content (posts, member list) is for its active members only. */
    public static function requireContentAccess(int $viewerId, int $clubId): array
    {
        $club = self::requireActive($clubId);
        $me = self::membership($clubId, $viewerId);
        if ($club['visibility'] === 'private' && !($me && $me['status'] === 'active')) {
            throw HttpException::forbidden(__('clubs.members_only'));
        }
        return $club;
    }

    /** @return array{0:list<array>,1:?string} */
    public static function members(int $viewerId, int $clubId, string $status, mixed $cursor, mixed $limit): array
    {
        $club = self::requireActive($clubId);
        $me = self::membership($clubId, $viewerId);
        $isMember = $me && $me['status'] === 'active';
        if ($status === 'pending') {
            self::requireRole($clubId, $viewerId, ['admin', 'moderator']);
        } elseif ($club['visibility'] === 'private' && !$isMember) {
            throw HttpException::forbidden(__('clubs.members_only'));
        }
        $status = in_array($status, ['active', 'pending'], true) ? $status : 'active';
        $limit = Cursor::limit($limit, 30, 100);
        $rows = Database::fetchAll(
            "SELECT m.user_id, m.role, m.joined_at, m.requested_at FROM walking_club_members m
             JOIN users u ON u.id = m.user_id AND u.status = 'active'
             WHERE m.club_id = :c AND m.status = :s AND m.user_id < :cursor"
            . GraphService::notBlockedSql('m.user_id', $viewerId) .
            ' ORDER BY m.user_id DESC LIMIT ' . ($limit + 1),
            ['c' => $clubId, 's' => $status, 'cursor' => Cursor::decode($cursor)] + GraphService::notBlockedParams($viewerId)
        );
        [$rows, $next] = Cursor::page($rows, $limit, 'user_id');
        $cards = UserCards::load(array_map(static fn ($r) => (int) $r['user_id'], $rows));
        $items = [];
        foreach ($rows as $r) {
            if (isset($cards[(int) $r['user_id']])) {
                $items[] = ['user' => $cards[(int) $r['user_id']], 'role' => $r['role'], 'since' => iso8601($r['joined_at'] ?? $r['requested_at'])];
            }
        }
        return [$items, $next];
    }

    public static function approve(int $actorId, int $clubId, int $userId): void
    {
        $club = self::requireActive($clubId);
        self::requireRole($clubId, $actorId, ['admin', 'moderator']);
        $updated = Database::execute(
            'UPDATE walking_club_members SET status = \'active\', joined_at = UTC_TIMESTAMP() WHERE club_id = :c AND user_id = :u AND status = \'pending\'',
            ['c' => $clubId, 'u' => $userId]
        );
        if ($updated === 0) {
            throw HttpException::notFound(__('clubs.request_not_found'));
        }
        self::recount($clubId);
        NotificationService::notify($userId, 'club_join_approved', $actorId, ['club_id' => $clubId, 'club_slug' => $club['slug']]);
    }

    public static function setRole(int $actorId, int $clubId, int $userId, string $role): void
    {
        self::requireActive($clubId);
        self::requireRole($clubId, $actorId, ['admin']);
        if (!in_array($role, ['admin', 'moderator', 'member'], true)) {
            throw new ValidationException(['role' => __('validation.in')]);
        }
        $member = self::membership($clubId, $userId);
        if (!$member || $member['status'] !== 'active') {
            throw HttpException::notFound(__('clubs.not_member'));
        }
        if ($member['role'] === 'admin' && $role !== 'admin' && self::adminCount($clubId) <= 1) {
            throw new HttpException(409, 'LAST_ADMIN', __('clubs.promote_first'));
        }
        Database::execute(
            'UPDATE walking_club_members SET role = :r WHERE club_id = :c AND user_id = :u',
            ['r' => $role, 'c' => $clubId, 'u' => $userId]
        );
    }

    /** Removes (or bans) a member or declines a pending request. Moderators cannot touch admins. */
    public static function removeMember(int $actorId, int $clubId, int $userId, bool $ban): void
    {
        self::requireActive($clubId);
        $actor = self::requireRole($clubId, $actorId, ['admin', 'moderator']);
        $member = self::membership($clubId, $userId);
        if (!$member || $userId === $actorId) {
            throw HttpException::notFound(__('clubs.not_member'));
        }
        if ($member['role'] !== 'member' && $actor['role'] !== 'admin') {
            throw HttpException::forbidden(__('clubs.staff_only'));
        }
        if ($member['role'] === 'admin' && self::adminCount($clubId) <= 1) {
            throw new HttpException(409, 'LAST_ADMIN', __('clubs.promote_first'));
        }
        if ($ban) {
            Database::execute(
                'UPDATE walking_club_members SET status = \'banned\', role = \'member\' WHERE club_id = :c AND user_id = :u',
                ['c' => $clubId, 'u' => $userId]
            );
        } else {
            Database::execute('DELETE FROM walking_club_members WHERE club_id = :c AND user_id = :u', ['c' => $clubId, 'u' => $userId]);
        }
        self::recount($clubId);
    }

    // ------------------------------------------------------------------ deleting a club

    public const DELETE_REASON_MIN = 5;
    public const DELETE_REASON_MAX = 500;

    /** The club's creator, still one of its active admins: the only member who may delete it. */
    public static function isCreator(array $club, int $userId): bool
    {
        if (!$userId || (int) ($club['creator_user_id'] ?? 0) !== $userId) {
            return false;
        }
        $me = self::membership((int) $club['id'], $userId);
        return $me !== null && $me['status'] === 'active' && $me['role'] === 'admin';
    }

    /** What deleting the club takes with it, counted, for the warnings shown before (creator only). */
    public static function deletionPreview(int $userId, int $clubId): array
    {
        $club = self::requireActive($clubId);
        if (!self::isCreator($club, $userId)) {
            throw HttpException::forbidden(__('clubs.creator_only'));
        }
        return ['name' => $club['name']] + self::deletionCounts($club);
    }

    /**
     * Counts of what goes with the club. notify: the people told it is gone (the active members,
     * the creator left out when the creator deletes it; admin deletions add the creator back).
     */
    public static function deletionCounts(array $club): array
    {
        $c = ['c' => (int) $club['id']];
        $count = static fn (string $sql, array $p = []): int => (int) Database::fetchValue($sql, ($p ?: $c));
        $members = $count('SELECT COUNT(*) FROM walking_club_members WHERE club_id = :c AND status = \'active\'');
        $creatorIsMember = $club['creator_user_id'] !== null && (bool) Database::fetchValue(
            'SELECT 1 FROM walking_club_members WHERE club_id = :c AND user_id = :u AND status = \'active\'',
            ['c' => (int) $club['id'], 'u' => (int) $club['creator_user_id']]
        );
        return [
            'members' => $members,
            'notify' => max(0, $members - ($creatorIsMember ? 1 : 0)),
            'pending' => $count('SELECT COUNT(*) FROM walking_club_members WHERE club_id = :c AND status = \'pending\''),
            'posts' => $count('SELECT COUNT(*) FROM posts WHERE club_id = :c AND deleted_at IS NULL'),
            'comments' => $count('SELECT COUNT(*) FROM comments k JOIN posts p ON p.id = k.post_id WHERE p.club_id = :c AND k.deleted_at IS NULL AND p.deleted_at IS NULL'),
            'photos' => $count('SELECT COUNT(DISTINCT pm.media_id) FROM post_media pm JOIN posts p ON p.id = pm.post_id WHERE p.club_id = :c AND p.deleted_at IS NULL'),
            'challenges' => $count('SELECT COUNT(*) FROM challenges WHERE club_id = :c'),
            'walks' => $count('SELECT COUNT(*) FROM walk_events WHERE club_id = :c AND status = \'scheduled\' AND ends_at > UTC_TIMESTAMP()'),
        ];
    }

    /**
     * The creator deletes their club, after typing its name. Members are told it is gone.
     * @return array the counts of what went
     */
    public static function deleteByCreator(int $userId, int $clubId, array $input): array
    {
        $club = self::requireActive($clubId);
        if (!self::isCreator($club, $userId)) {
            throw HttpException::forbidden(__('clubs.creator_only'));
        }
        $typed = is_string($input['confirm_name'] ?? null) ? $input['confirm_name'] : '';
        if (self::foldName($typed) === '' || self::foldName($typed) !== self::foldName((string) $club['name'])) {
            throw new ValidationException(['confirm_name' => __('clubs.confirm_name')]);
        }
        RateLimiter::enforce('club-delete:' . $userId, 10, 86400);
        return self::destroy($club, $userId, 'club_deleted', null);
    }

    /**
     * The admin panel deletes a club (active, archived or removed by moderation) with a reason the creator
     * and the members are told; it goes in the audit log, and the club's open reports are closed.
     */
    public static function deleteByAdmin(int $adminId, int $clubId, string $reason, ?string $ip = null): array
    {
        $club = self::find($clubId);
        if (!$club) {
            throw HttpException::notFound(__('clubs.not_found'));
        }
        $reason = trim((string) preg_replace('/\s+/u', ' ', $reason));
        if (mb_strlen($reason) < self::DELETE_REASON_MIN || mb_strlen($reason) > self::DELETE_REASON_MAX) {
            throw new ValidationException(['reason' => __('clubs.reason_required', ['min' => self::DELETE_REASON_MIN, 'max' => self::DELETE_REASON_MAX])]);
        }
        Database::execute(
            'UPDATE user_reports SET status = \'actioned\', resolved_at = UTC_TIMESTAMP(), resolved_by = :m
             WHERE target_type = \'club\' AND target_id = :i AND status = \'open\'',
            ['m' => $adminId, 'i' => $clubId]
        );
        return self::destroy($club, $adminId, 'club_removed', $reason, $ip);
    }

    /**
     * Deletes the club for good. With it go its memberships and requests, its posts (with their comments,
     * reactions, bookmarks and photos), its challenges and the club's picture. Its group walks stay with
     * the people who joined them: a members-only walk becomes a private one (participants keep it,
     * chat included), and every walk loses the club link. The people told are notified after the delete.
     */
    private static function destroy(array $club, int $actorId, string $type, ?string $reason, ?string $ip = null): array
    {
        $clubId = (int) $club['id'];
        $counts = self::deletionCounts($club);
        $creatorId = $club['creator_user_id'] !== null ? (int) $club['creator_user_id'] : null;
        $recipients = array_map('intval', array_column(Database::fetchAll(
            'SELECT user_id FROM walking_club_members WHERE club_id = :c AND status = \'active\'',
            ['c' => $clubId]
        ), 'user_id'));
        if ($type === 'club_removed' && $creatorId !== null) {
            $recipients[] = $creatorId; // told even if they had left the club
        } else {
            $recipients = array_values(array_diff($recipients, [$actorId]));
        }
        $recipients = array_values(array_unique($recipients));
        // Photos only these posts use, and the club's own picture; files go once the rows are gone.
        $media = array_map('intval', array_column(Database::fetchAll(
            'SELECT DISTINCT pm.media_id FROM post_media pm JOIN posts p ON p.id = pm.post_id
             WHERE p.club_id = :c AND NOT EXISTS (
                SELECT 1 FROM post_media o JOIN posts op ON op.id = o.post_id
                WHERE o.media_id = pm.media_id AND (op.club_id IS NULL OR op.club_id <> :c2))',
            ['c' => $clubId, 'c2' => $clubId]
        ), 'media_id'));
        if ($club['avatar_media_id'] !== null && !Database::fetchValue(
            'SELECT 1 FROM walking_clubs WHERE avatar_media_id = :m AND id <> :c',
            ['m' => (int) $club['avatar_media_id'], 'c' => $clubId]
        )) {
            $media[] = (int) $club['avatar_media_id'];
        }
        Database::transaction(static function () use ($clubId): void {
            Database::execute(
                'UPDATE walk_events SET visibility = \'private\', updated_at = UTC_TIMESTAMP() WHERE club_id = :c AND visibility = \'club\'',
                ['c' => $clubId]
            );
            Database::execute('UPDATE walk_events SET club_id = NULL WHERE club_id = :c', ['c' => $clubId]);
            // Cascades: members and requests, posts (comments, reactions, photos' links, bookmarks), challenges.
            Database::execute('DELETE FROM walking_clubs WHERE id = :id', ['id' => $clubId]);
        });
        MediaService::purge(array_values(array_unique($media)));
        \Cityrova\Modules\Share\OgImageService::forget('club', $clubId);
        $payload = ['title' => (string) $club['name']] + ($reason !== null ? ['reason' => $reason] : []);
        foreach ($recipients as $userId) {
            // No actor: the news reaches every member, whoever they have blocked.
            NotificationService::notify($userId, $type, null, $payload);
        }
        \Cityrova\Modules\Admin\AuditLog::record($actorId, $type === 'club_removed' ? 'club.delete' : 'club.delete_own', 'club', $clubId, [
            'name' => (string) $club['name'],
            'slug' => (string) $club['slug'],
            'status' => (string) $club['status'],
            'creator_user_id' => $creatorId,
        ] + $counts + ($reason !== null ? ['reason' => $reason] : []), $ip);
        return $counts + ['notified' => count($recipients)];
    }

    /** A club name as typed to confirm a delete: case and spacing do not matter. */
    private static function foldName(string $name): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));
    }

    public static function recount(int $clubId): void
    {
        Database::execute(
            'UPDATE walking_clubs SET member_count = (SELECT COUNT(*) FROM walking_club_members WHERE club_id = :c AND status = \'active\') WHERE id = :id',
            ['c' => $clubId, 'id' => $clubId]
        );
    }

    public static function toApi(array $club, int $viewerId): array
    {
        $city = CityService::find((int) $club['city_id']);
        $avatar = null;
        if ($club['avatar_media_id']) {
            $media = MediaService::find((int) $club['avatar_media_id']);
            $avatar = $media && $media['status'] === 'ready' ? MediaUrl::sign((int) $media['id'], 'thumb') : null;
        }
        $me = self::membership((int) $club['id'], $viewerId);
        return [
            'id' => (int) $club['id'],
            'slug' => $club['slug'],
            'name' => $club['name'],
            'description' => $club['description'],
            'city' => $city ? CityService::toApi($city) : null,
            'visibility' => $club['visibility'],
            'member_count' => (int) $club['member_count'],
            'avatar_url' => $avatar,
            'membership' => $me && $me['status'] !== 'banned' ? ['role' => $me['role'], 'status' => $me['status']] : null,
            // Only the creator, while still an admin of it, may delete the club.
            'can_delete' => $me !== null && $me['status'] === 'active' && $me['role'] === 'admin'
                && (int) ($club['creator_user_id'] ?? 0) === $viewerId,
            'web_url' => absolute_url('/clubs/' . $club['slug']),
            'created_at' => iso8601($club['created_at']),
        ];
    }

    /** @return list<int> active admins and moderators */
    public static function staffIds(int $clubId): array
    {
        return array_map('intval', array_column(Database::fetchAll(
            'SELECT user_id FROM walking_club_members WHERE club_id = :c AND status = \'active\' AND role IN (\'admin\',\'moderator\')',
            ['c' => $clubId]
        ), 'user_id'));
    }

    private static function requireRole(int $clubId, int $userId, array $roles): array
    {
        $member = self::membership($clubId, $userId);
        if (!$member || $member['status'] !== 'active' || !in_array($member['role'], $roles, true)) {
            throw HttpException::forbidden(__('clubs.staff_only'));
        }
        return $member;
    }

    private static function adminCount(int $clubId): int
    {
        return (int) Database::fetchValue(
            'SELECT COUNT(*) FROM walking_club_members WHERE club_id = :c AND role = \'admin\' AND status = \'active\'',
            ['c' => $clubId]
        );
    }

    private static function uniqueSlug(string $name): string
    {
        $base = strtolower(UserService::transliterate($name));
        $base = trim((string) preg_replace('/[^a-z0-9]+/', '-', $base), '-');
        $base = substr($base !== '' ? $base : 'club', 0, 70);
        $slug = $base;
        for ($i = 2; Database::fetchValue('SELECT 1 FROM walking_clubs WHERE slug = :s', ['s' => $slug]); $i++) {
            $slug = $base . '-' . ($i < 20 ? $i : bin2hex(random_bytes(3)));
        }
        return $slug;
    }
}
