<?php

declare(strict_types=1);

namespace Cityrova\Web\Controllers;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\Lang;
use Cityrova\Core\View;
use Cityrova\Support\PlayStore;
use Cityrova\Support\QrCode;

/** Static pages: privacy policy, terms, safety center, and the how-it-works, organisers, help and about pages. */
final class PageController
{
    public function privacy(Request $request): Response
    {
        return $this->legal('privacy', __('site.nav_privacy'), (string) config('auth.privacy_version'));
    }

    public function terms(Request $request): Response
    {
        return $this->legal('terms', __('site.nav_terms'), (string) config('auth.terms_version'));
    }

    public function safety(Request $request): Response
    {
        return $this->info('safety', __('site.nav_safety'), __('site.desc_safety'));
    }

    public function how(Request $request): Response
    {
        return $this->info('how-it-works', __('site.nav_how'), __('site.desc_how'));
    }

    public function organisers(Request $request): Response
    {
        return $this->info('organisers', __('site.nav_organisers'), __('site.desc_organisers'));
    }

    public function help(Request $request): Response
    {
        return $this->info('help', __('site.nav_help'), __('site.desc_help'));
    }

    public function about(Request $request): Response
    {
        return $this->info('about', __('site.nav_about'), __('site.desc_about'));
    }

    public function robots(Request $request): Response
    {
        $lines = config('app.env') === 'production'
            ? ['User-agent: *', 'Disallow: /admin', 'Disallow: /api/', 'Disallow: /account-deletion/confirm', 'Disallow: /reset-password', 'Disallow: /verify-email', 'Sitemap: ' . absolute_url('/sitemap.xml')]
            : ['User-agent: *', 'Disallow: /'];
        return Response::text(implode("\n", $lines) . "\n");
    }

    /** The playful pages: how it works, organisers, help, about and the Safety Center. */
    private function info(string $page, string $title, string $description): Response
    {
        $playUrl = PlayStore::url();
        return Response::html(View::render('pages/info', [
            'title' => $title,
            'description' => $description,
            'page' => $page,
            'body' => View::partial('pages/' . Lang::locale() . '/' . $page, ['playUrl' => $playUrl]),
            'canonical' => absolute_url('/' . $page),
            'playUrl' => $playUrl,
            'qrSvg' => QrCode::svg($playUrl, '#14324A', 2, __('site.qr_title')),
        ] + self::playful()));
    }

    /** The privacy policy and the terms: a playful header over a calm paper sheet. */
    private function legal(string $page, string $title, ?string $version): Response
    {
        $content = View::partial('pages/' . Lang::locale() . '/' . $page);
        return Response::html(View::render('pages/legal', [
            'title' => $title,
            'page' => $page,
            'version' => $version,
            'body' => $content,
            'canonical' => absolute_url('/' . $page),
        ] + self::playful()));
    }

    /** The body class and stylesheets of the playful pages (the home page's sticker book). */
    public static function playful(array $styles = []): array
    {
        return ['bodyClass' => 'fun', 'styles' => array_merge($styles, ['css/playful.css', 'css/pages.css'])];
    }
}
