<?php
/** @var array $city */
/** @var array $heatmap */
/** @var array $routes */
/** @var array $mapData */
/** @var string $playUrl */
$json = json_encode($mapData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
require __DIR__ . '/../site/_home_media.php';
$pid = $placePhoto('city:' . $city['slug']);
?>
<section class="panel panel--blush page-hero city-hero" aria-labelledby="page-title">
    <div class="panel__inner split">
        <div>
        <p class="page-hero__crumb"><a href="<?= e(url('/explore')) ?>">‹ <?= e(__('explore.cities')) ?></a></p>
        <h1 id="page-title"><?= e(city_name($city)) ?></h1>
        <p class="lede"><?= e(__('explore.city_lede')) ?></p>
        <a class="play-button" href="<?= e($playUrl) ?>">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 2.8v18.4c0 .5.5.8.9.6l10.4-9.8L4.9 2.2c-.4-.2-.9.1-.9.6Z" fill="#fff"/><path d="m15.3 12 3 2.8 2.9-1.6c.7-.4.7-1.4 0-1.8L18.3 9.8 15.3 12Z" fill="#F2C230"/></svg>
            <span><small><?= e(__('explore.cta')) ?></small> <?= e(__('public.open_app')) ?></span>
        </a>
        </div>
        <div class="place-stage">
            <figure class="snap"><?= $photo($pid, __('explore.photo_' . $pid), false, '(max-width: 900px) 92vw, 520px') ?></figure>
            <p class="sticker sticker--lemon sticker--a" aria-hidden="true"><?= e(__('explore.hero_walk_here')) ?></p>
        </div>
    </div>
</section>

<section class="panel panel--mint explore-lists explore-lists--city">
<div class="panel__inner">
    <figure class="explore-map">
        <div class="explore-map__canvas" id="explore-map" role="region" aria-label="<?= e(__('explore.map_label', ['city' => city_name($city)])) ?>">
            <p class="explore-map__nojs"><?= e(__('explore.map_nojs')) ?></p>
        </div>
        <figcaption class="explore-legend">
            <span class="explore-legend__scale">
                <span><?= e(__('explore.legend_less')) ?></span>
                <?php for ($l = 1; $l <= 5; $l++): ?><i class="heat-swatch heat-swatch--<?= $l ?>"></i><?php endfor; ?>
                <span><?= e(__('explore.legend_more')) ?></span>
            </span>
            <span class="explore-legend__route"><i></i><?= e(__('explore.legend_route')) ?></span>
            <span class="explore-legend__note">
                <?= e($heatmap['cells'] ? '' : __('explore.heat_empty') . ' ') ?><?= e(__('explore.privacy_note', ['k' => $heatmap['k_anonymity'], 'h' => $heatmap['delay_hours']])) ?>
            </span>
        </figcaption>
    </figure>
    <script type="application/json" id="explore-data"><?= $json ?></script>

    <section class="explore-routes" aria-labelledby="explore-routes-h">
        <h2 id="explore-routes-h"><span class="explore__emoji" aria-hidden="true">🗺️</span> <?= e(__('explore.routes_heading')) ?></h2>
        <?php if (!$routes): ?>
            <?= \Cityrova\Core\View::partial('public/_empty', ['emoji' => '🧭', 'text' => __('explore.routes_empty')]) ?>
        <?php else: ?>
            <ul class="curated-list">
                <?php foreach ($routes as $r): ?>
                    <?= \Cityrova\Core\View::partial('public/_curated-card', ['r' => $r]) ?>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
    <p class="explore__credit"><?= e(__('explore.photo_note')) ?></p>
</div>
</section>
<?= \Cityrova\Core\View::partial('site/_download', ['playUrl' => $playUrl, 'qrSvg' => $qrSvg, 'credit' => false]) ?>
