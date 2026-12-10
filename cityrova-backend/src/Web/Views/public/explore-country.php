<?php
/** @var array $country */
/** @var list<array> $featured cities of this country with curated routes or a city map */
/** @var list<array> $cities every active city of this country, largest first */
/** @var bool $inCityRanking whether a city of this country is in this month's city vs city */
$featuredIds = array_flip(array_map(static fn (array $c): int => (int) $c['id'], $featured));
require __DIR__ . '/../site/_home_media.php';
$pid = $placePhoto('country:' . $country['code']);
?>
<section class="panel panel--lemon page-hero" aria-labelledby="page-title">
    <div class="panel__inner split country-hero">
        <div>
            <p class="page-hero__crumb"><a href="<?= e(url('/explore')) ?>">‹ <?= e(__('explore.all_countries')) ?></a></p>
            <h1 id="page-title"><?= e(city_name($country)) ?></h1>
            <p class="lede"><?= e(__('explore.country_lede', ['n' => count($cities)])) ?></p>
        </div>
        <div class="place-stage">
            <figure class="snap"><?= $photo($pid, __('explore.photo_' . $pid), false, '(max-width: 900px) 92vw, 520px') ?></figure>
            <p class="country-badge" aria-hidden="true"><span><?= e($country['code']) ?></span><small>🏙️ <?= e(__('explore.cities_count', ['n' => count($cities)])) ?></small></p>
        </div>
    </div>
</section>

<section class="panel panel--sky explore-lists">
    <div class="panel__inner">
        <?php if ($featured): ?>
            <h2 class="explore__section"><span class="explore__emoji" aria-hidden="true">⭐</span> <?= e(__('explore.featured_heading')) ?></h2>
            <ul class="city-list">
                <?php foreach ($featured as $c): $n = (int) $c['curated']; ?>
                    <li>
                        <a class="city-list__link" href="<?= e(url('/explore/' . $c['slug'])) ?>">
                            <strong><?= e(city_name($c)) ?></strong>
                            <span><?= e($n === 0 ? __('explore.map_only') : ($n === 1 ? __('explore.routes_one') : __('explore.routes_many', ['n' => $n]))) ?></span>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <?php if ($inCityRanking): ?>
            <p class="city-note">🏆 <a href="<?= e(url('/explore/ranking', ['country' => strtolower($country['code'])])) ?>#ranking"><?= e(__('explore.cities_rank_country_link')) ?> →</a></p>
        <?php endif; ?>

        <h2 class="explore__section"><span class="explore__emoji" aria-hidden="true">🏙️</span> <?= e(__('explore.all_cities')) ?></h2>
        <ul class="city-chips">
            <?php foreach ($cities as $c): if (isset($featuredIds[(int) $c['id']])) { continue; } ?>
                <li><a href="<?= e(url('/explore/' . $c['slug'])) ?>"><?= e(city_name($c)) ?></a></li>
            <?php endforeach; ?>
        </ul>

        <div class="explore-ask">
            <span class="explore-ask__tile" aria-hidden="true">💌</span>
            <p><?= e(__('explore.missing_city')) ?> <a href="mailto:<?= e(config('app.support_email')) ?>"><?= str_replace('@', '<wbr>@', e(config('app.support_email'))) ?></a></p>
        </div>
        <p class="explore__credit"><?= e(__('explore.photo_note')) ?></p>
        <p class="explore__credit"><?= e(__('explore.geonames_credit')) ?> <a href="https://www.geonames.org/" rel="noopener">GeoNames</a> (CC BY 4.0)</p>
    </div>
</section>
<?= \Cityrova\Core\View::partial('site/_download', ['playUrl' => $playUrl, 'qrSvg' => $qrSvg, 'credit' => false]) ?>
