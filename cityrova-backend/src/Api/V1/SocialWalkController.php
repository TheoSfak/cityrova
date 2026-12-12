<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Modules\Walk\CheerService;
use Cityrova\Modules\Walk\CompanionService;
use Cityrova\Modules\Walk\MomentService;
use Cityrova\Modules\Walk\TogetherService;
use Cityrova\Modules\Walk\WalkPostService;

/** Walks meet the social graph (spec §4.3 A, B, E, F): companions, moments, live cheers, publishing, co-walk album. */
final class SocialWalkController
{
    // ---------------------------------------------------------------- Live Cheers

    public function updateSession(Request $r): Response
    {
        return Response::ok(CheerService::setLive($r->userId(), $this->id($r), $r->body));
    }

    public function liveWalks(Request $r): Response
    {
        return Response::ok(CheerService::liveWalks($r->userId()), 200, ['poll_after_ms' => 30000]);
    }

    public function cheer(Request $r): Response
    {
        return Response::ok(CheerService::cheer($r->userId(), $this->id($r), $r->body), 201);
    }

    // ---------------------------------------------------------------- Co-Walking

    public function companions(Request $r): Response
    {
        return Response::ok(CompanionService::list($r->userId(), $this->id($r)));
    }

    public function tag(Request $r): Response
    {
        return Response::ok(CompanionService::tag($r->userId(), $this->id($r), $r->body), 201);
    }

    public function suggestions(Request $r): Response
    {
        return Response::ok(CompanionService::suggestions($r->userId(), $this->id($r)));
    }

    public function respond(Request $r): Response
    {
        return Response::ok(CompanionService::respond($r->userId(), $this->id($r), $r->body));
    }

    public function untag(Request $r): Response
    {
        CompanionService::remove($r->userId(), $this->id($r), (int) $r->param('userId'));
        return Response::ok(['removed' => true]);
    }

    public function myTags(Request $r): Response
    {
        [$items, $next] = CompanionService::myTags(
            $r->userId(),
            (string) ($r->input('status') ?? 'invited'),
            $r->input('cursor'),
            $r->input('limit')
        );
        return Response::ok($items, 200, ['next_cursor' => $next]);
    }

    // ---------------------------------------------------------------- Walk Together (automatic, not tagged)

    public function together(Request $r): Response
    {
        return Response::ok(TogetherService::forSession($r->userId(), $this->id($r)));
    }

    // ---------------------------------------------------------------- Walk Moments

    public function moments(Request $r): Response
    {
        return Response::ok(MomentService::list($r->userId(), $this->id($r)));
    }

    public function addMoment(Request $r): Response
    {
        return Response::ok(MomentService::create($r->userId(), $this->id($r), $r->body), 201);
    }

    public function deleteMoment(Request $r): Response
    {
        MomentService::delete($r->userId(), $this->id($r), (int) $r->param('momentId'));
        return Response::ok(['deleted' => true]);
    }

    // ---------------------------------------------------------------- Publishing & shared album

    public function publish(Request $r): Response
    {
        return Response::ok(WalkPostService::publish($r->userId(), $this->id($r), $r->body));
    }

    public function unpublish(Request $r): Response
    {
        return Response::ok(WalkPostService::unpublish($r->userId(), $this->id($r)));
    }

    public function addAlbumPhotos(Request $r): Response
    {
        return Response::ok(WalkPostService::addPhotos($r->userId(), $this->id($r), $r->body), 201);
    }

    public function removeAlbumPhoto(Request $r): Response
    {
        WalkPostService::removePhoto($r->userId(), $this->id($r), (int) $r->param('mediaId'));
        return Response::ok(['deleted' => true]);
    }

    private function id(Request $r): int
    {
        return (int) $r->param('id');
    }
}
