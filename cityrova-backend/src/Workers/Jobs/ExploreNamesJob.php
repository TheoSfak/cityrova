<?php

declare(strict_types=1);

namespace Cityrova\Workers\Jobs;

use Cityrova\Modules\Explore\ExploreService;

/** Names a city's neighbourhoods after OpenStreetMap's place labels, once, after they are made. */
final class ExploreNamesJob implements Job
{
    public function handle(array $payload): void
    {
        ExploreService::fetchNames((int) $payload['city_id']);
    }
}
