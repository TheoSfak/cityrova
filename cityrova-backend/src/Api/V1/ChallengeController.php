<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Modules\Challenge\ChallengeService;

/** Challenges: list, detail with leaderboard, club/buddies challenges, joining and invitations. */
final class ChallengeController
{
    public function index(Request $r): Response
    {
        return Response::ok(ChallengeService::list($r->userId(), $r->query));
    }

    public function create(Request $r): Response
    {
        return Response::ok(ChallengeService::create($r->userId(), $r->body), 201);
    }

    public function show(Request $r): Response
    {
        return Response::ok(ChallengeService::show($r->userId(), (int) $r->param('id')));
    }

    public function update(Request $r): Response
    {
        return Response::ok(ChallengeService::update($r->userId(), (int) $r->param('id'), $r->body));
    }

    public function cancel(Request $r): Response
    {
        return Response::ok(ChallengeService::cancel($r->userId(), (int) $r->param('id')));
    }

    public function join(Request $r): Response
    {
        return Response::ok(ChallengeService::join($r->userId(), (int) $r->param('id'), $r->body));
    }

    public function updateParticipation(Request $r): Response
    {
        return Response::ok(ChallengeService::updateParticipation($r->userId(), (int) $r->param('id'), $r->body));
    }

    public function leave(Request $r): Response
    {
        ChallengeService::leave($r->userId(), (int) $r->param('id'));
        return Response::ok(['left' => true]);
    }

    public function invite(Request $r): Response
    {
        return Response::ok(ChallengeService::invite($r->userId(), (int) $r->param('id'), $r->body));
    }
}
