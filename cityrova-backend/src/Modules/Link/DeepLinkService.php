<?php

declare(strict_types=1);

namespace Cityrova\Modules\Link;

use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\Club\ClubService;
use Cityrova\Modules\Event\EventService;
use Cityrova\Modules\Post\PostService;
use Cityrova\Modules\Social\BuddyInviteService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Social\ProfileViewService;
use Cityrova\Modules\Walk\CuratedRouteService;
use Cityrova\Modules\Walk\PlannedRouteService;
use Cityrova\Modules\Walk\RouteService;

/**
 * Spec 5.3: what a shared link points at, for the app. Two inputs:
 *  - an Android App Link the app was opened with (https://cityrova.gr/r/{slug}, /walks/{slug},
 *    /clubs/{slug}, /@{username}, /explore/{city}, /p/{id} for a post, /b/{code} for a Walking Buddy invite), or its path;
 *  - the Play Install Referrer on first launch, "target_type:target_id" (deferred deep linking), or
 *    "invite:{code}" for a Walking Buddy invite.
 * The same visibility rules as everywhere else apply to the signed-in viewer: anything they could
 * not open in the app (private, removed, blocked) is a plain 404, so a link reveals nothing.
 */
final class DeepLinkService
{
    public const TYPES = ['route', 'walk', 'club', 'user', 'city', 'plan', 'tour', 'post', 'invite'];
    /** The path prefixes the apps open (Android manifest, iOS Universal Links); the rest stays on the web. */
    public const APP_PATHS = ['/r/', '/walks/', '/clubs/', '/explore/', '/@', '/p/', '/b/'];
    private const MAX_LENGTH = 500;

    /**
     * /.well-known/apple-app-site-association: the iOS apps (TEAMID.bundle) that may open APP_PATHS.
     * With no app configured the list is empty, so iOS opens every link in Safari.
     * @param list<string> $appIds
     */
    public static function appleAssociation(array $appIds): array
    {
        $appIds = array_values(array_filter($appIds, static fn ($id): bool => self::validAppleAppId((string) $id)));
        $details = [];
        if ($appIds) {
            $details[] = [
                'appIDs' => $appIds,
                'components' => array_map(static fn (string $p): array => ['/' => $p . '*'], self::APP_PATHS),
            ];
        }
        return ['applinks' => ['details' => $details]];
    }

    /** "ABCDE12345.gr.cityrova.app": a 10-character Apple team id, a dot, the bundle id. */
    public static function validAppleAppId(string $id): bool
    {
        return (bool) preg_match('/^[A-Z0-9]{10}\.[A-Za-z0-9-]+(\.[A-Za-z0-9-]+)+$/', $id);
    }

    /** @return array{type:string, id:int, title:string, web_url:?string, route?:array, curated?:bool} */
    public static function resolve(int $viewerId, string $target): array
    {
        $target = trim($target);
        if ($target === '' || strlen($target) > self::MAX_LENGTH) {
            throw new ValidationException(['target' => __('links.invalid')]);
        }
        $referrer = self::referrer($target);
        if ($referrer !== null) {
            return $referrer[0] === 'invite' ? self::invite($viewerId, (string) $referrer[1]) : self::byId($viewerId, $referrer[0], (int) $referrer[1]);
        }
        $path = self::path($target);
        if ($path === null) {
            throw new ValidationException(['target' => __('links.invalid')]);
        }
        return match (true) {
            (bool) preg_match('#^/r/([a-z0-9]{8,40})$#', $path, $m) => self::route($viewerId, RouteService::publicBySlug($m[1]), CuratedRouteService::publicTeamBySlug($m[1]), $m[1]),
            (bool) preg_match('#^/walks/([a-z0-9-]{3,100})$#', $path, $m) => self::walk($viewerId, EventService::findVisibleBySlug($viewerId, $m[1])),
            (bool) preg_match('#^/clubs/([a-z0-9-]{1,90})$#', $path, $m) => self::club($viewerId, ClubService::findBySlug($m[1])),
            (bool) preg_match('#^/@([a-z0-9._]{3,30})$#', $path, $m) => self::user(ProfileViewService::byUsername($viewerId, $m[1])),
            (bool) preg_match('#^/explore/([a-z0-9-]{2,80})$#', $path, $m) => self::city(CityService::findActiveBySlug($m[1])),
            (bool) preg_match('#^/p/([1-9]\d{0,17})$#', $path, $m) => self::post($viewerId, (int) $m[1]),
            (bool) preg_match('#^/b/(' . BuddyInviteService::CODE_PATTERN . ')$#', $path, $m) => self::invite($viewerId, $m[1]),
            default => throw HttpException::notFound(__('links.not_found')),
        };
    }

    /**
     * "route:12" (as Play hands it over, or still URL-encoded, or as a whole "referrer=route%3A12"
     * query); null for anything else, e.g. the "utm_source=google-play&utm_medium=organic" of a plain install.
     * @return array{0:string,1:int|string}|null
     */
    public static function referrer(string $value): ?array
    {
        $value = trim($value);
        if (str_contains($value, 'referrer=')) {
            parse_str($value, $q);
            $value = is_string($q['referrer'] ?? null) ? $q['referrer'] : '';
        }
        $value = rawurldecode($value);
        if (preg_match('/^(route|walk|club|user|city|plan|tour|post):([1-9]\d{0,17})$/', $value, $m)) {
            return [$m[1], (int) $m[2]];
        }
        if (preg_match('/^invite:(' . BuddyInviteService::CODE_PATTERN . ')$/', $value, $m)) {
            return ['invite', $m[1]];
        }
        return null;
    }

    /** The path of a link on this site (base path removed), or null for another host or scheme. */
    public static function path(string $target): ?string
    {
        if (str_starts_with($target, '/')) {
            $path = (string) parse_url('http://x' . $target, PHP_URL_PATH);
        } else {
            $u = parse_url($target);
            if (!$u || !in_array(strtolower($u['scheme'] ?? ''), ['https', 'http'], true) || !isset($u['host'])) {
                return null;
            }
            if (!in_array(strtolower($u['host']), self::hosts(), true)) {
                return null;
            }
            $path = $u['path'] ?? '/';
        }
        $base = rtrim((string) parse_url((string) config('app.url'), PHP_URL_PATH), '/');
        if ($base !== '' && str_starts_with($path, $base . '/')) {
            $path = substr($path, strlen($base));
        }
        $path = rawurldecode($path);
        return $path === '/' ? $path : rtrim($path, '/');
    }

    /** Hosts the app's App Links are declared for: APP_URL's host plus APP_LINK_HOSTS. */
    public static function hosts(): array
    {
        $hosts = (array) config('app.link_hosts', []);
        $hosts[] = (string) parse_url((string) config('app.url'), PHP_URL_HOST);
        return array_values(array_unique(array_filter(array_map('strtolower', $hosts))));
    }

    private static function byId(int $viewerId, string $type, int $id): array
    {
        return match ($type) {
            'route' => self::routeById($viewerId, $id),
            'walk' => self::walk($viewerId, EventService::requireVisible($viewerId, $id)),
            'club' => self::club($viewerId, ClubService::find($id)),
            'user' => self::user(ProfileViewService::byId($viewerId, $id)),
            'city' => self::city(($c = CityService::find($id)) && (int) $c['is_active'] === 1 ? $c : null),
            'plan' => self::plan($viewerId, PlannedRouteService::forLinkId($viewerId, $id)),
            'tour' => self::tour(\Cityrova\Modules\Walk\TourService::forLinkId($viewerId, $id)),
            'post' => self::post($viewerId, $id),
        };
    }

    private static function routeById(int $viewerId, int $id): array
    {
        $public = RouteService::publicById($id);
        if ($public) {
            return self::route($viewerId, $public, null);
        }
        // A curated route (team or featured community route) the viewer may see.
        $curated = CuratedRouteService::show($viewerId, $id);
        return ['type' => 'route', 'id' => $curated['id'], 'title' => (string) $curated['title'], 'web_url' => $curated['web_url'], 'curated' => true];
    }

    private static function route(int $viewerId, ?array $public, ?array $team, ?string $slug = null): array
    {
        if ($public) {
            $authorId = (int) ($public['author']['id'] ?? 0);
            if ($authorId && $authorId !== $viewerId && GraphService::blockedEither($viewerId, $authorId)) {
                throw HttpException::notFound(__('links.not_found'));
            }
            return [
                'type' => 'route', 'id' => $public['id'], 'title' => (string) ($public['title'] ?? ''),
                'web_url' => $public['web_url'], 'curated' => $public['curated'] !== null, 'route' => $public,
            ];
        }
        if ($team) {
            return ['type' => 'route', 'id' => $team['id'], 'title' => (string) $team['title'], 'web_url' => $team['web_url'], 'curated' => true];
        }
        // A route someone drew on the map and shared (or the viewer's own).
        return self::plan($viewerId, $slug !== null ? PlannedRouteService::forLink($viewerId, $slug) : null);
    }

    private static function plan(int $viewerId, ?array $plan): array
    {
        if (!$plan) {
            throw HttpException::notFound(__('links.not_found'));
        }
        // A drawn route that is a published walking tour opens as the tour.
        $tour = \Cityrova\Modules\Walk\TourService::forRoute($viewerId, (int) $plan['id']);
        if ($tour) {
            return self::tour($tour);
        }
        return ['type' => 'plan', 'id' => $plan['id'], 'title' => (string) $plan['title'], 'web_url' => $plan['web_url']];
    }

    private static function tour(?array $tour): array
    {
        if (!$tour) {
            throw HttpException::notFound(__('links.not_found'));
        }
        return ['type' => 'tour', 'id' => $tour['id'], 'title' => (string) $tour['title'], 'web_url' => $tour['web_url']];
    }

    private static function walk(int $viewerId, ?array $row): array
    {
        if (!$row) {
            throw HttpException::notFound(__('links.not_found'));
        }
        $event = EventService::hydrate([$row], $viewerId)[0];
        return ['type' => 'walk', 'id' => $event['id'], 'title' => (string) $event['title'], 'web_url' => $event['web_url'] ?? null];
    }

    private static function post(int $viewerId, int $id): array
    {
        $row = PostService::findVisible($viewerId, $id);
        if (!$row) {
            throw HttpException::notFound(__('links.not_found'));
        }
        $post = PostService::hydrate([$row], $viewerId)[0];
        return ['type' => 'post', 'id' => $post['id'], 'title' => (string) $post['author']['display_name'], 'web_url' => $post['web_url']];
    }

    private static function club(int $viewerId, ?array $row): array
    {
        if (!$row || $row['status'] !== 'active') {
            throw HttpException::notFound(__('links.not_found'));
        }
        $club = ClubService::toApi($row, $viewerId);
        return ['type' => 'club', 'id' => $club['id'], 'title' => (string) $club['name'], 'web_url' => $club['web_url']];
    }

    private static function user(array $profile): array
    {
        return [
            'type' => 'user', 'id' => (int) $profile['id'], 'title' => (string) ($profile['display_name'] ?: '@' . $profile['username']),
            'web_url' => $profile['profile_visibility'] === 'public' ? absolute_url('/@' . $profile['username']) : null,
        ];
    }

    /** A Walking Buddy invite: the app shows who invites and the one button. */
    private static function invite(int $viewerId, string $code): array
    {
        $p = BuddyInviteService::preview($viewerId, $code);
        return ['type' => 'invite', 'id' => (int) $p['inviter']['id'], 'code' => $code, 'title' => (string) ($p['inviter']['display_name'] ?: '@' . $p['inviter']['username']), 'web_url' => $p['url']];
    }

    private static function city(?array $city): array
    {
        if (!$city) {
            throw HttpException::notFound(__('links.not_found'));
        }
        return ['type' => 'city', 'id' => (int) $city['id'], 'title' => (string) $city['name'], 'web_url' => absolute_url('/explore/' . $city['slug']), 'slug' => $city['slug']];
    }
}
