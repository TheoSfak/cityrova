<?php

declare(strict_types=1);

namespace Cityrova\Web\Controllers\Admin;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\Session;
use Cityrova\Core\View;
use Cityrova\Modules\Admin\AuditLog;
use Cityrova\Modules\City\CityService;

/** /admin/events — group walks overview, participants inspection, cancel/moderate/restore. */
final class EventAdminController
{
    public function index(Request $request): Response
    {
        $q = trim((string) ($request->query['q'] ?? ''));
        $status = (string) ($request->query['status'] ?? '');
        $cityId = (int) ($request->query['city_id'] ?? 0);

        $where = ['1=1'];
        $params = [];
        if ($q !== '') {
            $where[] = '(e.title LIKE :q1 OR e.meeting_point_label LIKE :q2 OR p.username LIKE :q3)';
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $params += ['q1' => $like, 'q2' => $like, 'q3' => $like];
        }
        if (in_array($status, ['scheduled', 'cancelled', 'completed', 'removed'], true)) {
            $where[] = 'e.status = :st';
            $params['st'] = $status;
        }
        if ($cityId > 0) {
            $where[] = 'e.city_id = :city';
            $params['city'] = $cityId;
        }
        $whereSql = implode(' AND ', $where);
        $events = Database::fetchAll(
            "SELECT e.*, p.username AS organizer_username, c.name AS city_name, k.name AS club_name
             FROM walk_events e
             LEFT JOIN user_profiles p ON p.user_id = e.organizer_user_id
             LEFT JOIN cities c ON c.id = e.city_id
             LEFT JOIN walking_clubs k ON k.id = e.club_id
             WHERE {$whereSql}
             ORDER BY e.status = 'scheduled' DESC, e.starts_at DESC
             LIMIT 200",
            $params
        );

        return Response::html(View::render('admin/events', [
            'title' => __('admin.events'),
            'admin' => $request->attributes['admin'],
            'events' => $events,
            'cities' => CityService::active(),
            'q' => $q,
            'status' => $status,
            'cityId' => $cityId,
            'flash' => Session::pullFlash('admin_flash'),
            'nav' => 'events',
        ], 'layouts/admin'));
    }

    public function show(Request $request): Response
    {
        $id = (int) $request->param('id');
        $event = Database::fetch(
            "SELECT e.*, p.username AS organizer_username, p.display_name AS organizer_name, c.name AS city_name, k.name AS club_name
             FROM walk_events e
             LEFT JOIN user_profiles p ON p.user_id = e.organizer_user_id
             LEFT JOIN cities c ON c.id = e.city_id
             LEFT JOIN walking_clubs k ON k.id = e.club_id
             WHERE e.id = :id",
            ['id' => $id]
        );
        if (!$event) {
            throw HttpException::notFound();
        }
        $participants = Database::fetchAll(
            "SELECT ep.user_id, ep.role, ep.status, ep.requested_at, p.username, p.display_name
             FROM walk_event_participants ep
             LEFT JOIN user_profiles p ON p.user_id = ep.user_id
             WHERE ep.event_id = :e
             ORDER BY ep.role = 'organizer' DESC, ep.status = 'going' DESC, ep.id ASC LIMIT 100",
            ['e' => $id]
        );
        $chatCount = (int) Database::fetchValue('SELECT COUNT(*) FROM walk_event_messages WHERE event_id = :e AND deleted_at IS NULL', ['e' => $id]);
        $albumCount = (int) Database::fetchValue('SELECT COUNT(*) FROM walk_event_album WHERE event_id = :e', ['e' => $id]);

        return Response::html(View::render('admin/event', [
            'title' => $event['title'] . ' | ' . __('admin.events'),
            'admin' => $request->attributes['admin'],
            'e' => $event,
            'participants' => $participants,
            'chatCount' => $chatCount,
            'albumCount' => $albumCount,
            'flash' => Session::pullFlash('admin_flash'),
            'nav' => 'events',
        ], 'layouts/admin'));
    }

    public function setStatus(Request $request): Response
    {
        $id = (int) $request->param('id');
        $event = Database::fetch('SELECT id, ends_at, cancelled_at FROM walk_events WHERE id = :id', ['id' => $id]);
        if (!$event) {
            throw HttpException::notFound();
        }
        $action = (string) ($request->body['action'] ?? '');
        if (!in_array($action, ['cancel', 'remove', 'restore'], true)) {
            throw new HttpException(400, 'BAD_STATUS', __('errors.validation'));
        }
        if ($action === 'cancel') {
            Database::execute(
                "UPDATE walk_events SET status = 'cancelled', cancelled_at = COALESCE(cancelled_at, UTC_TIMESTAMP()), updated_at = UTC_TIMESTAMP() WHERE id = :id",
                ['id' => $id]
            );
        } elseif ($action === 'remove') {
            Database::execute(
                "UPDATE walk_events SET status = 'removed', updated_at = UTC_TIMESTAMP() WHERE id = :id",
                ['id' => $id]
            );
        } else {
            Database::execute(
                "UPDATE walk_events SET status = IF(ends_at <= UTC_TIMESTAMP(), 'completed', 'scheduled'), cancelled_at = NULL, updated_at = UTC_TIMESTAMP() WHERE id = :id",
                ['id' => $id]
            );
        }
        // The walk's recap goes with it, and comes back with it.
        if ($action !== 'cancel') {
            Database::execute(
                "UPDATE posts SET moderation_status = :s WHERE walk_event_id = :id AND post_type = 'walk_recap'",
                ['s' => $action === 'remove' ? 'removed' : 'visible', 'id' => $id]
            );
        }
        AuditLog::record((int) $request->attributes['admin']['id'], 'event.' . $action, 'event', $id, [], $request->ip());
        Session::flash('admin_flash', __('admin.saved'));
        return Response::redirect(url('/admin/events/' . $id), 303);
    }
}
