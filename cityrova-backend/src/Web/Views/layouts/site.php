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
// Google Analytics, when an ID is saved in Admin → Settings: analytics.js loads it only after the visitor accepts.
$gaId = \Cityrova\Modules\Settings\Analytics::enabledFor($herePath) ? \Cityrova\Modules\Settings\Analytics::id() : null;
?><!DOCTYPE html>
<html lang="<?= e(\Cityrova\Core\Lang::locale()) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($pageTitle) ?></title>
    <meta name="description" content="<?= e($pageDescription) ?>">
    <meta name="theme-color" content="#14324A">
    <?php if (!empty($googleSiteVerification)): ?><meta name="google-site-verification" content="<?= e($googleSiteVerification) ?>"><?php endif; ?>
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
    <?php if (!empty($jsonLd)): ?><script type="application/ld+json"><?= \Cityrova\Support\StructuredData::encode($jsonLd) ?></script><?php endif; ?>
    <?php foreach ($styles ?? [] as $style): ?><link rel="stylesheet" href="<?= e(asset($style)) ?>"><?php endforeach; ?>
    <link rel="stylesheet" href="<?= e(asset('css/site.css')) ?>">
    <script src="<?= e(asset('js/site.js')) ?>" defer></script>
    <?php if ($gaId): ?><meta name="cityrova-ga" content="<?= e($gaId) ?>">
    <script src="<?= e(asset('js/analytics.js')) ?>" defer></script><?php endif; ?>
    <?php foreach ($scripts ?? [] as $script): ?><script src="<?= e(asset($script)) ?>" defer></script><?php endforeach; ?>
</head>
<body class="<?= e($bodyClass) ?>">
<?php if ($showAppBanner): ?>
    <aside class="app-banner" data-app-banner hidden>
        <?= brand_mark('icon', 'app-banner__icon') ?>
        <p class="app-banner__text"><strong>CITYROVA</strong><span><?= e(__('site.banner_text')) ?></span></p>
        <?php /* On a shared page the banner carries the page's referrer too (deferred deep link). */ ?>
        <a class="app-banner__cta" href="<?= e($playUrl ?? \Cityrova\Support\PlayStore::url()) ?>"><?= e(__('site.banner_cta')) ?></a>
        <button class="app-banner__close" type="button" data-app-banner-close aria-label="<?= e(__('site.close')) ?>">×</button>
    </aside>
<?php endif; ?>
<header class="site-header" data-site-header>
    <a class="wordmark" href="<?= e(url('/')) ?>" aria-label="CITYROVA">
        <?= brand_lockup() ?>
    </a>
    <?php /* Shown by site.js on narrow screens; without JavaScript the links simply wrap. */ ?>
    <button class="site-menu-toggle" type="button" aria-expanded="false" aria-controls="site-nav" data-menu-toggle hidden>
        <span class="site-menu-toggle__bars" aria-hidden="true"></span><?= e(__('site.menu')) ?>
    </button>
    <nav class="site-nav" id="site-nav" aria-label="<?= e(__('site.nav_label')) ?>">
        <ul class="site-nav__links">
            <?php foreach ([
                '/how-it-works' => ['site.nav_how', '👟'], '/explore' => ['site.nav_explore', '🗺️'], '/organisers' => ['site.nav_organisers', '📣'], '/partners' => ['site.nav_partners', '🎁'],
                '/safety' => ['site.nav_safety', '🛡️'], '/help' => ['site.nav_help', '💬'], '/about' => ['site.nav_about', '💗'],
            ] as $navPath => [$navLabel, $navEmoji]): $navUrl = url($navPath); ?>
                <li><a href="<?= e($navUrl) ?>"<?= $herePath === $navUrl || str_starts_with($herePath, $navUrl . '/') ? ' aria-current="page"' : '' ?>><span class="site-nav__emoji" aria-hidden="true"><?= $navEmoji ?></span><?= e(__($navLabel)) ?></a></li>
            <?php endforeach; ?>
        </ul>
        <a class="site-nav__lang" href="<?= e(with_lang($here, $otherLocale, true)) ?>" hreflang="<?= $otherLocale ?>" lang="<?= $otherLocale ?>" title="<?= e(__('site.lang_switch')) ?>"><?= $otherLocale === 'en' ? 'EN' : 'ΕΛ' ?></a>
        <a class="site-nav__login" href="<?= e(url('/app')) ?>"><?= e(__('site.nav_login')) ?></a>
        <a class="site-nav__cta" href="<?= e(url('/#download')) ?>"><svg class="site-nav__play" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 2.8v18.4c0 .5.5.8.9.6l10.4-9.8L4.9 2.2c-.4-.2-.9.1-.9.6Z" fill="currentColor"/><path d="m15.3 12 3 2.8 2.9-1.6c.7-.4.7-1.4 0-1.8L18.3 9.8 15.3 12Z" fill="#F2C230"/></svg><?= e(__('site.nav_download')) ?></a>
    </nav>
</header>

<main id="main">
<?= $content ?>
</main>

<footer class="site-footer">
    <div class="site-footer__inner">
        <div class="site-footer__brand">
            <p class="site-footer__name" role="img" aria-label="CITYROVA. Walk. Discover. Connect."><?= brand_lockup('dark') ?></p>
            <p><?= e(__('site.footer_europe')) ?></p>
            <p class="sticker sticker--lemon site-footer__wave" aria-hidden="true"><?= e(__('site.footer_wave')) ?></p>
        </div>
        <nav class="site-footer__cols" aria-label="<?= e(__('site.footer_nav')) ?>">
            <div>
                <h2 class="site-footer__tag site-footer__tag--pop">👟 <?= e(__('site.footer_app')) ?></h2>
                <ul>
                    <li><a href="<?= e(url('/how-it-works')) ?>"><?= e(__('site.nav_how')) ?></a></li>
                    <li><a href="<?= e(url('/organisers')) ?>"><?= e(__('site.nav_organisers')) ?></a></li>
                    <li><a href="<?= e(url('/partners')) ?>"><?= e(__('site.nav_partners')) ?></a></li>
                    <li><a href="<?= e(url('/explore')) ?>"><?= e(__('site.nav_explore')) ?></a></li>
                    <li><a href="<?= e(url('/#download')) ?>"><?= e(__('site.nav_download')) ?></a></li>
                    <li><a href="<?= e(url('/app')) ?>"><?= e(__('site.nav_web')) ?></a></li>
                </ul>
            </div>
            <div>
                <h2 class="site-footer__tag site-footer__tag--mint">💬 <?= e(__('site.footer_help')) ?></h2>
                <ul>
                    <li><a href="<?= e(url('/help')) ?>"><?= e(__('site.nav_help')) ?></a></li>
                    <li><a href="<?= e(url('/safety')) ?>"><?= e(__('site.nav_safety')) ?></a></li>
                    <li><a href="<?= e(url('/account-deletion')) ?>"><?= e(__('site.nav_deletion')) ?></a></li>
                    <li><a class="site-footer__mail" href="mailto:<?= e(config('app.support_email')) ?>"><?= str_replace('@', '<wbr>@', e(config('app.support_email'))) ?></a></li>
                </ul>
            </div>
            <div>
                <h2 class="site-footer__tag site-footer__tag--blush">💗 CITYROVA</h2>
                <ul>
                    <li><a href="<?= e(url('/about')) ?>"><?= e(__('site.nav_about')) ?></a></li>
                    <li><a href="<?= e(url('/contact')) ?>"><?= e(__('site.nav_contact')) ?></a></li>
                    <li><a href="<?= e(url('/privacy')) ?>"><?= e(__('site.nav_privacy')) ?></a></li>
                    <li><a href="<?= e(url('/terms')) ?>"><?= e(__('site.nav_terms')) ?></a></li>
                    <?php if ($gaId): ?><li><button type="button" class="site-footer__link" data-consent-open><?= e(__('site.consent_settings')) ?></button></li><?php endif; ?>
                    <li><a class="site-footer__lang" href="<?= e(with_lang($here, $otherLocale, true)) ?>" hreflang="<?= $otherLocale ?>" lang="<?= $otherLocale ?>">🌐 <?= $otherLocale === 'en' ? 'English' : 'Ελληνικά' ?></a></li>
                </ul>
            </div>
        </nav>
        <p class="site-footer__legal">© <?= gmdate('Y') ?> <?= e(config('app.legal_entity')) ?>. <?= e(__('site.footer_age')) ?></p>
    </div>
</footer>
<?php if ($gaId): ?>
<aside class="consent" data-consent role="region" aria-label="<?= e(__('site.consent_label')) ?>" hidden>
    <p class="consent__text"><?= e(__('site.consent_text')) ?> <a href="<?= e(url('/privacy')) ?>#analytics"><?= e(__('site.consent_more')) ?></a></p>
    <div class="consent__actions">
        <button type="button" class="consent__button" data-consent-choice="no"><?= e(__('site.consent_no')) ?></button>
        <button type="button" class="consent__button" data-consent-choice="yes"><?= e(__('site.consent_yes')) ?></button>
    </div>
</aside>
<?php endif; ?>
</body>
</html>
