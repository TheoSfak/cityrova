<?php

declare(strict_types=1);

namespace Cityrova\Workers\Jobs;

use Cityrova\Modules\Event\EventChatService;

final class EventChatPushJob implements Job
{
    public function handle(array $payload): void
    {
        EventChatService::deliverPush((int) $payload['event_id'], (int) $payload['message_id']);
    }
}
