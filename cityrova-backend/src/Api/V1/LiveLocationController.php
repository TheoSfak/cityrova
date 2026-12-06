<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Modules\Walk\LiveLocationService;

/** Live Location Sharing: the walker's viewer list, and the viewer's shared walks. */
final class LiveLocationController
{
    public function viewers(Request $r): Response
    {
        return Response::ok(LiveLocationService::viewers($r->userId(), (int) $r->param('id')));
    }

    public function share(Request $r): Response
    {
        return Response::ok(LiveLocationService::share($r->userId(), (int) $r->param('id'), $r->body));
    }

    public function index(Request $r): Response
    {
        return Response::ok(LiveLocationService::index($r->userId()), 200, ['poll_after_ms' => LiveLocationService::POLL_MS]);
    }

    public function show(Request $r): Response
    {
        return Response::ok(LiveLocationService::show($r->userId(), (int) $r->param('id')));
    }

    public function dismiss(Request $r): Response
    {
        LiveLocationService::dismiss($r->userId(), (int) $r->param('id'));
        return Response::ok(['dismissed' => true]);
    }
}
