<?php

declare(strict_types=1);

namespace Cityrova\Web\Controllers;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\Lang;
use Cityrova\Core\View;
use Cityrova\Support\PlayStore;
use Cityrova\Support\QrCode;

final class HomeController
{
    public function index(Request $request): Response
    {
        $playUrl = PlayStore::url();
        return Response::html(View::render('site/' . Lang::locale() . '/home', [
            'title' => '',
            'canonical' => absolute_url('/'),
            'playUrl' => $playUrl,
            'qrSvg' => QrCode::svg($playUrl, '#14324A', 2, __('site.qr_title')),
            'showAppBanner' => $request->isAndroid(),
            'bodyClass' => 'home fun',
            'styles' => ['css/playful.css', 'css/home.css', 'css/home-motion.css'],
            'scripts' => ['js/home-motion.js'],
        ]));
    }

    /** Standalone QR image of the Play Store link (for print/social). */
    public function playQr(Request $request): Response
    {
        return (new Response(QrCode::svg(PlayStore::url()), 200, ['Content-Type' => 'image/svg+xml']))
            ->withHeader('Cache-Control', 'public, max-age=86400');
    }
}
