<?php
/** @var array $country */
/** @var list<array> $featured cities of this country with curated routes or a city map */
/** @var list<array> $cities every active city of this country, largest first */
$featuredIds = array_flip(array_map(static fn (array $c): int => (int) $c['id'], $featured));
?>
<section class="explore">
    <header class="explore__head">
        <p class="explore__back"><a href="<?= e(url('/explore')) ?>"><?= e(__('explore.all_countries')) ?></a></p>
        <h1 class="explore__title"><?= e(city_name($country)) ?></h1>
        <p class="explore__lede"><?= e(__('explore.country_lede', ['n' => count($cities)])) ?></p>
    </header>

    <?php if ($featured): ?>
        <h2 class="explore__section"><?= e(__('explore.featured_heading')) ?></h2>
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

    <h2 class="explore__section"><?= e(__('explore.all_cities')) ?></h2>
    <ul class="city-chips">
        <?php foreach ($cities as $c): if (isset($featuredIds[(int) $c['id']])) { continue; } ?>
            <li><a href="<?= e(url('/explore/' . $c['slug'])) ?>"><?= e(city_name($c)) ?></a></li>
        <?php endforeach; ?>
    </ul>

    <p class="explore__note"><?= e(__('explore.missing_city')) ?> <a href="mailto:<?= e(config('app.support_email')) ?>"><?= e(config('app.support_email')) ?></a></p>
    <p class="explore__credit"><?= e(__('explore.geonames_credit')) ?> <a href="https://www.geonames.org/" rel="noopener">GeoNames</a> (CC BY 4.0)</p>
</section>
