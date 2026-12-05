<?php
/** @var string $page */
/** @var ?string $version */
/** @var string $body */
$links = [
    'privacy' => __('site.nav_privacy'),
    'terms' => __('site.nav_terms'),
    'safety' => __('site.nav_safety'),
];
?>
<div class="page">
    <aside class="page__aside">
        <nav aria-label="<?= e(__('site.legal_nav')) ?>">
            <?php foreach ($links as $slug => $label): ?>
                <a href="<?= e(url('/' . $slug)) ?>"<?= $slug === $page ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
            <?php endforeach; ?>
            <a href="<?= e(url('/account-deletion')) ?>"><?= e(__('site.nav_deletion')) ?></a>
        </nav>
    </aside>
    <article class="prose">
        <?= $body ?>
        <?php if ($version): ?>
            <p class="page__meta"><?= e(__('site.version', ['version' => $version])) ?></p>
        <?php endif; ?>
    </article>
</div>
