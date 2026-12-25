<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Modules\Post\CityFeed;
use Cityrova\Modules\Post\MemoryService;
use Cityrova\Modules\Post\MentionService;
use Cityrova\Modules\Post\PollService;
use Cityrova\Modules\Post\PostSocial;
use Cityrova\Modules\Post\PostService;
use Cityrova\Modules\Post\ThemeService;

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

    /** GET /feed/city: from people of my city I do not follow; the first page brings walks and new clubs there too. */
    public function city(Request $r): Response
    {
        [$items, $meta] = CityFeed::page($r->userId(), $r->input('cursor'), $r->input('limit'));
        return Response::ok($items, 200, $meta);
    }

    /** GET /me/memories: today's, at most one. */
    public function memories(Request $r): Response
    {
        return Response::ok(MemoryService::today($r->userId()));
    }

    public function theme(Request $r): Response
    {
        return Response::ok(ThemeService::current($r->userId()));
    }

    public function themePosts(Request $r): Response
    {
        $week = (string) $r->param('week');
        if (!ThemeService::valid($week)) {
            throw \Cityrova\Core\Http\HttpException::notFound();
        }
        [$items, $next] = ThemeService::posts($r->userId(), $week, $r->input('cursor'), $r->input('limit'));
        return Response::ok($items, 200, ['next_cursor' => $next, 'title' => ThemeService::title($week)]);
    }

    /** GET /mentions/suggest?q=&post_id= */
    public function mentionable(Request $r): Response
    {
        $post = $r->input('post_id');
        return Response::ok(MentionService::suggest($r->userId(), (string) $r->input('q', ''), is_numeric($post) ? (int) $post : null));
    }

    /** GET /me/can-poll: whether the composer offers a question outside a club. */
    public function canPoll(Request $r): Response
    {
        return Response::ok(['can' => PollService::isOrganizer($r->userId())]);
    }

    public function vote(Request $r): Response
    {
        return Response::ok(PollService::vote($r->userId(), (int) $r->param('id'), $r->input('option_id')));
    }

    /** GET /posts/{id}/reactions: who reacted. */
    public function reactors(Request $r): Response
    {
        [$items, $next, $unnamed] = PostSocial::reactors($r->userId(), (int) $r->param('id'), $r->input('cursor'), $r->input('limit'));
        return Response::ok($items, 200, ['next_cursor' => $next, 'unnamed' => $unnamed]);
    }

    public function replies(Request $r): Response
    {
        [$items, $next] = PostSocial::replies($r->userId(), (int) $r->param('id'), $r->input('cursor'));
        return Response::ok($items, 200, ['next_cursor' => $next]);
    }

    public function heart(Request $r): Response
    {
        return Response::ok(PostSocial::heart($r->userId(), (int) $r->param('id'), true));
    }

    public function unheart(Request $r): Response
    {
        return Response::ok(PostSocial::heart($r->userId(), (int) $r->param('id'), false));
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
        return Response::ok(PostService::react($r->userId(), (int) $r->param('id'), (string) $r->input('type', 'like'), $r->input('named') === true));
    }

    public function unreact(Request $r): Response
    {
        return Response::ok(PostService::unreact($r->userId(), (int) $r->param('id')));
    }

    public function comments(Request $r): Response
    {
        // threads=1: top-level comments with their number of replies; without it the flat list of apps before 0.22.
        $list = (string) $r->input('threads', '') === '1' ? PostSocial::threads(...) : PostService::comments(...);
        [$items, $next] = $list($r->userId(), (int) $r->param('id'), $r->input('cursor'), $r->input('limit'));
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
