<?php

declare(strict_types=1);

namespace Cityrova\Web\Controllers\Admin;

use Cityrova\Core\Database;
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
        $targetType = trim((string) ($request->query['target_type'] ?? ''));
        $actor = trim((string) ($request->query['actor'] ?? ''));
        $targetId = (int) ($request->query['target_id'] ?? 0);
        $perPage = 50;

        $rows = AuditLog::latest(
            $perPage + 1,
            ($page - 1) * $perPage,
            $action !== '' ? $action : null,
            $targetType !== '' ? $targetType : null,
            $actor !== '' ? $actor : null,
            $targetId > 0 ? $targetId : null,
        );
        $targetTypes = array_column(
            Database::fetchAll('SELECT DISTINCT target_type FROM audit_logs WHERE target_type IS NOT NULL ORDER BY target_type'),
            'target_type'
        );

        return Response::html(View::render('admin/audit', [
            'title' => __('admin.audit'),
            'admin' => $request->attributes['admin'],
            'rows' => array_slice($rows, 0, $perPage),
            'hasMore' => count($rows) > $perPage,
            'page' => $page,
            'action' => $action,
            'targetType' => $targetType,
            'actor' => $actor,
            'targetId' => $targetId,
            'targetTypes' => $targetTypes,
            'nav' => 'audit',
        ], 'layouts/admin'));
    }
}
