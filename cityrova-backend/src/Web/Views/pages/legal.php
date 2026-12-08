<?php
/** @var string $page */
/** @var ?string $version */
/** @var string $body */
// The page's own title and lede go up into the coloured header; the rest stays on the paper sheet.
$heading = '';
$lede = '';
if (preg_match('~<h1>(.*?)</h1>\s*~s', $body, $m)) {
    $heading = $m[1];
    $body = str_replace($m[0], '', $body);
}
if (preg_match('~<p class="lede">(.*?)</p>\s*~s', $body, $m)) {
    $lede = $m[1];
    $body = str_replace($m[0], '', $body);
}
$look = ['privacy' => ['mint', '🔒', 'var(--sea)'], 'terms' => ['lemon', '📜', 'var(--bougainvillea-bright)']][$page] ?? ['sky', '📄', 'var(--sea)'];
$links = [
    'privacy' => __('site.nav_privacy'),
    'terms' => __('site.nav_terms'),
    'safety' => __('site.nav_safety'),
    'account-deletion' => __('site.nav_deletion'),
];
?>
<section class="panel panel--<?= $look[0] ?> page-hero page-hero--text legal-hero" aria-labelledby="page-title">
    <span class="legal-hero__emoji" aria-hidden="true"><?= $look[1] ?></span>
    <div class="panel__inner">
        <h1 id="page-title"><?= $heading !== '' ? $heading : e($title ?? '') ?></h1>
        <?php if ($lede !== ''): ?><p class="lede"><?= $lede ?></p><?php endif; ?>
        <?php if ($version): ?><p class="sticker sticker--pink legal-hero__version"><?= e(__('site.version', ['version' => $version])) ?></p><?php endif; ?>
    </div>
</section>
<div class="sheet-wrap">
    <nav class="sheet-nav" aria-label="<?= e(__('site.legal_nav')) ?>">
        <?php foreach ($links as $slug => $label): ?>
            <a href="<?= e(url('/' . $slug)) ?>"<?= $slug === $page ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
        <?php endforeach; ?>
    </nav>
    <article class="sheet prose" style="--accent: <?= $look[2] ?>">
        <?= $body ?>
    </article>
</div>
