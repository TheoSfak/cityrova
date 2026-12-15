<?php

declare(strict_types=1);

namespace Cityrova\Web\Controllers\Admin;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\Session;
use Cityrova\Core\View;
use Cityrova\Modules\Admin\AuditLog;
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\Club\ClubService;

/**
 * /admin/clubs — every walking club, status controls, members/posts inspection, and permanent deletion.
 */
final class ClubAdminController
{
    public function index(Request $request): Response
    {
        $q = trim((string) ($request->query['q'] ?? ''));
        $status = (string) ($request->query['status'] ?? '');
        $visibility = (string) ($request->query['visibility'] ?? '');
        $cityId = (int) ($request->query['city_id'] ?? 0);
        $reported = !empty($request->query['reported']);

        $clauses = [];
        $params = [];
        if (mb_strlen($q) >= 2) {
            $clauses[] = '(k.name LIKE :q OR k.slug LIKE :q2)';
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            $params += ['q' => $like, 'q2' => $like];
        }
        if (in_array($status, ['active', 'archived', 'removed'], true)) {
            $clauses[] = 'k.status = :st';
            $params['st'] = $status;
        }
        if (in_array($visibility, ['public', 'private'], true)) {
            $clauses[] = 'k.visibility = :vis';
            $params['vis'] = $visibility;
        }
        if ($cityId > 0) {
            $clauses[] = 'k.city_id = :city';
            $params['city'] = $cityId;
        }
        if ($reported) {
            $clauses[] = "EXISTS (SELECT 1 FROM user_reports r WHERE r.target_type = 'club' AND r.target_id = k.id AND r.status = 'open')";
        }
        $where = $clauses ? 'WHERE ' . implode(' AND ', $clauses) : '';

        $clubs = Database::fetchAll(
            "SELECT k.id, k.slug, k.name, k.visibility, k.status, k.member_count, k.created_at, c.name AS city_name, p.username AS creator_username,
                    (SELECT COUNT(*) FROM posts x WHERE x.club_id = k.id AND x.deleted_at IS NULL) AS post_count,
                    (SELECT COUNT(*) FROM user_reports r WHERE r.target_type = 'club' AND r.target_id = k.id AND r.status = 'open') AS open_reports
             FROM walking_clubs k LEFT JOIN cities c ON c.id = k.city_id LEFT JOIN user_profiles p ON p.user_id = k.creator_user_id
             {$where} ORDER BY k.status = 'active' DESC, k.member_count DESC, k.id DESC LIMIT 300",
            $params
        );
        return Response::html(View::render('admin/clubs', [
            'title' => __('admin.clubs'),
            'admin' => $request->attributes['admin'],
            'clubs' => $clubs,
            'cities' => CityService::active(),
            'q' => $q,
            'status' => $status,
            'visibility' => $visibility,
            'cityId' => $cityId,
            'reported' => $reported,
            'flash' => Session::pullFlash('admin_flash'),
            'nav' => 'clubs',
        ], 'layouts/admin'));
    }

    public function show(Request $request): Response
    {
        $id = (int) $request->param('id');
        $club = ClubService::find($id);
        if (!$club) {
            throw HttpException::notFound();
        }
        $creator = $club['creator_user_id'] !== null ? Database::fetch(
            'SELECT u.id, u.status, p.username, p.display_name FROM users u LEFT JOIN user_profiles p ON p.user_id = u.id WHERE u.id = :id',
            ['id' => (int) $club['creator_user_id']]
        ) : null;
        $members = Database::fetchAll(
            "SELECT m.user_id, m.role, m.status, m.joined_at, p.username, p.display_name
             FROM walking_club_members m LEFT JOIN user_profiles p ON p.user_id = m.user_id
             WHERE m.club_id = :c AND m.status = 'active'
             ORDER BY FIELD(m.role, 'admin', 'moderator', 'member'), m.joined_at DESC LIMIT 30",
            ['c' => $id]
        );
        $posts = Database::fetchAll(
            "SELECT po.id, po.post_type, po.text_content, po.moderation_status, po.created_at, p.username
             FROM posts po LEFT JOIN user_profiles p ON p.user_id = po.user_id
             WHERE po.club_id = :c AND po.deleted_at IS NULL
             ORDER BY po.id DESC LIMIT 15",
            ['c' => $id]
        );
        return Response::html(View::render('admin/club', [
            'title' => $club['name'] . ' | ' . __('admin.clubs'),
            'admin' => $request->attributes['admin'],
            'club' => $club,
            'city' => Database::fetchValue('SELECT name FROM cities WHERE id = :id', ['id' => (int) $club['city_id']]),
            'creator' => $creator,
            'members' => $members,
            'posts' => $posts,
            'counts' => ClubService::deletionCounts($club),
            'errors' => Session::pullFlash('club_errors') ?? [],
            'old' => Session::pullFlash('club_old') ?? [],
            'flash' => Session::pullFlash('admin_flash'),
            'nav' => 'clubs',
        ], 'layouts/admin'));
    }

    public function setStatus(Request $request): Response
    {
        $id = (int) $request->param('id');
        $club = ClubService::find($id);
        if (!$club) {
            throw HttpException::notFound();
        }
        $status = (string) ($request->body['status'] ?? '');
        if (!in_array($status, ['active', 'archived', 'removed'], true)) {
            throw new HttpException(400, 'BAD_STATUS', __('errors.validation'));
        }
        Database::execute('UPDATE walking_clubs SET status = :s, updated_at = UTC_TIMESTAMP() WHERE id = :id', ['s' => $status, 'id' => $id]);
        AuditLog::record((int) $request->attributes['admin']['id'], 'club.status', 'club', $id, ['status' => $status], $request->ip());
        Session::flash('admin_flash', __('admin.saved'));
        return Response::redirect(url('/admin/clubs/' . $id), 303);
    }

    public function destroy(Request $request): Response
    {
        $id = (int) $request->param('id');
        $club = ClubService::find($id);
        if (!$club) {
            throw HttpException::notFound();
        }
        $reason = (string) $request->input('reason', '');
        if (trim((string) $request->input('confirm_name', '')) !== trim((string) $club['name'])) {
            Session::flash('club_errors', ['confirm_name' => 'Γράψε το όνομα του club ακριβώς όπως είναι.']);
            Session::flash('club_old', ['reason' => $reason]);
            return Response::redirect(url('/admin/clubs/' . $id), 303);
        }
        try {
            $done = ClubService::deleteByAdmin((int) $request->attributes['admin']['id'], $id, $reason, $request->ip());
        } catch (ValidationException $e) {
            Session::flash('club_errors', $e->fields);
            Session::flash('club_old', ['reason' => $reason]);
            return Response::redirect(url('/admin/clubs/' . $id), 303);
        }
        Session::flash('admin_flash', sprintf('Το club «%s» διαγράφηκε. Ειδοποιήθηκαν %d άτομα.', $club['name'], $done['notified']));
        return Response::redirect(url('/admin/clubs'), 303);
    }
}
