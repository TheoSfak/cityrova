<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Modules\Squad\SquadService;

/** Squads: a few Walking Buddies with one shared weekly goal, the streak, invitations and nudges. */
final class SquadController
{
    public function index(Request $r): Response
    {
        return Response::ok(SquadService::list($r->userId()));
    }

    public function create(Request $r): Response
    {
        return Response::ok(SquadService::create($r->userId(), $r->body), 201);
    }

    public function show(Request $r): Response
    {
        return Response::ok(SquadService::show($r->userId(), (int) $r->param('id')));
    }

    public function update(Request $r): Response
    {
        return Response::ok(SquadService::update($r->userId(), (int) $r->param('id'), $r->body));
    }

    public function join(Request $r): Response
    {
        return Response::ok(SquadService::join($r->userId(), (int) $r->param('id')));
    }

    public function leave(Request $r): Response
    {
        SquadService::leave($r->userId(), (int) $r->param('id'));
        return Response::ok(['left' => true]);
    }

    public function invite(Request $r): Response
    {
        return Response::ok(SquadService::invite($r->userId(), (int) $r->param('id'), $r->body));
    }

    public function remove(Request $r): Response
    {
        return Response::ok(SquadService::remove($r->userId(), (int) $r->param('id'), (int) $r->param('userId')));
    }

    public function nudge(Request $r): Response
    {
        return Response::ok(SquadService::nudge($r->userId(), (int) $r->param('id'), $r->body));
    }
}
