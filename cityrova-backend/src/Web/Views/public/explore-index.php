<?php
/** @var list<array> $featured cities with curated routes or a city map */
/** @var list<array> $countries code, name, name_en, cities */
/** @var array $cityRanking CityRankingService::ranking(), city vs city this month */
require __DIR__ . '/../site/_home_media.php';
$routes = static function (array $c): string {
    $n = (int) $c['curated'];
    return $n === 0 ? __('explore.map_only') : ($n === 1 ? __('explore.routes_one') : __('explore.routes_many', ['n' => $n]));
};
$thousands = \Cityrova\Core\Lang::locale() === 'el' ? '.' : ',';
$cityTotal = number_format(array_sum(array_map(static fn (array $co): int => (int) $co['cities'], $countries)), 0, ',', $thousands);
?>
<section class="panel panel--sea page-hero" aria-labelledby="page-title">
    <div class="panel__inner split">
        <div>
            <h1 id="page-title"><?= e(__('explore.index_heading')) ?></h1>
            <p class="lede"><?= e(__('explore.index_lede')) ?></p>
            <ul class="page-hero__stickers">
                <li class="sticker sticker--lemon">🌍 <?= e(__('explore.countries_count', ['n' => count($countries)])) ?></li>
                <li class="sticker">🏙️ <?= e(__('explore.cities_count', ['n' => $cityTotal])) ?></li>
            </ul>
        </div>
        <div class="phone-pair">
            <figure class="phone"><?= $screen('4_map', __('explore.hero_map_alt'), false) ?></figure>
            <figure class="phone"><?= $screen('3_discover', __('explore.hero_discover_alt'), false) ?></figure>
            <p class="sticker sticker--pink sticker--a" aria-hidden="true"><?= e(__('explore.hero_map')) ?></p>
        </div>
    </div>
</section>

<section class="panel panel--lemon" aria-labelledby="strip-title">
    <div class="panel__inner">
        <div class="section-head">
            <h2 id="strip-title"><?= e(__('explore.strip_title')) ?></h2>
            <p class="lede"><?= e(__('explore.strip_lede')) ?></p>
        </div>
        <ul class="walk-strip">
            <?php foreach (['12384636' => ['sea', 'pink'], '1187520' => ['old', 'sky'], '34593699' => ['park', 'mint'], '20158423' => ['snow', 'lemon']] as $id => [$k, $tone]): ?>
                <li class="walk-strip__item">
                    <figure class="snap"><?= $photo((string) $id, __('explore.photo_' . $id), true, '(max-width: 560px) 92vw, (max-width: 1100px) 46vw, 300px') ?></figure>
                    <p class="sticker sticker--<?= $tone ?>"><?= e(__('explore.strip_' . $k)) ?></p>
                </li>
            <?php endforeach; ?>
        </ul>
    </div>
</section>

<section class="panel panel--mint explore-lists">
    <div class="panel__inner">
        <section class="city-battle" aria-labelledby="battle-h">
            <h2 class="explore__section" id="battle-h"><span class="explore__emoji" aria-hidden="true">🏆</span> <?= e(__('explore.cities_rank_section', ['month' => __('month.' . (int) substr($cityRanking['month'], 5, 2))])) ?></h2>
            <?php if ($cityRanking['cities']): ?>
                <ol class="city-list">
                    <?php foreach (array_slice($cityRanking['cities'], 0, 5) as $r): ?>
                        <li>
                            <a class="city-list__link" href="<?= e(url('/explore/' . $r['city']['slug'])) ?>">
                                <strong><?= $r['rank'] <= 3 ? ['', '🥇', '🥈', '🥉'][$r['rank']] : '#' . (int) $r['rank'] ?> <?= e(city_name($r['city'])) ?></strong>
                                <span><?= e(__('explore.cities_rank_line', ['km' => number_format($r['km'], 1, $thousands === '.' ? ',' : '.', $thousands), 'n' => $r['walkers']])) ?></span>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ol>
            <?php else: ?>
                <p class="city-note"><?= e(__('explore.cities_rank_empty', ['k' => $cityRanking['min_walkers']])) ?></p>
            <?php endif; ?>
            <p class="city-note"><a href="<?= e(url('/explore/ranking')) ?>"><?= e(__('explore.cities_rank_more')) ?> →</a></p>
        </section>

        <?php if ($featured): ?>
            <h2 class="explore__section"><span class="explore__emoji" aria-hidden="true">⭐</span> <?= e(__('explore.featured_heading')) ?></h2>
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

        <h2 class="explore__section"><span class="explore__emoji" aria-hidden="true">🌍</span> <?= e(__('explore.countries_heading')) ?></h2>
        <ul class="country-list">
            <?php foreach ($countries as $co): ?>
                <li>
                    <a class="country-list__link" href="<?= e(url('/explore/country/' . strtolower($co['code']))) ?>">
                        <span class="country-list__code" aria-hidden="true"><?= e($co['code']) ?></span>
                        <strong><?= e(city_name($co)) ?></strong>
                        <span class="country-list__count"><?= e((int) $co['cities'] === 1 ? __('explore.cities_one') : __('explore.cities_count', ['n' => (int) $co['cities']])) ?></span>
                    </a>
                </li>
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
