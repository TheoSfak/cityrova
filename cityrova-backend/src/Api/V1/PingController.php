<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Modules\Ping\PingService;

final class PingController
{
    public function index(Request $r): Response
    {
        return Response::ok(PingService::list($r->userId()));
    }

    public function create(Request $r): Response
    {
        return Response::ok(PingService::create($r->userId(), $r->body), 201);
    }

    public function show(Request $r): Response
    {
        return Response::ok(PingService::show($r->userId(), (int) $r->param('id')));
    }

    public function cancel(Request $r): Response
    {
        PingService::cancel($r->userId(), (int) $r->param('id'));
        return Response::ok(['status' => 'cancelled']);
    }

    public function respond(Request $r): Response
    {
        return Response::ok(PingService::respond($r->userId(), (int) $r->param('id'), (string) $r->input('status', '')));
    }

    public function pulse(Request $r): Response
    {
        return Response::ok(PingService::pulse($r->userId()));
    }

    public function seen(Request $r): Response
    {
        return Response::ok(PingService::seen($r->userId(), (int) $r->param('id'), $r->input('user_ids')));
    }

    public function messages(Request $r): Response
    {
        [$items, $meta] = PingService::messagesWithMeta($r->userId(), (int) $r->param('id'), (int) $r->input('after_id', 0));
        return Response::ok($items, 200, $meta);
    }

    public function postMessage(Request $r): Response
    {
        return Response::ok(PingService::postMessage($r->userId(), (int) $r->param('id'), $r->body), 201);
    }

    public function deleteMessage(Request $r): Response
    {
        PingService::deleteMessage($r->userId(), (int) $r->param('id'), (int) $r->param('messageId'));
        return Response::ok(['deleted' => true]);
    }
}
