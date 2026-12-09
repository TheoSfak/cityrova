<?php

declare(strict_types=1);

namespace Cityrova\Web\Controllers;

use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\View;
use Cityrova\Modules\Club\ClubService;
use Cityrova\Modules\Event\EventService;
use Cityrova\Modules\Post\PostService;
use Cityrova\Modules\Share\OgImageService;
use Cityrova\Modules\Social\ProfileViewService;
use Cityrova\Modules\Walk\CuratedRouteService;
use Cityrova\Modules\Walk\PlannedRouteService;
use Cityrova\Modules\Walk\RouteService;
use Cityrova\Support\Dates;
use Cityrova\Support\PlayStore;
use Cityrova\Support\QrCode;

/**
 * Shareable web pages for public profiles and walking clubs. Visitors are anonymous here, so the
 * same visibility rules as the API apply with viewer = 0: private profiles do not get a page,
 * and only public posts are shown. The CTA opens the app (or Play Store with an install referrer).
 */
final class PublicProfileController
{
    public function user(Request $request): Response
    {
        $profile = ProfileViewService::byUsername(0, (string) $request->param('username'));
        if ($profile['profile_visibility'] !== 'public') {
            throw HttpException::notFound(__('social.user_not_found'));
        }
        [$posts] = PostService::userFeed(0, $profile['id'], null, 12);
        $canonical = absolute_url('/@' . $profile['username']);
        return Response::html(View::render('public/user', [
            'title' => $profile['display_name'] . ' (@' . $profile['username'] . ')',
            'description' => $profile['bio'] ?: __('public.profile_description', ['name' => $profile['display_name']]),
            'canonical' => $canonical,
            'ogType' => 'profile',
            'ogImage' => ($og = OgImageService::specFor('user', $profile['id'])) ? OgImageService::url($og) : null,
            'showAppBanner' => true,
            'profile' => $profile,
            'posts' => $posts,
            // A guide's published tours, each opening its route's page.
            'tours' => $profile['guide'] ? array_values(array_filter(
                \Cityrova\Modules\Walk\TourService::list(0, ['user' => (string) $profile['id']]),
                static fn (array $t): bool => $t['web_url'] !== null,
            )) : [],
        ] + self::app('user', $profile['id']) + PageController::playful(), 'layouts/site'))->withHeader('Cache-Control', 'public, max-age=300');
    }

    public function club(Request $request): Response
    {
        $row = ClubService::findBySlug((string) $request->param('slug'));
        if (!$row || $row['status'] !== 'active') {
            throw HttpException::notFound(__('clubs.not_found'));
        }
        $club = ClubService::toApi($row, 0);
        $posts = [];
        if ($club['visibility'] === 'public') {
            [$posts] = PostService::clubFeed(0, $club['id'], null, 12);
        }
        return Response::html(View::render('public/club', [
            'title' => $club['name'],
            'description' => $club['description'] ?: __('public.club_description', ['name' => $club['name'], 'city' => city_name($club['city'] ?? null)]),
            'canonical' => $club['web_url'],
            'ogImage' => OgImageService::url(OgImageService::clubSpec($club, $row['avatar_media_id'] !== null ? (int) $row['avatar_media_id'] : null)),
            'showAppBanner' => true,
            'club' => $club,
            'posts' => $posts,
        ] + self::app('club', $club['id']) + PageController::playful(), 'layouts/site'))->withHeader('Cache-Control', 'public, max-age=300');
    }

    /** Only public walks get a page; the meeting point shows its name, never coordinates. */
    public function walk(Request $request): Response
    {
        $row = EventService::findVisibleBySlug(0, (string) $request->param('slug'));
        if (!$row || $row['visibility'] !== 'public') {
            throw HttpException::notFound(__('events.not_found'));
        }
        $event = EventService::hydrate([$row], 0, true)[0];
        return Response::html(View::render('public/walk', [
            'title' => $event['title'],
            'description' => __('public.walk_description', ['title' => $event['title'], 'date' => Dates::full($event['starts_at'], $event['city']['timezone'] ?? null)]),
            'canonical' => $event['web_url'],
            'ogImage' => OgImageService::url(OgImageService::walkSpec($row)),
            'showAppBanner' => true,
            'event' => $event,
        ] + self::app('walk', $event['id']) + PageController::playful(), 'layouts/site'))->withHeader('Cache-Control', 'public, max-age=120');
    }

    /**
     * /r/{slug}: a published route. Drawn from the shareable polyline only (start and end already
     * masked, privacy zones cut out); moment pins are snapped onto that line.
     */
    public function route(Request $request): Response
    {
        $route = RouteService::publicBySlug((string) $request->param('slug'));
        if ($route === null) {
            return $this->curatedRoute((string) $request->param('slug'));
        }
        $km = number_format($route['distance_meters'] / 1000, 1, ',', '.');
        $name = $route['author']['display_name'] ?? '';
        $title = $route['title'] ?: __('public.route_default_title', ['city' => (city_name($route['city'] ?? null) ?: 'CITYROVA')]);
        return Response::html(View::render('public/route', [
            'title' => $title,
            'description' => $route['description'] ?: __('public.route_description', ['name' => $name, 'km' => $km]),
            'canonical' => $route['web_url'],
            'ogImage' => OgImageService::url(OgImageService::routeSpec($route)),
            'showAppBanner' => true,
            'route' => $route,
            'routeTitle' => $title,
        ] + self::app('route', $route['id']) + PageController::playful(), 'layouts/site'))->withHeader('Cache-Control', 'public, max-age=300');
    }

    /** A curated route drawn by the CITYROVA team (no walk, no author): the whole path is public. */
    private function curatedRoute(string $slug): Response
    {
        $route = CuratedRouteService::publicTeamBySlug($slug);
        if ($route === null) {
            return $this->plannedRoute($slug);
        }
        $km = number_format($route['distance_meters'] / 1000, 1, ',', '.');
        $city = (city_name($route['city'] ?? null) ?: 'CITYROVA');
        return Response::html(View::render('public/curated-route', [
            'title' => $route['title'],
            'description' => $route['description']
                ? mb_substr($route['description'], 0, 200)
                : __('public.curated_description', ['km' => $km, 'city' => $city]),
            'canonical' => $route['web_url'],
            'ogImage' => OgImageService::url(OgImageService::routeSpec($route)),
            'showAppBanner' => true,
            'route' => $route,
        ] + self::app('route', $route['id']) + PageController::playful(), 'layouts/site'))->withHeader('Cache-Control', 'public, max-age=300');
    }

    /** A route someone drew on the map and shared: the line as drawn, its length, time and climbs; no times. */
    private function plannedRoute(string $slug): Response
    {
        $route = PlannedRouteService::publicBySlug($slug);
        if ($route === null) {
            throw HttpException::notFound();
        }
        $km = number_format($route['distance_meters'] / 1000, 1, ',', '.');
        // A published walking tour on this route: its title, guide, introduction and stop names.
        $tour = \Cityrova\Modules\Walk\TourService::publicForRoute((int) $route['id']);
        return Response::html(View::render('public/planned-route', [
            'title' => $tour['title'] ?? $route['title'],
            'description' => $tour
                ? __('public.tour_description', ['name' => $tour['author']['display_name'] ?? '', 'km' => $km, 'n' => count($tour['stops'])])
                : __('public.plan_description', ['name' => $route['author']['display_name'] ?? '', 'km' => $km]),
            'canonical' => $route['web_url'],
            'ogImage' => OgImageService::url(OgImageService::planSpec($route)),
            'showAppBanner' => true,
            'route' => $route,
            'tour' => $tour,
        ] + ($tour ? self::app('tour', $tour['id']) : self::app('plan', $route['id'])) + PageController::playful(), 'layouts/site'))->withHeader('Cache-Control', 'public, max-age=300');
    }

    /** The app link (with an install referrer for this page) and its QR code for the closing download panel. */
    private static function app(string $kind, int|string $id): array
    {
        $playUrl = PlayStore::url($kind, $id);
        return ['playUrl' => $playUrl, 'qrSvg' => QrCode::svg($playUrl, '#14324A', 2, __('site.qr_title'))];
    }
}
