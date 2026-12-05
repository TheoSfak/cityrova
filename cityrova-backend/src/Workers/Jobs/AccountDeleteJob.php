<?php

declare(strict_types=1);

namespace Cityrova\Workers\Jobs;

use Cityrova\Modules\Account\AccountDeletionService;

final class AccountDeleteJob implements Job
{
    public function handle(array $payload): void
    {
        AccountDeletionService::process((int) $payload['request_id']);
    }
}
