<?php
/** The pink "get the app" panel that closes every playful page. @var string $playUrl @var string $qrSvg */
require __DIR__ . '/_home_media.php';
?>
<section class="panel panel--pink download" id="download" aria-labelledby="download-title">
    <?= $trail() ?>
    <div class="panel__inner">
        <div class="download__grid">
            <div>
                <h2 id="download-title"><?= e(__('site.dl_title')) ?></h2>
                <p class="lede"><?= e(__('site.dl_text')) ?></p>
                <a class="play-button" href="<?= e($playUrl) ?>">
                    <?= $playIcon ?>
                    <span><small><?= e(__('site.dl_get_it')) ?></small> Google Play</span>
                </a>
            </div>
            <figure class="download__qr">
                <?= $qrSvg ?>
                <figcaption><?= e(__('site.dl_scan')) ?></figcaption>
            </figure>
        </div>
        <?php if (!empty($credit)): ?><p class="download__credit"><?= e(__('site.photo_credit')) ?></p><?php endif; ?>
    </div>
</section>
