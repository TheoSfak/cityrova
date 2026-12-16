<?php

declare(strict_types=1);

namespace Cityrova\Web\Controllers\Admin;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\Session;
use Cityrova\Core\View;
use Cityrova\Modules\Account\AccountDeletionService;
use Cityrova\Modules\Admin\AuditLog;
use Cityrova\Modules\Admin\RoleService;
use Cityrova\Modules\Auth\TokenService;
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\Social\PeopleSearch;
use Cityrova\Modules\User\UserService;

final class UserController
{
    private const PER_PAGE = 30;

    public function index(Request $request): Response
    {
        $f = $this->filter($request);
        $whereSql = $f['whereSql'];
        $params = $f['params'];
        $order = $f['order'];
        $page = max(1, (int) ($request->query['page'] ?? 1));

        $total = (int) Database::fetchValue("SELECT COUNT(*) FROM users u LEFT JOIN user_profiles p ON p.user_id = u.id WHERE {$whereSql}", $params);
        $users = Database::fetchAll(
            "SELECT u.id, u.email, u.status, u.email_verified_at, u.google_sub IS NOT NULL AS google, u.created_at, u.last_login_at,
                    p.username, p.display_name, p.guide_since, c.name AS city,
                    (SELECT GROUP_CONCAT(r.role ORDER BY r.role) FROM user_roles r WHERE r.user_id = u.id) AS roles,
                    (SELECT COUNT(*) FROM walking_sessions ws WHERE ws.user_id = u.id AND ws.status = 'completed') AS walks_count
             FROM users u
             LEFT JOIN user_profiles p ON p.user_id = u.id
             LEFT JOIN cities c ON c.id = p.city_id
             WHERE {$whereSql}
             ORDER BY {$order} LIMIT :lim OFFSET :off",
            $params + ['lim' => self::PER_PAGE, 'off' => ($page - 1) * self::PER_PAGE]
        );
        return Response::html(View::render('admin/users', [
            'title' => __('admin.users'),
            'admin' => $request->attributes['admin'],
            'users' => $users,
            'cities' => CityService::active(),
            'q' => $f['q'],
            'status' => $f['status'],
            'cityId' => $f['cityId'],
            'role' => $f['role'],
            'verified' => $f['verified'],
            'sort' => $f['sort'],
            'page' => $page,
            'pages' => max(1, (int) ceil($total / self::PER_PAGE)),
            'total' => $total,
            'nav' => 'users',
        ], 'layouts/admin'));
    }

    public function export(Request $request): Response
    {
        $f = $this->filter($request);
        $whereSql = $f['whereSql'];
        $params = $f['params'];
        $order = $f['order'];
        $rows = Database::fetchAll(
            "SELECT u.id, u.email, p.username, p.display_name, c.name AS city, u.status,
                    u.email_verified_at IS NOT NULL AS email_verified,
                    (SELECT GROUP_CONCAT(r.role ORDER BY r.role) FROM user_roles r WHERE r.user_id = u.id) AS roles,
                    (SELECT COUNT(*) FROM walking_sessions ws WHERE ws.user_id = u.id AND ws.status = 'completed') AS walks_count,
                    u.last_login_at, u.created_at
             FROM users u
             LEFT JOIN user_profiles p ON p.user_id = u.id
             LEFT JOIN cities c ON c.id = p.city_id
             WHERE {$whereSql}
             ORDER BY {$order}
             LIMIT 5000",
            $params
        );
        AuditLog::record((int) $request->attributes['admin']['id'], 'admin.users_export', 'users', 0, ['count' => count($rows)], $request->ip());
        return Response::csv(
            'cityrova-users-' . gmdate('Ymd') . '.csv',
            ['ID', 'Email', 'Username', 'Name', 'City', 'Status', 'Email Verified', 'Roles', 'Walks', 'Last Login UTC', 'Created UTC'],
            array_map(static fn (array $r): array => [
                $r['id'],
                $r['email'],
                $r['username'],
                $r['display_name'],
                $r['city'],
                $r['status'],
                $r['email_verified'] ? 'yes' : 'no',
                $r['roles'],
                $r['walks_count'],
                $r['last_login_at'],
                $r['created_at'],
            ], $rows)
        );
    }

    /** @return array{q:string, status:string, cityId:int, role:string, verified:string, sort:string, whereSql:string, params:array, order:string} */
    private function filter(Request $request): array
    {
        $q = trim((string) ($request->query['q'] ?? ''));
        $status = (string) ($request->query['status'] ?? '');
        $cityId = (int) ($request->query['city_id'] ?? 0);
        $role = (string) ($request->query['role'] ?? '');
        $verified = (string) ($request->query['verified'] ?? '');
        $sort = (string) ($request->query['sort'] ?? 'newest');

        $where = ["u.status <> 'deleted'"];
        $params = [];
        if ($q !== '') {
            $cleanId = ltrim($q, '#');
            if (ctype_digit($cleanId)) {
                $where[] = '(u.id = :qid OR u.email LIKE :q1 OR p.username LIKE :q2 OR p.display_name LIKE :q3)';
                $params['qid'] = (int) $cleanId;
            } else {
                $where[] = '(u.email LIKE :q1 OR p.username LIKE :q2 OR p.display_name LIKE :q3)';
            }
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $params += ['q1' => $like, 'q2' => $like, 'q3' => $like];
        }
        if (in_array($status, ['active', 'suspended', 'pending_deletion'], true)) {
            $where[] = 'u.status = :status';
            $params['status'] = $status;
        }
        if ($cityId > 0) {
            $where[] = 'p.city_id = :city';
            $params['city'] = $cityId;
        }
        if ($verified === 'verified') {
            $where[] = 'u.email_verified_at IS NOT NULL';
        } elseif ($verified === 'unverified') {
            $where[] = 'u.email_verified_at IS NULL';
        }
        if ($role === 'guide') {
            $where[] = 'p.guide_since IS NOT NULL';
        } elseif ($role === 'any_admin') {
            $where[] = 'EXISTS (SELECT 1 FROM user_roles r WHERE r.user_id = u.id)';
        } elseif (in_array($role, RoleService::ROLES, true)) {
            $where[] = 'EXISTS (SELECT 1 FROM user_roles r WHERE r.user_id = u.id AND r.role = :role)';
            $params['role'] = $role;
        }

        $order = match ($sort) {
            'last_login' => 'u.last_login_at IS NULL, u.last_login_at DESC, u.id DESC',
            'oldest' => 'u.id ASC',
            default => 'u.id DESC',
        };

        return [
            'q' => $q,
            'status' => $status,
            'cityId' => $cityId,
            'role' => $role,
            'verified' => $verified,
            'sort' => $sort,
            'whereSql' => implode(' AND ', $where),
            'params' => $params,
            'order' => $order,
        ];
    }

    public function show(Request $request): Response
    {
        $id = (int) $request->param('id');
        $user = UserService::findById($id);
        if (!$user || $user['status'] === 'deleted') {
            throw HttpException::notFound();
        }
        $profile = Database::fetch(
            'SELECT p.*, c.name AS city FROM user_profiles p LEFT JOIN cities c ON c.id = p.city_id WHERE p.user_id = :id',
            ['id' => $id]
        );
        $sessions = Database::fetchAll(
            'SELECT id, device_name, ip_address, created_at, last_used_at, expires_at FROM refresh_tokens
             WHERE user_id = :id AND revoked_at IS NULL AND expires_at > UTC_TIMESTAMP() ORDER BY id DESC LIMIT 20',
            ['id' => $id]
        );
        $consents = Database::fetchAll(
            'SELECT consent_type, version, source, accepted_at FROM privacy_consents WHERE user_id = :id ORDER BY id DESC LIMIT 10',
            ['id' => $id]
        );
        $audit = Database::fetchAll(
            'SELECT action, actor_user_id, metadata_json, created_at FROM audit_logs
             WHERE (target_type = \'user\' AND target_id = :id1) OR actor_user_id = :id2 ORDER BY id DESC LIMIT 25',
            ['id1' => $id, 'id2' => $id]
        );
        $activity = Database::fetch(
            "SELECT
                (SELECT COUNT(*) FROM walking_sessions WHERE user_id = :u1 AND status = 'completed') AS walks,
                (SELECT COALESCE(SUM(distance_meters), 0) FROM walking_sessions WHERE user_id = :u2 AND status = 'completed' AND validation_status = 'valid') AS meters,
                (SELECT COUNT(*) FROM posts WHERE user_id = :u3 AND deleted_at IS NULL) AS posts,
                (SELECT COUNT(*) FROM walking_club_members WHERE user_id = :u4 AND status = 'active') AS clubs,
                (SELECT COALESCE(SUM(points_delta), 0) FROM points_ledger WHERE user_id = :u5) AS points,
                (SELECT COUNT(*) FROM user_coupons WHERE user_id = :u6) AS coupons,
                (SELECT COUNT(*) FROM user_reports WHERE target_user_id = :u7 AND status = 'open') AS open_reports,
                (SELECT COUNT(*) FROM user_reports WHERE target_user_id = :u8) AS total_reports",
            ['u1' => $id, 'u2' => $id, 'u3' => $id, 'u4' => $id, 'u5' => $id, 'u6' => $id, 'u7' => $id, 'u8' => $id]
        ) ?? [];
        $recentWalks = Database::fetchAll(
            'SELECT id, status, validation_status, distance_meters, active_duration_seconds, started_at
             FROM walking_sessions WHERE user_id = :u ORDER BY id DESC LIMIT 8',
            ['u' => $id]
        );
        $recentPosts = Database::fetchAll(
            'SELECT id, post_type, text_content, visibility, moderation_status, created_at
             FROM posts WHERE user_id = :u AND deleted_at IS NULL ORDER BY id DESC LIMIT 8',
            ['u' => $id]
        );
        $clubs = Database::fetchAll(
            "SELECT k.id, k.name, m.role, m.joined_at
             FROM walking_club_members m JOIN walking_clubs k ON k.id = m.club_id
             WHERE m.user_id = :u AND m.status = 'active' ORDER BY m.joined_at DESC LIMIT 12",
            ['u' => $id]
        );

        return Response::html(View::render('admin/user', [
            'title' => $profile['display_name'] ?? ('#' . $id),
            'admin' => $request->attributes['admin'],
            'user' => $user,
            'profile' => $profile,
            'cities' => CityService::active(),
            'roles' => RoleService::rolesFor($id),
            'isGuide' => \Cityrova\Modules\Walk\TourService::isGuide($id),
            'activity' => array_map('intval', $activity),
            'recentWalks' => $recentWalks,
            'recentPosts' => $recentPosts,
            'clubs' => $clubs,
            'sessions' => $sessions,
            'consents' => $consents,
            'audit' => $audit,
            'deletion' => AccountDeletionService::scheduled($id),
            'flash' => Session::pullFlash('admin_flash'),
            'nav' => 'users',
        ], 'layouts/admin'));
    }

    public function setStatus(Request $request): Response
    {
        $id = (int) $request->param('id');
        $admin = $request->attributes['admin'];
        $status = (string) ($request->body['status'] ?? '');
        if (!in_array($status, ['active', 'suspended'], true)) {
            throw new HttpException(400, 'BAD_STATUS', __('errors.validation'));
        }
        $this->guardTarget($id, (int) $admin['id']);
        UserService::setStatus($id, $status);
        if ($status === 'suspended') {
            TokenService::revokeAll($id, 'suspended');
        }
        AuditLog::record((int) $admin['id'], 'admin.user_status', 'user', $id, ['status' => $status], $request->ip());
        Session::flash('admin_flash', __('admin.saved'));
        return Response::redirect(url('/admin/users/' . $id), 303);
    }

    public function verifyEmail(Request $request): Response
    {
        $id = (int) $request->param('id');
        $admin = $request->attributes['admin'];
        $this->guardTarget($id, null);
        Database::execute(
            'UPDATE users SET email_verified_at = COALESCE(email_verified_at, UTC_TIMESTAMP()), updated_at = UTC_TIMESTAMP() WHERE id = :id',
            ['id' => $id]
        );
        AuditLog::record((int) $admin['id'], 'admin.user_verify_email', 'user', $id, [], $request->ip());
        Session::flash('admin_flash', 'Το email επιβεβαιώθηκε.');
        return Response::redirect(url('/admin/users/' . $id), 303);
    }

    public function updateProfile(Request $request): Response
    {
        $id = (int) $request->param('id');
        $admin = $request->attributes['admin'];
        $this->guardTarget($id, null);

        $displayName = trim((string) ($request->body['display_name'] ?? ''));
        $bio = !empty($request->body['clear_bio']) ? null : trim((string) ($request->body['bio'] ?? ''));
        $cityId = (int) ($request->body['city_id'] ?? 0);
        $vis = (string) ($request->body['profile_visibility'] ?? 'private');

        if (mb_strlen($displayName) < 2 || mb_strlen($displayName) > 60) {
            Session::flash('admin_flash', 'Το εμφανιζόμενο όνομα πρέπει να είναι 2 έως 60 χαρακτήρες.');
            return Response::redirect(url('/admin/users/' . $id), 303);
        }
        if (!in_array($vis, ['public', 'private'], true)) {
            $vis = 'private';
        }
        $cityVal = $cityId > 0 && CityService::find($cityId) ? $cityId : null;
        $bioVal = ($bio === null || $bio === '') ? null : mb_substr($bio, 0, 300);

        Database::execute(
            'UPDATE user_profiles SET display_name = :d, bio = :b, city_id = :c, profile_visibility = :v, updated_at = UTC_TIMESTAMP() WHERE user_id = :u',
            ['d' => $displayName, 'b' => $bioVal, 'c' => $cityVal, 'v' => $vis, 'u' => $id]
        );
        PeopleSearch::refresh($id);
        AuditLog::record((int) $admin['id'], 'admin.user_profile_edit', 'user', $id, ['visibility' => $vis, 'cleared_bio' => !empty($request->body['clear_bio'])], $request->ip());
        Session::flash('admin_flash', __('admin.saved'));
        return Response::redirect(url('/admin/users/' . $id), 303);
    }

    public function cancelDeletion(Request $request): Response
    {
        $id = (int) $request->param('id');
        $admin = $request->attributes['admin'];
        $this->guardTarget($id, null);
        $ok = AccountDeletionService::cancel($id, $request->ip());
        AuditLog::record((int) $admin['id'], 'admin.user_cancel_deletion', 'user', $id, ['cancelled' => $ok], $request->ip());
        Session::flash('admin_flash', $ok ? 'Η προγραμματισμένη διαγραφή ακυρώθηκε.' : 'Δεν βρέθηκε ενεργό αίτημα διαγραφής.');
        return Response::redirect(url('/admin/users/' . $id), 303);
    }

    public function revokeSession(Request $request): Response
    {
        $id = (int) $request->param('id');
        $sessionId = (int) $request->param('sessionId');
        $admin = $request->attributes['admin'];
        $this->guardTarget($id, null);
        $revoked = Database::execute(
            "UPDATE refresh_tokens SET revoked_at = UTC_TIMESTAMP(), revoked_reason = 'admin_revoke' WHERE id = :sid AND user_id = :uid AND revoked_at IS NULL",
            ['sid' => $sessionId, 'uid' => $id]
        );
        if ($revoked) {
            AuditLog::record((int) $admin['id'], 'admin.user_session_revoke', 'user', $id, ['session_id' => $sessionId], $request->ip());
        }
        Session::flash('admin_flash', $revoked ? 'Η συνεδρία τερματίστηκε.' : 'Η συνεδρία δεν βρέθηκε.');
        return Response::redirect(url('/admin/users/' . $id), 303);
    }

    public function logoutAll(Request $request): Response
    {
        $id = (int) $request->param('id');
        $admin = $request->attributes['admin'];
        $this->guardTarget($id, null);
        TokenService::revokeAll($id, 'admin_logout');
        AuditLog::record((int) $admin['id'], 'admin.user_logout_all', 'user', $id, [], $request->ip());
        Session::flash('admin_flash', __('admin.sessions_revoked'));
        return Response::redirect(url('/admin/users/' . $id), 303);
    }

    public function setRole(Request $request): Response
    {
        $id = (int) $request->param('id');
        $admin = $request->attributes['admin'];
        $role = (string) ($request->body['role'] ?? '');
        $grant = ($request->body['action'] ?? '') === 'grant';
        if (!in_array($role, RoleService::ROLES, true)) {
            throw new HttpException(400, 'BAD_ROLE', __('errors.validation'));
        }
        $this->guardTarget($id, null);
        if (!$grant && $role === 'super_admin' && RoleService::countWithRole('super_admin') <= 1) {
            Session::flash('admin_flash', __('admin.last_super_admin'));
            return Response::redirect(url('/admin/users/' . $id), 303);
        }
        $grant ? RoleService::grant($id, $role, (int) $admin['id']) : RoleService::revoke($id, $role);
        AuditLog::record((int) $admin['id'], $grant ? 'admin.role_granted' : 'admin.role_revoked', 'user', $id, ['role' => $role], $request->ip());
        Session::flash('admin_flash', __('admin.saved'));
        return Response::redirect(url('/admin/users/' . $id), 303);
    }

    /** A walking-tour guide, verified by the team: writes tours and shows the Guide badge. */
    public function setGuide(Request $request): Response
    {
        $id = (int) $request->param('id');
        $admin = $request->attributes['admin'];
        $guide = ($request->body['action'] ?? '') === 'grant';
        $this->guardTarget($id, null);
        \Cityrova\Modules\Walk\TourService::setGuide($id, $guide);
        AuditLog::record((int) $admin['id'], $guide ? 'admin.guide_granted' : 'admin.guide_revoked', 'user', $id, [], $request->ip());
        Session::flash('admin_flash', __('admin.saved'));
        return Response::redirect(url('/admin/users/' . $id), 303);
    }

    public function setCreatorTrust(Request $request): Response
    {
        $id = (int) $request->param('id');
        $admin = $request->attributes['admin'];
        $trust = ($request->body['action'] ?? '') === 'grant';
        $this->guardTarget($id, null);
        Database::execute(
            'UPDATE user_profiles SET creator_trusted_at = ' . ($trust ? 'UTC_TIMESTAMP()' : 'NULL') . ', updated_at = UTC_TIMESTAMP() WHERE user_id = :u',
            ['u' => $id]
        );
        AuditLog::record((int) $admin['id'], $trust ? 'admin.creator_trust_granted' : 'admin.creator_trust_revoked', 'user', $id, [], $request->ip());
        Session::flash('admin_flash', __('admin.saved'));
        return Response::redirect(url('/admin/users/' . $id), 303);
    }

    private function guardTarget(int $id, ?int $selfId): void
    {
        $user = UserService::findById($id);
        if (!$user || $user['status'] === 'deleted') {
            throw HttpException::notFound();
        }
        if ($selfId !== null && $id === $selfId) {
            throw HttpException::forbidden(__('admin.not_self'));
        }
    }
}
