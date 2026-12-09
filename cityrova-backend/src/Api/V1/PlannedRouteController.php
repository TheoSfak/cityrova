<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Modules\Walk\PlannedRouteService;
use Cityrova\Modules\Walk\RoutingService;

/** Stage C: drawing a route, sharing it, walking it, and times on it. */
final class PlannedRouteController
{
    /** POST /routes/plan: the line through tapped points (along streets when routing is on). */
    public function plan(Request $r): Response
    {
        return Response::ok(RoutingService::plan($r->userId(), $r->body));
    }

    public function index(Request $r): Response
    {
        [$items, $next] = PlannedRouteService::mine($r->userId(), $r->query['cursor'] ?? null, $r->query['limit'] ?? null);
        return Response::ok($items, 200, ['next_cursor' => $next, 'follows_streets' => RoutingService::enabled()]);
    }

    public function walked(Request $r): Response
    {
        return Response::ok(PlannedRouteService::walked($r->userId()));
    }

    public function create(Request $r): Response
    {
        return Response::ok(PlannedRouteService::create($r->userId(), $r->body), 201);
    }

    public function show(Request $r): Response
    {
        return Response::ok(PlannedRouteService::show($r->userId(), $this->id($r)));
    }

    public function update(Request $r): Response
    {
        return Response::ok(PlannedRouteService::update($r->userId(), $this->id($r), $r->body));
    }

    public function delete(Request $r): Response
    {
        PlannedRouteService::delete($r->userId(), $this->id($r));
        return Response::ok(['deleted' => true]);
    }

    public function challenge(Request $r): Response
    {
        return Response::ok(PlannedRouteService::challenge($r->userId(), $this->id($r), $r->body));
    }

    public function follow(Request $r): Response
    {
        return Response::ok(PlannedRouteService::follow($r->userId(), $this->id($r), $r->body));
    }

    public function removeAttempt(Request $r): Response
    {
        PlannedRouteService::removeAttempt($r->userId(), $this->id($r));
        return Response::ok(['deleted' => true]);
    }

    private function id(Request $r): int
    {
        return (int) $r->param('id');
    }
}
