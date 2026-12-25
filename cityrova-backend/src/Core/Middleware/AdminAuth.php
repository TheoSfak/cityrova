<?php

declare(strict_types=1);

namespace Cityrova\Core\Middleware;

use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\Middleware;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\Session;
use Cityrova\Modules\Admin\RoleService;
use Cityrova\Modules\User\UserService;

/**
 * Session-based admin authentication with RBAC. Roles and account status are re-read on every
 * request so that revoking a role or suspending an account takes effect immediately.
 */
final class AdminAuth implements Middleware
{
    public function __construct(private readonly string $permission = 'admin.access')
    {
    }

    /** The permission this route needs (read by the access audit test). */
    public function permission(): string
    {
        return $this->permission;
    }

    public function handle(Request $request, callable $next): Response
    {
        // The panel's pages are opened, never read by a script. The app in the browser (/app) is on the same address, so
        // without this a hole in it could read and do whatever an administrator signed in to both can. Browsers that
        // do not say what a request is for (Safari before 16.4) are let through.
        if (in_array($request->header('sec-fetch-dest'), ['empty', 'iframe', 'frame', 'embed', 'object', 'worker', 'sharedworker', 'serviceworker', 'script'], true)) {
            throw HttpException::forbidden();
        }
        Session::start();
        $userId = (int) Session::get('admin_user_id', 0);
        $lastSeen = (int) Session::get('admin_last_seen', 0);
        $idle = (int) config('auth.admin_idle_timeout', 7200);

        if ($userId <= 0 || time() - $lastSeen > $idle) {
            Session::forget('admin_user_id');
            return Response::redirect(url('/admin/login'));
        }
        $user = UserService::findById($userId);
        $roles = $user && $user['status'] === 'active' ? RoleService::rolesFor($userId) : [];
        if (!RoleService::can($roles, 'admin.access')) {
            Session::forget('admin_user_id');
            return Response::redirect(url('/admin/login'));
        }
        if (!RoleService::can($roles, $this->permission)) {
            throw HttpException::forbidden();
        }
        Session::put('admin_last_seen', time());
        $request->attributes['admin'] = ['id' => $userId, 'email' => $user['email'], 'roles' => $roles];
        return $next($request);
    }
}
