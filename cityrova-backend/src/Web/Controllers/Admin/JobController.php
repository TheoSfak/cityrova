<?php

declare(strict_types=1);

namespace Cityrova\Web\Controllers\Admin;

use Cityrova\Core\Database;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\Queue;
use Cityrova\Core\Session;
use Cityrova\Core\View;
use Cityrova\Modules\Admin\AuditLog;
use Cityrova\Workers\Worker;

final class JobController
{
    public function index(Request $request): Response
    {
        $status = (string) ($request->query['status'] ?? 'all');
        if (!in_array($status, ['all', 'failed', 'queued', 'running'], true)) {
            $status = 'all';
        }
        $jobType = trim((string) ($request->query['job'] ?? ''));

        $counts = Database::fetch(
            'SELECT COUNT(*) AS total,
                    SUM(failed_at IS NOT NULL) AS failed,
                    SUM(failed_at IS NULL AND reserved_at IS NOT NULL) AS running,
                    SUM(failed_at IS NULL AND reserved_at IS NULL) AS queued
             FROM jobs'
        ) ?? [];

        $conditions = [];
        $params = [];
        if ($status === 'failed') {
            $conditions[] = 'failed_at IS NOT NULL';
        } elseif ($status === 'running') {
            $conditions[] = 'failed_at IS NULL AND reserved_at IS NOT NULL';
        } elseif ($status === 'queued') {
            $conditions[] = 'failed_at IS NULL AND reserved_at IS NULL';
        }
        if ($jobType !== '') {
            $conditions[] = 'job = :job';
            $params['job'] = $jobType;
        }
        $whereSql = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';

        // Payloads are not shown: they can contain email bodies with one-time links.
        $jobs = Database::fetchAll(
            "SELECT id, queue, job, attempts, available_at, reserved_at, reserved_by, failed_at, last_error, created_at
             FROM jobs {$whereSql} ORDER BY failed_at IS NULL, id DESC LIMIT 200",
            $params
        );
        $types = array_column(Database::fetchAll('SELECT DISTINCT job FROM jobs ORDER BY job'), 'job');

        return Response::html(View::render('admin/jobs', [
            'title' => __('admin.jobs'),
            'admin' => $request->attributes['admin'],
            'jobs' => $jobs,
            'counts' => array_map('intval', $counts),
            'status' => $status,
            'jobType' => $jobType,
            'types' => $types,
            'flash' => Session::pullFlash('admin_flash'),
            'nav' => 'jobs',
        ], 'layouts/admin'));
    }

    public function retry(Request $request): Response
    {
        $id = (int) $request->param('id');
        Queue::retry($id);
        AuditLog::record((int) $request->attributes['admin']['id'], 'admin.job_retry', 'job', $id, [], $request->ip());
        Session::flash('admin_flash', __('admin.job_retried'));
        return Response::redirect(url('/admin/jobs'), 303);
    }

    public function destroy(Request $request): Response
    {
        $id = (int) $request->param('id');
        $deleted = Database::execute('DELETE FROM jobs WHERE id = :id', ['id' => $id]);
        if ($deleted) {
            AuditLog::record((int) $request->attributes['admin']['id'], 'admin.job_delete', 'job', $id, [], $request->ip());
        }
        Session::flash('admin_flash', $deleted ? 'Η εργασία διαγράφηκε από την ουρά.' : 'Η εργασία δεν βρέθηκε.');
        return Response::redirect(url('/admin/jobs'), 303);
    }

    public function retryFailed(Request $request): Response
    {
        $n = Database::execute(
            'UPDATE jobs SET failed_at = NULL, attempts = 0, reserved_at = NULL, reserved_by = NULL, available_at = UTC_TIMESTAMP() WHERE failed_at IS NOT NULL'
        );
        AuditLog::record((int) $request->attributes['admin']['id'], 'admin.jobs_retry_failed', 'job', null, ['count' => $n], $request->ip());
        Session::flash('admin_flash', $n > 0 ? "Μπήκαν ξανά στην ουρά {$n} αποτυχημένες εργασίες." : 'Δεν υπάρχουν αποτυχημένες εργασίες.');
        return Response::redirect(url('/admin/jobs'), 303);
    }

    public function purgeFailed(Request $request): Response
    {
        $n = Database::execute('DELETE FROM jobs WHERE failed_at IS NOT NULL');
        AuditLog::record((int) $request->attributes['admin']['id'], 'admin.jobs_purge_failed', 'job', null, ['count' => $n], $request->ip());
        Session::flash('admin_flash', $n > 0 ? "Διαγράφηκαν {$n} αποτυχημένες εργασίες." : 'Δεν υπάρχουν αποτυχημένες εργασίες.');
        return Response::redirect(url('/admin/jobs'), 303);
    }

    public function bulk(Request $request): Response
    {
        $action = (string) ($request->body['action'] ?? '');
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($request->body['ids'] ?? [])))));
        if (!$ids || !in_array($action, ['retry', 'delete'], true)) {
            Session::flash('admin_flash', 'Επίλεξε εργασίες και ενέργεια.');
            return Response::redirect(url('/admin/jobs'), 303);
        }
        [$in, $params] = Database::in(array_slice($ids, 0, 200), 'j');
        if ($action === 'retry') {
            $n = Database::execute(
                "UPDATE jobs SET failed_at = NULL, attempts = 0, reserved_at = NULL, reserved_by = NULL, available_at = UTC_TIMESTAMP() WHERE id IN ({$in})",
                $params
            );
            AuditLog::record((int) $request->attributes['admin']['id'], 'admin.jobs_bulk_retry', 'job', null, ['count' => $n], $request->ip());
            Session::flash('admin_flash', "Μπήκαν ξανά στην ουρά {$n} εργασίες.");
        } else {
            $n = Database::execute("DELETE FROM jobs WHERE id IN ({$in})", $params);
            AuditLog::record((int) $request->attributes['admin']['id'], 'admin.jobs_bulk_delete', 'job', null, ['count' => $n], $request->ip());
            Session::flash('admin_flash', "Διαγράφηκαν {$n} εργασίες.");
        }
        return Response::redirect(url('/admin/jobs'), 303);
    }

    public function housekeeping(Request $request): Response
    {
        Worker::housekeeping();
        AuditLog::record((int) $request->attributes['admin']['id'], 'admin.housekeeping', 'system', null, [], $request->ip());
        Session::flash('admin_flash', 'Ο περιοδικός καθαρισμός (housekeeping) εκτελέστηκε.');
        return Response::redirect(url('/admin/jobs'), 303);
    }
}
