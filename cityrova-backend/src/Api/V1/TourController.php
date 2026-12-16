<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Modules\Walk\TourService;

/** Walking tours: lists, a tour's page, writing one (guides), and its stops on the walk. */
final class TourController
{
    public function index(Request $r): Response
    {
        return Response::ok(TourService::list($r->userId(), $r->query));
    }

    public function mine(Request $r): Response
    {
        return Response::ok(TourService::mine($r->userId()));
    }

    public function show(Request $r): Response
    {
        return Response::ok(TourService::show($r->userId(), $this->id($r)));
    }

    public function create(Request $r): Response
    {
        return Response::ok(TourService::create($r->userId(), $r->body), 201);
    }

    public function update(Request $r): Response
    {
        return Response::ok(TourService::update($r->userId(), $this->id($r), $r->body));
    }

    public function delete(Request $r): Response
    {
        TourService::delete($r->userId(), $this->id($r));
        return Response::ok(['deleted' => true]);
    }

    public function addStop(Request $r): Response
    {
        return Response::ok(TourService::addStop($r->userId(), $this->id($r), $r->body), 201);
    }

    public function updateStop(Request $r): Response
    {
        return Response::ok(TourService::updateStop($r->userId(), $this->id($r), $this->stop($r), $r->body));
    }

    public function deleteStop(Request $r): Response
    {
        return Response::ok(TourService::deleteStop($r->userId(), $this->id($r), $this->stop($r)));
    }

    public function reorder(Request $r): Response
    {
        return Response::ok(TourService::reorder($r->userId(), $this->id($r), $r->body));
    }

    public function unlock(Request $r): Response
    {
        return Response::ok(TourService::unlock($r->userId(), $this->id($r), $this->stop($r), $r->body));
    }

    public function answer(Request $r): Response
    {
        return Response::ok(TourService::answer($r->userId(), $this->id($r), $this->stop($r), $r->body));
    }

    public function rate(Request $r): Response
    {
        return Response::ok(TourService::rate($r->userId(), $this->id($r), $r->body));
    }

    public function applyGuide(Request $r): Response
    {
        return Response::ok(\Cityrova\Modules\Walk\GuideApplicationService::apply($r->userId(), $r->body), 201);
    }

    private function id(Request $r): int
    {
        return (int) $r->param('id');
    }

    private function stop(Request $r): int
    {
        return (int) $r->param('stop');
    }
}
