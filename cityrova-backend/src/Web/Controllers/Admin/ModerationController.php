<?php

declare(strict_types=1);

namespace Cityrova\Web\Controllers\Admin;

use Cityrova\Core\Database;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\Session;
use Cityrova\Core\View;
use Cityrova\Modules\Moderation\ReportService;

/** Report queue: one row per reported item, most-reported first. */
final class ModerationController
{
    public function index(Request $request): Response
    {
        $status = (string) ($request->query['status'] ?? 'open');
        if (!in_array($status, ['open', 'actioned', 'dismissed'], true)) {
            $status = 'open';
        }
        $type = trim((string) ($request->query['type'] ?? ''));
        $reason = trim((string) ($request->query['reason'] ?? ''));

        $countsRaw = Database::fetchAll(
            'SELECT status, COUNT(DISTINCT target_type, target_id) AS c FROM user_reports GROUP BY status'
        );
        $counts = ['open' => 0, 'actioned' => 0, 'dismissed' => 0];
        foreach ($countsRaw as $r) {
            $counts[(string) $r['status']] = (int) $r['c'];
        }

        return Response::html(View::render('admin/moderation', [
            'title' => __('admin.moderation'),
            'admin' => $request->attributes['admin'],
            'items' => ReportService::queue($status, 80, $type !== '' ? $type : null, $reason !== '' ? $reason : null),
            'counts' => $counts,
            'status' => $status,
            'type' => $type,
            'reason' => $reason,
            'flash' => Session::pullFlash('admin_flash'),
            'nav' => 'moderation',
        ], 'layouts/admin'));
    }

    public function show(Request $request): Response
    {
        $type = (string) $request->param('type');
        $id = (int) $request->param('id');
        return Response::html(View::render('admin/moderation-item', [
            'title' => __('admin.moderation'),
            'admin' => $request->attributes['admin'],
            'type' => $type,
            'id' => $id,
            'preview' => ReportService::preview($type, $id),
            'reports' => ReportService::reportsFor($type, $id),
            'flash' => Session::pullFlash('admin_flash'),
            'nav' => 'moderation',
        ], 'layouts/admin'));
    }

    public function resolve(Request $request): Response
    {
        $type = (string) $request->param('type');
        $id = (int) $request->param('id');
        ReportService::resolve(
            (int) $request->attributes['admin']['id'],
            $type,
            $id,
            (string) ($request->body['action'] ?? ''),
            isset($request->body['note']) ? (string) $request->body['note'] : null,
            $request->ip()
        );
        Session::flash('admin_flash', __('admin.saved'));
        return Response::redirect(url('/admin/moderation/' . $type . '/' . $id), 303);
    }

    public function bulkDismiss(Request $request): Response
    {
        $targets = (array) ($request->body['targets'] ?? []);
        $adminId = (int) $request->attributes['admin']['id'];
        $note = trim((string) ($request->body['note'] ?? ''));
        $done = 0;
        foreach (array_slice($targets, 0, 100) as $raw) {
            if (!is_string($raw) || !str_contains($raw, ':')) {
                continue;
            }
            [$t, $idStr] = explode(':', $raw, 2);
            $id = (int) $idStr;
            if (!in_array($t, ReportService::TARGETS, true) || $id <= 0) {
                continue;
            }
            ReportService::resolve($adminId, $t, $id, 'dismiss', $note !== '' ? $note : null, $request->ip());
            $done++;
        }
        Session::flash('admin_flash', $done > 0 ? "Απορρίφθηκαν αναφορές για {$done} στοιχεία." : 'Δεν επιλέχθηκαν στοιχεία.');
        return Response::redirect(url('/admin/moderation'), 303);
    }
}
