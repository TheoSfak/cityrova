<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Modules\Heatmap\HeatmapService;
use Cityrova\Modules\Walk\CuratedRouteService;
use Cityrova\Support\MapTiles;

/** Map tab (spec §3.1, §4.6, §7): heatmaps, curated routes, route discovery, tile settings. */
final class MapController
{
    /** Public: the map background the app draws under its own data (vector style, raster fallback). */
    public function config(Request $r): Response
    {
        return Response::ok(MapTiles::client());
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
