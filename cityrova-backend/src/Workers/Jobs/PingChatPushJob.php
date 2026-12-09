<?php

declare(strict_types=1);

namespace Cityrova\Workers\Jobs;

use Cityrova\Modules\Ping\PingService;

final class PingChatPushJob implements Job
{
    public function handle(array $payload): void
    {
        PingService::deliverPush((int) $payload['ping_id'], (int) $payload['message_id']);
    }
}
