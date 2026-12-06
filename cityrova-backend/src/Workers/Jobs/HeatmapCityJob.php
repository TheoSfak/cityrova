<?php

declare(strict_types=1);

namespace Cityrova\Workers\Jobs;

use Cityrova\Modules\Heatmap\HeatmapService;

/** Rebuilds the derived, k-anonymous city heatmap (daily, after account deletions, or on request). */
final class HeatmapCityJob implements Job
{
    public function handle(array $payload): void
    {
        ini_set('memory_limit', '512M');
        HeatmapService::rebuild(isset($payload['city_id']) ? (int) $payload['city_id'] : null);
    }
}
