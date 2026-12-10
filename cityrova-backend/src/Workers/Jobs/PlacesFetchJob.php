<?php

declare(strict_types=1);

namespace Cityrova\Workers\Jobs;

use Cityrova\Modules\Explore\PlaceService;

/** Fetches a city's landmarks from OpenStreetMap for place cards, once, and fills albums from earlier walks. */
final class PlacesFetchJob implements Job
{
    public function handle(array $payload): void
    {
        PlaceService::fetch((int) $payload['city_id']);
    }
}
