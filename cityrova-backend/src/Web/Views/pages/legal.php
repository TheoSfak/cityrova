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
// hero colour, emoji, sheet shadow, and the colour of the panel the sheet sits on
$look = ['privacy' => ['mint', '🔒', 'var(--sea)', 'sky'], 'terms' => ['lemon', '📜', 'var(--bougainvillea-bright)', 'blush']][$page] ?? ['sky', '📄', 'var(--sea)', 'mint'];
// Numbered sections ("<h2>3. Title</h2>") get an anchor and a number badge, and are listed in the side index.
$sections = [];
$body = preg_replace_callback('~<h2>(\d+)\.\s*(.*?)</h2>~s', static function (array $m) use (&$sections): string {
    $sections[] = [$m[1], trim(strip_tags($m[2]))];
    return '<h2 id="s' . $m[1] . '"><span class="sheet__num">' . $m[1] . '<span class="visually-hidden">.</span></span> ' . $m[2] . '</h2>';
}, $body);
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
<div class="panel panel--<?= $look[3] ?> sheet-panel">
<div class="sheet-wrap">
    <div class="sheet-side">
    <nav class="sheet-nav" aria-label="<?= e(__('site.legal_nav')) ?>">
        <?php foreach ($links as $slug => $label): ?>
            <a href="<?= e(url('/' . $slug)) ?>"<?= $slug === $page ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
        <?php endforeach; ?>
    </nav>
    <?php if ($sections): ?>
        <nav class="sheet-toc" aria-labelledby="sheet-toc-title">
            <p class="sheet-toc__title" id="sheet-toc-title"><span aria-hidden="true">📍</span> <?= e(__('site.legal_on_page')) ?></p>
            <ol>
                <?php foreach ($sections as [$n, $label]): ?>
                    <li><a href="#s<?= e($n) ?>"><span class="sheet__num" aria-hidden="true"><?= e($n) ?></span> <span class="sheet-toc__label"><?= e($label) ?></span></a></li>
                <?php endforeach; ?>
            </ol>
        </nav>
    <?php endif; ?>
    </div>
    <article class="sheet prose" style="--accent: <?= $look[2] ?>">
        <?= $body ?>
    </article>
</div>
</div>
