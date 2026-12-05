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

final class JobController
{
    public function index(Request $request): Response
    {
        // Payloads are not shown: they can contain email bodies with one-time links.
        $jobs = Database::fetchAll(
            'SELECT id, queue, job, attempts, available_at, reserved_at, failed_at, last_error, created_at
             FROM jobs ORDER BY failed_at IS NULL, id DESC LIMIT 100'
        );
        return Response::html(View::render('admin/jobs', [
            'title' => __('admin.jobs'),
            'admin' => $request->attributes['admin'],
            'jobs' => $jobs,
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
}
