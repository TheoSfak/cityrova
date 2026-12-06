<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Modules\Heatmap\HeatmapService;
use Cityrova\Modules\Walk\CuratedRouteService;

/** Map tab (spec §3.1, §4.6, §7): heatmaps, curated routes, route discovery, tile settings. */
final class MapController
{
    /** Public: the tile layer the app should draw under its own data. */
    public function config(Request $r): Response
    {
        return Response::ok([
            'tile_url' => (string) config('maps.tile_url'),
            'attribution' => (string) config('maps.tile_attribution'),
            'attribution_url' => (string) config('maps.tile_attribution_url'),
            'max_zoom' => (int) config('maps.max_zoom', 19),
        ]);
    }

    /** GET /heatmap/personal — the caller's own cells and walks (private). */
    public function personal(Request $r): Response
    {
        return Response::ok(HeatmapService::personal($r->userId(), $r->query));
    }

    /** GET /heatmap/city?city=slug&period=all|month&month=YYYY-MM — aggregated, k-anonymous levels. */
    public function city(Request $r): Response
    {
        return Response::ok(HeatmapService::cityBySlug((string) ($r->query['city'] ?? ''), $r->query));
    }

    public function curated(Request $r): Response
    {
        return Response::ok(CuratedRouteService::list($r->userId(), $r->query));
    }

    public function curatedShow(Request $r): Response
    {
        return Response::ok(CuratedRouteService::show($r->userId(), (int) $r->param('id')));
    }

    public function discover(Request $r): Response
    {
        return Response::ok(CuratedRouteService::discover($r->userId(), $r->query));
    }
}
