<?php

declare(strict_types=1);

namespace Cityrova\Workers\Jobs;

use Cityrova\Modules\Walk\WalkProcessor;

/** Privacy zones changed: rebuild the shareable path of every route of the user. */
final class WalkRemaskJob implements Job
{
    public function handle(array $payload): void
    {
        ini_set('memory_limit', '512M');
        WalkProcessor::remaskUser((int) $payload['user_id']);
        // What counts for neighbourhood turf is the masked path: work their neighbourhoods out again.
        \Cityrova\Modules\Explore\ExploreService::userChanged((int) $payload['user_id']);
    }
}
