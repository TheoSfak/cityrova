<?php

declare(strict_types=1);

namespace Cityrova\Workers\Jobs;

use Cityrova\Modules\Message\DirectMessageService;

/** Pushes a direct message to its recipient, unless they are reading the thread or muted it. */
final class DirectMessagePushJob implements Job
{
    public function handle(array $payload): void
    {
        DirectMessageService::deliverPush((int) ($payload['conversation_id'] ?? 0), (int) ($payload['message_id'] ?? 0));
    }
}
