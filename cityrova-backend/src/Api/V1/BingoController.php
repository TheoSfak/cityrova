<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Modules\Bingo\BingoService;

/** The signed-in person's weekly bingo card (GET /bingo, ?brief=1 for the Feed's small card) and the app saying it celebrated it (POST /bingo/seen). */
final class BingoController
{
    public function show(Request $r): Response
    {
        if (!empty($r->query['brief'])) {
            return Response::ok(BingoService::brief($r->userId()));
        }
        return Response::ok(BingoService::show($r->userId()));
    }

    public function seen(Request $r): Response
    {
        return Response::ok(BingoService::markSeen($r->userId()));
    }
}
