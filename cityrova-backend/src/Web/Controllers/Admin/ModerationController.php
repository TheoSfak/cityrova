<?php

declare(strict_types=1);

namespace Cityrova\Web\Controllers\Admin;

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
        return Response::html(View::render('admin/moderation', [
            'title' => __('admin.moderation'),
            'admin' => $request->attributes['admin'],
            'items' => ReportService::queue($status),
            'status' => $status,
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
}
