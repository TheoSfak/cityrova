<?php /** @var int $status */ /** @var string $message */
require __DIR__ . '/../site/_home_media.php';
?>
<section class="panel panel--lemon error-hero" aria-labelledby="error-title">
    <?= $trail('error-hero__trail') ?>
    <div class="panel__inner">
        <p class="error-hero__code"><?= (int) $status ?></p>
        <h1 id="error-title"><?= e($message) ?></h1>
        <p class="error-hero__actions">
            <a class="button" href="<?= e(url('/')) ?>"><?= e(__('site.back_home')) ?></a>
            <a class="sticker" href="<?= e(url('/explore')) ?>">🗺️ <?= e(__('site.nav_explore')) ?></a>
            <a class="sticker sticker--mint" href="<?= e(url('/help')) ?>">💬 <?= e(__('site.nav_help')) ?></a>
        </p>
    </div>
</section>
