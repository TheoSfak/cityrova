<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Modules\Explore\PlaceService;

/** The signed-in person's album of place cards (GET /places?city=) and one card (GET /places/{id}). */
final class PlaceController
{
    public function album(Request $r): Response
    {
        $city = $r->query['city'] ?? null;
        return Response::ok(PlaceService::album($r->userId(), is_string($city) ? $city : null));
    }

    public function show(Request $r): Response
    {
        return Response::ok(PlaceService::card($r->userId(), (int) $r->param('id')));
    }
}
