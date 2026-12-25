<?php

declare(strict_types=1);

namespace Cityrova\Web\Controllers\Admin;

use Cityrova\Core\Csrf;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\RateLimiter;
use Cityrova\Core\Session;
use Cityrova\Core\View;
use Cityrova\Modules\Admin\AuditLog;
use Cityrova\Modules\Admin\RoleService;
use Cityrova\Modules\Auth\AuthService;
use Cityrova\Modules\User\UserService;

final class AdminAuthController
{
    public function loginForm(Request $request): Response
    {
        if ((int) Session::get('admin_user_id', 0) > 0) {
            return Response::redirect(url('/admin'));
        }
        return $this->form(null);
    }

    public function login(Request $request): Response
    {
        $email = mb_strtolower(trim((string) ($request->body['email'] ?? '')));
        $password = (string) ($request->body['password'] ?? '');
        $ip = $request->ip();

        $retry = max(
            RateLimiter::hit('admin-login:ip:' . $ip, 20, 900),
            RateLimiter::hit('admin-login:email:' . $email, 6, 900)
        );
        if ($retry > 0) {
            return $this->form(__('errors.rate_limited'), $email, 429);
        }

        $userId = $email !== '' && $password !== '' ? AuthService::checkCredentials($email, $password) : null;
        $user = $userId ? UserService::findById($userId) : null;
        $roles = $user && $user['status'] === 'active' ? RoleService::rolesFor($userId) : [];
        if (!RoleService::can($roles, 'admin.access')) {
            AuditLog::record($userId, 'admin.login_failed', 'user', $userId, [], $ip);
            return $this->form(__('admin.login_failed'), $email, 401);
        }

        RateLimiter::clear('admin-login:email:' . $email);
        Session::regenerate();
        Session::put('admin_user_id', $userId);
        Session::put('admin_last_seen', time());
        Csrf::renew(); // fresh CSRF token for the authenticated session
        AuditLog::record($userId, 'admin.login', 'user', $userId, [], $ip);
        return Response::redirect(url('/admin'), 303);
    }

    public function logout(Request $request): Response
    {
        $userId = (int) Session::get('admin_user_id', 0);
        if ($userId > 0) {
            AuditLog::record($userId, 'admin.logout', 'user', $userId, [], $request->ip());
        }
        Session::destroy();
        return Response::redirect(url('/admin/login'), 303);
    }

    private function form(?string $error, string $email = '', int $status = 200): Response
    {
        return Response::html(View::render('admin/login', [
            'title' => __('admin.login_title'),
            'error' => $error,
            'email' => $email,
        ], 'layouts/admin-bare'), $status);
    }
}
