<?php

declare(strict_types=1);

namespace Cityrova\Web\Controllers;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\View;
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\Heatmap\HeatmapService;
use Cityrova\Modules\Walk\CuratedRouteService;
use Cityrova\Modules\Walk\Geo;
use Cityrova\Support\PlayStore;

/**
 * Read-only public City Explorer (spec §3.2): curated routes and the aggregated city heatmap on a
 * map, for search engines and first-time visitors. Anonymous: nothing here is per-person.
 */
final class ExploreController
{
    public function index(Request $request): Response
    {
        $cities = Database::fetchAll(
            "SELECT c.*, (SELECT COUNT(*) FROM curated_routes cr JOIN walking_routes r ON r.id = cr.route_id
                          WHERE r.city_id = c.id AND cr.status = 'published' AND r.visibility = 'public') AS curated
             FROM cities c WHERE c.is_active = 1 ORDER BY curated DESC, c.name"
        );
        return Response::html(View::render('public/explore-index', [
            'title' => __('explore.index_title'),
            'description' => __('explore.index_description'),
            'canonical' => absolute_url('/explore'),
            'cities' => $cities,
        ], 'layouts/site'))->withHeader('Cache-Control', 'public, max-age=600');
    }

    public function city(Request $request): Response
    {
        $city = CityService::findActiveBySlug((string) $request->param('slug'));
        if (!$city) {
            throw HttpException::notFound();
        }
        $heatmap = HeatmapService::city($city, ['period' => 'all']);
        $routes = CuratedRouteService::forCity((int) $city['id']);
        // Map data as compact [lat, lng] arrays for Leaflet; the page embeds it as inert JSON.
        $mapData = [
            'tiles' => [
                'url' => (string) config('maps.tile_url'),
                'attribution' => (string) config('maps.tile_attribution'),
                'attribution_url' => (string) config('maps.tile_attribution_url'),
                'max_zoom' => (int) config('maps.max_zoom', 19),
            ],
            'center' => $heatmap['center'],
            'cells' => array_map(static fn (array $c): array => ['l' => $c['level'], 'b' => $c['boundary']], $heatmap['cells']),
            'routes' => array_map(static fn (array $r): array => [
                'title' => $r['title'],
                'url' => $r['web_url'],
                'km' => number_format($r['distance_meters'] / 1000, 1, ',', '.'),
                'lines' => array_map(static fn (string $p): array => array_map(
                    static fn (array $pt): array => [round($pt[0], 5), round($pt[1], 5)],
                    Geo::decode($p)
                ), $r['polyline']),
            ], $routes),
            'labels' => ['open' => __('explore.open_route')],
        ];
        $cover = null;
        foreach ($routes as $r) {
            if ($r['cover']) {
                $cover = $r['cover']['url'];
                break;
            }
        }
        return Response::html(View::render('public/explore', [
            'title' => __('explore.city_title', ['city' => $city['name']]),
            'description' => __('explore.city_description', ['city' => $city['name']]),
            'canonical' => absolute_url('/explore/' . $city['slug']),
            'ogImage' => $cover,
            'showAppBanner' => true,
            'styles' => ['vendor/leaflet/leaflet.css'],
            'scripts' => ['vendor/leaflet/leaflet.js', 'js/explore.js'],
            'city' => $city,
            'heatmap' => $heatmap,
            'routes' => $routes,
            'mapData' => $mapData,
            'playUrl' => PlayStore::url('city', (int) $city['id']),
        ], 'layouts/site'))->withHeader('Cache-Control', 'public, max-age=600');
    }

    /** /sitemap.xml: the public pages worth indexing. */
    public function sitemap(Request $request): Response
    {
        $urls = [absolute_url('/'), absolute_url('/explore'), absolute_url('/privacy'), absolute_url('/terms'), absolute_url('/safety')];
        foreach (CityService::active() as $c) {
            $urls[] = absolute_url('/explore/' . $c['slug']);
            foreach (CuratedRouteService::forCity((int) $c['id']) as $r) {
                $urls[] = $r['web_url'];
            }
        }
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach (array_unique($urls) as $u) {
            $xml .= '  <url><loc>' . htmlspecialchars($u, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</loc></url>\n";
        }
        $xml .= "</urlset>\n";
        return Response::text($xml, 200, 'application/xml')->withHeader('Cache-Control', 'public, max-age=3600');
    }
}
