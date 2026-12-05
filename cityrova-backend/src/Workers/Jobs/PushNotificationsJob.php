<?php

declare(strict_types=1);

namespace Cityrova\Workers\Jobs;

use Cityrova\Modules\Notification\NotificationService;

final class PushNotificationsJob implements Job
{
    public function handle(array $payload): void
    {
        NotificationService::deliverPush((array) ($payload['ids'] ?? []));
    }
}
