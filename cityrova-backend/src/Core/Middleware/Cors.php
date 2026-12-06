<?php

declare(strict_types=1);

namespace Cityrova\Core\Middleware;

use Cityrova\Core\Http\Middleware;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;

/** Strict CORS: only the configured Capacitor WebView origins may call /api/v1 from a browser context. */
final class Cors implements Middleware
{
    public function handle(Request $request, callable $next): Response
    {
        if ($request->method === 'OPTIONS') {
            return self::apply($request, new Response('', self::allowed($request) ? 204 : 403));
        }
        return self::apply($request, $next($request));
    }

    /**
     * Adds the CORS headers for an allowed origin. Also called by App for API errors thrown past this
     * middleware (401 from ApiAuth, 404, 500): without them the WebView cannot read the status, and the
     * app could not tell an expired token (refresh) from a network failure.
     */
    public static function apply(Request $request, Response $response): Response
    {
        if (self::allowed($request)) {
            $response->withHeader('Access-Control-Allow-Origin', (string) $request->header('origin'))
                ->withHeader('Vary', 'Origin')
                ->withHeader('Access-Control-Allow-Methods', 'GET, POST, PATCH, PUT, DELETE, OPTIONS')
                ->withHeader('Access-Control-Allow-Headers', 'Authorization, Content-Type, Idempotency-Key, Accept-Language')
                ->withHeader('Access-Control-Expose-Headers', 'Retry-After')
                ->withHeader('Access-Control-Max-Age', '600');
        }
        return $response;
    }

    private static function allowed(Request $request): bool
    {
        $origin = $request->header('origin');
        return $origin !== null && in_array($origin, (array) config('app.cors_origins', []), true);
    }
}
