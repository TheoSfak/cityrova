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
use Cityrova\Modules\User\UserService;

/** /admin/cities — manage cities, coordinates, active flags, and trigger city explore/heatmap/places jobs. */
final class CityAdminController
{
    public function index(Request $request): Response
    {
        $q = trim((string) ($request->query['q'] ?? ''));
        $country = strtoupper(trim((string) ($request->query['country'] ?? '')));
        $active = (string) ($request->query['active'] ?? '');

        $where = ['1=1'];
        $params = [];
        if ($q !== '') {
            $where[] = '(ci.name LIKE :q1 OR ci.name_en LIKE :q2 OR ci.slug LIKE :q3)';
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $params += ['q1' => $like, 'q2' => $like, 'q3' => $like];
        }
        if ($country !== '' && preg_match('/^[A-Z]{2}$/', $country)) {
            $where[] = 'ci.country_code = :cc';
            $params['cc'] = $country;
        }
        if ($active === '1' || $active === '0') {
            $where[] = 'ci.is_active = :act';
            $params['act'] = (int) $active;
        }
        $whereSql = implode(' AND ', $where);
        $cities = Database::fetchAll(
            "SELECT ci.*, co.name AS country_name,
                    (SELECT COUNT(*) FROM user_profiles p WHERE p.city_id = ci.id) AS members,
                    (SELECT COUNT(*) FROM walking_clubs k WHERE k.city_id = ci.id AND k.status = 'active') AS clubs,
                    (SELECT COUNT(*) FROM curated_routes cr JOIN walking_routes r ON r.id = cr.route_id WHERE r.city_id = ci.id AND cr.status = 'published') AS curated,
                    (SELECT COUNT(*) FROM city_districts d WHERE d.city_id = ci.id) AS districts,
                    (SELECT COUNT(*) FROM city_places pl WHERE pl.city_id = ci.id) AS places
             FROM cities ci
             LEFT JOIN countries co ON co.code = ci.country_code
             WHERE {$whereSql}
             ORDER BY ci.is_active DESC, members DESC, ci.population DESC, ci.name ASC LIMIT 300",
            $params
        );
        $countries = Database::fetchAll('SELECT code, name, name_en FROM countries ORDER BY name_en');

        return Response::html(View::render('admin/cities', [
            'title' => __('admin.cities'),
            'admin' => $request->attributes['admin'],
            'cities' => $cities,
            'countries' => $countries,
            'q' => $q,
            'country' => $country,
            'active' => $active,
            'flash' => Session::pullFlash('admin_flash'),
            'nav' => 'cities',
        ], 'layouts/admin'));
    }

    public function store(Request $request): Response
    {
        $name = trim((string) ($request->body['name'] ?? ''));
        $nameEn = trim((string) ($request->body['name_en'] ?? ''));
        $country = strtoupper(trim((string) ($request->body['country_code'] ?? 'GR')));
        $tz = trim((string) ($request->body['timezone'] ?? 'Europe/Athens'));
        $lat = $request->body['center_lat'] !== '' && is_numeric($request->body['center_lat'] ?? null) ? (float) $request->body['center_lat'] : null;
        $lng = $request->body['center_lng'] !== '' && is_numeric($request->body['center_lng'] ?? null) ? (float) $request->body['center_lng'] : null;
        $pop = $request->body['population'] !== '' && is_numeric($request->body['population'] ?? null) ? max(0, (int) $request->body['population']) : null;

        if ($name === '' || !preg_match('/^[A-Z]{2}$/', $country) || !in_array($tz, \DateTimeZone::listIdentifiers(), true)) {
            Session::flash('admin_flash', 'Έλεγξε το όνομα, τη χώρα (2 γράμματα) και τη ζώνη ώρας.');
            return Response::redirect(url('/admin/cities'), 303);
        }
        $slugBase = preg_replace('/[^a-z0-9-]+/', '-', strtolower(UserService::transliterate($nameEn !== '' ? $nameEn : $name))) ?? 'city';
        $slugBase = trim($slugBase, '-') ?: 'city';
        $slug = $slugBase;
        for ($i = 2; Database::fetchValue('SELECT 1 FROM cities WHERE slug = :s', ['s' => $slug]); $i++) {
            $slug = $slugBase . '-' . $i;
        }
        $id = Database::insert(
            'INSERT INTO cities (slug, name, name_en, country_code, timezone, center_lat, center_lng, population, is_active, created_at)
             VALUES (:s, :n, :ne, :cc, :tz, :la, :ln, :pop, 1, UTC_TIMESTAMP())',
            ['s' => $slug, 'n' => mb_substr($name, 0, 120), 'ne' => $nameEn !== '' ? mb_substr($nameEn, 0, 120) : null, 'cc' => $country, 'tz' => $tz, 'la' => $lat, 'ln' => $lng, 'pop' => $pop]
        );
        AuditLog::record((int) $request->attributes['admin']['id'], 'city.create', 'city', $id, ['slug' => $slug], $request->ip());
        Session::flash('admin_flash', "Η πόλη «{$name}» προστέθηκε.");
        return Response::redirect(url('/admin/cities/' . $id), 303);
    }

    public function show(Request $request): Response
    {
        $id = (int) $request->param('id');
        $city = Database::fetch('SELECT * FROM cities WHERE id = :id', ['id' => $id]);
        if (!$city) {
            throw HttpException::notFound();
        }
        $stats = Database::fetch(
            "SELECT
                (SELECT COUNT(*) FROM user_profiles WHERE city_id = :c1) AS members,
                (SELECT COUNT(*) FROM walking_clubs WHERE city_id = :c2 AND status = 'active') AS clubs,
                (SELECT COUNT(*) FROM walk_events WHERE city_id = :c3 AND status = 'scheduled') AS events,
                (SELECT COUNT(*) FROM tours WHERE city_id = :c4 AND status = 'published') AS tours,
                (SELECT COUNT(*) FROM city_districts WHERE city_id = :c5) AS districts,
                (SELECT COUNT(*) FROM city_places WHERE city_id = :c6) AS places,
                (SELECT COUNT(*) FROM city_heatmap_aggregates WHERE city_id = :c7) AS heatmap_cells",
            ['c1' => $id, 'c2' => $id, 'c3' => $id, 'c4' => $id, 'c5' => $id, 'c6' => $id, 'c7' => $id]
        ) ?? [];
        $explore = Database::fetch('SELECT * FROM explore_cities WHERE city_id = :id', ['id' => $id]);
        $countries = Database::fetchAll('SELECT code, name, name_en FROM countries ORDER BY name_en');

        return Response::html(View::render('admin/city', [
            'title' => $city['name'] . ' | ' . __('admin.cities'),
            'admin' => $request->attributes['admin'],
            'c' => $city,
            'stats' => array_map('intval', $stats),
            'explore' => $explore,
            'countries' => $countries,
            'flash' => Session::pullFlash('admin_flash'),
            'nav' => 'cities',
        ], 'layouts/admin'));
    }

    public function update(Request $request): Response
    {
        $id = (int) $request->param('id');
        $city = Database::fetch('SELECT * FROM cities WHERE id = :id', ['id' => $id]);
        if (!$city) {
            throw HttpException::notFound();
        }
        $name = trim((string) ($request->body['name'] ?? ''));
        $nameEn = trim((string) ($request->body['name_en'] ?? ''));
        $country = strtoupper(trim((string) ($request->body['country_code'] ?? $city['country_code'])));
        $tz = trim((string) ($request->body['timezone'] ?? $city['timezone']));
        $lat = $request->body['center_lat'] !== '' && is_numeric($request->body['center_lat'] ?? null) ? (float) $request->body['center_lat'] : null;
        $lng = $request->body['center_lng'] !== '' && is_numeric($request->body['center_lng'] ?? null) ? (float) $request->body['center_lng'] : null;
        $pop = $request->body['population'] !== '' && is_numeric($request->body['population'] ?? null) ? max(0, (int) $request->body['population']) : null;
        $active = !empty($request->body['is_active']) ? 1 : 0;

        if ($name === '' || !preg_match('/^[A-Z]{2}$/', $country) || !in_array($tz, \DateTimeZone::listIdentifiers(), true)) {
            Session::flash('admin_flash', 'Μη έγκυρο όνομα, χώρα ή ζώνη ώρας.');
            return Response::redirect(url('/admin/cities/' . $id), 303);
        }
        Database::execute(
            'UPDATE cities SET name = :n, name_en = :ne, country_code = :cc, timezone = :tz, center_lat = :la, center_lng = :ln, population = :pop, is_active = :act WHERE id = :id',
            ['n' => mb_substr($name, 0, 120), 'ne' => $nameEn !== '' ? mb_substr($nameEn, 0, 120) : null, 'cc' => $country, 'tz' => $tz, 'la' => $lat, 'ln' => $lng, 'pop' => $pop, 'act' => $active, 'id' => $id]
        );
        AuditLog::record((int) $request->attributes['admin']['id'], 'city.update', 'city', $id, ['is_active' => $active], $request->ip());
        Session::flash('admin_flash', __('admin.saved'));
        return Response::redirect(url('/admin/cities/' . $id), 303);
    }

    public function queueJob(Request $request): Response
    {
        $id = (int) $request->param('id');
        if (!Database::fetch('SELECT id FROM cities WHERE id = :id', ['id' => $id])) {
            throw HttpException::notFound();
        }
        $job = (string) ($request->body['job'] ?? '');
        if (!in_array($job, ['heatmap.city', 'explore.names', 'places.fetch', 'places.stories'], true)) {
            throw new HttpException(400, 'BAD_JOB', __('errors.validation'));
        }
        Queue::push($job, ['city_id' => $id], 'default');
        AuditLog::record((int) $request->attributes['admin']['id'], 'city.job_queued', 'city', $id, ['job' => $job], $request->ip());
        Session::flash('admin_flash', "Η εργασία {$job} μπήκε στην ουρά για την πόλη #{$id}.");
        return Response::redirect(url('/admin/cities/' . $id), 303);
    }
}
