<?php

declare(strict_types=1);

return [
    // Raster tiles for the Leaflet maps (web City Explorer and the app's Map tab). The OSM default is
    // fine for development; production should point to a tile provider with an agreement.
    'tile_url' => (string) env('MAP_TILE_URL', 'https://tile.openstreetmap.org/{z}/{x}/{y}.png'),
    'tile_attribution' => (string) env('MAP_TILE_ATTRIBUTION', '© OpenStreetMap contributors'),
    'tile_attribution_url' => (string) env('MAP_TILE_ATTRIBUTION_URL', 'https://www.openstreetmap.org/copyright'),
    'max_zoom' => 19,

    // City heatmap privacy (spec §4.6): never fewer than 5 distinct walkers per cell, never sooner
    // than 24 hours after a walk was processed. The env can only make these stricter.
    'heatmap_k' => max(5, (int) env('HEATMAP_K_ANONYMITY', 5)),
    'heatmap_delay_hours' => max(24, (int) env('HEATMAP_DELAY_HOURS', 24)),
    // Local hour (Europe/Athens) after which the daily rebuild is queued.
    'heatmap_rebuild_hour' => (int) env('HEATMAP_REBUILD_HOUR', 3),
];
