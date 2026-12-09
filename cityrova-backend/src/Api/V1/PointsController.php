<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Modules\Points\AchievementService;
use Cityrova\Modules\Points\PointsService;

/** The signed-in person's own points and achievements. Nobody else's points are ever returned. */
final class PointsController
{
    public function points(Request $r): Response
    {
        $summary = PointsService::summary($r->userId(), $r->input('cursor'), $r->input('limit'));
        $next = $summary['next_cursor'];
        unset($summary['next_cursor']);
        return Response::ok($summary, 200, ['next_cursor' => $next]);
    }

    public function achievements(Request $r): Response
    {
        return Response::ok(AchievementService::list($r->userId()));
    }

    public function fresh(Request $r): Response
    {
        return Response::ok(AchievementService::fresh($r->userId()));
    }

    public function seen(Request $r): Response
    {
        return Response::ok(AchievementService::markSeen($r->userId(), $r->body));
    }

    public function pin(Request $r): Response
    {
        return Response::ok(AchievementService::pin($r->userId(), $r->body));
    }

    public function share(Request $r): Response
    {
        return Response::ok(AchievementService::share($r->userId(), (string) $r->param('code'), $r->body), 201);
    }
}
