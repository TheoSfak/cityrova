<?php
/** @var string $content */
$pageTitle = isset($title) && $title !== '' ? $title . ' | CITYROVA' : 'CITYROVA: ' . __('site.meta_title');
$pageDescription = $description ?? __('site.meta_description');
$canonical = $canonical ?? null;
$showAppBanner = $showAppBanner ?? false;
$bodyClass = $bodyClass ?? '';
$locale = \Cityrova\Core\Lang::locale();
$otherLocale = $locale === 'el' ? 'en' : 'el';
// The page in each language: the canonical URL plus ?lang=en for English (hreflang alternates).
$here = $canonical ?? absolute_url(strtok((string) ($_SERVER['REQUEST_URI'] ?? '/'), '?') ?: '/');
// This page's path as url() writes it (with the base path), to mark the current menu entry.
$herePath = strtok((string) ($_SERVER['REQUEST_URI'] ?? '/'), '?') ?: '/';
?><!DOCTYPE html>
<html lang="<?= e(\Cityrova\Core\Lang::locale()) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($pageTitle) ?></title>
    <meta name="description" content="<?= e($pageDescription) ?>">
    <meta name="theme-color" content="#14324A">
    <?php if ($canonical): ?><link rel="canonical" href="<?= e(with_lang($canonical, $locale)) ?>">
    <link rel="alternate" hreflang="el" href="<?= e(with_lang($canonical, 'el')) ?>">
    <link rel="alternate" hreflang="en" href="<?= e(with_lang($canonical, 'en')) ?>">
    <link rel="alternate" hreflang="x-default" href="<?= e(with_lang($canonical, 'en')) ?>"><?php endif; ?>
    <meta property="og:site_name" content="CITYROVA">
    <meta property="og:type" content="<?= e($ogType ?? 'website') ?>">
    <meta property="og:title" content="<?= e($pageTitle) ?>">
    <meta property="og:description" content="<?= e($pageDescription) ?>">
    <meta property="og:locale" content="<?= $locale === 'en' ? 'en_GB' : 'el_GR' ?>">
    <?php if ($canonical): ?><meta property="og:url" content="<?= e(with_lang($canonical, $locale)) ?>"><?php endif; ?>
    <meta property="og:image" content="<?= e(!empty($ogImage) ? $ogImage : absolute_url('/assets/img/' . basename(\Cityrova\Modules\Share\OgImageService::defaultFile()))) ?>">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:image:alt" content="<?= e($pageTitle) ?>">
    <meta name="twitter:card" content="summary_large_image">
    <link rel="icon" href="<?= e(asset('img/favicon.svg')) ?>" type="image/svg+xml">
    <?php foreach ($styles ?? [] as $style): ?><link rel="stylesheet" href="<?= e(asset($style)) ?>"><?php endforeach; ?>
    <link rel="stylesheet" href="<?= e(asset('css/site.css')) ?>">
    <script src="<?= e(asset('js/site.js')) ?>" defer></script>
    <?php foreach ($scripts ?? [] as $script): ?><script src="<?= e(asset($script)) ?>" defer></script><?php endforeach; ?>
</head>
<body class="<?= e($bodyClass) ?>">
<?php if ($showAppBanner): ?>
    <aside class="app-banner" data-app-banner hidden>
        <svg class="app-banner__icon" viewBox="0 0 40 40" aria-hidden="true"><rect width="40" height="40" rx="10" fill="#14324A"/><path d="M9 29c5-2 4-9 10-11s8 3 12-6" fill="none" stroke="#E0457E" stroke-width="3.5" stroke-linecap="round"/><circle cx="31" cy="12" r="3.5" fill="#F2C230"/></svg>
        <p class="app-banner__text"><strong>CITYROVA</strong><span><?= e(__('site.banner_text')) ?></span></p>
        <?php /* On a shared page the banner carries the page's referrer too (deferred deep link). */ ?>
        <a class="app-banner__cta" href="<?= e($playUrl ?? \Cityrova\Support\PlayStore::url()) ?>"><?= e(__('site.banner_cta')) ?></a>
        <button class="app-banner__close" type="button" data-app-banner-close aria-label="<?= e(__('site.close')) ?>">×</button>
    </aside>
<?php endif; ?>
<header class="site-header" data-site-header>
    <a class="wordmark" href="<?= e(url('/')) ?>" aria-label="CITYROVA">
        <svg viewBox="0 0 28 28" aria-hidden="true" class="wordmark__mark"><path d="M4 22c4-1.5 3-7.5 8-9s6.5 2.5 10-5" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round"/><circle cx="22.5" cy="7.5" r="3" class="wordmark__dot"/></svg>
        <span>CITYROVA</span>
    </a>
    <?php /* Shown by site.js on narrow screens; without JavaScript the links simply wrap. */ ?>
    <button class="site-menu-toggle" type="button" aria-expanded="false" aria-controls="site-nav" data-menu-toggle hidden>
        <span class="site-menu-toggle__bars" aria-hidden="true"></span><?= e(__('site.menu')) ?>
    </button>
    <nav class="site-nav" id="site-nav" aria-label="<?= e(__('site.nav_label')) ?>">
        <ul class="site-nav__links">
            <?php foreach ([
                '/how-it-works' => 'site.nav_how', '/explore' => 'site.nav_explore', '/organisers' => 'site.nav_organisers',
                '/safety' => 'site.nav_safety', '/help' => 'site.nav_help', '/about' => 'site.nav_about',
            ] as $navPath => $navLabel): $navUrl = url($navPath); ?>
                <li><a href="<?= e($navUrl) ?>"<?= $herePath === $navUrl || str_starts_with($herePath, $navUrl . '/') ? ' aria-current="page"' : '' ?>><?= e(__($navLabel)) ?></a></li>
            <?php endforeach; ?>
        </ul>
        <a class="site-nav__lang" href="<?= e(with_lang($here, $otherLocale, true)) ?>" hreflang="<?= $otherLocale ?>" lang="<?= $otherLocale ?>" title="<?= e(__('site.lang_switch')) ?>"><?= $otherLocale === 'en' ? 'EN' : 'ΕΛ' ?></a>
        <a class="site-nav__cta" href="<?= e(url('/#download')) ?>"><?= e(__('site.nav_download')) ?></a>
    </nav>
</header>

<main id="main">
<?= $content ?>
</main>

<footer class="site-footer">
    <div class="site-footer__inner">
        <div class="site-footer__brand">
            <p class="site-footer__name">CITYROVA</p>
            <p><?= e(__('site.footer_line')) ?></p>
            <p><?= e(__('site.footer_europe')) ?></p>
        </div>
        <nav class="site-footer__cols" aria-label="<?= e(__('site.footer_nav')) ?>">
            <div>
                <h2><?= e(__('site.footer_app')) ?></h2>
                <ul>
                    <li><a href="<?= e(url('/how-it-works')) ?>"><?= e(__('site.nav_how')) ?></a></li>
                    <li><a href="<?= e(url('/organisers')) ?>"><?= e(__('site.nav_organisers')) ?></a></li>
                    <li><a href="<?= e(url('/explore')) ?>"><?= e(__('site.nav_explore')) ?></a></li>
                    <li><a href="<?= e(url('/#download')) ?>"><?= e(__('site.nav_download')) ?></a></li>
                </ul>
            </div>
            <div>
                <h2><?= e(__('site.footer_help')) ?></h2>
                <ul>
                    <li><a href="<?= e(url('/help')) ?>"><?= e(__('site.nav_help')) ?></a></li>
                    <li><a href="<?= e(url('/safety')) ?>"><?= e(__('site.nav_safety')) ?></a></li>
                    <li><a href="<?= e(url('/account-deletion')) ?>"><?= e(__('site.nav_deletion')) ?></a></li>
                    <li><a href="mailto:<?= e(config('app.support_email')) ?>"><?= e(config('app.support_email')) ?></a></li>
                </ul>
            </div>
            <div>
                <h2>CITYROVA</h2>
                <ul>
                    <li><a href="<?= e(url('/about')) ?>"><?= e(__('site.nav_about')) ?></a></li>
                    <li><a href="<?= e(url('/privacy')) ?>"><?= e(__('site.nav_privacy')) ?></a></li>
                    <li><a href="<?= e(url('/terms')) ?>"><?= e(__('site.nav_terms')) ?></a></li>
                    <li><a class="site-footer__lang" href="<?= e(with_lang($here, $otherLocale, true)) ?>" hreflang="<?= $otherLocale ?>" lang="<?= $otherLocale ?>"><?= $otherLocale === 'en' ? 'English' : 'Ελληνικά' ?></a></li>
                </ul>
            </div>
        </nav>
        <p class="site-footer__legal">© <?= gmdate('Y') ?> <?= e(config('app.legal_entity')) ?>. <?= e(__('site.footer_age')) ?></p>
    </div>
</footer>
</body>
</html>
