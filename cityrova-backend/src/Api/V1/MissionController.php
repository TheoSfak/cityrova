<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Modules\Points\MissionService;

/** The mission of the day: GET /missions/today, POST /missions/today (draw), POST /missions/today/reroll. */
final class MissionController
{
    public function today(Request $r): Response
    {
        return Response::ok(MissionService::today($r->userId()));
    }

    public function draw(Request $r): Response
    {
        return Response::ok(MissionService::draw($r->userId()));
    }

    public function reroll(Request $r): Response
    {
        return Response::ok(MissionService::reroll($r->userId()));
    }
}
