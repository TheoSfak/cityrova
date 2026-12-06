<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Modules\Walk\PrivacyZoneService;
use Cityrova\Modules\Walk\RouteService;
use Cityrova\Modules\Walk\WalkSessionService;

/** GPS engine: /walk-sessions…, /routes/{id}, /safety/privacy-zones (spec §4.7, §7). Owner only. */
final class WalkController
{
    public function index(Request $r): Response
    {
        [$items, $next] = WalkSessionService::list($r->userId(), $r->input('cursor'), $r->input('limit'));
        return Response::ok($items, 200, ['next_cursor' => $next]);
    }

    public function start(Request $r): Response
    {
        [$session, $created] = WalkSessionService::start($r->userId(), $r->body);
        return Response::ok($session, $created ? 201 : 200);
    }

    public function show(Request $r): Response
    {
        return Response::ok(WalkSessionService::show($r->userId(), $this->id($r)));
    }

    public function points(Request $r): Response
    {
        return Response::ok(WalkSessionService::addPoints($r->userId(), $this->id($r), $r->body));
    }

    public function pause(Request $r): Response
    {
        return Response::ok(WalkSessionService::pause($r->userId(), $this->id($r), $r->body));
    }

    public function resume(Request $r): Response
    {
        return Response::ok(WalkSessionService::resume($r->userId(), $this->id($r), $r->body));
    }

    /** Answers 202: the walk is being processed by the worker. */
    public function finish(Request $r): Response
    {
        $session = WalkSessionService::finish($r->userId(), $this->id($r), $r->body);
        return Response::ok($session, $session['status'] === 'processing' ? 202 : 200);
    }

    public function cancel(Request $r): Response
    {
        WalkSessionService::cancel($r->userId(), $this->id($r));
        return Response::ok(['status' => 'cancelled']);
    }

    public function delete(Request $r): Response
    {
        WalkSessionService::delete($r->userId(), $this->id($r));
        return Response::ok(['deleted' => true]);
    }

    public function route(Request $r): Response
    {
        return Response::ok(RouteService::show($r->userId(), $this->id($r)));
    }

    public function updateRoute(Request $r): Response
    {
        return Response::ok(RouteService::update($r->userId(), $this->id($r), $r->body));
    }

    public function zones(Request $r): Response
    {
        return Response::ok(PrivacyZoneService::list($r->userId()));
    }

    public function createZone(Request $r): Response
    {
        return Response::ok(PrivacyZoneService::create($r->userId(), $r->body), 201);
    }

    public function deleteZone(Request $r): Response
    {
        PrivacyZoneService::delete($r->userId(), $this->id($r));
        return Response::ok(['deleted' => true]);
    }

    private function id(Request $r): int
    {
        return (int) $r->param('id');
    }
}
