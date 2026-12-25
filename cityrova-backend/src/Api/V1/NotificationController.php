<?php

declare(strict_types=1);

namespace Cityrova\Api\V1;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Modules\Moderation\ReportService;
use Cityrova\Modules\Notification\NotificationService;

/** Notifications, push device tokens and reports. */
final class NotificationController
{
    public function index(Request $r): Response
    {
        // grouped=1: many about the same thing as one (apps before 0.22 read them one by one).
        $grouped = (string) $r->input('grouped', '') === '1';
        [$items, $next] = NotificationService::list($r->userId(), $r->input('cursor'), $r->input('limit'), $grouped);
        return Response::ok($items, 200, ['next_cursor' => $next, 'unread' => NotificationService::unreadCount($r->userId(), $grouped)]);
    }

    public function unreadCount(Request $r): Response
    {
        return Response::ok(['unread' => NotificationService::unreadCount($r->userId(), (string) $r->input('grouped', '') === '1')]);
    }

    public function markRead(Request $r): Response
    {
        $ids = $r->input('ids');
        $count = NotificationService::markRead($r->userId(), is_array($ids) ? $ids : null);
        return Response::ok(['marked' => $count, 'unread' => NotificationService::unreadCount($r->userId())]);
    }

    public function registerDevice(Request $r): Response
    {
        NotificationService::registerDevice($r->userId(), $r->body);
        return Response::ok(['registered' => true]);
    }

    public function removeDevice(Request $r): Response
    {
        NotificationService::removeDevice($r->userId(), (string) $r->input('token', ''));
        return Response::ok(['removed' => true]);
    }

    public function report(Request $r): Response
    {
        return Response::ok(ReportService::create($r->userId(), $r->body), 202);
    }
}
