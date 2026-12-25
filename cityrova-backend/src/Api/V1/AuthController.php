<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\RateLimiter;
use Cityrova\Core\Validator;
use Cityrova\Modules\Admin\AuditLog;
use Cityrova\Modules\Auth\AuthService;
use Cityrova\Modules\Auth\GoogleWebSignIn;
use Cityrova\Modules\Auth\TokenService;
use Cityrova\Modules\Auth\WebSession;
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
        WebSession::wanted($request); // refused before anything happens, not after
        $result = AuthService::login($request->body, $request->ip());
        return WebSession::answer($request, [
            'tokens' => $result['tokens'],
            'user' => UserService::me($result['user_id']),
        ]);
    }

    public function google(Request $request): Response
    {
        return $this->googleAnswer($request, $request->body);
    }

    /** The web app, back from Google's page: the id token waits in this browser's session (GoogleWebSignIn). */
    public function googleWeb(Request $request): Response
    {
        if (!WebSession::wanted($request)) {
            throw HttpException::forbidden();
        }
        $idToken = GoogleWebSignIn::pending();
        if ($idToken === null) {
            throw new HttpException(401, 'INVALID_GOOGLE_TOKEN', __('auth.invalid_google'));
        }
        // It stays there while the 18+ details are asked for (REGISTRATION_INCOMPLETE), and goes once signed in.
        $response = $this->googleAnswer($request, ['id_token' => $idToken] + $request->body);
        GoogleWebSignIn::done();
        return $response;
    }

    private function googleAnswer(Request $request, array $input): Response
    {
        WebSession::wanted($request);
        $result = AuthService::google($input, $request->ip());
        return WebSession::answer($request, [
            'tokens' => $result['tokens'],
            'user' => UserService::me($result['user_id']),
            'created' => $result['created'],
        ], $result['created'] ? 201 : 200);
    }

    public function refresh(Request $request): Response
    {
        RateLimiter::enforce('refresh:ip:' . $request->ip(), 60, 60);
        if (WebSession::wanted($request)) {
            $token = WebSession::token($request);
            // Nobody is signed in in this browser: an answer, not an error (the web app asks at every start).
            if ($token === null) {
                return Response::ok(['tokens' => null]);
            }
            try {
                return WebSession::answer($request, ['tokens' => TokenService::refresh($token, $request->ip())]);
            } catch (HttpException $e) {
                // A cookie that is refused once is refused for good.
                return WebSession::forget(Response::error($e->errorCode, $e->getMessage(), $e->status));
            }
        }
        $data = Validator::validate($request->body, ['refresh_token' => 'required|string|max:200']);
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

    /** The web app signs out: the cookie says which session ends, even when the page's access token has expired. */
    public function endSession(Request $request): Response
    {
        if (!WebSession::wanted($request)) {
            throw HttpException::forbidden();
        }
        $token = WebSession::token($request);
        $userId = $token === null ? null : TokenService::owner($token);
        if ($userId !== null) {
            TokenService::revokeByToken($token, $userId);
            AuditLog::record($userId, 'auth.logout', 'user', $userId, [], $request->ip());
        }
        return WebSession::forget(Response::ok(['message' => __('auth.logged_out')]));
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
