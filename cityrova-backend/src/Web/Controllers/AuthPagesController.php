<?php

declare(strict_types=1);

namespace Cityrova\Web\Controllers;

use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\Session;
use Cityrova\Core\Validator;
use Cityrova\Core\View;
use Cityrova\Modules\Auth\AuthService;
use Cityrova\Modules\Auth\UserTokenService;

/** Landing pages for emailed links: email verification and password reset. */
final class AuthPagesController
{
    public function verifyEmail(Request $request): Response
    {
        $ok = AuthService::verifyEmail((string) ($request->query['token'] ?? ''));
        return Response::html(self::page('auth/verify-email', [
            'title' => __('auth.verify_title'),
            'ok' => $ok,
        ]), $ok ? 200 : 400);
    }

    public function forgotForm(Request $request): Response
    {
        return Response::html(self::page('auth/forgot-password', [
            'title' => __('auth.forgot_title'),
            'sent' => (bool) Session::pullFlash('forgot_sent', false),
            'errors' => [],
            'old' => [],
        ]));
    }

    public function forgot(Request $request): Response
    {
        try {
            $data = Validator::validate($request->body, ['email' => 'required|email']);
        } catch (ValidationException $e) {
            return Response::html(self::page('auth/forgot-password', [
                'title' => __('auth.forgot_title'), 'sent' => false, 'errors' => $e->fields, 'old' => $request->body,
            ]), 422);
        }
        AuthService::forgotPassword($data['email'], $request->ip());
        Session::flash('forgot_sent', true);
        return Response::redirect(url('/forgot-password'), 303);
    }

    public function resetForm(Request $request): Response
    {
        $token = (string) ($request->query['token'] ?? '');
        return Response::html(self::page('auth/reset-password', [
            'title' => __('auth.reset_title'),
            'token' => $token,
            'valid' => UserTokenService::peek($token, UserTokenService::PASSWORD_RESET) !== null,
            'done' => false,
            'errors' => [],
        ]));
    }

    public function reset(Request $request): Response
    {
        $token = (string) ($request->body['token'] ?? '');
        $view = ['title' => __('auth.reset_title'), 'token' => $token, 'valid' => true, 'done' => false, 'errors' => []];
        $password = (string) ($request->body['password'] ?? '');
        if ($password !== (string) ($request->body['password_confirmation'] ?? '')) {
            $view['errors'] = ['password_confirmation' => __('validation.same')];
            return Response::html(self::page('auth/reset-password', $view), 422);
        }
        try {
            AuthService::resetPassword(['token' => $token, 'password' => $password], $request->ip());
        } catch (ValidationException $e) {
            $view['errors'] = $e->fields;
            return Response::html(self::page('auth/reset-password', $view), 422);
        } catch (HttpException $e) {
            if ($e->errorCode !== 'INVALID_TOKEN') {
                throw $e;
            }
            $view['valid'] = false;
            return Response::html(self::page('auth/reset-password', $view), 400);
        }
        $view['done'] = true;
        return Response::html(self::page('auth/reset-password', $view));
    }

    /** The auth pages wear the same playful look as the other public pages. */
    private static function page(string $template, array $data): string
    {
        return View::render($template, $data + PageController::playful());
    }
}
