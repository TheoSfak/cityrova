<?php

declare(strict_types=1);

namespace Cityrova\Web\Controllers\Admin;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\Queue;
use Cityrova\Core\Session;
use Cityrova\Core\View;
use Cityrova\Modules\Admin\AuditLog;
use Cityrova\Modules\Challenge\ChallengeService;

/** /admin/walks — GPS sessions monitor, anti-cheat override, re-processing, and linked route moderation. */
final class WalkAdminController
{
    private const PER_PAGE = 40;

    public function index(Request $request): Response
    {
        $f = $this->filter($request);
        $whereSql = $f['whereSql'];
        $params = $f['params'];
        $page = max(1, (int) ($request->query['page'] ?? 1));

        $total = (int) Database::fetchValue(
            "SELECT COUNT(*) FROM walking_sessions ws LEFT JOIN user_profiles p ON p.user_id = ws.user_id WHERE {$whereSql}",
            $params
        );
        $walks = Database::fetchAll(
            "SELECT ws.*, p.username, c.name AS city_name,
                    r.id AS route_id, r.slug AS route_slug, r.visibility AS route_visibility, r.moderation_status AS route_moderation_status
             FROM walking_sessions ws
             LEFT JOIN user_profiles p ON p.user_id = ws.user_id
             LEFT JOIN cities c ON c.id = ws.city_id
             LEFT JOIN walking_routes r ON r.session_id = ws.id
             WHERE {$whereSql}
             ORDER BY ws.validation_status = 'suspicious' DESC, ws.id DESC
             LIMIT :lim OFFSET :off",
            $params + ['lim' => self::PER_PAGE, 'off' => ($page - 1) * self::PER_PAGE]
        );
        $counts = Database::fetch(
            "SELECT COUNT(*) AS total,
                    SUM(validation_status = 'suspicious') AS suspicious,
                    SUM(validation_status = 'too_short') AS too_short,
                    SUM(status = 'failed') AS failed,
                    SUM(status IN ('recording', 'paused')) AS live
             FROM walking_sessions"
        ) ?? [];

        return Response::html(View::render('admin/walks', [
            'title' => __('admin.walks'),
            'admin' => $request->attributes['admin'],
            'walks' => $walks,
            'counts' => array_map('intval', $counts),
            'q' => $f['q'],
            'validation' => $f['validation'],
            'status' => $f['status'],
            'page' => $page,
            'pages' => max(1, (int) ceil($total / self::PER_PAGE)),
            'total' => $total,
            'flash' => Session::pullFlash('admin_flash'),
            'nav' => 'walks',
        ], 'layouts/admin'));
    }

    public function export(Request $request): Response
    {
        $f = $this->filter($request);
        $whereSql = $f['whereSql'];
        $params = $f['params'];
        $rows = Database::fetchAll(
            "SELECT ws.id, p.username, c.name AS city_name, ws.distance_meters, ws.active_duration_seconds,
                    ws.accepted_point_count, ws.point_count, ws.status, ws.validation_status,
                    r.visibility AS route_visibility, ws.started_at
             FROM walking_sessions ws
             LEFT JOIN user_profiles p ON p.user_id = ws.user_id
             LEFT JOIN cities c ON c.id = ws.city_id
             LEFT JOIN walking_routes r ON r.session_id = ws.id
             WHERE {$whereSql}
             ORDER BY ws.id DESC
             LIMIT 5000",
            $params
        );
        AuditLog::record((int) $request->attributes['admin']['id'], 'walk.export', 'walking_sessions', 0, ['count' => count($rows)], $request->ip());
        return Response::csv(
            'cityrova-walks-' . gmdate('Ymd') . '.csv',
            ['ID', 'Username', 'City', 'Distance (m)', 'Active Duration (s)', 'Accepted Points', 'Total Points', 'Status', 'Validation', 'Route Visibility', 'Started UTC'],
            array_map(static fn (array $w): array => [
                $w['id'],
                $w['username'],
                $w['city_name'],
                $w['distance_meters'],
                $w['active_duration_seconds'],
                $w['accepted_point_count'],
                $w['point_count'],
                $w['status'],
                $w['validation_status'],
                $w['route_visibility'],
                $w['started_at'],
            ], $rows)
        );
    }

    /** @return array{q:string, validation:string, status:string, whereSql:string, params:array} */
    private function filter(Request $request): array
    {
        $q = trim((string) ($request->query['q'] ?? ''));
        $validation = (string) ($request->query['validation'] ?? '');
        $status = (string) ($request->query['status'] ?? '');

        $where = ['1=1'];
        $params = [];
        if ($q !== '') {
            $clean = ltrim($q, '@#');
            if (ctype_digit($clean)) {
                $where[] = '(ws.id = :wid OR p.username LIKE :q1)';
                $params['wid'] = (int) $clean;
                $params['q1'] = '%' . addcslashes($clean, '%_\\') . '%';
            } else {
                $where[] = '(p.username LIKE :q1 OR p.display_name LIKE :q2)';
                $like = '%' . addcslashes($clean, '%_\\') . '%';
                $params += ['q1' => $like, 'q2' => $like];
            }
        }
        if (in_array($validation, ['pending', 'valid', 'too_short', 'suspicious'], true)) {
            $where[] = 'ws.validation_status = :val';
            $params['val'] = $validation;
        }
        if (in_array($status, ['recording', 'paused', 'processing', 'completed', 'cancelled', 'failed'], true)) {
            $where[] = 'ws.status = :st';
            $params['st'] = $status;
        }

        return [
            'q' => $q,
            'validation' => $validation,
            'status' => $status,
            'whereSql' => implode(' AND ', $where),
            'params' => $params,
        ];
    }

    public function reprocess(Request $request): Response
    {
        $id = (int) $request->param('id');
        $ws = Database::fetch('SELECT id FROM walking_sessions WHERE id = :id', ['id' => $id]);
        if (!$ws) {
            throw HttpException::notFound();
        }
        Queue::push('walk.process', ['session_id' => $id], 'default');
        AuditLog::record((int) $request->attributes['admin']['id'], 'walk.reprocess', 'walk_session', $id, [], $request->ip());
        Session::flash('admin_flash', "Η βόλτα #{$id} μπήκε ξανά για επεξεργασία GPS.");
        return Response::redirect(url('/admin/walks'), 303);
    }

    public function setValidation(Request $request): Response
    {
        $id = (int) $request->param('id');
        $ws = Database::fetch('SELECT id, user_id FROM walking_sessions WHERE id = :id', ['id' => $id]);
        if (!$ws) {
            throw HttpException::notFound();
        }
        $val = (string) ($request->body['validation_status'] ?? '');
        if (!in_array($val, ['valid', 'suspicious', 'too_short'], true)) {
            throw new HttpException(400, 'BAD_STATUS', __('errors.validation'));
        }
        Database::execute('UPDATE walking_sessions SET validation_status = :v, updated_at = UTC_TIMESTAMP() WHERE id = :id', ['v' => $val, 'id' => $id]);
        ChallengeService::recomputeForUser((int) $ws['user_id']);
        AuditLog::record((int) $request->attributes['admin']['id'], 'walk.validation', 'walk_session', $id, ['validation_status' => $val], $request->ip());
        Session::flash('admin_flash', __('admin.saved'));
        return Response::redirect(url('/admin/walks'), 303);
    }

    public function routeModeration(Request $request): Response
    {
        $id = (int) $request->param('id');
        $route = Database::fetch('SELECT id FROM walking_routes WHERE session_id = :id', ['id' => $id]);
        if (!$route) {
            throw HttpException::notFound();
        }
        $ms = (string) ($request->body['moderation_status'] ?? '');
        if (!in_array($ms, ['visible', 'removed'], true)) {
            throw new HttpException(400, 'BAD_STATUS', __('errors.validation'));
        }
        Database::execute('UPDATE walking_routes SET moderation_status = :s, updated_at = UTC_TIMESTAMP() WHERE id = :id', ['s' => $ms, 'id' => (int) $route['id']]);
        AuditLog::record((int) $request->attributes['admin']['id'], 'route.moderation', 'route', (int) $route['id'], ['moderation_status' => $ms], $request->ip());
        Session::flash('admin_flash', __('admin.saved'));
        return Response::redirect(url('/admin/walks'), 303);
    }
}
