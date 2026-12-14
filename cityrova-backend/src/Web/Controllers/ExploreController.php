<?php

declare(strict_types=1);

namespace Cityrova\Web\Controllers;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\Lang;
use Cityrova\Core\View;
use Cityrova\Modules\City\CityRankingService;
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\City\LeaderboardService;
use Cityrova\Modules\Event\EventService;
use Cityrova\Modules\Walk\TourService;
use Cityrova\Modules\Heatmap\HeatmapService;
use Cityrova\Modules\Share\OgImageService;
use Cityrova\Modules\Walk\CuratedRouteService;
use Cityrova\Modules\Walk\Geo;
use Cityrova\Support\MapTiles;
use Cityrova\Support\PlayStore;
use Cityrova\Support\QrCode;

/**
 * Read-only public City Explorer (spec §3.2): curated routes and the aggregated city heatmap on a
 * map, for search engines and first-time visitors. Anonymous: nothing here is per-person.
 */
final class ExploreController
{
    /** /explore: the cities that already have something to see, then every country. */
    public function index(Request $request): Response
    {
        $countries = CityService::countries();
        usort($countries, static fn (array $a, array $b): int => strcoll(city_name($a), city_name($b)) ?: strcmp(city_name($a), city_name($b)));
        return Response::html(View::render('public/explore-index', [
            'title' => __('explore.index_title'),
            'description' => __('explore.index_description'),
            'canonical' => absolute_url('/explore'),
            'featured' => self::featured(null),
            'countries' => $countries,
            'cityRanking' => CityRankingService::ranking(),
        ] + self::app() + PageController::playful(), 'layouts/site'))->withHeader('Cache-Control', 'public, max-age=600');
    }

    /** /explore/ranking: city vs city this month; ?sort=avg orders by km per walker, ?country=gr keeps one country. */
    public function ranking(Request $request): Response
    {
        $code = strtolower((string) $request->input('country', ''));
        $country = preg_match('/^[a-z]{2}$/', $code) ? CityService::country($code) : null;
        $ranking = CityRankingService::ranking(null, $request->input('sort') === 'avg' ? 'avg' : 'km', $country['code'] ?? null);
        $countries = array_values(array_filter(array_map([CityService::class, 'country'], $ranking['countries'])));
        usort($countries, static fn (array $a, array $b): int => strcoll(city_name($a), city_name($b)));
        return Response::html(View::render('public/explore-ranking', [
            'title' => __('explore.cities_rank_title'),
            'description' => __('explore.cities_rank_description'),
            'canonical' => absolute_url('/explore/ranking'),
            'ranking' => $ranking,
            'country' => $country,
            'countries' => $countries,
            'winner' => CityRankingService::lastWinner(),
        ] + self::app() + PageController::playful(), 'layouts/site'))->withHeader('Cache-Control', 'public, max-age=600');
    }

    /** /explore/country/{code}: one country's cities, largest first. */
    public function country(Request $request): Response
    {
        $country = CityService::country((string) $request->param('code'));
        if (!$country) {
            throw HttpException::notFound();
        }
        $name = city_name($country);
        return Response::html(View::render('public/explore-country', [
            'title' => __('explore.country_title', ['country' => $name]),
            'description' => __('explore.country_description', ['country' => $name]),
            'canonical' => absolute_url('/explore/country/' . strtolower($country['code'])),
            'country' => $country,
            'featured' => self::featured($country['code']),
            'cities' => CityService::inCountry($country['code']),
            'inCityRanking' => in_array($country['code'], CityRankingService::ranking()['countries'], true),
        ] + self::app() + PageController::playful(), 'layouts/site'))->withHeader('Cache-Control', 'public, max-age=600');
    }

    /**
     * Cities with published curated routes or a publishable city map, optionally in one country:
     * about 1,150 cities exist, and these are the ones with something to show.
     */
    private static function featured(?string $countryCode): array
    {
        $params = [];
        $where = '';
        if ($countryCode !== null) {
            $where = ' AND c.country_code = :cc';
            $params['cc'] = $countryCode;
        }
        return Database::fetchAll(
            "SELECT * FROM (
                 SELECT c.id, c.slug, c.name, c.name_en, c.country_code,
                        (SELECT COUNT(*) FROM curated_routes cr JOIN walking_routes r ON r.id = cr.route_id
                          WHERE r.city_id = c.id AND cr.status = 'published' AND r.visibility = 'public') AS curated,
                        EXISTS (SELECT 1 FROM city_heatmap_aggregates a WHERE a.city_id = c.id AND a.is_publishable = 1) AS heat
                 FROM cities c WHERE c.is_active = 1{$where}
             ) x WHERE x.curated > 0 OR x.heat = 1 ORDER BY x.curated DESC, x.name",
            $params
        );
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
            'tiles' => MapTiles::client(),
            'lang' => Lang::locale(),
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
        // The city now: this month's numbers, the ranking (?board=all for all time), tours and public group walks.
        $board = $request->input('board') === 'all' ? 'all' : 'month';
        $tours = array_values(array_filter(TourService::list(0, ['city' => (string) $city['id']]), static fn (array $t): bool => $t['web_url'] !== null));
        return Response::html(View::render('public/explore', [
            'title' => __('explore.city_title', ['city' => city_name($city)]),
            'description' => __('explore.city_description', ['city' => city_name($city)]),
            'canonical' => absolute_url('/explore/' . $city['slug']),
            'ogImage' => OgImageService::url(OgImageService::citySpec($city, $heatmap['cells'], $routes)),
            'showAppBanner' => true,
            'scripts' => ['vendor/leaflet/leaflet.js', 'js/explore.js'],
            'city' => $city,
            'heatmap' => $heatmap,
            'routes' => $routes,
            'mapData' => $mapData,
            'month' => LeaderboardService::cityMonth($city),
            'ranking' => LeaderboardService::city($city, $board),
            'cityRank' => CityRankingService::positionOf((int) $city['id']),
            'tours' => array_slice($tours, 0, 6),
            'events' => array_slice(EventService::list(0, ['city_id' => (string) $city['id'], 'limit' => 4])[0], 0, 4),
        ] + self::app('city', (int) $city['id']) + PageController::playful(['vendor/leaflet/leaflet.css']), 'layouts/site'))->withHeader('Cache-Control', 'public, max-age=600');
    }

    /** The Play link (with an install referrer when the page is about one city) and its QR code for the download panel. */
    private static function app(?string $kind = null, ?int $id = null): array
    {
        $playUrl = PlayStore::url($kind, $id);
        return ['playUrl' => $playUrl, 'qrSvg' => QrCode::svg($playUrl, '#14324A', 2, __('site.qr_title'))];
    }

    /** /sitemap.xml: the public pages worth indexing. */
    public function sitemap(Request $request): Response
    {
        // Each URL with the day it last changed (lastmod): a page's own view files for the static pages,
        // the routes' and heatmaps' own dates for the explorer, so the date only moves when the page does.
        $urls = [];
        foreach (['/' => ['site/el/home', 'site/en/home'], '/how-it-works' => 'how-it-works', '/organisers' => 'organisers',
            '/partners' => 'partners', '/help' => 'help', '/about' => 'about', '/safety' => 'safety',
            '/privacy' => 'privacy', '/terms' => 'terms'] as $path => $views) {
            $views = is_array($views) ? $views : ['pages/el/' . $views, 'pages/en/' . $views];
            $urls[absolute_url($path)] = self::viewsChanged($views);
        }
        $routeChanged = [];
        foreach (Database::fetchAll(
            "SELECT c.route_id, GREATEST(c.updated_at, r.updated_at) AS changed
             FROM curated_routes c JOIN walking_routes r ON r.id = c.route_id WHERE c.status = 'published'"
        ) as $row) {
            $routeChanged[(int) $row['route_id']] = (string) $row['changed'];
        }
        $heatChanged = [];
        foreach (Database::fetchAll(
            'SELECT city_id, MAX(computed_at) AS changed FROM city_heatmap_aggregates WHERE is_publishable = 1 GROUP BY city_id'
        ) as $row) {
            $heatChanged[(int) $row['city_id']] = (string) $row['changed'];
        }
        $explore = null;
        $countries = [];
        $cityUrls = [];
        // Only cities with something on their page: an empty city page is not worth indexing.
        foreach (self::featured(null) as $c) {
            $cityDate = $heatChanged[(int) $c['id']] ?? null;
            $routeUrls = [];
            foreach (CuratedRouteService::forCity((int) $c['id']) as $r) {
                $d = $routeChanged[(int) $r['id']] ?? null;
                $routeUrls[$r['web_url']] = $d;
                $cityDate = max($cityDate, $d);
            }
            $cityUrls[absolute_url('/explore/' . $c['slug'])] = $cityDate;
            $cityUrls += $routeUrls;
            $cc = strtolower((string) $c['country_code']);
            $countries[$cc] = max($countries[$cc] ?? null, $cityDate);
            $explore = max($explore, $cityDate);
        }
        $urls[absolute_url('/explore')] = $explore;
        $urls[absolute_url('/explore/ranking')] = $explore;
        foreach (CityService::countries() as $country) {
            $cc = strtolower($country['code']);
            $urls[absolute_url('/explore/country/' . $cc)] = $countries[$cc] ?? null;
        }
        $urls += $cityUrls;
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach ($urls as $u => $changed) {
            $xml .= '  <url><loc>' . htmlspecialchars($u, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</loc>'
                . ($changed ? '<lastmod>' . substr((string) $changed, 0, 10) . '</lastmod>' : '') . "</url>\n";
        }
        $xml .= "</urlset>\n";
        return Response::text($xml, 200, 'application/xml')->withHeader('Cache-Control', 'public, max-age=3600');
    }

    /** The day the newest of these view files (paths under Views, without .php) was changed, or null. */
    private static function viewsChanged(array $views): ?string
    {
        $newest = 0;
        foreach ($views as $v) {
            $newest = max($newest, (int) @filemtime(dirname(__DIR__) . '/Views/' . $v . '.php'));
        }
        return $newest > 0 ? gmdate('Y-m-d', $newest) : null;
    }
}
