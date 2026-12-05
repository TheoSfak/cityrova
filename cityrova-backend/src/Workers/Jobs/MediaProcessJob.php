<?php

declare(strict_types=1);

namespace Cityrova\Workers\Jobs;

use Cityrova\Modules\Media\MediaService;

final class MediaProcessJob implements Job
{
    public function handle(array $payload): void
    {
        // Decoding a 40 MP photo needs ~160 MB of GD memory; only the worker gets this headroom.
        ini_set('memory_limit', '512M');
        MediaService::process((int) $payload['media_id']);
    }
}
