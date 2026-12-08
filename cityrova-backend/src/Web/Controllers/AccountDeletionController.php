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
use Cityrova\Modules\Account\AccountDeletionService;
use Cityrova\Modules\Auth\UserTokenService;

/**
 * Web Account Deletion (Google Play requirement): works without the app.
 * Step 1: enter email → confirmation link. Step 2: confirm on the linked page.
 */
final class AccountDeletionController
{
    public function show(Request $request): Response
    {
        return $this->render('form', [
            'sent' => (bool) Session::pullFlash('deletion_sent', false),
            'errors' => [],
            'old' => [],
        ]);
    }

    public function request(Request $request): Response
    {
        try {
            $data = Validator::validate($request->body, ['email' => 'required|email']);
        } catch (ValidationException $e) {
            return $this->render('form', ['sent' => false, 'errors' => $e->fields, 'old' => $request->body], 422);
        }
        AccountDeletionService::requestByEmail($data['email'], $request->ip());
        Session::flash('deletion_sent', true);
        return Response::redirect(url('/account-deletion'), 303);
    }

    public function confirmForm(Request $request): Response
    {
        $token = (string) ($request->query['token'] ?? '');
        $valid = UserTokenService::peek($token, UserTokenService::ACCOUNT_DELETION) !== null;
        return $this->render('confirm', ['token' => $token, 'valid' => $valid, 'scheduledFor' => null]);
    }

    public function confirm(Request $request): Response
    {
        $token = (string) ($request->body['token'] ?? '');
        $scheduledFor = AccountDeletionService::confirmByToken($token, $request->ip());
        if ($scheduledFor === null) {
            return $this->render('confirm', ['token' => '', 'valid' => false, 'scheduledFor' => null], 400);
        }
        return $this->render('confirm', ['token' => '', 'valid' => true, 'scheduledFor' => $scheduledFor]);
    }

    private function render(string $view, array $data, int $status = 200): Response
    {
        return Response::html(View::render('pages/account-deletion-' . $view, $data + [
            'title' => __('site.nav_deletion'),
            'graceDays' => AccountDeletionService::graceDays(),
            'dateIfConfirmed' => gmdate('d/m/Y', strtotime(AccountDeletionService::dateIfRequestedNow() . ' UTC')),
        ] + PageController::playful()), $status);
    }
}
