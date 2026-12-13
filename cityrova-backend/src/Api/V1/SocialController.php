<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Modules\Post\PostService;
use Cityrova\Modules\Social\BuddyInviteService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Social\ProfileViewService;
use Cityrova\Modules\Social\WalkerDiscovery;

/** Profiles of other people, follows, requests, blocks and mutes. */
final class SocialController
{
    public function search(Request $r): Response
    {
        return Response::ok(GraphService::search($r->userId(), (string) $r->input('q', ''), $r->input('limit')));
    }

    /** GET /users/suggested — people to follow, for Discover. */
    public function suggested(Request $r): Response
    {
        return Response::ok(GraphService::suggested($r->userId(), $r->input('limit')));
    }

    /** GET /users/discover — Find walkers: people to walk with, filtered and ordered by how well they match. */
    public function discover(Request $r): Response
    {
        [$items, $meta] = WalkerDiscovery::discover($r->userId(), [
            'city' => $r->input('city'), 'pace' => $r->input('pace'), 'age' => $r->input('age'), 'when' => $r->input('when'),
            'open' => $r->input('open'), 'cursor' => $r->input('cursor'), 'limit' => $r->input('limit'),
        ]);
        return Response::ok($items, 200, $meta);
    }

    public function show(Request $r): Response
    {
        return Response::ok(ProfileViewService::byId($r->userId(), (int) $r->param('id')));
    }

    public function showByUsername(Request $r): Response
    {
        return Response::ok(ProfileViewService::byUsername($r->userId(), (string) $r->param('username')));
    }

    public function posts(Request $r): Response
    {
        [$items, $next] = PostService::userFeed($r->userId(), (int) $r->param('id'), $r->input('cursor'), $r->input('limit'));
        return Response::ok($items, 200, ['next_cursor' => $next]);
    }

    public function followers(Request $r): Response
    {
        [$items, $next] = GraphService::connections($r->userId(), (int) $r->param('id'), 'followers', $r->input('cursor'), $r->input('limit'));
        return Response::ok($items, 200, ['next_cursor' => $next]);
    }

    public function following(Request $r): Response
    {
        [$items, $next] = GraphService::connections($r->userId(), (int) $r->param('id'), 'following', $r->input('cursor'), $r->input('limit'));
        return Response::ok($items, 200, ['next_cursor' => $next]);
    }

    public function follow(Request $r): Response
    {
        $status = GraphService::follow($r->userId(), (int) $r->param('id'));
        return Response::ok(['status' => $status, 'relationship' => GraphService::relationship($r->userId(), (int) $r->param('id'))]);
    }

    public function unfollow(Request $r): Response
    {
        GraphService::unfollow($r->userId(), (int) $r->param('id'));
        return Response::ok(['relationship' => GraphService::relationship($r->userId(), (int) $r->param('id'))]);
    }

    public function block(Request $r): Response
    {
        GraphService::block($r->userId(), (int) $r->param('id'));
        return Response::ok(['blocked' => true]);
    }

    public function unblock(Request $r): Response
    {
        GraphService::unblock($r->userId(), (int) $r->param('id'));
        return Response::ok(['blocked' => false]);
    }

    public function mute(Request $r): Response
    {
        GraphService::mute($r->userId(), (int) $r->param('id'));
        return Response::ok(['muted' => true]);
    }

    public function unmute(Request $r): Response
    {
        GraphService::unmute($r->userId(), (int) $r->param('id'));
        return Response::ok(['muted' => false]);
    }

    public function removeFollower(Request $r): Response
    {
        GraphService::removeFollower($r->userId(), (int) $r->param('id'));
        return Response::ok(['removed' => true]);
    }

    public function requests(Request $r): Response
    {
        [$items, $next] = GraphService::pendingRequests($r->userId(), $r->input('cursor'), $r->input('limit'));
        return Response::ok($items, 200, ['next_cursor' => $next]);
    }

    public function acceptRequest(Request $r): Response
    {
        GraphService::acceptRequest($r->userId(), (int) $r->param('id'));
        // How I stand with them now, so the list can offer "Follow back" (one tap to Walking Buddies).
        return Response::ok(['status' => 'accepted', 'relationship' => GraphService::relationship($r->userId(), (int) $r->param('id'))]);
    }

    public function declineRequest(Request $r): Response
    {
        GraphService::declineRequest($r->userId(), (int) $r->param('id'));
        return Response::ok(['status' => 'declined']);
    }

    public function buddies(Request $r): Response
    {
        [$items, $next] = GraphService::buddies($r->userId(), $r->input('cursor'), $r->input('limit'));
        return Response::ok($items, 200, ['next_cursor' => $next]);
    }

    /** GET /me/buddies/follow-back — people who follow me and are one tap from being Walking Buddies. */
    public function followBack(Request $r): Response
    {
        return Response::ok(GraphService::followBack($r->userId(), $r->input('limit')));
    }

    /** GET /me/buddy-invite — my Walking Buddy invite link. */
    public function myInvite(Request $r): Response
    {
        return Response::ok(BuddyInviteService::mine($r->userId()));
    }

    /** POST /me/buddy-invite/reset — a new link; the old one stops working. */
    public function resetInvite(Request $r): Response
    {
        return Response::ok(BuddyInviteService::reset($r->userId()));
    }

    /** GET /buddy-invites/{code} — who invites, before the tap. */
    public function showInvite(Request $r): Response
    {
        return Response::ok(BuddyInviteService::preview($r->userId(), (string) $r->param('code')));
    }

    /** POST /buddy-invites/{code}/accept — follow each other at once. */
    public function acceptInvite(Request $r): Response
    {
        return Response::ok(BuddyInviteService::accept($r->userId(), (string) $r->param('code')));
    }

    public function blocked(Request $r): Response
    {
        [$items, $next] = GraphService::blocked($r->userId(), $r->input('cursor'), $r->input('limit'));
        return Response::ok($items, 200, ['next_cursor' => $next]);
    }

    public function muted(Request $r): Response
    {
        [$items, $next] = GraphService::muted($r->userId(), $r->input('cursor'), $r->input('limit'));
        return Response::ok($items, 200, ['next_cursor' => $next]);
    }
}
