<?php
/** @var list<array> $featured cities with curated routes or a city map */
/** @var list<array> $countries code, name, name_en, cities */
$routes = static function (array $c): string {
    $n = (int) $c['curated'];
    return $n === 0 ? __('explore.map_only') : ($n === 1 ? __('explore.routes_one') : __('explore.routes_many', ['n' => $n]));
};
?>
<section class="explore">
    <header class="explore__head">
        <h1 class="explore__title"><?= e(__('explore.index_heading')) ?></h1>
        <p class="explore__lede"><?= e(__('explore.index_lede')) ?></p>
    </header>

    <?php if ($featured): ?>
        <h2 class="explore__section"><?= e(__('explore.featured_heading')) ?></h2>
        <ul class="city-list">
            <?php foreach ($featured as $c): ?>
                <li>
                    <a class="city-list__link" href="<?= e(url('/explore/' . $c['slug'])) ?>">
                        <strong><?= e(city_name($c)) ?></strong>
                        <span><?= e($routes($c)) ?></span>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <h2 class="explore__section"><?= e(__('explore.countries_heading')) ?></h2>
    <ul class="country-list">
        <?php foreach ($countries as $co): ?>
            <li>
                <a class="country-list__link" href="<?= e(url('/explore/country/' . strtolower($co['code']))) ?>">
                    <span class="country-list__code" aria-hidden="true"><?= e($co['code']) ?></span>
                    <strong><?= e(city_name($co)) ?></strong>
                    <span class="country-list__count"><?= e(__('explore.cities_count', ['n' => (int) $co['cities']])) ?></span>
                </a>
            </li>
        <?php endforeach; ?>
    </ul>

    <p class="explore__note"><?= e(__('explore.missing_city')) ?> <a href="mailto:<?= e(config('app.support_email')) ?>"><?= e(config('app.support_email')) ?></a></p>
    <p class="explore__credit"><?= e(__('explore.geonames_credit')) ?> <a href="https://www.geonames.org/" rel="noopener">GeoNames</a> (CC BY 4.0)</p>
</section>
