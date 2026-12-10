<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Modules\Explore\ExploreService;

/** The signed-in person's fog of war and a city's neighbourhoods (GET /explore?city=), and the Feed's line (GET /explore/brief). */
final class FogController
{
    public function show(Request $r): Response
    {
        $city = $r->query['city'] ?? null;
        return Response::ok(ExploreService::show($r->userId(), is_string($city) ? $city : null));
    }

    public function brief(Request $r): Response
    {
        return Response::ok(ExploreService::brief($r->userId()));
    }
}
