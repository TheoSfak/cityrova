<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Modules\Explore\PlaceService;
use Cityrova\Modules\Post\PostService;

/** The signed-in person's album of place cards (GET /places?city=) and one card (GET /places/{id}) with the posts about it. */
final class PlaceController
{
    public function album(Request $r): Response
    {
        $city = $r->query['city'] ?? null;
        return Response::ok(PlaceService::album($r->userId(), is_string($city) ? $city : null));
    }

    /** GET /places/{id}/posts: posts about it that the person may see. */
    public function posts(Request $r): Response
    {
        [$items, $next] = PostService::placeFeed($r->userId(), (int) $r->param('id'), $r->input('cursor'), $r->input('limit'));
        return Response::ok($items, 200, ['next_cursor' => $next]);
    }

    public function show(Request $r): Response
    {
        return Response::ok(PlaceService::card($r->userId(), (int) $r->param('id')));
    }
}
