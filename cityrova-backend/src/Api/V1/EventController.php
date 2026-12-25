<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Modules\Event\EventAlbumService;
use Cityrova\Modules\Event\EventChatService;
use Cityrova\Modules\Event\EventService;
use Cityrova\Modules\Event\RecapService;

/** Group walks: /walk-events… (spec §7). */
final class EventController
{
    public function index(Request $r): Response
    {
        [$items, $next] = EventService::list($r->userId(), $r->query);
        return Response::ok($items, 200, ['next_cursor' => $next]);
    }

    public function create(Request $r): Response
    {
        return Response::ok(EventService::create($r->userId(), $r->body), 201);
    }

    public function show(Request $r): Response
    {
        return Response::ok(EventService::show($r->userId(), $this->id($r)));
    }

    public function update(Request $r): Response
    {
        return Response::ok(EventService::update($r->userId(), $this->id($r), $r->body));
    }

    public function repeat(Request $r): Response
    {
        return Response::ok(EventService::repeat($r->userId(), $this->id($r), $r->body), 201);
    }

    public function cancel(Request $r): Response
    {
        EventService::cancel($r->userId(), $this->id($r));
        return Response::ok(['status' => 'cancelled']);
    }

    /** POST /walk-events/{id}/join-requests — joins, or asks to join when approval is required. */
    public function join(Request $r): Response
    {
        $event = EventService::join($r->userId(), $this->id($r), $r->body);
        return Response::ok($event, in_array($event['my_participation']['status'] ?? null, ['pending', 'waitlist'], true) ? 202 : 200);
    }

    public function leave(Request $r): Response
    {
        EventService::leave($r->userId(), $this->id($r));
        return Response::ok(['status' => 'left']);
    }

    /** GET /walk-events/{id}/join-requests — the organizer's pending list. */
    public function requests(Request $r): Response
    {
        [$items, $next] = EventService::participants($r->userId(), $this->id($r), 'pending', $r->input('cursor'), $r->input('limit'));
        return Response::ok($items, 200, ['next_cursor' => $next]);
    }

    public function decide(Request $r): Response
    {
        $decision = (string) $r->input('decision', '');
        EventService::decide($r->userId(), $this->id($r), (int) $r->param('userId'), $decision);
        return Response::ok(['status' => $decision === 'approve' ? 'going' : 'declined']);
    }

    public function participants(Request $r): Response
    {
        [$items, $next] = EventService::participants(
            $r->userId(),
            $this->id($r),
            (string) $r->input('status', 'going'),
            $r->input('cursor'),
            $r->input('limit')
        );
        return Response::ok($items, 200, ['next_cursor' => $next]);
    }

    public function removeParticipant(Request $r): Response
    {
        EventService::removeParticipant($r->userId(), $this->id($r), (int) $r->param('userId'));
        return Response::ok(['status' => 'removed']);
    }

    public function invite(Request $r): Response
    {
        return Response::ok(EventService::invite($r->userId(), $this->id($r), $r->input('user_ids')));
    }

    public function thank(Request $r): Response
    {
        return Response::ok(EventService::thank($r->userId(), $this->id($r)));
    }

    // recap

    public function recap(Request $r): Response
    {
        return Response::ok(RecapService::create($r->userId(), $this->id($r), $r->body), 201);
    }

    public function recapName(Request $r): Response
    {
        return Response::ok(RecapService::showName($r->userId(), $this->id($r), $r->input('show') === true));
    }

    public function again(Request $r): Response
    {
        return Response::ok(RecapService::again($r->userId(), $this->id($r), true));
    }

    public function notAgain(Request $r): Response
    {
        return Response::ok(RecapService::again($r->userId(), $this->id($r), false));
    }

    public function recapPhoto(Request $r): Response
    {
        $show = $r->input('in_recap') === true;
        RecapService::showPhoto($r->userId(), $this->id($r), (int) $r->param('photoId'), $show);
        return Response::ok(['in_recap' => $show]);
    }

    // chat

    public function messages(Request $r): Response
    {
        [$items, $meta] = EventChatService::messages($r->userId(), $this->id($r), $r->query);
        return Response::ok($items, 200, $meta);
    }

    public function postMessage(Request $r): Response
    {
        return Response::ok(EventChatService::post($r->userId(), $this->id($r), $r->body), 201);
    }

    public function deleteMessage(Request $r): Response
    {
        EventChatService::delete($r->userId(), $this->id($r), (int) $r->param('messageId'));
        return Response::ok(['deleted' => true]);
    }

    // album

    public function album(Request $r): Response
    {
        [$items, $next] = EventAlbumService::list($r->userId(), $this->id($r), $r->input('cursor'), $r->input('limit'));
        return Response::ok($items, 200, ['next_cursor' => $next]);
    }

    public function addPhotos(Request $r): Response
    {
        return Response::ok(EventAlbumService::add($r->userId(), $this->id($r), $r->body), 201);
    }

    public function removePhoto(Request $r): Response
    {
        EventAlbumService::remove($r->userId(), $this->id($r), (int) $r->param('photoId'));
        return Response::ok(['deleted' => true]);
    }

    private function id(Request $r): int
    {
        return (int) $r->param('id');
    }
}
