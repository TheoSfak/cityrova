<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Modules\City\LeaderboardService;

/** GET /leaderboard?city_id=: a city's ranking this month (your city by default) and where you stand. */
final class LeaderboardController
{
    public function show(Request $r): Response
    {
        $city = $r->input('city_id');
        return Response::ok(LeaderboardService::forUser($r->userId(), is_string($city) && ctype_digit($city) ? (int) $city : null));
    }
}
