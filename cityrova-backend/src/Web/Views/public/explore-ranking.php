<?php
/** @var array $ranking CityRankingService::ranking() */
/** @var ?array $country the country kept, or null for all */
/** @var list<array> $countries countries with a city in this month's ranking */
/** @var ?array $winner CityRankingService::lastWinner() */
$el = \Cityrova\Core\Lang::locale() === 'el';
$num = static fn (int|float $n, int $d = 0): string => number_format((float) $n, $d, $el ? ',' : '.', $el ? '.' : ',');
$monthName = static fn (string $ym): string => __('month.' . (int) substr($ym, 5, 2));
$link = static function (string $sort, ?array $co): string {
    return url('/explore/ranking', array_filter(['sort' => $sort === 'avg' ? 'avg' : null, 'country' => $co ? strtolower($co['code']) : null])) . '#ranking';
};
$cities = $ranking['cities'];
$n = count($cities);
$sortedBy = $ranking['sort'];
?>
<section class="panel panel--sea page-hero" aria-labelledby="page-title">
    <div class="panel__inner">
        <p class="page-hero__crumb"><a href="<?= e(url('/explore')) ?>">‹ <?= e(__('explore.index_title')) ?></a></p>
        <h1 id="page-title"><?= e(__('explore.cities_rank_title')) ?></h1>
        <p class="lede"><?= e(__('explore.cities_rank_lede')) ?></p>
        <ul class="page-hero__stickers">
            <li class="sticker sticker--lemon">📅 <?= e($monthName($ranking['month'])) ?></li>
            <li class="sticker">🏙️ <?= e($n === 1 ? __('explore.cities_rank_count_one') : __('explore.cities_rank_count', ['n' => $n])) ?></li>
            <?php if ($winner): ?>
                <li class="sticker sticker--pink">🏆 <?= e(__('explore.cities_rank_winner', ['city' => city_name($winner['city'])])) ?></li>
            <?php endif; ?>
        </ul>
    </div>
</section>

<section class="panel panel--mint explore-lists">
<div class="panel__inner">
    <section class="city-ranking" id="ranking" aria-labelledby="ranking-h">
        <h2 class="explore__section" id="ranking-h"><span class="explore__emoji" aria-hidden="true">🏆</span> <?= e(__('explore.cities_rank_section', ['month' => $monthName($ranking['month'])])) ?><?= $country ? ' · ' . e(city_name($country)) : '' ?></h2>
        <nav class="city-ranking__tabs" aria-label="<?= e(__('explore.cities_rank_order')) ?>">
            <a href="<?= e($link('km', $country)) ?>"<?= $sortedBy === 'km' ? ' aria-current="page"' : '' ?>><?= e(__('explore.cities_rank_by_km')) ?></a>
            <a href="<?= e($link('avg', $country)) ?>"<?= $sortedBy === 'avg' ? ' aria-current="page"' : '' ?>><?= e(__('explore.cities_rank_by_avg')) ?></a>
        </nav>
        <?php if (count($countries) > 1 || $country): ?>
            <nav class="city-ranking__tabs city-ranking__tabs--wrap" aria-label="<?= e(__('explore.cities_rank_country')) ?>">
                <a href="<?= e($link($sortedBy, null)) ?>"<?= $country ? '' : ' aria-current="page"' ?>><?= e(__('explore.all_countries')) ?></a>
                <?php foreach ($countries as $co): ?>
                    <a href="<?= e($link($sortedBy, $co)) ?>"<?= $country && $country['code'] === $co['code'] ? ' aria-current="page"' : '' ?>><?= e(city_name($co)) ?></a>
                <?php endforeach; ?>
            </nav>
        <?php endif; ?>

        <?php if (!$cities): ?>
            <?= \Cityrova\Core\View::partial('public/_empty', ['emoji' => '🏙️', 'text' => __('explore.cities_rank_empty', ['k' => $ranking['min_walkers']])]) ?>
        <?php else: ?>
            <div class="city-ranking__table">
            <table>
                <thead><tr>
                    <th scope="col">#</th>
                    <th scope="col"><?= e(__('explore.cities_rank_city')) ?></th>
                    <th scope="col" class="num"<?= $sortedBy === 'km' ? ' aria-sort="descending"' : '' ?>>km</th>
                    <th scope="col" class="num"><?= e(__('explore.cities_rank_walkers')) ?></th>
                    <th scope="col" class="num"<?= $sortedBy === 'avg' ? ' aria-sort="descending"' : '' ?>><?= e(__('explore.cities_rank_avg')) ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($cities as $r): ?>
                    <tr<?= $r['rank'] <= 3 ? ' class="is-podium"' : '' ?>>
                        <td class="city-ranking__rank"><?= $r['rank'] <= 3 ? ['', '🥇', '🥈', '🥉'][$r['rank']] : (int) $r['rank'] ?></td>
                        <td><a href="<?= e(url('/explore/' . $r['city']['slug'])) ?>"><?= e(city_name($r['city'])) ?></a><?php if (!$country && count($countries) > 1): ?> <small class="city-ranking__country"><?= e($r['city']['country_code']) ?></small><?php endif; ?></td>
                        <td class="num"><?= e($num($r['km'], 1)) ?></td>
                        <td class="num"><?= e($num($r['walkers'])) ?></td>
                        <td class="num"><?= e($num($r['km_per_walker'], 1)) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        <?php endif; ?>
        <p class="city-note"><?= e(__('explore.cities_rank_how', ['k' => $ranking['min_walkers']])) ?></p>
        <p class="city-note"><?= e(__('explore.cities_rank_help')) ?></p>
    </section>
</div>
</section>
<?= \Cityrova\Core\View::partial('site/_download', ['playUrl' => $playUrl, 'qrSvg' => $qrSvg, 'credit' => false]) ?>
