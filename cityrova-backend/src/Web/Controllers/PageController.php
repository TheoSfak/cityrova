<?php

declare(strict_types=1);

namespace Cityrova\Web\Controllers;

use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\Lang;
use Cityrova\Core\RateLimiter;
use Cityrova\Core\Session;
use Cityrova\Core\View;
use Cityrova\Modules\Rewards\RewardService;
use Cityrova\Support\PlayStore;
use Cityrova\Support\QrCode;

/** Static pages: privacy policy, terms, safety center, and the how-it-works, organisers, partners, help and about pages. */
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

    /** For businesses: how partner shops give coupons, the free start, the interest form and the partner terms. */
    public function partners(Request $request): Response
    {
        return $this->info('partners', __('site.nav_partners'), __('site.desc_partners'), [
            'flash' => Session::pullFlash('partner_flash'),
            'errors' => Session::pullFlash('partner_errors') ?? [],
            'old' => Session::pullFlash('partner_old') ?? [],
        ]);
    }

    /** POST /partners: a shop's interest form, stored as a lead in Admin → Shops. */
    public function partnerLead(Request $request): Response
    {
        $back = Response::redirect(url('/partners') . '#join', 303);
        if (trim((string) $request->input('website', '')) !== '') {
            Session::flash('partner_flash', __('partners.thanks')); // a bot filled the hidden field: say thanks, keep nothing
            return $back;
        }
        RateLimiter::enforce('partner_lead:' . $request->ip(), 5, 3600);
        $in = $request->body;
        $email = trim((string) ($in['contact_email'] ?? ''));
        $phone = trim((string) ($in['contact_phone'] ?? ''));
        $errors = [];
        foreach (['name', 'city'] as $k) {
            if (trim((string) ($in[$k] ?? '')) === '') {
                $errors[$k] = true;
            }
        }
        if (($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) && $phone === '') {
            $errors['contact'] = true;
        }
        if ($errors) {
            Session::flash('partner_errors', $errors + ['form' => __('partners.missing')]);
            Session::flash('partner_old', array_intersect_key($in, array_flip(['name', 'category', 'city', 'address', 'contact_name', 'contact_email', 'contact_phone', 'message'])));
            return $back;
        }
        RewardService::lead($in);
        Session::flash('partner_flash', __('partners.thanks'));
        return $back;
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
            ? ['User-agent: *', 'Disallow: /admin', 'Disallow: /api/', 'Disallow: /account-deletion/confirm', 'Disallow: /reset-password', 'Disallow: /m/', 'Disallow: /verify-email', 'Sitemap: ' . absolute_url('/sitemap.xml')]
            : ['User-agent: *', 'Disallow: /'];
        return Response::text(implode("\n", $lines) . "\n");
    }

    /** The playful pages: how it works, organisers, help, about and the Safety Center. */
    private function info(string $page, string $title, string $description, array $data = []): Response
    {
        $playUrl = PlayStore::url();
        return Response::html(View::render('pages/info', [
            'title' => $title,
            'description' => $description,
            'page' => $page,
            'body' => View::partial('pages/' . Lang::locale() . '/' . $page, ['playUrl' => $playUrl] + $data),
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
