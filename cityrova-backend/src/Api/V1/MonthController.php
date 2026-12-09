<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Modules\Walk\MonthService;

/** GET /me/month?month=YYYY-MM: the signed-in person's own month of walking ("My month"). */
final class MonthController
{
    public function show(Request $r): Response
    {
        $month = $r->input('month');
        return Response::ok(MonthService::recap($r->userId(), is_string($month) && $month !== '' ? $month : null));
    }
}
