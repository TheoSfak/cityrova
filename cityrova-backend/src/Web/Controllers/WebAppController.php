<?php

declare(strict_types=1);

namespace Cityrova\Web\Controllers;

use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\Lang;
use Cityrova\Modules\Auth\GoogleWebSignIn;
use Cityrova\Support\PlayStore;

/**
 * The whole app in the browser, at /app: the same files as the phone app (cityrova-app/www), put in
 * public/assets/app/<version>/ by "npm run release:web", which also writes config/webapp.php. Every address under
 * /app gives the same page; the app reads the address and opens that screen.
 */
final class WebAppController
{
    public function show(Request $request): Response
    {
        $version = (string) config('webapp.version', '');
        $file = CITYROVA_ROOT . '/public/assets/app/' . $version . '/index.html';
        if (!preg_match('/^[a-f0-9]{8,40}$/', $version) || !is_file($file)) {
            throw HttpException::notFound();
        }
        $lang = $request->query['lang'] ?? $request->cookies[Lang::COOKIE] ?? null;
        $settings = json_encode([
            'base' => url('/'),
            'version' => $version,
            'app' => (string) config('webapp.app', ''),
            'google' => GoogleWebSignIn::enabled(),
            'play' => PlayStore::url(),
            // The language picked on the website, if any; else the app goes by its own setting and the browser's.
            'lang' => Lang::isSupported($lang) ? $lang : '',
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        // <base> makes the page's own files load from their version folder whatever the address is.
        $html = str_replace(
            '<meta charset="utf-8">',
            '<meta charset="utf-8">' . "\n"
                . '    <base href="' . e(url('/assets/app/' . $version . '/')) . '">' . "\n"
                . '    <meta name="cityrova-web" content="' . e($settings) . '">' . "\n"
                . '    <link rel="icon" href="' . e(asset('img/favicon.svg')) . '" type="image/svg+xml">',
            (string) file_get_contents($file),
            $count
        );
        if ($count !== 1) {
            throw new \RuntimeException('The web app page has no charset line');
        }
        return Response::html($html)
            ->withHeader('Cache-Control', 'no-cache')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    public function googleStart(Request $request): Response
    {
        if (!GoogleWebSignIn::enabled()) {
            return Response::redirect(url('/app/login'));
        }
        return Response::redirect(GoogleWebSignIn::start())->withHeader('Cache-Control', 'no-store');
    }

    public function googleCallback(Request $request): Response
    {
        $result = GoogleWebSignIn::enabled() ? GoogleWebSignIn::finish($request) : 'failed';
        return Response::redirect(url('/app/login', ['google' => $result]), 303)->withHeader('Cache-Control', 'no-store');
    }
}
