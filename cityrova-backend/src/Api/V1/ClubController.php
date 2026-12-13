<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Modules\Club\ClubService;
use Cityrova\Modules\Post\PostService;

final class ClubController
{
    public function index(Request $r): Response
    {
        [$items, $next] = ClubService::list($r->userId(), $r->query);
        return Response::ok($items, 200, ['next_cursor' => $next]);
    }

    public function create(Request $r): Response
    {
        return Response::ok(ClubService::create($r->userId(), $r->body), 201);
    }

    public function show(Request $r): Response
    {
        return Response::ok(ClubService::show($r->userId(), (int) $r->param('id')));
    }

    public function update(Request $r): Response
    {
        return Response::ok(ClubService::update($r->userId(), (int) $r->param('id'), $r->body));
    }

    /** What deleting the club would take with it (the creator only), for the warnings before. */
    public function deletion(Request $r): Response
    {
        return Response::ok(ClubService::deletionPreview($r->userId(), (int) $r->param('id')));
    }

    /** The creator deletes the club for good; confirm_name must be the club's name. */
    public function destroy(Request $r): Response
    {
        return Response::ok(['deleted' => true] + ClubService::deleteByCreator($r->userId(), (int) $r->param('id'), $r->body));
    }

    public function posts(Request $r): Response
    {
        ClubService::requireContentAccess($r->userId(), (int) $r->param('id'));
        [$items, $next] = PostService::clubFeed($r->userId(), (int) $r->param('id'), $r->input('cursor'), $r->input('limit'));
        return Response::ok($items, 200, ['next_cursor' => $next]);
    }

    public function join(Request $r): Response
    {
        return Response::ok(['status' => ClubService::join($r->userId(), (int) $r->param('id'))]);
    }

    public function leave(Request $r): Response
    {
        ClubService::leave($r->userId(), (int) $r->param('id'));
        return Response::ok(['left' => true]);
    }

    public function members(Request $r): Response
    {
        [$items, $next] = ClubService::members(
            $r->userId(),
            (int) $r->param('id'),
            (string) $r->input('status', 'active'),
            $r->input('cursor'),
            $r->input('limit')
        );
        return Response::ok($items, 200, ['next_cursor' => $next]);
    }

    public function approve(Request $r): Response
    {
        ClubService::approve($r->userId(), (int) $r->param('id'), (int) $r->param('userId'));
        return Response::ok(['status' => 'active']);
    }

    public function setRole(Request $r): Response
    {
        ClubService::setRole($r->userId(), (int) $r->param('id'), (int) $r->param('userId'), (string) $r->input('role', ''));
        return Response::ok(['role' => (string) $r->input('role')]);
    }

    public function removeMember(Request $r): Response
    {
        $ban = in_array($r->input('ban'), [true, 1, '1', 'true'], true);
        ClubService::removeMember($r->userId(), (int) $r->param('id'), (int) $r->param('userId'), $ban);
        return Response::ok(['removed' => true, 'banned' => $ban]);
    }
}
