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
use Cityrova\Modules\User\UserService;

final class UserController
{
    private const PER_PAGE = 30;

    public function index(Request $request): Response
    {
        $q = trim((string) ($request->query['q'] ?? ''));
        $status = (string) ($request->query['status'] ?? '');
        $page = max(1, (int) ($request->query['page'] ?? 1));

        $where = ["u.status <> 'deleted'"];
        $params = [];
        if ($q !== '') {
            $where[] = '(u.email LIKE :q1 OR p.username LIKE :q2 OR p.display_name LIKE :q3)';
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $params += ['q1' => $like, 'q2' => $like, 'q3' => $like];
        }
        if (in_array($status, ['active', 'suspended', 'pending_deletion'], true)) {
            $where[] = 'u.status = :status';
            $params['status'] = $status;
        }
        $whereSql = implode(' AND ', $where);
        $total = (int) Database::fetchValue("SELECT COUNT(*) FROM users u LEFT JOIN user_profiles p ON p.user_id = u.id WHERE {$whereSql}", $params);
        $users = Database::fetchAll(
            "SELECT u.id, u.email, u.status, u.email_verified_at, u.google_sub IS NOT NULL AS google, u.created_at, u.last_login_at,
                    p.username, p.display_name, c.name AS city,
                    (SELECT GROUP_CONCAT(r.role ORDER BY r.role) FROM user_roles r WHERE r.user_id = u.id) AS roles
             FROM users u
             LEFT JOIN user_profiles p ON p.user_id = u.id
             LEFT JOIN cities c ON c.id = p.city_id
             WHERE {$whereSql}
             ORDER BY u.id DESC LIMIT :lim OFFSET :off",
            $params + ['lim' => self::PER_PAGE, 'off' => ($page - 1) * self::PER_PAGE]
        );
        return Response::html(View::render('admin/users', [
            'title' => __('admin.users'),
            'admin' => $request->attributes['admin'],
            'users' => $users,
            'q' => $q,
            'status' => $status,
            'page' => $page,
            'pages' => max(1, (int) ceil($total / self::PER_PAGE)),
            'total' => $total,
            'nav' => 'users',
        ], 'layouts/admin'));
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
            'SELECT device_name, ip_address, created_at, last_used_at, expires_at FROM refresh_tokens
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
        return Response::html(View::render('admin/user', [
            'title' => $profile['display_name'] ?? ('#' . $id),
            'admin' => $request->attributes['admin'],
            'user' => $user,
            'profile' => $profile,
            'roles' => RoleService::rolesFor($id),
            'isGuide' => \Cityrova\Modules\Walk\TourService::isGuide($id),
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
