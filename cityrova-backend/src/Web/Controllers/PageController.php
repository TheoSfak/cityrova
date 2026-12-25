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

    /** /contact: the contact card on the About page (one place for the addresses). */
    public function contact(Request $request): Response
    {
        $lang = ($request->query['lang'] ?? '') === 'en' ? '?lang=en' : '';
        return Response::redirect(url('/about') . $lang . '#contact', 301);
    }

    /** /iphone-test: tries out a phone's GPS from a web page. For the people testing the web app; linked from nowhere. */
    public function iphoneTest(Request $request): Response
    {
        return Response::html(View::render('site/gps-test', [], null))->withHeader('X-Robots-Tag', 'noindex');
    }

    /** /llms.txt (llmstxt.org): a short Markdown summary of the site for AI agents, with its key pages. */
    public function llms(Request $request): Response
    {
        $page = static fn (string $path, string $name, string $what): string => '- [' . $name . '](' . absolute_url($path) . '): ' . $what;
        $lines = [
            '# CITYROVA',
            '',
            '> CITYROVA is a social walking app for Android: invite friends for a walk, find group walks and Walking Clubs in your city, record walks and keep the moments. It covers more than 1,100 cities in the EU, the EEA, Switzerland and the United Kingdom, in Greek and English. Free to download.',
            '',
            'The site is in Greek by default; add `?lang=en` to any page for English. Profiles are private by default and nobody\'s live location is shown. Contact: ' . config('app.support_email') . '.',
            '',
            '## Key pages',
            '',
            $page('/', 'Home', 'what CITYROVA is and the download link'),
            $page('/how-it-works', 'How it works', 'walks with buddies, recording walks, moments, group walks'),
            $page('/explore', 'Cities', 'the public City Explorer: curated walking routes and walking heatmaps per city'),
            $page('/explore/ranking', 'City ranking', 'which cities walk the most'),
            $page('/organisers', 'For organisers', 'organising group walks and Walking Clubs'),
            $page('/partners', 'For businesses', 'shops giving coupons to walkers through treasure chests'),
            $page('/safety', 'Safety Center', 'privacy zones, blocking and reporting, meeting new people'),
            $page('/help', 'Help', 'frequently asked questions'),
            $page('/about', 'About and contact', 'who runs CITYROVA and how to reach us'),
            '',
            '## App',
            '',
            '- [CITYROVA on Google Play](' . PlayStore::url() . '): the Android app',
            '- [CITYROVA in the browser](' . absolute_url('/app') . '): the same account on any device, without recording walks',
            '',
            '## Legal',
            '',
            $page('/privacy', 'Privacy Policy', 'what data is kept and why'),
            $page('/terms', 'Terms of Use', 'the rules for using CITYROVA'),
            '',
            '## Optional',
            '',
            '- [Sitemap](' . absolute_url('/sitemap.xml') . '): every public page, including each city and curated route',
        ];
        return Response::text(implode("\n", $lines) . "\n")->withHeader('Cache-Control', 'public, max-age=86400');
    }

    public function robots(Request $request): Response
    {
        $lines = config('app.env') === 'production'
            // Content-Signal (contentsignals.org): search engines and AI answers may use the pages, AI training may not.
            ? ['User-agent: *', 'Content-Signal: search=yes, ai-input=yes, ai-train=no', 'Disallow: /admin', 'Disallow: /api/', 'Disallow: /account-deletion/confirm', 'Disallow: /reset-password', 'Disallow: /m/', 'Disallow: /verify-email', 'Sitemap: ' . absolute_url('/sitemap.xml')]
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
