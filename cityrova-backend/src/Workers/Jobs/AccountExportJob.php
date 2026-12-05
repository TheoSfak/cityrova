<?php

declare(strict_types=1);

namespace Cityrova\Workers\Jobs;

use Cityrova\Modules\Export\ExportService;

final class AccountExportJob implements Job
{
    public function handle(array $payload): void
    {
        ExportService::build((int) $payload['export_id']);
    }
}
