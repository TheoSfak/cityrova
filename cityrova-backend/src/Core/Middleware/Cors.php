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
        $origin = $request->header('origin');
        $allowed = $origin !== null && in_array($origin, (array) config('app.cors_origins', []), true);

        if ($request->method === 'OPTIONS') {
            $response = new Response('', $allowed ? 204 : 403);
        } else {
            $response = $next($request);
        }
        if ($allowed) {
            $response->withHeader('Access-Control-Allow-Origin', $origin)
                ->withHeader('Vary', 'Origin')
                ->withHeader('Access-Control-Allow-Methods', 'GET, POST, PATCH, PUT, DELETE, OPTIONS')
                ->withHeader('Access-Control-Allow-Headers', 'Authorization, Content-Type, Idempotency-Key, Accept-Language')
                ->withHeader('Access-Control-Expose-Headers', 'Retry-After')
                ->withHeader('Access-Control-Max-Age', '600');
        }
        return $response;
    }
}
