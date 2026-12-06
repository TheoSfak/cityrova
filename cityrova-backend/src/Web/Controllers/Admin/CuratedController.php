<?php

declare(strict_types=1);

namespace Cityrova\Web\Controllers\Admin;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\Session;
use Cityrova\Core\View;
use Cityrova\Modules\Admin\AuditLog;
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\Heatmap\HeatmapService;
use Cityrova\Modules\Media\MediaService;
use Cityrova\Modules\Walk\CuratedRouteService;
use Cityrova\Support\Gpx;

/** Curated routes and the city heatmap in the admin panel (permission routes.curate). */
final class CuratedController
{
    public function index(Request $request): Response
    {
        return $this->page($request, 'admin/curated', [
            'routes' => CuratedRouteService::adminList(),
            'errors' => Session::pullFlash('curated_errors') ?? [],
            'link' => Session::pullFlash('curated_link') ?? '',
        ]);
    }

    public function create(Request $request): Response
    {
        return $this->form($request, null, []);
    }

    public function store(Request $request): Response
    {
        $admin = $this->adminId($request);
        try {
            $id = CuratedRouteService::createTeam($admin, $request->body, $this->gpx($request, true), $request->ip());
        } catch (ValidationException $e) {
            return $this->form($request, null, $e->fields, 422);
        }
        Session::flash('admin_flash', __('curated.saved'));
        return Response::redirect(url('/admin/curated/' . $id), 303);
    }

    public function edit(Request $request): Response
    {
        return $this->form($request, CuratedRouteService::adminFind((int) $request->param('id')), []);
    }

    public function update(Request $request): Response
    {
        $id = (int) $request->param('id');
        try {
            CuratedRouteService::update($this->adminId($request), $id, $request->body, $this->gpx($request, false), $request->ip());
        } catch (ValidationException $e) {
            return $this->form($request, CuratedRouteService::adminFind($id), $e->fields, 422);
        }
        Session::flash('admin_flash', __('curated.saved'));
        return Response::redirect(url('/admin/curated/' . $id), 303);
    }

    public function feature(Request $request): Response
    {
        try {
            $id = CuratedRouteService::feature($this->adminId($request), (string) ($request->body['link'] ?? ''), $request->ip());
        } catch (ValidationException $e) {
            Session::flash('curated_errors', $e->fields);
            Session::flash('curated_link', (string) ($request->body['link'] ?? ''));
            return Response::redirect(url('/admin/curated'), 303);
        }
        Session::flash('admin_flash', __('curated.saved'));
        return Response::redirect(url('/admin/curated/' . $id), 303);
    }

    public function photos(Request $request): Response
    {
        $id = (int) $request->param('id');
        try {
            CuratedRouteService::addPhotos($this->adminId($request), $id, self::files($request->files['photos'] ?? null), $request->ip());
            Session::flash('admin_flash', __('curated.photos_added'));
        } catch (ValidationException $e) {
            Session::flash('admin_flash', implode(' ', $e->fields));
        }
        return Response::redirect(url('/admin/curated/' . $id), 303);
    }

    public function removePhoto(Request $request): Response
    {
        $id = (int) $request->param('id');
        CuratedRouteService::removePhoto($this->adminId($request), $id, (int) $request->param('photoId'), $request->ip());
        return Response::redirect(url('/admin/curated/' . $id), 303);
    }

    public function cover(Request $request): Response
    {
        $id = (int) $request->param('id');
        CuratedRouteService::setCover($this->adminId($request), $id, (int) $request->param('photoId'));
        return Response::redirect(url('/admin/curated/' . $id), 303);
    }

    public function destroy(Request $request): Response
    {
        CuratedRouteService::remove($this->adminId($request), (int) $request->param('id'), $request->ip());
        Session::flash('admin_flash', __('curated.removed'));
        return Response::redirect(url('/admin/curated'), 303);
    }

    public function heatmaps(Request $request): Response
    {
        return Response::html(View::render('admin/heatmaps', [
            'title' => __('admin.heatmaps'),
            'admin' => $request->attributes['admin'],
            'status' => HeatmapService::status(),
            'flash' => Session::pullFlash('admin_flash'),
            'nav' => 'heatmaps',
        ], 'layouts/admin'));
    }

    public function rebuild(Request $request): Response
    {
        HeatmapService::queueRebuild();
        AuditLog::record($this->adminId($request), 'heatmap.rebuild_requested', 'system', null, [], $request->ip());
        Session::flash('admin_flash', 'Ο υπολογισμός μπήκε στην ουρά (default).');
        return Response::redirect(url('/admin/heatmaps'), 303);
    }

    // ------------------------------------------------------------------

    private function form(Request $request, ?array $route, array $errors, int $status = 200): Response
    {
        $old = $errors ? $request->body : [];
        return (new Response(View::render('admin/curated-form', [
            'title' => $route ? ($route['title'] ?: __('admin.curated')) : 'Νέα επιλεγμένη διαδρομή',
            'admin' => $request->attributes['admin'],
            'route' => $route,
            'old' => $old,
            'errors' => $errors,
            'cities' => CityService::active(),
            'flash' => Session::pullFlash('admin_flash'),
            'nav' => 'curated',
            'photoUrls' => $route ? self::photoUrls($route['photos']) : [],
        ], 'layouts/admin'), $status, ['Content-Type' => 'text/html; charset=utf-8']));
    }

    private function page(Request $request, string $view, array $data): Response
    {
        return Response::html(View::render($view, $data + [
            'title' => __('admin.curated'),
            'admin' => $request->attributes['admin'],
            'flash' => Session::pullFlash('admin_flash'),
            'nav' => 'curated',
        ], 'layouts/admin'));
    }

    private function adminId(Request $request): int
    {
        return (int) $request->attributes['admin']['id'];
    }

    /** The uploaded GPX file's contents ('' when none was sent and none is required). */
    private function gpx(Request $request, bool $required): string
    {
        $file = $request->files['gpx'] ?? null;
        if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            if ($required) {
                throw new ValidationException(['gpx' => __('validation.required')]);
            }
            return '';
        }
        if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name']) || (int) $file['size'] > Gpx::MAX_BYTES) {
            throw new ValidationException(['gpx' => __('curated.gpx_invalid')]);
        }
        return (string) file_get_contents((string) $file['tmp_name']);
    }

    /** $_FILES['photos'] (name="photos[]") as a list of single-file entries. */
    private static function files(?array $f): array
    {
        if (!$f || !isset($f['name'])) {
            return [];
        }
        if (!is_array($f['name'])) {
            return [$f];
        }
        $out = [];
        foreach (array_keys($f['name']) as $i) {
            $out[] = ['name' => $f['name'][$i], 'type' => $f['type'][$i], 'tmp_name' => $f['tmp_name'][$i], 'error' => $f['error'][$i], 'size' => $f['size'][$i]];
        }
        return $out;
    }

    private static function photoUrls(array $photos): array
    {
        $out = [];
        foreach ($photos as $p) {
            $m = MediaService::find((int) $p['media_id']);
            $out[(int) $p['id']] = $m ? MediaService::toApi($m)['thumb_url'] : null;
        }
        return $out;
    }
}
