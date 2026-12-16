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
use Cityrova\Modules\Walk\TourService;

/** /admin/tours — walking tours created by verified guides: inspect stops, unpublish, or moderate. */
final class TourAdminController
{
    public function index(Request $request): Response
    {
        $q = trim((string) ($request->query['q'] ?? ''));
        $status = (string) ($request->query['status'] ?? '');
        $moderation = (string) ($request->query['moderation'] ?? '');
        $cityId = (int) ($request->query['city_id'] ?? 0);

        $where = ['1=1'];
        $params = [];
        if ($q !== '') {
            $where[] = '(t.title LIKE :q1 OR p.username LIKE :q2)';
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $params += ['q1' => $like, 'q2' => $like];
        }
        if (in_array($status, ['published', 'draft'], true)) {
            $where[] = 't.status = :st';
            $params['st'] = $status;
        }
        if (in_array($moderation, ['visible', 'removed'], true)) {
            $where[] = 't.moderation_status = :ms';
            $params['ms'] = $moderation;
        }
        if ($cityId > 0) {
            $where[] = 't.city_id = :city';
            $params['city'] = $cityId;
        }
        $whereSql = implode(' AND ', $where);
        $tours = Database::fetchAll(
            "SELECT t.*, p.username AS guide_username, c.name AS city_name, pr.slug AS route_slug, pr.distance_meters,
                    (SELECT COUNT(*) FROM tour_stops s WHERE s.tour_id = t.id) AS stops_count,
                    (SELECT COUNT(*) FROM tour_progress tp WHERE tp.tour_id = t.id AND tp.completed_at IS NOT NULL) AS completions,
                    (SELECT ROUND(AVG(tp.rating), 1) FROM tour_progress tp WHERE tp.tour_id = t.id AND tp.rating IS NOT NULL) AS avg_rating
             FROM tours t
             LEFT JOIN user_profiles p ON p.user_id = t.user_id
             LEFT JOIN cities c ON c.id = t.city_id
             LEFT JOIN planned_routes pr ON pr.id = t.route_id
             WHERE {$whereSql}
             ORDER BY t.status = 'published' DESC, t.id DESC LIMIT 200",
            $params
        );

        $applications = Database::fetchAll(
            "SELECT ga.*, p.username, p.display_name, c.name AS city_name
             FROM guide_applications ga
             JOIN user_profiles p ON p.user_id = ga.user_id
             LEFT JOIN cities c ON c.id = ga.city_id
             ORDER BY FIELD(ga.status, 'pending', 'approved', 'declined'), ga.id DESC
             LIMIT 100"
        );

        return Response::html(View::render('admin/tours', [
            'title' => __('admin.tours'),
            'admin' => $request->attributes['admin'],
            'tours' => $tours,
            'applications' => $applications,
            'cities' => CityService::active(),
            'q' => $q,
            'status' => $status,
            'moderation' => $moderation,
            'cityId' => $cityId,
            'flash' => Session::pullFlash('admin_flash'),
            'nav' => 'tours',
        ], 'layouts/admin'));
    }

    public function show(Request $request): Response
    {
        $id = (int) $request->param('id');
        $tour = Database::fetch(
            "SELECT t.*, p.username AS guide_username, p.display_name AS guide_name, c.name AS city_name, pr.slug AS route_slug, pr.distance_meters, pr.title AS route_title
             FROM tours t
             LEFT JOIN user_profiles p ON p.user_id = t.user_id
             LEFT JOIN cities c ON c.id = t.city_id
             LEFT JOIN planned_routes pr ON pr.id = t.route_id
             WHERE t.id = :id",
            ['id' => $id]
        );
        if (!$tour) {
            throw HttpException::notFound();
        }
        $stops = Database::fetchAll(
            'SELECT s.*, (SELECT COUNT(*) FROM tour_stop_unlocks u WHERE u.stop_id = s.id) AS unlocks
             FROM tour_stops s WHERE s.tour_id = :t ORDER BY s.position ASC',
            ['t' => $id]
        );
        $stats = Database::fetch(
            'SELECT COUNT(*) AS started, SUM(completed_at IS NOT NULL) AS completed, ROUND(AVG(rating), 2) AS avg_rating, COUNT(rating) AS ratings_count
             FROM tour_progress WHERE tour_id = :t',
            ['t' => $id]
        ) ?? [];

        return Response::html(View::render('admin/tour', [
            'title' => $tour['title'] . ' | ' . __('admin.tours'),
            'admin' => $request->attributes['admin'],
            't' => $tour,
            'stops' => $stops,
            'stats' => $stats,
            'flash' => Session::pullFlash('admin_flash'),
            'nav' => 'tours',
        ], 'layouts/admin'));
    }

    public function moderate(Request $request): Response
    {
        $id = (int) $request->param('id');
        $tour = Database::fetch('SELECT id FROM tours WHERE id = :id', ['id' => $id]);
        if (!$tour) {
            throw HttpException::notFound();
        }
        $action = (string) ($request->body['action'] ?? '');
        if (!in_array($action, ['remove', 'restore', 'unpublish'], true)) {
            throw new HttpException(400, 'BAD_ACTION', __('errors.validation'));
        }
        if ($action === 'unpublish') {
            Database::execute("UPDATE tours SET status = 'draft', updated_at = UTC_TIMESTAMP() WHERE id = :id", ['id' => $id]);
        } else {
            Database::execute(
                'UPDATE tours SET moderation_status = :ms, updated_at = UTC_TIMESTAMP() WHERE id = :id',
                ['ms' => $action === 'remove' ? 'removed' : 'visible', 'id' => $id]
            );
        }
        AuditLog::record((int) $request->attributes['admin']['id'], 'tour.' . $action, 'tour', $id, [], $request->ip());
        Session::flash('admin_flash', __('admin.saved'));
        return Response::redirect(url('/admin/tours/' . $id), 303);
    }

    public function addStop(Request $request): Response
    {
        $id = (int) $request->param('id');
        $tour = Database::fetch('SELECT id, user_id FROM tours WHERE id = :id', ['id' => $id]);
        if (!$tour) {
            throw HttpException::notFound();
        }
        $in = $request->body;
        $quiz = null;
        $question = trim((string) ($in['quiz_question'] ?? ''));
        if ($question !== '') {
            $rawOpts = preg_split('/\r?\n/', (string) ($in['quiz_options'] ?? '')) ?: [];
            $options = array_values(array_filter(array_map('trim', $rawOpts), static fn (string $o): bool => $o !== ''));
            $quiz = [
                'question' => $question,
                'options' => $options,
                'answer' => (int) ($in['quiz_answer'] ?? 0),
            ];
        }
        try {
            TourService::addStop((int) $tour['user_id'], $id, [
                'lat' => trim((string) ($in['lat'] ?? '')),
                'lng' => trim((string) ($in['lng'] ?? '')),
                'title' => trim((string) ($in['title'] ?? '')),
                'story' => trim((string) ($in['story'] ?? '')),
                'quiz' => $quiz,
            ]);
            AuditLog::record((int) $request->attributes['admin']['id'], 'tour.stop_add', 'tour', $id, ['title' => trim((string) ($in['title'] ?? ''))], $request->ip());
            Session::flash('admin_flash', 'Η στάση προστέθηκε.');
        } catch (ValidationException $e) {
            Session::flash('admin_flash', 'Σφάλμα: ' . implode(' · ', $e->fields));
        } catch (HttpException $e) {
            Session::flash('admin_flash', 'Σφάλμα: ' . $e->getMessage());
        }
        return Response::redirect(url('/admin/tours/' . $id), 303);
    }

    public function deleteStop(Request $request): Response
    {
        $id = (int) $request->param('id');
        $stopId = (int) $request->param('stopId');
        $tour = Database::fetch('SELECT id, user_id FROM tours WHERE id = :id', ['id' => $id]);
        if (!$tour) {
            throw HttpException::notFound();
        }
        try {
            TourService::deleteStop((int) $tour['user_id'], $id, $stopId);
            AuditLog::record((int) $request->attributes['admin']['id'], 'tour.stop_delete', 'tour_stop', $stopId, ['tour_id' => $id], $request->ip());
            Session::flash('admin_flash', 'Η στάση διαγράφηκε.');
        } catch (HttpException $e) {
            Session::flash('admin_flash', 'Σφάλμα: ' . $e->getMessage());
        }
        return Response::redirect(url('/admin/tours/' . $id), 303);
    }

    public function reviewApplication(Request $request): Response
    {
        $appId = (int) $request->param('id');
        $decision = (string) ($request->body['decision'] ?? '');
        $note = trim((string) ($request->body['review_note'] ?? ''));
        \Cityrova\Modules\Walk\GuideApplicationService::review(
            (int) $request->attributes['admin']['id'],
            $appId,
            $decision,
            $note !== '' ? $note : null,
            $request->ip()
        );
        Session::flash('admin_flash', $decision === 'approve' ? 'Η αίτηση εγκρίθηκε και ο χρήστης έγινε ξεναγός.' : 'Η αίτηση απορρίφθηκε.');
        return Response::redirect(url('/admin/tours'), 303);
    }
}
