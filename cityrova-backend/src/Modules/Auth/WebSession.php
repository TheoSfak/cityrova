<?php

declare(strict_types=1);

namespace Cityrova\Modules\Auth;

use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;

/**
 * How the web app (/app) keeps its session. The phone app stores the refresh token itself; in a browser the server
 * keeps it in a cookie that no script can read, sent only to /api/v1/auth, and the page holds just the short-lived
 * access token, in memory. The web app asks for this with "X-Auth-Transport: cookie". A page of another site cannot
 * send that header (it needs a CORS permission that is never given), so the cookie alone never acts for anyone.
 */
final class WebSession
{
    public const COOKIE = 'cityrova_app';

    /** Whether this request is the web app's. Refused when it says so but does not come from the site's own pages. */
    public static function wanted(Request $request): bool
    {
        if ($request->header('x-auth-transport') !== 'cookie') {
            return false;
        }
        $site = $request->header('sec-fetch-site');
        $origin = $request->header('origin');
        $sameOrigin = $site !== null
            ? $site === 'same-origin'
            : $origin === null || strtolower($origin) === self::origin($request);
        if (!$sameOrigin) {
            throw HttpException::forbidden();
        }
        return true;
    }

    /** The refresh token the browser sent, or null. */
    public static function token(Request $request): ?string
    {
        $token = $request->cookies[self::COOKIE] ?? null;
        return is_string($token) && $token !== '' && strlen($token) <= 200 ? $token : null;
    }

    /**
     * The answer to a request that gives new tokens: as it is for the phone app; for the web app the refresh token
     * moves from the body to the cookie.
     */
    public static function answer(Request $request, array $data, int $status = 200): Response
    {
        if (!self::wanted($request)) {
            return Response::ok($data, $status);
        }
        $refresh = (string) $data['tokens']['refresh_token'];
        $ttl = (int) $data['tokens']['refresh_expires_in'];
        unset($data['tokens']['refresh_token'], $data['tokens']['refresh_expires_in']);
        return Response::ok($data, $status)->withCookie(self::COOKIE, $refresh, self::options(time() + $ttl));
    }

    public static function forget(Response $response): Response
    {
        return $response->withCookie(self::COOKIE, '', self::options(time() - 86400));
    }

    private static function options(int $expires): array
    {
        return [
            'expires' => $expires,
            'path' => rtrim((string) config('app.base_path', ''), '/') . '/api/v1/auth',
            'secure' => (bool) config('app.secure_cookies'),
            'httponly' => true,
            'samesite' => 'Strict',
        ];
    }

    /** The address this request was sent to, as a browser writes it in Origin. */
    private static function origin(Request $request): string
    {
        $scheme = parse_url((string) config('app.url'), PHP_URL_SCHEME) ?: 'https';
        return strtolower($scheme . '://' . $request->header('host'));
    }
}
