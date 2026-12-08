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
// A walking photo for the header (people seen from behind); the emoji tile sits on its corner.
$shot = ['privacy' => '5838858', 'terms' => '17837422'][$page] ?? null;
if ($shot !== null) {
    require __DIR__ . '/../site/_home_media.php';
}
$links = [
    'privacy' => __('site.nav_privacy'),
    'terms' => __('site.nav_terms'),
    'safety' => __('site.nav_safety'),
    'account-deletion' => __('site.nav_deletion'),
];
?>
<?php if ($shot !== null): ?>
<section class="panel panel--<?= $look[0] ?> page-hero legal-hero legal-hero--photo" aria-labelledby="page-title">
    <div class="panel__inner split">
        <div>
            <h1 id="page-title"><?= $heading !== '' ? $heading : e($title ?? '') ?></h1>
            <?php if ($lede !== ''): ?><p class="lede"><?= $lede ?></p><?php endif; ?>
            <?php if ($version): ?><p class="sticker sticker--pink legal-hero__version"><?= e(__('site.version', ['version' => $version])) ?></p><?php endif; ?>
        </div>
        <div class="legal-hero__stage">
            <figure class="snap snap--arch"><?= $photo($shot, __('explore.photo_' . $shot), false, '(max-width: 720px) 70vw, 360px') ?></figure>
            <span class="legal-hero__emoji" aria-hidden="true"><?= $look[1] ?></span>
            <p class="legal-hero__credit"><?= e(__('site.photo_credit_one')) ?></p>
        </div>
    </div>
</section>
<?php else: ?>
<section class="panel panel--<?= $look[0] ?> page-hero page-hero--text legal-hero" aria-labelledby="page-title">
    <span class="legal-hero__emoji" aria-hidden="true"><?= $look[1] ?></span>
    <div class="panel__inner">
        <h1 id="page-title"><?= $heading !== '' ? $heading : e($title ?? '') ?></h1>
        <?php if ($lede !== ''): ?><p class="lede"><?= $lede ?></p><?php endif; ?>
        <?php if ($version): ?><p class="sticker sticker--pink legal-hero__version"><?= e(__('site.version', ['version' => $version])) ?></p><?php endif; ?>
    </div>
</section>
<?php endif; ?>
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
