<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\RateLimiter;
use Cityrova\Core\Validator;
use Cityrova\Modules\Account\AccountDeletionService;
use Cityrova\Modules\Export\ExportService;
use Cityrova\Modules\User\UserService;

final class AccountController
{
    /**
     * In-app account deletion. Password accounts confirm with their password;
     * Google-only accounts confirm by typing the confirmation word.
     */
    public function requestDeletion(Request $request): Response
    {
        $userId = $request->userId();
        RateLimiter::enforce('delete-account:' . $userId, 5, 3600);
        $data = Validator::validate($request->body, [
            'password' => 'nullable|string|max:128',
            'confirm' => 'nullable|string|max:20',
        ]);
        $user = UserService::findById($userId);
        if ($user === null) {
            throw HttpException::unauthorized();
        }
        if ($user['password_hash'] !== null) {
            if (!password_verify((string) ($data['password'] ?? ''), $user['password_hash'])) {
                throw new ValidationException(['password' => __('auth.wrong_password')]);
            }
        } elseif (mb_strtoupper((string) ($data['confirm'] ?? '')) !== 'DELETE') {
            throw new ValidationException(['confirm' => __('account.type_delete')]);
        }
        $scheduledFor = AccountDeletionService::schedule($userId, 'app', $userId, $request->ip());
        return Response::ok([
            'status' => 'scheduled',
            'scheduled_for' => iso8601($scheduledFor),
            'message' => __('account.deletion_scheduled'),
        ], 202);
    }

    public function cancelDeletion(Request $request): Response
    {
        if (!AccountDeletionService::cancel($request->userId(), $request->ip())) {
            throw HttpException::notFound(__('account.no_deletion'));
        }
        return Response::ok(['status' => 'cancelled', 'message' => __('account.deletion_cancelled')]);
    }

    /** GDPR export: built in the background and emailed as a 7-day download link. */
    public function requestExport(Request $request): Response
    {
        return Response::ok(ExportService::request($request->userId()), 202);
    }
}
