<?php

declare(strict_types=1);

namespace Cityrova\Workers\Jobs;

use Cityrova\Modules\Mail\Mailer;

final class SendMailJob implements Job
{
    public function handle(array $payload): void
    {
        Mailer::deliver((string) $payload['to'], (string) $payload['subject'], (string) $payload['html']);
    }
}
