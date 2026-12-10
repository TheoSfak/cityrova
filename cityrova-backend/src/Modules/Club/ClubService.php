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
