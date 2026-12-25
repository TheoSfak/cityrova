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
use Cityrova\Modules\Social\BuddyInviteService;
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

    /**
     * /p/{id}: one post, when its author shows it to everyone and has a public profile; anything else is a plain 404.
     * Checked on every request and never cached or indexed, so taking a post back takes its page with it. Its
     * comments stay in the app: the people who wrote them did not choose the web.
     */
    public function post(Request $request): Response
    {
        $row = PostService::findVisible(0, (int) $request->param('id'));
        $post = $row ? PostService::hydrate([$row], 0)[0] : null;
        if ($post === null || $post['web_url'] === null) {
            throw HttpException::notFound(__('posts.not_found'));
        }
        $name = (string) $post['author']['display_name'];
        $text = trim(preg_replace('/\s+/u', ' ', (string) $post['text']) ?? '');
        return Response::html(View::render('public/post', [
            'title' => __('public.post_title', ['name' => $name]),
            'description' => $text !== '' ? mb_strimwidth($text, 0, 160, '…') : __('public.profile_description', ['name' => $name]),
            'canonical' => $post['web_url'],
            'ogImage' => ($og = OgImageService::specFor('user', (int) $post['author']['id'])) ? OgImageService::url($og) : null,
            'showAppBanner' => true,
            'post' => $post,
        ] + self::app('post', $post['id']) + PageController::playful(), 'layouts/site'))
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    /**
     * /b/{code}: a Walking Buddy invite, for a friend who opened it outside the app (or has no app yet). It shows
     * only who invites (their name and photo, which are public anyway) and the way in: the store button carries
     * the invite as the install referrer, so the app opens it after the first sign-in. Never indexed.
     */
    public function buddyInvite(Request $request): Response
    {
        $code = (string) $request->param('code');
        $invite = BuddyInviteService::preview(0, $code);
        $who = (string) ($invite['inviter']['display_name'] ?: '@' . $invite['inviter']['username']);
        $host = (string) parse_url($invite['url'], PHP_URL_HOST);
        $path = (string) parse_url($invite['url'], PHP_URL_PATH);
        $play = self::app('invite', $code);
        // Chrome on Android: opens the app when it is installed, else the store with the same referrer.
        $intent = 'intent://' . $host . $path . '#Intent;scheme=https;package=' . config('app.android_package')
            . ';S.browser_fallback_url=' . rawurlencode($play['playUrl']) . ';end';
        return Response::html(View::render('public/buddy-invite', [
            'title' => __('buddy_invite.page_title', ['name' => $who]),
            'description' => __('buddy_invite.page_description', ['name' => $who]),
            'canonical' => null,
            'showAppBanner' => false,
            'invite' => $invite,
            'who' => $who,
            'intentUrl' => $intent,
        ] + $play + PageController::playful(), 'layouts/site'))
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow')
            ->withHeader('Referrer-Policy', 'no-referrer');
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
            return $this->curatedRoute((string) $request->param('slug'), self::stopParam($request));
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
    private function curatedRoute(string $slug, ?int $stop = null): Response
    {
        $route = CuratedRouteService::publicTeamBySlug($slug);
        if ($route === null) {
            return $this->plannedRoute($slug, $stop);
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
    private function plannedRoute(string $slug, ?int $stop = null): Response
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
            // ?stop=N from a QR code at that stop: the page says where you are.
            'here' => $tour && $stop !== null ? (array_values(array_filter($tour['stops'], static fn (array $s): bool => $s['position'] === $stop))[0] ?? null) : null,
        ] + ($tour ? self::app('tour', $tour['id']) : self::app('plan', $route['id'])) + PageController::playful(), 'layouts/site'))->withHeader('Cache-Control', 'public, max-age=300');
    }

    /**
     * GET /r/{slug}/qr: a printable sheet of QR codes for a published walking tour, one for its start and one per
     * stop. Each code opens the tour's page (a stop's with ?stop=N, which says "you are at stop N"). Only what the
     * tour's page already shows; not indexed.
     */
    public function tourQr(Request $request): Response
    {
        $route = PlannedRouteService::publicBySlug((string) $request->param('slug'));
        $tour = $route ? \Cityrova\Modules\Walk\TourService::publicForRoute((int) $route['id']) : null;
        if ($tour === null) {
            throw HttpException::notFound();
        }
        $base = (string) $route['web_url'];
        $codes = [['kind' => 'start', 'title' => $tour['title'], 'url' => $base . '?from=qr', 'n' => null]];
        foreach ($tour['stops'] as $s) {
            $codes[] = ['kind' => 'stop', 'title' => $s['title'], 'url' => $base . '?stop=' . $s['position'], 'n' => $s['position']];
        }
        foreach ($codes as &$c) {
            $c['svg'] = QrCode::svg($c['url'], '#14324A', 2, $c['kind'] === 'start' ? __('qr.start') : __('qr.stop', ['n' => $c['n']]));
        }
        unset($c);
        return Response::html(View::render('public/tour-qr', [
            'title' => __('qr.title', ['title' => $tour['title']]),
            'tour' => $tour,
            'route' => $route,
            'codes' => $codes,
        ], 'layouts/print'))
            ->withHeader('Cache-Control', 'public, max-age=300')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    /** ?stop=N (1–99) on a tour's page, or null. */
    private static function stopParam(Request $request): ?int
    {
        $stop = $request->input('stop');
        return is_string($stop) && preg_match('/^[1-9]\d?$/', $stop) ? (int) $stop : null;
    }

    /** The app link (with an install referrer for this page) and its QR code for the closing download panel. */
    private static function app(string $kind, int|string $id): array
    {
        $playUrl = PlayStore::url($kind, $id);
        return ['playUrl' => $playUrl, 'qrSvg' => QrCode::svg($playUrl, '#14324A', 2, __('site.qr_title'))];
    }
}
