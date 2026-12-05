<?php

declare(strict_types=1);

namespace Cityrova\Web\Controllers\Admin;

use Cityrova\Core\Database;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\View;
use Cityrova\Modules\Admin\AuditLog;

final class DashboardController
{
    public function index(Request $request): Response
    {
        $stats = Database::fetch(
            "SELECT
                SUM(status <> 'deleted') AS users_total,
                SUM(status = 'active') AS users_active,
                SUM(status = 'suspended') AS users_suspended,
                SUM(status = 'pending_deletion') AS users_pending_deletion,
                SUM(status <> 'deleted' AND created_at >= UTC_TIMESTAMP() - INTERVAL 7 DAY) AS users_new_7d,
                SUM(status <> 'deleted' AND email_verified_at IS NULL) AS users_unverified
             FROM users"
        ) ?? [];
        $jobs = Database::fetch(
            "SELECT SUM(failed_at IS NULL) AS queued, SUM(failed_at IS NOT NULL) AS failed FROM jobs"
        ) ?? [];
        $byCity = Database::fetchAll(
            "SELECT c.name, COUNT(p.user_id) AS members
             FROM cities c LEFT JOIN user_profiles p ON p.city_id = c.id
             WHERE c.is_active = 1 GROUP BY c.id, c.name ORDER BY members DESC, c.name LIMIT 10"
        );
        return Response::html(View::render('admin/dashboard', [
            'title' => __('admin.dashboard'),
            'admin' => $request->attributes['admin'],
            'stats' => array_map('intval', $stats),
            'jobs' => array_map('intval', $jobs),
            'byCity' => $byCity,
            'recent' => AuditLog::latest(8),
            'nav' => 'dashboard',
        ], 'layouts/admin'));
    }
}
