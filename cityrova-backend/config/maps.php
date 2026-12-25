<?php

declare(strict_types=1);

return [
    // The map background (web City Explorer and the app's Map tab): a vector style drawn by MapLibre
    // inside Leaflet. OpenFreeMap is free, with no key and no usage limit. MAP_STYLE_URL=false switches
    // every map to the raster tiles below. The style's tiles, fonts and icons must come from its own host,
    // the only one the site's security policy lets the page fetch from.
    'style_url' => (string) env('MAP_STYLE_URL', 'https://tiles.openfreemap.org/styles/liberty'),
    // The credits shown on the map, "Text|URL" separated by ";".
    'style_attribution' => (string) env('MAP_STYLE_ATTRIBUTION', 'OpenFreeMap|https://openfreemap.org; © OpenMapTiles|https://www.openmaptiles.org/; © OpenStreetMap contributors|https://www.openstreetmap.org/copyright'),

    // Raster tiles: the fallback for devices without WebGL2 (a small share), or for every map when the
    // vector style is off. OSM's own server is fine for that small share, not for an app's whole traffic.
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

    // Drawing a route (Stage C): openrouteservice's foot-walking directions make the line follow streets
    // and paths and give the climbs. Free plan: 2,000 requests a day. Without a key (here or saved in
    // Admin → Settings) the planner joins the tapped points with straight lines.
    'ors_key' => (string) env('ORS_API_KEY', ''),
    'ors_url' => (string) env('ORS_URL', 'https://api.heigit.org/openrouteservice/v2/directions/foot-walking/geojson'),
    // Requests a day the whole app may send, kept under the plan's limit; past it, straight lines.
    'ors_daily_limit' => (int) env('ORS_DAILY_LIMIT', 1900),

    // Neighbourhood names for fog of war and turf: OpenStreetMap's place labels from the Overpass API, asked
    // once per city with only the city's box. Empty (OVERPASS_URL=) keeps the names by direction from the centre.
    'overpass_url' => (string) env('OVERPASS_URL', 'https://overpass-api.de/api/interpreter'),
    // Place cards' stories: a Wikipedia article's summary ({lang} el or en, {title} encoded). Empty: no stories.
    'wikipedia_summary_url' => (string) env('WIKIPEDIA_SUMMARY_URL', 'https://{lang}.wikipedia.org/api/rest_v1/page/summary/{title}'),
];
