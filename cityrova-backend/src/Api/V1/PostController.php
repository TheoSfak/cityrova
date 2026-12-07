<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Modules\Post\PostService;

final class PostController
{
    public function home(Request $r): Response
    {
        [$items, $next] = PostService::homeFeed($r->userId(), $r->input('cursor'), $r->input('limit'));
        return Response::ok($items, 200, ['next_cursor' => $next]);
    }

    public function public(Request $r): Response
    {
        $city = $r->input('city_id');
        [$items, $next] = PostService::publicFeed($r->userId(), is_numeric($city) ? (int) $city : null, $r->input('cursor'), $r->input('limit'));
        return Response::ok($items, 200, ['next_cursor' => $next]);
    }

    public function saved(Request $r): Response
    {
        [$items, $next] = PostService::savedFeed($r->userId(), $r->input('cursor'), $r->input('limit'));
        return Response::ok($items, 200, ['next_cursor' => $next]);
    }

    public function create(Request $r): Response
    {
        return Response::ok(PostService::create($r->userId(), $r->body), 201);
    }

    public function show(Request $r): Response
    {
        return Response::ok(PostService::show($r->userId(), (int) $r->param('id')));
    }

    public function update(Request $r): Response
    {
        return Response::ok(PostService::update($r->userId(), (int) $r->param('id'), $r->body));
    }

    public function delete(Request $r): Response
    {
        PostService::delete($r->userId(), (int) $r->param('id'));
        return Response::ok(['deleted' => true]);
    }

    public function react(Request $r): Response
    {
        return Response::ok(PostService::react($r->userId(), (int) $r->param('id'), (string) $r->input('type', 'like')));
    }

    public function unreact(Request $r): Response
    {
        return Response::ok(PostService::unreact($r->userId(), (int) $r->param('id')));
    }

    public function comments(Request $r): Response
    {
        [$items, $next] = PostService::comments($r->userId(), (int) $r->param('id'), $r->input('cursor'), $r->input('limit'));
        return Response::ok($items, 200, ['next_cursor' => $next]);
    }

    public function comment(Request $r): Response
    {
        return Response::ok(PostService::comment($r->userId(), (int) $r->param('id'), $r->body), 201);
    }

    public function updateComment(Request $r): Response
    {
        return Response::ok(PostService::editComment($r->userId(), (int) $r->param('id'), $r->body));
    }

    public function deleteComment(Request $r): Response
    {
        PostService::deleteComment($r->userId(), (int) $r->param('id'));
        return Response::ok(['deleted' => true]);
    }

    public function save(Request $r): Response
    {
        PostService::save($r->userId(), (int) $r->param('id'));
        return Response::ok(['saved' => true]);
    }

    public function unsave(Request $r): Response
    {
        PostService::unsave($r->userId(), (int) $r->param('id'));
        return Response::ok(['saved' => false]);
    }
}
