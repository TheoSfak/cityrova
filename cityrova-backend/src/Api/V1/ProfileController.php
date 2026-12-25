<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\RateLimiter;
use Cityrova\Core\Validator;
use Cityrova\Modules\Admin\AuditLog;
use Cityrova\Modules\Auth\AuthService;
use Cityrova\Modules\Auth\TokenService;
use Cityrova\Modules\Auth\WebSession;
use Cityrova\Modules\User\UserService;

final class ProfileController
{
    public function me(Request $request): Response
    {
        return Response::ok(UserService::me($request->userId()));
    }

    public function eligibility(Request $request): Response
    {
        return Response::ok(\Cityrova\Modules\Account\EligibilityService::summary($request->userId()));
    }

    public function update(Request $request): Response
    {
        UserService::updateProfile($request->userId(), $request->body);
        return Response::ok(UserService::me($request->userId()));
    }

    public function updatePrivacy(Request $request): Response
    {
        UserService::updatePrivacy($request->userId(), $request->body);
        return Response::ok(UserService::me($request->userId()));
    }

    /** Change (or, for Google-only accounts, set) a password. Signs out other devices. */
    public function changePassword(Request $request): Response
    {
        $userId = $request->userId();
        WebSession::wanted($request);
        RateLimiter::enforce('change-password:' . $userId, 5, 900);
        $data = Validator::validate($request->body, [
            'current_password' => 'nullable|string|max:128',
            'password' => AuthService::passwordRules(),
        ]);
        $user = UserService::findById($userId);
        if ($user === null) {
            throw HttpException::unauthorized();
        }
        if ($user['password_hash'] !== null && !password_verify((string) ($data['current_password'] ?? ''), $user['password_hash'])) {
            throw new ValidationException(['current_password' => __('auth.wrong_password')]);
        }
        Database::execute(
            'UPDATE users SET password_hash = :h, updated_at = UTC_TIMESTAMP() WHERE id = :id',
            ['h' => AuthService::hashPassword($data['password']), 'id' => $userId]
        );
        TokenService::revokeAll($userId, 'password_changed');
        AuditLog::record($userId, 'auth.password_changed', 'user', $userId, [], $request->ip());
        $tokens = TokenService::issue($userId, null, $request->ip());
        return WebSession::answer($request, ['message' => __('auth.password_changed'), 'tokens' => $tokens]);
    }
}
