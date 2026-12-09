<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Modules\Walk\LocationShareService;

/** "Show where I am" outside a walk: to friends for a while, or to an invite's people until they meet. */
final class LocationShareController
{
    public function mine(Request $r): Response
    {
        return Response::ok(LocationShareService::mine($r->userId()));
    }

    public function share(Request $r): Response
    {
        return Response::ok(LocationShareService::shareWithFriends($r->userId(), $r->body));
    }

    public function stopAll(Request $r): Response
    {
        return Response::ok(LocationShareService::stopAll($r->userId()));
    }

    public function report(Request $r): Response
    {
        return Response::ok(LocationShareService::report($r->userId(), $r->body));
    }

    public function index(Request $r): Response
    {
        return Response::ok(LocationShareService::index($r->userId()), 200, ['poll_after_ms' => LocationShareService::POLL_MS]);
    }

    public function dismiss(Request $r): Response
    {
        LocationShareService::dismiss($r->userId(), (int) $r->param('userId'));
        return Response::ok(['dismissed' => true]);
    }

    public function meet(Request $r): Response
    {
        return Response::ok(LocationShareService::meet($r->userId(), (int) $r->param('id')));
    }

    public function startMeet(Request $r): Response
    {
        return Response::ok(LocationShareService::startMeet($r->userId(), (int) $r->param('id')), 201);
    }

    public function stopMeet(Request $r): Response
    {
        return Response::ok(LocationShareService::stopMeet($r->userId(), (int) $r->param('id')));
    }
}
