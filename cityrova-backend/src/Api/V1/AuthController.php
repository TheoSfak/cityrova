<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\RateLimiter;
use Cityrova\Core\Validator;
use Cityrova\Modules\Admin\AuditLog;
use Cityrova\Modules\Auth\AuthService;
use Cityrova\Modules\Auth\TokenService;
use Cityrova\Modules\Notification\NotificationService;
use Cityrova\Modules\User\UserService;

final class AuthController
{
    public function register(Request $request): Response
    {
        AuthService::register($request->body, $request->ip(), 'app');
        return Response::ok(['message' => __('auth.register_accepted')], 202);
    }

    public function login(Request $request): Response
    {
        $result = AuthService::login($request->body, $request->ip());
        return Response::ok([
            'tokens' => $result['tokens'],
            'user' => UserService::me($result['user_id']),
        ]);
    }

    public function google(Request $request): Response
    {
        $result = AuthService::google($request->body, $request->ip());
        return Response::ok([
            'tokens' => $result['tokens'],
            'user' => UserService::me($result['user_id']),
            'created' => $result['created'],
        ], $result['created'] ? 201 : 200);
    }

    public function refresh(Request $request): Response
    {
        $data = Validator::validate($request->body, ['refresh_token' => 'required|string|max:200']);
        RateLimiter::enforce('refresh:ip:' . $request->ip(), 60, 60);
        return Response::ok(['tokens' => TokenService::refresh($data['refresh_token'], $request->ip())]);
    }

    public function logout(Request $request): Response
    {
        $data = Validator::validate($request->body, ['refresh_token' => 'required|string|max:200', 'push_token' => 'nullable|string|max:255']);
        TokenService::revokeByToken($data['refresh_token'], $request->userId());
        // This phone stops getting pushes for this account.
        if (!empty($data['push_token'])) {
            NotificationService::removeDevice($request->userId(), $data['push_token']);
        }
        AuditLog::record($request->userId(), 'auth.logout', 'user', $request->userId(), [], $request->ip());
        return Response::ok(['message' => __('auth.logged_out')]);
    }

    public function logoutAll(Request $request): Response
    {
        TokenService::revokeAll($request->userId());
        AuditLog::record($request->userId(), 'auth.logout_all', 'user', $request->userId(), [], $request->ip());
        return Response::ok(['message' => __('auth.logged_out_all')]);
    }

    public function forgotPassword(Request $request): Response
    {
        $data = Validator::validate($request->body, ['email' => 'required|email']);
        AuthService::forgotPassword($data['email'], $request->ip());
        return Response::ok(['message' => __('auth.reset_link_sent')], 202);
    }

    public function resetPassword(Request $request): Response
    {
        AuthService::resetPassword($request->body, $request->ip());
        return Response::ok(['message' => __('auth.password_changed')]);
    }

    public function resendVerification(Request $request): Response
    {
        $data = Validator::validate($request->body, ['email' => 'required|email']);
        AuthService::resendVerification($data['email'], $request->ip());
        return Response::ok(['message' => __('auth.verification_resent')], 202);
    }

    public function usernameAvailable(Request $request): Response
    {
        RateLimiter::enforce('username-check:' . $request->ip(), 60, 60);
        $data = Validator::validate($request->query, [
            'username' => ['required', 'string', 'regex:' . UserService::USERNAME_REGEX],
        ]);
        return Response::ok(['available' => !UserService::usernameTaken(strtolower($data['username']))]);
    }
}
