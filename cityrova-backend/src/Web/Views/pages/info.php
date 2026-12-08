<?php
/** @var string $page */
/** @var string $body */
$links = [
    'how-it-works' => __('site.nav_how'),
    'organisers' => __('site.nav_organisers'),
    'help' => __('site.nav_help'),
    'about' => __('site.nav_about'),
];
?>
<div class="page">
    <aside class="page__aside">
        <nav aria-label="<?= e(__('site.info_nav')) ?>">
            <?php foreach ($links as $slug => $label): ?>
                <a href="<?= e(url('/' . $slug)) ?>"<?= $slug === $page ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
            <?php endforeach; ?>
            <a href="<?= e(url('/explore')) ?>"><?= e(__('site.nav_explore')) ?></a>
            <a href="<?= e(url('/safety')) ?>"><?= e(__('site.nav_safety')) ?></a>
        </nav>
    </aside>
    <article class="prose">
        <?= $body ?>
        <div class="info-cta">
            <h2><?= e(__('site.info_cta_title')) ?></h2>
            <p><?= e(__('site.info_cta_text')) ?></p>
            <a class="site-nav__cta" href="<?= e(url('/#download')) ?>"><?= e(__('site.nav_download')) ?></a>
        </div>
    </article>
</div>
