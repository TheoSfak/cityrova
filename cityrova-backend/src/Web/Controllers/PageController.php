<?php

declare(strict_types=1);

namespace Cityrova\Web\Controllers;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\Lang;
use Cityrova\Core\View;

/** Google Play compliance pages: privacy policy, terms, safety center. */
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
        return $this->legal('safety', __('site.nav_safety'), null);
    }

    public function robots(Request $request): Response
    {
        $lines = config('app.env') === 'production'
            ? ['User-agent: *', 'Disallow: /admin', 'Disallow: /api/', 'Disallow: /account-deletion/confirm', 'Disallow: /reset-password', 'Disallow: /verify-email', 'Sitemap: ' . absolute_url('/sitemap.xml')]
            : ['User-agent: *', 'Disallow: /'];
        return Response::text(implode("\n", $lines) . "\n");
    }

    private function legal(string $page, string $title, ?string $version): Response
    {
        $content = View::partial('pages/' . Lang::locale() . '/' . $page);
        return Response::html(View::render('pages/legal', [
            'title' => $title,
            'page' => $page,
            'version' => $version,
            'body' => $content,
            'canonical' => absolute_url('/' . $page),
        ]));
    }
}
