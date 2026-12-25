<?php

declare(strict_types=1);

namespace Cityrova\Core;

use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\Http\Router;
use Cityrova\Support\MapTiles;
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
            Lang::setLocale(Lang::forRequest($request));
            $this->rememberLanguage($request);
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

    /** A ?lang= choice on the site sticks for a year (a cookie with the two letters only). */
    private function rememberLanguage(Request $request): void
    {
        $asked = $request->query['lang'] ?? null;
        if ($request->isApi() || !Lang::isSupported($asked) || ($request->cookies[Lang::COOKIE] ?? null) === $asked || headers_sent()) {
            return;
        }
        setcookie(Lang::COOKIE, $asked, [
            'expires' => time() + 31536000,
            'path' => '/' . ltrim((string) config('app.base_path', ''), '/'),
            'secure' => (bool) config('app.secure_cookies'),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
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
                'bodyClass' => 'fun',
                'styles' => ['css/playful.css', 'css/pages.css'],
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
            // The partner shop's page scans coupon QR codes with the phone's camera; nothing else may use it.
            // The app in the browser shows where you are on its maps, and the iPhone test page tries out the GPS.
            ->withHeader('Permissions-Policy', 'geolocation=(' . (self::under($request, '/app') || self::under($request, '/iphone-test') ? 'self' : '')
                . '), camera=(' . (self::under($request, '/m') ? 'self' : '') . '), microphone=()');

        $type = $response->headers['Content-Type'] ?? '';
        if (str_starts_with($type, 'text/html')) {
            $ga = $request !== null && \Cityrova\Modules\Settings\Analytics::enabledFor($request->path)
                ? \Cityrova\Modules\Settings\Analytics::cspSources() : ['script' => '', 'connect' => '', 'img' => ''];
            // The app sets widths, colours and positions on its own elements, and previews photos from memory.
            $app = self::under($request, '/app');
            $response->withHeader('Content-Language', Lang::locale())
                ->withHeader('Vary', 'Accept-Language, Cookie')
                ->withHeader('X-Frame-Options', 'DENY')
                ->withHeader('Content-Security-Policy', implode('; ', [
                    "default-src 'self'",
                    "img-src 'self' data:" . MapTiles::origin((string) config('maps.tile_url')) . $ga['img'] . ($app ? ' blob:' : ''),
                    "style-src 'self'" . ($app ? "; style-src-attr 'unsafe-inline'" : ''),
                    "script-src 'self'" . $ga['script'],
                    "font-src 'self'",
                    "connect-src 'self'" . MapTiles::origin(MapTiles::styleUrl()) . $ga['connect'],
                    "form-action 'self'",
                    "frame-ancestors 'none'",
                    "base-uri 'self'",
                    "object-src 'none'",
                ]));
            // A page that opened the admin panel, or that it opened, gets no hold of its window.
            if (self::under($request, '/admin')) {
                $response->withHeader('Cross-Origin-Opener-Policy', 'same-origin');
            }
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

    /** Whether the request is for $path or something below it. */
    private static function under(?Request $request, string $path): bool
    {
        return $request !== null && ($request->path === $path || str_starts_with($request->path, $path . '/'));
    }
}
