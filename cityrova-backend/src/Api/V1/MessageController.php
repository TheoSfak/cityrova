<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Modules\Message\DirectMessageService;

/** Direct Messages: /conversations… */
final class MessageController
{
    public function index(Request $r): Response
    {
        [$items, $next] = DirectMessageService::inbox($r->userId(), $r->input('cursor'), $r->input('limit'));
        return Response::ok($items, 200, ['next_cursor' => $next, 'unread_count' => DirectMessageService::unreadCount($r->userId())]);
    }

    public function unread(Request $r): Response
    {
        return Response::ok(['unread_count' => DirectMessageService::unreadCount($r->userId())]);
    }

    public function open(Request $r): Response
    {
        return Response::ok(DirectMessageService::open($r->userId(), $r->body), 201);
    }

    public function show(Request $r): Response
    {
        return Response::ok(DirectMessageService::show($r->userId(), (int) $r->param('id')));
    }

    public function update(Request $r): Response
    {
        return Response::ok(DirectMessageService::update($r->userId(), (int) $r->param('id'), $r->body));
    }

    public function clear(Request $r): Response
    {
        DirectMessageService::clear($r->userId(), (int) $r->param('id'));
        return Response::ok(['cleared' => true]);
    }

    public function messages(Request $r): Response
    {
        [$items, $meta] = DirectMessageService::messages($r->userId(), (int) $r->param('id'), $r->query);
        return Response::ok($items, 200, $meta);
    }

    public function post(Request $r): Response
    {
        return Response::ok(DirectMessageService::post($r->userId(), (int) $r->param('id'), $r->body), 201);
    }

    public function delete(Request $r): Response
    {
        DirectMessageService::delete($r->userId(), (int) $r->param('id'), (int) $r->param('messageId'));
        return Response::ok(['deleted' => true]);
    }
}
