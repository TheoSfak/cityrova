<?php

declare(strict_types=1);

namespace Cityrova\Core;

use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\Http\Router;
use Throwable;

/** HTTP kernel shared by the public site, /api/v1 and /admin. */
final class App
{
    private Router $router;

    public function __construct()
    {
        $this->router = new Router();
        $define = require CITYROVA_ROOT . '/config/routes.php';
        $define($this->router);
    }

    public function handle(?Request $request = null): Response
    {
        try {
            $request ??= Request::capture((string) config('app.base_path', ''));
            $response = $this->router->dispatch($request);
        } catch (HttpException $e) {
            $response = $this->renderHttpException($e, $request ?? null);
        } catch (Throwable $e) {
            Logger::error('Unhandled exception', [
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'file' => $e->getFile() . ':' . $e->getLine(),
            ]);
            $debug = config('app.debug') ? get_class($e) . ': ' . $e->getMessage() : null;
            $response = $this->renderHttpException(
                new HttpException(500, 'SERVER_ERROR', $debug ?? __('errors.server')),
                $request ?? null
            );
        }
        return $this->secure($response, $request ?? null);
    }

    private function renderHttpException(HttpException $e, ?Request $request): Response
    {
        if ($request === null || $request->isApi()) {
            $response = Response::error($e->errorCode, $e->getMessage(), $e->status, $e->fields);
            if ($request !== null) {
                \Cityrova\Core\Middleware\Cors::apply($request, $response);
            }
        } else {
            $response = Response::html(View::render('errors/generic', [
                'title' => $e->getMessage(),
                'status' => $e->status,
                'message' => $e->getMessage(),
            ]), $e->status);
        }
        foreach ($e->headers as $name => $value) {
            $response->withHeader($name, $value);
        }
        return $response;
    }

    private function secure(Response $response, ?Request $request): Response
    {
        $response->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->withHeader('X-Request-Id', RequestContext::id())
            ->withHeader('Permissions-Policy', 'geolocation=(), camera=(), microphone=()');

        $type = $response->headers['Content-Type'] ?? '';
        if (str_starts_with($type, 'text/html')) {
            $response->withHeader('X-Frame-Options', 'DENY')
                ->withHeader('Content-Security-Policy', implode('; ', [
                    "default-src 'self'",
                    "img-src 'self' data:" . self::tileOrigin(),
                    "style-src 'self'",
                    "script-src 'self'",
                    "font-src 'self'",
                    "connect-src 'self'",
                    "form-action 'self'",
                    "frame-ancestors 'none'",
                    "base-uri 'self'",
                    "object-src 'none'",
                ]));
            if ($request !== null && (str_starts_with($request->path, '/admin') || str_starts_with($request->path, '/account-deletion') || str_starts_with($request->path, '/reset-password'))) {
                $response->withHeader('Cache-Control', 'no-store');
            }
        }
        if ($request !== null && $request->isApi()) {
            $response->withHeader('Cache-Control', 'no-store');
        }
        if (config('app.secure_cookies')) {
            $response->withHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }
        return $response;
    }

    /** The map tile host (City Explorer), allowed as an image source: " https://tile.example.org". */
    private static function tileOrigin(): string
    {
        $parts = parse_url(str_replace('{s}', 'a', (string) config('maps.tile_url', '')));
        if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['https', 'http'], true) || empty($parts['host'])) {
            return '';
        }
        $host = str_contains((string) config('maps.tile_url'), '{s}.') ? '*.' . substr($parts['host'], 2) : $parts['host'];
        return ' ' . $parts['scheme'] . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }
}
