<?php

declare(strict_types=1);

namespace Cityrova\Workers\Jobs;

use Cityrova\Modules\Explore\PlaceService;

/** Fetches the Wikipedia summaries that are rare place cards' stories. */
final class PlacesStoriesJob implements Job
{
    public function handle(array $payload): void
    {
        PlaceService::fetchStories((int) $payload['city_id']);
    }
}
