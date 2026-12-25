<?php

declare(strict_types=1);

/*
 * Phase 7 security audit (IDOR/BOLA, spec §8) against the running site.
 *
 * 1. Route guards, read from the router itself so new endpoints are covered automatically:
 *    every /api/v1 route needs ApiAuth unless it is on the short public list, every /admin route
 *    (but the login pages) needs AdminAuth, and every route with an id or slug in its path must be
 *    either in the cross-user matrix below or on the allowlist with the reason it is not object-private.
 * 2. Cross-user matrix: user A owns one of everything; stranger B and blocked user C call every
 *    object endpoint on A's objects. Each call must answer 403/404, and a fingerprint of A's rows
 *    must be identical before and after (no write slipped through, whatever the status).
 * 3. Admin RBAC: a moderator gets exactly the admin pages their role allows.
 */

use Cityrova\Core\Database;
use Cityrova\Core\Http\Router;
use Cityrova\Modules\Admin\RoleService;
use Cityrova\Modules\Challenge\ChallengeService;
use Cityrova\Modules\Club\ClubService;
use Cityrova\Modules\Event\EventChatService;
use Cityrova\Modules\Event\EventService;
use Cityrova\Modules\Media\MediaService;
use Cityrova\Modules\Message\DirectMessageService;
use Cityrova\Modules\Ping\PingService;
use Cityrova\Modules\Post\PostService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Walk\CuratedRouteService;
use Cityrova\Modules\Walk\LiveLocationService;
use Cityrova\Modules\Walk\MomentService;
use Cityrova\Modules\Walk\PlannedRouteService;
use Cityrova\Modules\Walk\PrivacyZoneService;
use Cityrova\Modules\Walk\WalkProcessor;
use Cityrova\Modules\Walk\WalkSessionService;

require_once dirname(__DIR__) . '/Support/fixtures.php';
require_once dirname(__DIR__) . '/Support/http.php';

if (config('app.env') !== 'development') {
    echo "  (skipped: HTTP tests run only with APP_ENV=development)\n";
    return;
}

$base = rtrim((string) (getenv('TEST_BASE_URL') ?: config('app.url')), '/');
Database::execute('DELETE FROM rate_limits');
cleanup_test_users();
$jobsBefore = (int) Database::fetchValue('SELECT COALESCE(MAX(id), 0) FROM jobs');

$router = new Router();
(require CITYROVA_ROOT . '/config/routes.php')($router);
$routes = $router->routes();
$norm = static fn (string $path): string => preg_replace('/\{(\w+):(?:[^{}]|\{[^{}]*\})+\}/', '{$1}', $path);

/** Public API endpoints (no token). Everything else under /api/v1 must require ApiAuth. */
const AUDIT_PUBLIC_API = [
    'GET /api/v1/health', 'GET /api/v1/meta/announcement', 'GET /api/v1/countries', 'GET /api/v1/cities', 'GET /api/v1/cities/ranking', 'GET /api/v1/cities/{id}', 'GET /api/v1/map/config',
    'POST /api/v1/auth/register', 'POST /api/v1/auth/login', 'POST /api/v1/auth/google', 'POST /api/v1/auth/google/web', 'POST /api/v1/auth/refresh', 'DELETE /api/v1/auth/session',
    'POST /api/v1/auth/forgot-password', 'POST /api/v1/auth/reset-password', 'POST /api/v1/auth/resend-verification',
    'GET /api/v1/auth/username-available',
];

/** Routes with an id/slug that are not object-private, and why. */
const AUDIT_ALLOW = [
    'POST /api/v1/users/{id}/block' => "changes the caller's own block list",
    'DELETE /api/v1/users/{id}/block' => "changes the caller's own block list",
    'POST /api/v1/users/{id}/mute' => "changes the caller's own mute list",
    'DELETE /api/v1/users/{id}/mute' => "changes the caller's own mute list",
    'DELETE /api/v1/users/{id}/follow' => "removes the caller's own follow edge",
    'DELETE /api/v1/me/followers/{id}' => "the caller's own followers",
    'POST /api/v1/me/follow-requests/{id}/accept' => "the caller's own incoming requests",
    'DELETE /api/v1/me/follow-requests/{id}' => "the caller's own incoming requests",
    'GET /api/v1/clubs/{id}' => 'a club card is public (private clubs hide posts and members, tested here)',
    'POST /api/v1/clubs/{id}/join' => 'joining is the public action; a private club turns it into a request',
    'DELETE /api/v1/clubs/{id}/membership' => "the caller's own membership",
    'DELETE /api/v1/shared-locations/{userId}' => "ends only shares to the caller (no-op for anyone else)",
    'DELETE /api/v1/live-locations/{id}' => "ends only the caller's own view of a shared walk (no-op for anyone else)",
    'DELETE /api/v1/challenges/{id}/participation' => "removes only the caller's own participant row",
    'DELETE /api/v1/squads/{id}/membership' => "removes only the caller's own squad row (a no-op for anyone else)",
    'GET /api/v1/themes/{week}/posts' => 'a calendar week, not a record; only posts the caller may see (CityFeedTest)',
    'GET /api/v1/places/{id}/posts' => 'a public landmark; only posts the caller may see (SharedWalksTest)',
    'GET /p/{id}' => 'public posts of public profiles only, 404 otherwise (SharedWalksTest)',
    'GET /api/v1/places/{id}' => "a public OpenStreetMap landmark with only the caller's own unlock state (PlacesTest)",
    'DELETE /api/v1/planned-route-attempts/{id}' => "deletes only the caller's own time (404 for anyone else's)",
    'DELETE /api/v1/posts/{id}/save' => "deletes only the caller's own bookmark, answers the same for any id (and must work for a post since hidden)",
    'GET /media/{id}/{variant}' => 'HMAC-signed, expiring URL (tampering tested in SocialApiTest)',
    'GET /account/export/{token}' => 'random 256-bit token, expiring (tested in SocialApiTest)',
    'GET /@{username}' => 'public pages only; private profiles 404 (SocialApiTest)',
    'GET /clubs/{slug}' => 'public club page (SocialApiTest)',
    'GET /walks/{slug}' => 'public walks only; private walks 404 (GroupWalksApiTest)',
    'GET /r/{slug}' => 'public routes of public profiles only (SocialWalksApiTest, ExploreApiTest)',
    'GET /r/{slug}/qr' => 'QR sheet of a published tour on a shared route only, 404 otherwise (ToursTest)',
    'GET /explore/{slug}' => 'aggregated, anonymous city page (ExploreApiTest)',
    'GET /api/v1/buddy-invites/{code}' => "an invite link the inviter shares on purpose: random 10-character code, shows only the inviter's card, 404 when blocked either way (BuddyInvitesTest)",
    'POST /api/v1/buddy-invites/{code}/accept' => "the invite link's own action: makes the caller and the inviter buddies, rate limited, 404 when blocked (BuddyInvitesTest)",
    'GET /b/{code}' => "an invite link's web page: the inviter's public card and the app links only (BuddyInvitesTest)",
    'GET /explore/country/{code}' => 'public list of a country\'s cities, no user data',
    'GET /api/v1/cities/{id}' => 'public city reference data, no user data',
    'POST /api/v1/chests/{id}/open' => "only the caller's own chest of today, 404 for anyone else's (RewardsTest)",
    'GET /api/v1/coupons/{id}' => "only the caller's own coupon, 404 for anyone else's (RewardsTest)",
    'GET /m/c/{code}' => "a coupon's check at the counter: only for the shop signed in on this phone (its secret in a cookie), says valid/used/expired/another shop's without naming that shop or anyone, redeems nothing, rate limited (RewardsTest)",
    'GET /m/{token}' => "a partner shop's emailed link: random 128-bit secret, moves it into an HttpOnly cookie and on to /m, no user data (RewardsTest)",
    'GET /app/{path}' => 'the web app: the same page for every address, no data in it; everything it shows comes from the API (WebAppTest)',
    'POST /m/offers/{id}/status' => "the shop signed in on this phone (cookie); only its own offers, never approval, CSRF (RewardsTest)",
];

T::test('route guards: API auth, admin auth, and every id/slug route audited', function () use ($routes, $norm) {
    $matrixTemplates = array_unique(array_map(static fn (array $c): string => $c[1] . ' ' . $c[2], audit_matrix([])));
    $missing = [];
    foreach ($routes as $r) {
        $key = $r['method'] . ' ' . $norm($r['path']);
        $mw = $r['middleware'];
        if (str_starts_with($r['path'], '/api/v1/') || $r['path'] === '/api/v1') {
            $authed = in_array('Cityrova\Core\Middleware\ApiAuth', $mw, true);
            check($authed || in_array($key, AUDIT_PUBLIC_API, true), "$key must require ApiAuth or be on the public list");
            check(!$authed || !in_array($key, AUDIT_PUBLIC_API, true), "$key is on the public list but requires auth");
        }
        if (str_starts_with($r['path'], '/admin') && !in_array($norm($r['path']), ['/admin/login', '/admin/logout'], true)) {
            check(in_array('Cityrova\Core\Middleware\AdminAuth', $mw, true), "$key must require AdminAuth");
        }
        if (str_contains($r['path'], '{') && !str_starts_with($r['path'], '/admin')) {
            if (!in_array($key, $matrixTemplates, true) && !isset(AUDIT_ALLOW[$key])) {
                $missing[] = $key;
            }
        }
    }
    check_same([], $missing, 'routes with an id or slug that are neither in the cross-user matrix nor allowlisted');
});

/** A short walk recorded, finished and processed, owned by $userId. */
function audit_walk(int $userId): int
{
    $t0 = time() - 3600;
    [$s] = WalkSessionService::start($userId, ['client_session_id' => 'e2e-acc-' . bin2hex(random_bytes(6)), 'started_at' => gmdate('Y-m-d\TH:i:s\Z', $t0 - 2)]);
    $points = [];
    foreach (range(0, 300) as $i) {
        $points[] = [
            'client_point_id' => 'a' . $i, 'lat' => 35.3431, 'lng' => 25.1375 + ($i * 5) / (111195.08 * cos(deg2rad(35.3431))),
            'recorded_at' => gmdate('Y-m-d\TH:i:s', $t0 + 4 * $i) . '.000Z', 'accuracy' => 4, 'sequence_number' => $i,
        ];
    }
    foreach (array_chunk($points, 200) as $chunk) {
        WalkSessionService::addPoints($userId, $s['id'], ['points' => $chunk]);
    }
    WalkSessionService::finish($userId, $s['id'], ['point_count' => count($points)]);
    WalkProcessor::process($s['id']);
    return $s['id'];
}

/**
 * [actor, method, template, path, body]. With an empty $o it only lists the templates (for the guard).
 * Actor B is a stranger to A; C is blocked by A (for objects strangers may see, like a public post).
 */
function audit_matrix(array $o): array
{
    $v = static fn (string $k): string => (string) ($o[$k] ?? 0);
    $rows = [
        // Users: the blocked user sees nothing of A and cannot follow.
        ['C', 'GET', '/api/v1/users/{id}', '/api/v1/users/' . $v('A'), null],
        ['C', 'GET', '/api/v1/users/by-username/{username}', '/api/v1/users/by-username/' . ($o['Aname'] ?? 'nobody'), null],
        ['C', 'GET', '/api/v1/users/{id}/posts', '/api/v1/users/' . $v('A') . '/posts', null],
        ['C', 'GET', '/api/v1/users/{id}/followers', '/api/v1/users/' . $v('A') . '/followers', null],
        ['C', 'GET', '/api/v1/users/{id}/following', '/api/v1/users/' . $v('A') . '/following', null],
        ['C', 'POST', '/api/v1/users/{id}/follow', '/api/v1/users/' . $v('A') . '/follow', null],
        // Posts: followers-only post invisible to B; A's public post not editable by B, invisible to C.
        ['B', 'GET', '/api/v1/posts/{id}', '/api/v1/posts/' . $v('P'), null],
        ['C', 'GET', '/api/v1/posts/{id}', '/api/v1/posts/' . $v('Ppub'), null],
        ['B', 'PATCH', '/api/v1/posts/{id}', '/api/v1/posts/' . $v('Ppub'), ['text' => 'hacked']],
        ['B', 'DELETE', '/api/v1/posts/{id}', '/api/v1/posts/' . $v('Ppub'), null],
        ['B', 'PUT', '/api/v1/posts/{id}/reaction', '/api/v1/posts/' . $v('P') . '/reaction', ['type' => 'like']],
        ['C', 'DELETE', '/api/v1/posts/{id}/reaction', '/api/v1/posts/' . $v('Ppub') . '/reaction', null],
        ['B', 'GET', '/api/v1/posts/{id}/comments', '/api/v1/posts/' . $v('P') . '/comments', null],
        ['B', 'GET', '/api/v1/posts/{id}/reactions', '/api/v1/posts/' . $v('P') . '/reactions', null],
        ['B', 'PUT', '/api/v1/posts/{id}/vote', '/api/v1/posts/' . $v('P') . '/vote', ['option_id' => 1]],
        ['C', 'GET', '/api/v1/comments/{id}/replies', '/api/v1/comments/' . $v('K') . '/replies', null],
        ['C', 'PUT', '/api/v1/comments/{id}/heart', '/api/v1/comments/' . $v('K') . '/heart', null],
        ['C', 'DELETE', '/api/v1/comments/{id}/heart', '/api/v1/comments/' . $v('K') . '/heart', null],
        ['C', 'POST', '/api/v1/posts/{id}/comments', '/api/v1/posts/' . $v('Ppub') . '/comments', ['body' => 'x']],
        ['B', 'PATCH', '/api/v1/comments/{id}', '/api/v1/comments/' . $v('K'), ['body' => 'hacked']],
        ['B', 'DELETE', '/api/v1/comments/{id}', '/api/v1/comments/' . $v('K'), null],
        ['B', 'POST', '/api/v1/posts/{id}/save', '/api/v1/posts/' . $v('P') . '/save', null],
        ['B', 'POST', '/api/v1/posts/{id}/album', '/api/v1/posts/' . $v('Ppub') . '/album', ['media_ids' => [(int) $v('MDB')]]],
        ['B', 'DELETE', '/api/v1/posts/{id}/album/{mediaId}', '/api/v1/posts/' . $v('Ppub') . '/album/' . $v('MD'), null],
        // Private club: B is not a member.
        ['B', 'PATCH', '/api/v1/clubs/{id}', '/api/v1/clubs/' . $v('CL'), ['description' => 'hacked']],
        // Deleting a club is its creator's alone: a stranger neither sees the preview nor deletes, even with the right name.
        ['B', 'GET', '/api/v1/clubs/{id}/deletion', '/api/v1/clubs/' . $v('CL') . '/deletion', null],
        ['B', 'DELETE', '/api/v1/clubs/{id}', '/api/v1/clubs/' . $v('CL'), ['confirm_name' => $o['CLname'] ?? '']],
        ['C', 'DELETE', '/api/v1/clubs/{id}', '/api/v1/clubs/' . $v('CL'), ['confirm_name' => $o['CLname'] ?? '']],
        ['B', 'GET', '/api/v1/clubs/{id}/posts', '/api/v1/clubs/' . $v('CL') . '/posts', null],
        ['B', 'GET', '/api/v1/clubs/{id}/members', '/api/v1/clubs/' . $v('CL') . '/members', null],
        ['B', 'POST', '/api/v1/clubs/{id}/members/{userId}/approve', '/api/v1/clubs/' . $v('CL') . '/members/' . $v('X') . '/approve', null],
        ['B', 'PATCH', '/api/v1/clubs/{id}/members/{userId}', '/api/v1/clubs/' . $v('CL') . '/members/' . $v('A'), ['role' => 'member']],
        ['B', 'DELETE', '/api/v1/clubs/{id}/members/{userId}', '/api/v1/clubs/' . $v('CL') . '/members/' . $v('A'), null],
        // Buddy ping: B is not a buddy.
        ['B', 'GET', '/api/v1/pings/{id}', '/api/v1/pings/' . $v('G'), null],
        ['B', 'DELETE', '/api/v1/pings/{id}', '/api/v1/pings/' . $v('G'), null],
        ['B', 'PUT', '/api/v1/pings/{id}/response', '/api/v1/pings/' . $v('G') . '/response', ['status' => 'in']],
        ['B', 'POST', '/api/v1/pings/{id}/seen', '/api/v1/pings/' . $v('G') . '/seen', ['user_ids' => [1]]],
        ['B', 'GET', '/api/v1/pings/{id}/messages', '/api/v1/pings/' . $v('G') . '/messages', null],
        ['B', 'POST', '/api/v1/pings/{id}/messages', '/api/v1/pings/' . $v('G') . '/messages', ['body' => 'x']],
        ['B', 'DELETE', '/api/v1/pings/{id}/messages/{messageId}', '/api/v1/pings/' . $v('G') . '/messages/' . $v('GM'), null],
        ['B', 'GET', '/api/v1/pings/{id}/meet', '/api/v1/pings/' . $v('G') . '/meet', null],
        ['B', 'POST', '/api/v1/pings/{id}/meet', '/api/v1/pings/' . $v('G') . '/meet', null],
        ['B', 'DELETE', '/api/v1/pings/{id}/meet', '/api/v1/pings/' . $v('G') . '/meet', null],
        // Private group walk.
        ['B', 'GET', '/api/v1/walk-events/{id}', '/api/v1/walk-events/' . $v('E'), null],
        ['B', 'PATCH', '/api/v1/walk-events/{id}', '/api/v1/walk-events/' . $v('E'), ['title' => 'hacked walk']],
        ['B', 'POST', '/api/v1/walk-events/{id}/repeat', '/api/v1/walk-events/' . $v('E') . '/repeat', null],
        ['B', 'POST', '/api/v1/walk-events/{id}/cancel', '/api/v1/walk-events/' . $v('E') . '/cancel', null],
        ['B', 'POST', '/api/v1/walk-events/{id}/join-requests', '/api/v1/walk-events/' . $v('E') . '/join-requests', ['safety_ack' => true]],
        ['B', 'GET', '/api/v1/walk-events/{id}/join-requests', '/api/v1/walk-events/' . $v('E') . '/join-requests', null],
        ['B', 'POST', '/api/v1/walk-events/{id}/join-requests/{userId}', '/api/v1/walk-events/' . $v('E') . '/join-requests/' . $v('B'), ['decision' => 'approve']],
        ['B', 'DELETE', '/api/v1/walk-events/{id}/participation', '/api/v1/walk-events/' . $v('E') . '/participation', null],
        ['B', 'GET', '/api/v1/walk-events/{id}/participants', '/api/v1/walk-events/' . $v('E') . '/participants', null],
        ['B', 'DELETE', '/api/v1/walk-events/{id}/participants/{userId}', '/api/v1/walk-events/' . $v('E') . '/participants/' . $v('A'), null],
        ['B', 'POST', '/api/v1/walk-events/{id}/invites', '/api/v1/walk-events/' . $v('E') . '/invites', ['user_ids' => [(int) $v('B')]]],
        ['B', 'POST', '/api/v1/walk-events/{id}/thanks', '/api/v1/walk-events/' . $v('E') . '/thanks', null],
        ['B', 'POST', '/api/v1/walk-events/{id}/recap', '/api/v1/walk-events/' . $v('E') . '/recap', ['visibility' => 'public']],
        ['B', 'PUT', '/api/v1/walk-events/{id}/recap/name', '/api/v1/walk-events/' . $v('E') . '/recap/name', ['show' => true]],
        ['B', 'PUT', '/api/v1/walk-events/{id}/again', '/api/v1/walk-events/' . $v('E') . '/again', null],
        ['B', 'DELETE', '/api/v1/walk-events/{id}/again', '/api/v1/walk-events/' . $v('E') . '/again', null],
        ['B', 'GET', '/api/v1/walk-events/{id}/messages', '/api/v1/walk-events/' . $v('E') . '/messages', null],
        ['B', 'POST', '/api/v1/walk-events/{id}/messages', '/api/v1/walk-events/' . $v('E') . '/messages', ['body' => 'x']],
        ['B', 'DELETE', '/api/v1/walk-events/{id}/messages/{messageId}', '/api/v1/walk-events/' . $v('E') . '/messages/' . $v('M'), null],
        ['B', 'GET', '/api/v1/walk-events/{id}/album', '/api/v1/walk-events/' . $v('E') . '/album', null],
        ['B', 'POST', '/api/v1/walk-events/{id}/album', '/api/v1/walk-events/' . $v('E') . '/album', ['media_ids' => [(int) $v('MDB')]]],
        ['B', 'PATCH', '/api/v1/walk-events/{id}/album/{photoId}', '/api/v1/walk-events/' . $v('E') . '/album/1', ['in_recap' => true]],
        ['B', 'DELETE', '/api/v1/walk-events/{id}/album/{photoId}', '/api/v1/walk-events/' . $v('E') . '/album/1', null],
        // A's recorded walk, route, zone, moments, companions.
        ['B', 'GET', '/api/v1/walk-sessions/{id}', '/api/v1/walk-sessions/' . $v('S'), null],
        ['B', 'DELETE', '/api/v1/walk-sessions/{id}', '/api/v1/walk-sessions/' . $v('S'), null],
        ['B', 'PATCH', '/api/v1/walk-sessions/{id}', '/api/v1/walk-sessions/' . $v('S'), ['live_cheers_enabled' => true]],
        ['B', 'POST', '/api/v1/walk-sessions/{id}/points:batch', '/api/v1/walk-sessions/' . $v('S') . '/points:batch', ['points' => []]],
        ['B', 'POST', '/api/v1/walk-sessions/{id}/pause', '/api/v1/walk-sessions/' . $v('S') . '/pause', null],
        ['B', 'POST', '/api/v1/walk-sessions/{id}/resume', '/api/v1/walk-sessions/' . $v('S') . '/resume', null],
        ['B', 'POST', '/api/v1/walk-sessions/{id}/finish', '/api/v1/walk-sessions/' . $v('S') . '/finish', ['point_count' => 0]],
        ['B', 'POST', '/api/v1/walk-sessions/{id}/cancel', '/api/v1/walk-sessions/' . $v('S') . '/cancel', null],
        ['B', 'POST', '/api/v1/walk-sessions/{id}/cheers', '/api/v1/walk-sessions/' . $v('S') . '/cheers', ['type' => 'bravo']],
        ['B', 'GET', '/api/v1/walk-sessions/{id}/companions', '/api/v1/walk-sessions/' . $v('S') . '/companions', null],
        ['B', 'POST', '/api/v1/walk-sessions/{id}/companions', '/api/v1/walk-sessions/' . $v('S') . '/companions', ['user_ids' => [(int) $v('B')]]],
        ['B', 'GET', '/api/v1/walk-sessions/{id}/companions/suggestions', '/api/v1/walk-sessions/' . $v('S') . '/companions/suggestions', null],
        ['B', 'PUT', '/api/v1/walk-sessions/{id}/companions/me', '/api/v1/walk-sessions/' . $v('S') . '/companions/me', ['decision' => 'accept']],
        ['B', 'DELETE', '/api/v1/walk-sessions/{id}/companions/{userId}', '/api/v1/walk-sessions/' . $v('S') . '/companions/' . $v('X'), null],
        ['B', 'GET', '/api/v1/walk-sessions/{id}/together', '/api/v1/walk-sessions/' . $v('S') . '/together', null],
        ['B', 'GET', '/api/v1/walk-sessions/{id}/moments', '/api/v1/walk-sessions/' . $v('S') . '/moments', null],
        ['B', 'POST', '/api/v1/walk-sessions/{id}/moments', '/api/v1/walk-sessions/' . $v('S') . '/moments', ['caption' => 'x', 'lat' => 35.3431, 'lng' => 25.14]],
        ['B', 'DELETE', '/api/v1/walk-sessions/{id}/moments/{momentId}', '/api/v1/walk-sessions/' . $v('S') . '/moments/' . $v('MO'), null],
        ['B', 'GET', '/api/v1/routes/{id}', '/api/v1/routes/' . $v('R'), null],
        ['B', 'PATCH', '/api/v1/routes/{id}', '/api/v1/routes/' . $v('R'), ['title' => 'hacked']],
        ['B', 'POST', '/api/v1/routes/{id}/publish', '/api/v1/routes/' . $v('R') . '/publish', ['visibility' => 'public']],
        ['B', 'POST', '/api/v1/routes/{id}/unpublish', '/api/v1/routes/' . $v('R') . '/unpublish', null],
        ['B', 'DELETE', '/api/v1/safety/privacy-zones/{id}', '/api/v1/safety/privacy-zones/' . $v('Z'), null],
        ['B', 'GET', '/api/v1/media/{id}', '/api/v1/media/' . $v('MD'), null],
        ['B', 'GET', '/api/v1/routes/curated/{id}', '/api/v1/routes/curated/' . $v('CR'), null],
        // Direct messages: the conversation is between A and X; B is outside it.
        ['B', 'GET', '/api/v1/conversations/{id}', '/api/v1/conversations/' . $v('DM'), null],
        ['B', 'PATCH', '/api/v1/conversations/{id}', '/api/v1/conversations/' . $v('DM'), ['muted' => true]],
        ['B', 'DELETE', '/api/v1/conversations/{id}', '/api/v1/conversations/' . $v('DM'), null],
        ['B', 'GET', '/api/v1/conversations/{id}/messages', '/api/v1/conversations/' . $v('DM') . '/messages', null],
        ['B', 'POST', '/api/v1/conversations/{id}/messages', '/api/v1/conversations/' . $v('DM') . '/messages', ['body' => 'x']],
        ['B', 'DELETE', '/api/v1/conversations/{id}/messages/{messageId}', '/api/v1/conversations/' . $v('DM') . '/messages/' . $v('DMM'), null],
        ['C', 'GET', '/api/v1/conversations/{id}/messages', '/api/v1/conversations/' . $v('DM') . '/messages', null],
        // Live location: A's walk in progress is shared with buddy X only.
        ['B', 'GET', '/api/v1/walk-sessions/{id}/live-location', '/api/v1/walk-sessions/' . $v('LS') . '/live-location', null],
        ['B', 'PUT', '/api/v1/walk-sessions/{id}/live-location', '/api/v1/walk-sessions/' . $v('LS') . '/live-location', ['viewer_ids' => []]],
        ['B', 'GET', '/api/v1/live-locations/{id}', '/api/v1/live-locations/' . $v('LS'), null],
        ['C', 'GET', '/api/v1/live-locations/{id}', '/api/v1/live-locations/' . $v('LS'), null],
        // A buddies challenge of A's (X invited): invisible to B and to the blocked C.
        ['B', 'GET', '/api/v1/challenges/{id}', '/api/v1/challenges/' . $v('CH'), null],
        ['C', 'GET', '/api/v1/challenges/{id}', '/api/v1/challenges/' . $v('CH'), null],
        ['B', 'PATCH', '/api/v1/challenges/{id}', '/api/v1/challenges/' . $v('CH'), ['title' => 'hacked']],
        ['B', 'POST', '/api/v1/challenges/{id}/cancel', '/api/v1/challenges/' . $v('CH') . '/cancel', null],
        ['B', 'POST', '/api/v1/challenges/{id}/join', '/api/v1/challenges/' . $v('CH') . '/join', null],
        ['B', 'PATCH', '/api/v1/challenges/{id}/participation', '/api/v1/challenges/' . $v('CH') . '/participation', ['show_on_leaderboard' => false]],
        ['B', 'POST', '/api/v1/challenges/{id}/invites', '/api/v1/challenges/' . $v('CH') . '/invites', ['user_ids' => [(int) $v('B')]]],
        // A squad of A's (X in it): B and the blocked C see nothing, change nothing.
        ['B', 'GET', '/api/v1/squads/{id}', '/api/v1/squads/' . $v('SQ'), null],
        ['C', 'GET', '/api/v1/squads/{id}', '/api/v1/squads/' . $v('SQ'), null],
        ['B', 'PATCH', '/api/v1/squads/{id}', '/api/v1/squads/' . $v('SQ'), ['name' => 'hacked']],
        ['B', 'POST', '/api/v1/squads/{id}/join', '/api/v1/squads/' . $v('SQ') . '/join', null],
        ['C', 'POST', '/api/v1/squads/{id}/join', '/api/v1/squads/' . $v('SQ') . '/join', null],
        ['B', 'POST', '/api/v1/squads/{id}/invites', '/api/v1/squads/' . $v('SQ') . '/invites', ['user_ids' => [(int) $v('B')]]],
        ['B', 'DELETE', '/api/v1/squads/{id}/members/{userId}', '/api/v1/squads/' . $v('SQ') . '/members/' . $v('X'), null],
        ['B', 'POST', '/api/v1/squads/{id}/nudge', '/api/v1/squads/' . $v('SQ') . '/nudge', ['user_id' => (int) $v('X')]],
        ['C', 'POST', '/api/v1/squads/{id}/nudge', '/api/v1/squads/' . $v('SQ') . '/nudge', ['user_id' => (int) $v('A')]],
        // Phase 9: A's unlocked achievement cannot be shared by anyone else (each person's own list only).
        ['B', 'POST', '/api/v1/achievements/{code}/post', '/api/v1/achievements/first_walk/post', ['visibility' => 'public', 'text' => 'hacked']],
        ['C', 'POST', '/api/v1/achievements/{code}/post', '/api/v1/achievements/first_walk/post', ['visibility' => 'public']],
        // Stage C: A's private drawn route (PR) is A's alone; the shared one (PRS) is hidden from blocked C.
        ['B', 'GET', '/api/v1/planned-routes/{id}', '/api/v1/planned-routes/' . $v('PR'), null],
        ['B', 'PATCH', '/api/v1/planned-routes/{id}', '/api/v1/planned-routes/' . $v('PRS'), ['title' => 'hacked', 'shared' => false]],
        ['B', 'DELETE', '/api/v1/planned-routes/{id}', '/api/v1/planned-routes/' . $v('PRS'), null],
        ['B', 'POST', '/api/v1/planned-routes/{id}/challenge', '/api/v1/planned-routes/' . $v('PR') . '/challenge', ['user_ids' => [(int) $v('B')]]],
        ['C', 'GET', '/api/v1/planned-routes/{id}', '/api/v1/planned-routes/' . $v('PRS'), null],
        ['C', 'POST', '/api/v1/planned-routes/{id}/challenge', '/api/v1/planned-routes/' . $v('PRS') . '/challenge', ['user_ids' => [(int) $v('C')]]],
        ['B', 'PUT', '/api/v1/walk-sessions/{id}/planned-route', '/api/v1/walk-sessions/' . $v('LS') . '/planned-route', ['route_id' => (int) $v('PRS')]],
        // Walking tours: a draft is the guide's own; only the guide edits; the blocked user sees nothing.
        ['B', 'GET', '/api/v1/tours/{id}', '/api/v1/tours/' . $v('T'), null],
        ['B', 'POST', '/api/v1/tours/{id}/stops/{stop}/unlock', '/api/v1/tours/' . $v('T') . '/stops/' . $v('TDS') . '/unlock', ['lat' => 35.3405, 'lng' => 25.13075, 'session_id' => (int) $v('LS')]],
        ['B', 'PATCH', '/api/v1/tours/{id}', '/api/v1/tours/' . $v('TP'), ['title' => 'hacked', 'published' => false]],
        ['B', 'DELETE', '/api/v1/tours/{id}', '/api/v1/tours/' . $v('TP'), null],
        ['B', 'POST', '/api/v1/tours/{id}/stops', '/api/v1/tours/' . $v('TP') . '/stops', ['lat' => 35.341, 'lng' => 25.1315, 'title' => 'x', 'story' => 'x']],
        ['B', 'PUT', '/api/v1/tours/{id}/stops/order', '/api/v1/tours/' . $v('TP') . '/stops/order', ['ids' => []]],
        ['B', 'PATCH', '/api/v1/tours/{id}/stops/{stop}', '/api/v1/tours/' . $v('TP') . '/stops/' . $v('TS'), ['title' => 'hacked']],
        ['B', 'DELETE', '/api/v1/tours/{id}/stops/{stop}', '/api/v1/tours/' . $v('TP') . '/stops/' . $v('TS'), null],
        ['C', 'GET', '/api/v1/tours/{id}', '/api/v1/tours/' . $v('TP'), null],
        ['C', 'POST', '/api/v1/tours/{id}/stops/{stop}/unlock', '/api/v1/tours/' . $v('TP') . '/stops/' . $v('TS') . '/unlock', ['lat' => 35.3405, 'lng' => 25.13075]],
        ['C', 'POST', '/api/v1/tours/{id}/stops/{stop}/answer', '/api/v1/tours/' . $v('TP') . '/stops/' . $v('TS') . '/answer', ['choice' => 0]],
        ['C', 'PUT', '/api/v1/tours/{id}/rating', '/api/v1/tours/' . $v('TP') . '/rating', ['stars' => 1]],
        // Share images exist only while there is a public page.
        ['anon', 'GET', '/og/{type}/{id}.png', '/og/user/' . $v('PRIV') . '.png', null],
        ['anon', 'GET', '/og/{type}/{id}.png', '/og/walk/' . $v('E') . '.png', null],
        ['anon', 'GET', '/og/{type}/{id}.png', '/og/route/' . $v('R') . '.png', null],
    ];
    return $rows;
}

/** A's rows that no call by B or C may change. */
function audit_fingerprint(array $o): string
{
    $q = static fn (string $sql, array $p = []): array => Database::fetchAll($sql, $p);
    return md5(json_encode([
        $q('SELECT * FROM posts WHERE user_id = :a ORDER BY id', ['a' => $o['A']]),
        $q('SELECT * FROM comments WHERE post_id IN (:p, :q) ORDER BY id', ['p' => $o['P'], 'q' => $o['Ppub']]),
        $q('SELECT post_id, user_id FROM post_reactions WHERE post_id IN (:p, :q) ORDER BY post_id, user_id', ['p' => $o['P'], 'q' => $o['Ppub']]),
        $q('SELECT * FROM post_media WHERE post_id IN (:p, :q) ORDER BY post_id, media_id', ['p' => $o['P'], 'q' => $o['Ppub']]),
        $q('SELECT id, name, description, visibility, status, member_count FROM walking_clubs WHERE id = :c', ['c' => $o['CL']]),
        $q('SELECT club_id, user_id, role, status FROM walking_club_members WHERE club_id = :c ORDER BY user_id', ['c' => $o['CL']]),
        $q('SELECT * FROM walk_pings WHERE id = :g', ['g' => $o['G']]),
        $q('SELECT ping_id, user_id, status, seen_at FROM walk_ping_responses WHERE ping_id = :g ORDER BY user_id', ['g' => $o['G']]),
        $q('SELECT id, body, deleted_at FROM walk_ping_messages WHERE ping_id = :g ORDER BY id', ['g' => $o['G']]),
        $q('SELECT id, title, status, visibility, participant_count, cancelled_at FROM walk_events WHERE id = :e', ['e' => $o['E']]),
        $q('SELECT event_id, user_id, status, role FROM walk_event_participants WHERE event_id = :e ORDER BY user_id', ['e' => $o['E']]),
        $q('SELECT id, deleted_at FROM walk_event_messages WHERE event_id = :e ORDER BY id', ['e' => $o['E']]),
        $q('SELECT id, status, validation_status, live_cheers_enabled, cheer_count FROM walking_sessions WHERE id = :s', ['s' => $o['S']]),
        $q('SELECT id, title, description, visibility FROM walking_routes WHERE id IN (:r, :cr) ORDER BY id', ['r' => $o['R'], 'cr' => $o['CR']]),
        $q('SELECT id, is_active FROM user_privacy_zones WHERE user_id = :a ORDER BY id', ['a' => $o['A']]),
        $q('SELECT id FROM walk_moments WHERE session_id = :s ORDER BY id', ['s' => $o['S']]),
        $q('SELECT session_id, companion_user_id, status FROM walk_session_companions WHERE session_id = :s ORDER BY companion_user_id', ['s' => $o['S']]),
        $q('SELECT COUNT(*) AS n FROM walk_cheers WHERE session_id = :s', ['s' => $o['S']]),
        $q('SELECT id, status, deleted_at FROM media_files WHERE id = :m', ['m' => $o['MD']]),
        $q('SELECT id, title, status, moderation_status FROM tours WHERE id IN (:t, :tp) ORDER BY id', ['t' => $o['T'], 'tp' => $o['TP']]),
        $q('SELECT s.id, s.position, s.title FROM tour_stops s WHERE s.tour_id IN (:t2, :tp2) ORDER BY s.id', ['t2' => $o['T'], 'tp2' => $o['TP']]),
        $q('SELECT stop_id, user_id FROM tour_stop_unlocks k JOIN tour_stops s ON s.id = k.stop_id WHERE s.tour_id IN (:t3, :tp3)', ['t3' => $o['T'], 'tp3' => $o['TP']]),
        $q('SELECT tour_id, user_id, rating FROM tour_progress WHERE tour_id IN (:t4, :tp4)', ['t4' => $o['T'], 'tp4' => $o['TP']]),
        $q('SELECT route_id, status FROM curated_routes WHERE route_id = :cr', ['cr' => $o['CR']]),
        $q('SELECT conversation_id, user_id, last_read_message_id, cleared_through_id, muted FROM dm_members WHERE conversation_id = :c ORDER BY user_id', ['c' => $o['DM']]),
        $q('SELECT id, body, media_id, deleted_at FROM dm_messages WHERE conversation_id = :c ORDER BY id', ['c' => $o['DM']]),
        $q('SELECT id, status FROM walking_sessions WHERE id = :s', ['s' => $o['LS']]),
        $q('SELECT viewer_user_id, ended_at FROM live_location_shares WHERE session_id = :s ORDER BY viewer_user_id', ['s' => $o['LS']]),
        $q('SELECT id, title, description, status, participant_count FROM challenges WHERE id = :c', ['c' => $o['CH']]),
        $q('SELECT user_id, status, show_on_leaderboard FROM challenge_participants WHERE challenge_id = :c ORDER BY user_id', ['c' => $o['CH']]),
        $q('SELECT follower_user_id, followed_user_id, status FROM user_follows WHERE followed_user_id = :a OR follower_user_id = :b ORDER BY 1, 2', ['a' => $o['A'], 'b' => $o['A']]),
        // Phase 9: A's points, achievements and the setting that shows them.
        $q('SELECT id, reason_code, points_delta, idempotency_key FROM points_ledger WHERE user_id = :a ORDER BY id', ['a' => $o['A']]),
        $q('SELECT code, unlocked_at, post_id FROM user_achievements WHERE user_id = :a ORDER BY code', ['a' => $o['A']]),
        $q('SELECT show_achievements, default_post_visibility FROM user_privacy_settings WHERE user_id = :a', ['a' => $o['A']]),
        // Stage C: A's drawn routes and the route A's open walk follows.
        $q('SELECT id, title, polyline, shared_at, updated_at FROM planned_routes WHERE user_id = :a ORDER BY id', ['a' => $o['A']]),
        $q('SELECT id, planned_route_id FROM walking_sessions WHERE id = :s', ['s' => $o['LS']]),
        // Squads and bingo: A's squad, its members and nudges; A's card and the setting that shows it.
        $q('SELECT id, owner_user_id, name, emoji, weekly_goal_meters, status FROM squads WHERE id = :q', ['q' => $o['SQ']]),
        $q('SELECT user_id, status, joined_at FROM squad_members WHERE squad_id = :q ORDER BY user_id', ['q' => $o['SQ']]),
        $q('SELECT from_user_id, to_user_id, local_day FROM squad_nudges WHERE squad_id = :q ORDER BY 1, 2', ['q' => $o['SQ']]),
        $q('SELECT week_start, done_mask, lines_mask, seen_lines_mask FROM bingo_cards WHERE user_id = :a ORDER BY week_start', ['a' => $o['A']]),
        $q('SELECT bingo_buddies FROM user_privacy_settings WHERE user_id = :a', ['a' => $o['A']]),
    ], JSON_UNESCAPED_UNICODE));
}

$password = 'Audit-' . bin2hex(random_bytes(4));
$o = [];
foreach (['A' => 'acca', 'B' => 'accb', 'C' => 'accc', 'X' => 'accx'] as $k => $tag) {
    $o[$k] = make_user($tag, 'public', $password);
}
$o['PRIV'] = make_user('accpriv', 'private', $password);
$tok = [];
foreach (['A', 'B', 'C'] as $k) {
    $r = http('POST', "$base/api/v1/auth/login", ['email' => user_email($o[$k]), 'password' => $password]);
    check_same(200, $r['status'], "login $k");
    $tok[$k] = $r['json']['data']['tokens']['access_token'];
}

T::test('cross-user matrix: strangers and blocked users get 403/404 and change nothing', function () use ($base, $tok, $password, &$o) {
    // A owns one of everything; X follows A (so A has a follower B could try to remove or approve).
    GraphService::follow($o['X'], $o['A']);
    GraphService::follow($o['A'], $o['X']);
    GraphService::block($o['A'], $o['C']);
    $o['Aname'] = (string) Database::fetchValue('SELECT username FROM user_profiles WHERE user_id = :u', ['u' => $o['A']]);
    $o['S'] = audit_walk($o['A']);
    $o['R'] = (int) Database::fetchValue('SELECT id FROM walking_routes WHERE session_id = :s', ['s' => $o['S']]);
    $o['MO'] = MomentService::create($o['A'], $o['S'], ['caption' => 'Στιγμή', 'vibe_tag' => 'sunset', 'lat' => 35.3431, 'lng' => 25.1430])['id'];
    $o['Z'] = PrivacyZoneService::create($o['A'], ['zone_type' => 'home', 'center' => ['lat' => 35.35, 'lng' => 25.15], 'radius_meters' => 150])['id'];
    $o['P'] = PostService::create($o['A'], ['text' => 'Μόνο για ακόλουθους', 'visibility' => 'followers'])['id'];
    $o['Ppub'] = PostService::create($o['A'], ['text' => 'Δημόσια ανάρτηση', 'visibility' => 'public'])['id'];
    $o['K'] = PostService::comment($o['A'], $o['Ppub'], ['body' => 'Σχόλιο του Α'])['id'];
    $o['CL'] = ClubService::create($o['A'], ['name' => 'E2E Ιδιωτικό ' . bin2hex(random_bytes(2)), 'city_id' => 1, 'visibility' => 'private'])['id'];
    $o['CLname'] = (string) ClubService::find($o['CL'])['name'];
    ClubService::join($o['X'], $o['CL']); // pending request B could try to approve
    $o['G'] = PingService::create($o['A'], ['message' => 'Βόλτα στο λιμάνι;', 'area_label' => 'Λιμάνι'])['id'];
    $o['GM'] = PingService::postMessage($o['A'], $o['G'], ['body' => 'Στις έξι στο λιμάνι'])['id'];
    $o['E'] = EventService::create($o['A'], [
        'title' => 'E2E Ιδιωτική βόλτα', 'city_id' => 1, 'visibility' => 'private', 'meeting_point_label' => 'Πλατεία Λιονταριών',
        'meeting_lat' => 35.3392, 'meeting_lng' => 25.1332, 'starts_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400),
        'expected_duration_minutes' => 60, 'public_place_confirmed' => true,
    ])['id'];
    $o['M'] = EventChatService::post($o['A'], $o['E'], ['body' => 'Καλώς ήρθατε'])['id'];
    foreach (['A' => 'MD', 'B' => 'MDB'] as $owner => $key) {
        $tmp = tempnam(sys_get_temp_dir(), 'acc');
        file_put_contents($tmp, jpeg_with_exif(80, 60));
        $o[$key] = MediaService::store($o[$owner], $tmp, 'post')['id'];
        @unlink($tmp);
        MediaService::process($o[$key]);
    }
    // Phase 8: a conversation A–X, a walk in progress shared with X, a buddies challenge with X invited.
    $o['DM'] = DirectMessageService::open($o['A'], ['user_id' => $o['X']])['id'];
    $o['DMM'] = DirectMessageService::post($o['A'], $o['DM'], ['body' => 'Γεια σου'])['id'];
    DirectMessageService::post($o['X'], $o['DM'], ['body' => 'Γεια']);
    [$live] = WalkSessionService::start($o['A'], ['client_session_id' => 'e2e-acc-live-' . bin2hex(random_bytes(4)), 'started_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 60)]);
    $o['LS'] = $live['id'];
    WalkSessionService::addPoints($o['A'], $o['LS'], ['points' => [[
        'client_point_id' => 'l0', 'lat' => 35.3391, 'lng' => 25.1442, 'recorded_at' => gmdate('Y-m-d\TH:i:s', time() - 20) . '.000Z', 'accuracy' => 5, 'sequence_number' => 0,
    ]]]);
    LiveLocationService::share($o['A'], $o['LS'], ['viewer_ids' => [$o['X']]]);
    $o['CH'] = ChallengeService::create($o['A'], [
        'kind' => 'buddies', 'title' => 'E2E 20 km', 'metric' => 'distance', 'goal_value' => 20000,
        'starts_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600), 'ends_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 7 * 86400), 'invite_ids' => [$o['X']],
    ])['id'];
    $o['SQ'] = \Cityrova\Modules\Squad\SquadService::create($o['A'], ['name' => 'E2E παρέα', 'invite_ids' => [$o['X']]])['id'];
    \Cityrova\Modules\Squad\SquadService::join($o['X'], $o['SQ']);
    $plan = ['waypoints' => [[35.34, 25.13], [35.342, 25.133]], 'polyline' => \Cityrova\Modules\Walk\Geo::encode([[35.34, 25.13], [35.342, 25.133]])];
    $o['PR'] = PlannedRouteService::create($o['A'], ['title' => 'E2E ιδιωτική διαδρομή'] + $plan)['id'];
    $o['PRS'] = PlannedRouteService::create($o['A'], ['title' => 'E2E κοινή διαδρομή', 'shared' => true] + $plan)['id'];
    \Cityrova\Modules\Walk\TourService::setGuide($o['A'], true);
    $tourStops = static function (int $tourId) use ($o): int {
        $first = 0;
        foreach ([[35.3405, 25.13075], [35.341, 25.1315], [35.3415, 25.13225]] as $i => [$lat, $lng]) {
            $t = \Cityrova\Modules\Walk\TourService::addStop($o['A'], $tourId, ['lat' => $lat, 'lng' => $lng, 'title' => 'E2E στάση', 'story' => 'E2E',
                'quiz' => ['question' => 'E2E;', 'options' => ['a', 'b'], 'answer' => 0]]);
            $first = $first ?: $t['stops'][0]['id'];
        }
        return $first;
    };
    $o['T'] = \Cityrova\Modules\Walk\TourService::create($o['A'], ['route_id' => $o['PR'], 'title' => 'E2E πρόχειρη ξενάγηση'])['id'];
    $o['TDS'] = $tourStops($o['T']);
    $o['TP'] = \Cityrova\Modules\Walk\TourService::create($o['A'], ['route_id' => $o['PRS'], 'title' => 'E2E ξενάγηση'])['id'];
    $o['TS'] = $tourStops($o['TP']);
    \Cityrova\Modules\Walk\TourService::update($o['A'], $o['TP'], ['published' => true]);
    $gpx = '<gpx><trk><trkseg><trkpt lat="35.3400" lon="25.1300"/><trkpt lat="35.3420" lon="25.1330"/><trkpt lat="35.3440" lon="25.1360"/></trkseg></trk></gpx>';
    $o['CR'] = CuratedRouteService::createTeam($o['A'], ['title' => 'E2E draft', 'city_id' => 1, 'difficulty' => 'easy', 'status' => 'draft'], $gpx);

    $before = audit_fingerprint($o);
    $failures = [];
    foreach (audit_matrix($o) as [$actor, $method, $template, $path, $body]) {
        $headers = $actor === 'anon' ? [] : ['Authorization' => 'Bearer ' . $tok[$actor]];
        $r = http($method, $base . $path, $body, $headers);
        if (!in_array($r['status'], [403, 404], true)) {
            $failures[] = "$actor $method $path → {$r['status']} " . substr($r['body'], 0, 160);
        }
    }
    check_same([], $failures, 'every cross-user call refused');
    check_same($before, audit_fingerprint($o), "A's rows unchanged");

    // The same calls as A (the owner) are not refused across the board: the matrix tests access, not broken routes.
    $own = http('GET', "$base/api/v1/walk-sessions/{$o['S']}", null, ['Authorization' => 'Bearer ' . $tok['A']]);
    check_same(200, $own['status']);
    check_same(200, http('GET', "$base/api/v1/walk-events/{$o['E']}", null, ['Authorization' => 'Bearer ' . $tok['A']])['status']);
    check_same(200, http('GET', "$base/api/v1/posts/{$o['Ppub']}", null, ['Authorization' => 'Bearer ' . $tok['B']])['status'], 'a public post is visible to a stranger');
    check_same(200, http('GET', "$base/api/v1/conversations/{$o['DM']}/messages", null, ['Authorization' => 'Bearer ' . $tok['A']])['status']);
    check_same(200, http('GET', "$base/api/v1/walk-sessions/{$o['LS']}/live-location", null, ['Authorization' => 'Bearer ' . $tok['A']])['status']);
    check_same(200, http('GET', "$base/api/v1/challenges/{$o['CH']}", null, ['Authorization' => 'Bearer ' . $tok['A']])['status']);
    // Phase 9: points and achievements are each person's own. A earned some with the walk above;
    // B's /points shows B's (none), and A's achievements are not on A's profile until A shows them.
    check(Database::fetchValue('SELECT COUNT(*) FROM user_achievements WHERE user_id = :a', ['a' => $o['A']]) > 0, 'A has an achievement to protect');
    $pa = http('GET', "$base/api/v1/points", null, ['Authorization' => 'Bearer ' . $tok['A']])['json']['data'];
    $pb = http('GET', "$base/api/v1/points", null, ['Authorization' => 'Bearer ' . $tok['B']])['json']['data'];
    check($pa['total'] > 0 && $pb['total'] === 0 && $pb['items'] === [], "B's points are B's own");
    check_same(null, http('GET', "$base/api/v1/users/{$o['A']}", null, ['Authorization' => 'Bearer ' . $tok['B']])['json']['data']['achievements'], 'hidden by default');
    check(!str_contains(http('GET', "$base/api/v1/users/{$o['A']}", null, ['Authorization' => 'Bearer ' . $tok['B']])['body'], '"points'), 'no points on a profile');
    // Suggestions never offer a blocked person. B and C both follow X, who follows A: B is offered A, C is not.
    GraphService::follow($o['B'], $o['X']);
    GraphService::follow($o['C'], $o['X']);
    Database::execute("UPDATE user_follows SET status = 'accepted', accepted_at = UTC_TIMESTAMP() WHERE followed_user_id = :x AND follower_user_id IN (:b, :c)", ['x' => $o['X'], 'b' => $o['B'], 'c' => $o['C']]);
    $sugB = http('GET', "$base/api/v1/users/suggested", null, ['Authorization' => 'Bearer ' . $tok['B']]);
    $sugC = http('GET', "$base/api/v1/users/suggested", null, ['Authorization' => 'Bearer ' . $tok['C']]);
    check_same(200, $sugC['status']);
    check(in_array($o['A'], array_column($sugB['json']['data'], 'id'), true), 'control: B is offered A through X');
    check(!in_array($o['A'], array_column($sugC['json']['data'], 'id'), true), 'A is never suggested to the person A blocked');
    Database::execute('DELETE FROM user_follows WHERE followed_user_id = :x AND follower_user_id IN (:b, :c)', ['x' => $o['X'], 'b' => $o['B'], 'c' => $o['C']]);
    // The allowlisted DELETEs answer for anyone but touch only the caller's own rows (fingerprint below).
    $mark = audit_fingerprint($o);
    http('DELETE', "$base/api/v1/live-locations/{$o['LS']}", null, ['Authorization' => 'Bearer ' . $tok['B']]);
    http('DELETE', "$base/api/v1/shared-locations/{$o['A']}", null, ['Authorization' => 'Bearer ' . $tok['B']]);
    http('DELETE', "$base/api/v1/challenges/{$o['CH']}/participation", null, ['Authorization' => 'Bearer ' . $tok['B']]);
    check_same($mark, audit_fingerprint($o), 'own-row DELETEs by a stranger change nothing of A\'s');
});

T::test('unauthenticated: every protected API route answers 401', function () use ($base, $routes, $norm) {
    $wrong = [];
    $swept = 0;
    foreach ($routes as $r) {
        if (!in_array('Cityrova\Core\Middleware\ApiAuth', $r['middleware'], true)) {
            continue;
        }
        // More routes than the per-IP API limit allows in a minute: start each 150 afresh.
        if ($swept++ % 150 === 0) {
            Database::execute('DELETE FROM rate_limits');
        }
        // A value each parameter's pattern accepts, so the route matches and only auth decides.
        // A sample value the placeholder's own pattern accepts (an invite code is exactly 10 characters).
        $path = preg_replace_callback('/\{(\w+)(?::((?:[^{}]|\{[^{}]*\})+))?\}/', static function (array $m): string {
            foreach (['1', 'abc1', 'abc1abc1ab', '2026-W01'] as $sample) {
                if (!isset($m[2]) || preg_match('~^(?:' . $m[2] . ')$~', $sample)) {
                    return $sample;
                }
            }
            return 'abc1';
        }, $r['path']);
        $status = http($r['method'], $base . $path, in_array($r['method'], ['POST', 'PUT', 'PATCH'], true) ? [] : null)['status'];
        if ($status !== 401) {
            $wrong[] = $r['method'] . ' ' . $norm($r['path']) . " → $status";
        }
    }
    check_same([], $wrong);
    $forged = http('GET', "$base/api/v1/profile/me", null, ['Authorization' => 'Bearer eyJhbGciOiJub25lIn0.eyJzdWIiOjF9.']);
    check_same(401, $forged['status'], 'alg=none token refused');
});

T::test('admin RBAC: a moderator gets exactly the pages the role allows', function () use ($base, $routes, $password, $norm) {
    $mod = make_user('accmod', 'private', $password);
    RoleService::grant($mod, 'moderator', null);
    $jar = tempnam(sys_get_temp_dir(), 'acm');
    $form = http('GET', "$base/admin/login", null, [], null, $jar);
    preg_match('/name="_csrf" value="([^"]+)"/', $form['body'], $m);
    check_same(303, http('POST', "$base/admin/login", null, [], ['email' => user_email($mod), 'password' => $password, '_csrf' => $m[1]], $jar)['status'], 'moderator login');
    $wrong = [];
    $checked = 0;
    foreach ($routes as $r) {
        if ($r['method'] !== 'GET' || !$r['permissions'] || str_contains($r['path'], '{')) {
            continue;
        }
        $allowed = array_reduce($r['permissions'], static fn (bool $ok, string $p): bool => $ok && RoleService::can(['moderator'], $p), true);
        $expected = $allowed ? 200 : 403;
        $status = http('GET', $base . $r['path'], null, ['Accept' => 'text/html'], null, $jar)['status'];
        $checked++;
        if ($status !== $expected) {
            $wrong[] = "GET {$r['path']} (" . implode('+', $r['permissions']) . ") → $status, expected $expected";
        }
    }
    check($checked >= 5, "admin pages checked: $checked");
    check_same([], $wrong);
    @unlink($jar);
});

Database::execute('DELETE FROM walking_routes WHERE id = :id', ['id' => $o['CR'] ?? 0]);
Database::execute("DELETE FROM jobs WHERE id > :id AND job IN ('walk.process', 'walk.remask', 'heatmap.city', 'media.process', 'og.render', 'push.send', 'mail.send', 'dm.push')", ['id' => $jobsBefore]);
cleanup_test_users();
Database::execute('DELETE FROM rate_limits');
