<?php

declare(strict_types=1);

namespace Cityrova\Web\Controllers\Admin;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\View;
use Cityrova\Modules\Admin\AuditLog;

final class AuditController
{
    public function index(Request $request): Response
    {
        $page = max(1, (int) ($request->query['page'] ?? 1));
        $action = trim((string) ($request->query['action'] ?? ''));
        $perPage = 50;
        $rows = AuditLog::latest($perPage + 1, ($page - 1) * $perPage, $action !== '' ? $action : null);
        return Response::html(View::render('admin/audit', [
            'title' => __('admin.audit'),
            'admin' => $request->attributes['admin'],
            'rows' => array_slice($rows, 0, $perPage),
            'hasMore' => count($rows) > $perPage,
            'page' => $page,
            'action' => $action,
            'nav' => 'audit',
        ], 'layouts/admin'));
    }
}
