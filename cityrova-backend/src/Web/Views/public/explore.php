<?php
/** @var array $city */
/** @var array $heatmap */
/** @var array $routes */
/** @var array $mapData */
/** @var string $playUrl */
/** @var array $month LeaderboardService::cityMonth() */
/** @var array $ranking LeaderboardService::city() */
/** @var ?array $cityRank CityRankingService::positionOf(): the city against the others this month */
/** @var list<array> $tours */
/** @var list<array> $events */
$zone = $city['timezone'] ?? null;
$num = static fn (int|float $n, int $d = 0): string => number_format((float) $n, $d, ',', '.');
$tourCard = static function (array $t): string {
    ob_start(); ?>
    <li><a href="<?= e($t['web_url']) ?>">
        <?php if ($t['cover']['thumb_url'] ?? null): ?><img src="<?= e($t['cover']['thumb_url']) ?>" alt="" width="72" height="72" loading="lazy"><?php else: ?><span class="profile-tours__ph" aria-hidden="true">🎧</span><?php endif; ?>
        <span><strong><?= e($t['title']) ?></strong>
            <small><?= e(implode(' · ', array_filter([
                $t['route'] ? number_format($t['route']['distance_meters'] / 1000, 1, ',', '') . ' km' : null,
                __('public.tour_stop_count', ['n' => $t['stop_count']]),
                $t['rating']['average'] ? '★ ' . str_replace('.', ',', (string) $t['rating']['average']) : null,
                isset($t['completed_this_month']) ? __('explore.tour_of_month_count', ['n' => $t['completed_this_month']]) : null,
            ]))) ?></small></span>
    </a></li>
    <?php return (string) ob_get_clean();
};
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
    <section class="city-month" aria-labelledby="city-month-h">
        <h2 class="explore__section" id="city-month-h"><span class="explore__emoji" aria-hidden="true">📅</span> <?= e(__('explore.month_heading')) ?></h2>
        <ul class="city-stats">
            <?php if ($month['km'] !== null): ?>
                <li><strong><?= e($num($month['km'])) ?></strong> <?= e(__('explore.month_km')) ?></li>
                <li><strong><?= e($num($month['walkers'])) ?></strong> <?= e(__('explore.month_walkers')) ?></li>
            <?php endif; ?>
            <li><strong><?= e($num($month['group_walks'])) ?></strong> <?= e(__('explore.month_group_walks')) ?></li>
        </ul>
        <?php if ($month['km'] === null): ?><p class="city-note"><?= e(__('explore.month_quiet', ['k' => \Cityrova\Modules\City\LeaderboardService::MIN_WALKERS])) ?></p><?php endif; ?>
        <p class="city-note">🏙️ <?= e($cityRank
            ? __('explore.cities_rank_city_pos', ['rank' => $cityRank['rank'], 'of' => $cityRank['of']])
            : __('explore.cities_rank_city_out', ['k' => \Cityrova\Modules\City\CityRankingService::MIN_WALKERS])) ?>
            <a href="<?= e(url('/explore/ranking')) ?>"><?= e(__('explore.cities_rank_link')) ?> →</a></p>
    </section>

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

    <section class="city-ranking" id="ranking" aria-labelledby="ranking-h">
        <h2 class="explore__section" id="ranking-h"><span class="explore__emoji" aria-hidden="true">🏆</span> <?= e(__($ranking['period'] === 'all' ? 'explore.ranking_heading_all' : 'explore.ranking_heading')) ?></h2>
        <nav class="city-ranking__tabs" aria-label="<?= e(__('explore.ranking_period')) ?>">
            <a href="<?= e(url('/explore/' . $city['slug'])) ?>#ranking"<?= $ranking['period'] === 'month' ? ' aria-current="page"' : '' ?>><?= e(__('explore.ranking_month')) ?></a>
            <a href="<?= e(url('/explore/' . $city['slug']) . '?board=all') ?>#ranking"<?= $ranking['period'] === 'all' ? ' aria-current="page"' : '' ?>><?= e(__('explore.ranking_all')) ?></a>
        </nav>
        <?php if (!$ranking['published']): ?>
            <?= \Cityrova\Core\View::partial('public/_empty', ['emoji' => '🏆', 'text' => __('explore.ranking_empty', ['k' => $ranking['min_walkers']])]) ?>
        <?php else: ?>
            <div class="city-ranking__table">
            <table>
                <thead><tr>
                    <th scope="col">#</th><th scope="col"><?= e(__('explore.ranking_name')) ?></th>
                    <th scope="col" class="num">km</th><th scope="col" class="num"><?= e(__('explore.ranking_walks')) ?></th><th scope="col" class="num"><?= e(__('explore.ranking_points')) ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($ranking['top'] as $r): ?>
                    <tr<?= $r['rank'] <= 3 ? ' class="is-podium"' : '' ?>>
                        <td class="city-ranking__rank"><?= $r['rank'] <= 3 ? ['', '🥇', '🥈', '🥉'][$r['rank']] : (int) $r['rank'] ?></td>
                        <td><?= e($r['name']) ?></td>
                        <td class="num"><?= e($num($r['km'], 1)) ?></td>
                        <td class="num"><?= (int) $r['walks'] ?></td>
                        <td class="num"><?= e($num($r['points'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        <?php endif; ?>
        <p class="city-note"><?= e(__('explore.ranking_join')) ?></p>
    </section>

    <?php if ($month['tour'] || $tours): ?>
    <section class="city-tours" aria-labelledby="city-tours-h">
        <h2 class="explore__section" id="city-tours-h"><span class="explore__emoji" aria-hidden="true">🎧</span> <?= e(__('explore.tours_heading')) ?></h2>
        <?php if ($month['tour']): ?>
            <p class="city-tours__label"><?= e(__('explore.tour_of_month')) ?></p>
            <ul class="profile-tours city-tours__best"><?= $tourCard($month['tour']) ?></ul>
        <?php endif; ?>
        <?php $rest = array_filter($tours, static fn (array $t): bool => !$month['tour'] || (int) $t['id'] !== (int) $month['tour']['id']); ?>
        <?php if ($rest): ?><ul class="profile-tours"><?php foreach ($rest as $t) { echo $tourCard($t); } ?></ul><?php endif; ?>
    </section>
    <?php endif; ?>

    <section class="city-events" aria-labelledby="city-events-h">
        <h2 class="explore__section" id="city-events-h"><span class="explore__emoji" aria-hidden="true">👟</span> <?= e(__('explore.events_heading')) ?></h2>
        <?php if (!$events): ?>
            <?= \Cityrova\Core\View::partial('public/_empty', ['emoji' => '👟', 'text' => __('explore.events_empty')]) ?>
        <?php else: ?>
            <ul class="city-events__list">
                <?php foreach ($events as $ev): ?>
                    <li><a href="<?= e($ev['web_url']) ?>">
                        <time datetime="<?= e($ev['starts_at']) ?>"><?= e(\Cityrova\Support\Dates::full($ev['starts_at'], $zone)) ?></time>
                        <strong><?= e($ev['title']) ?></strong>
                        <small><?= e(implode(' · ', array_filter([$ev['meeting_point']['label'] ?? null, __('explore.event_going', ['n' => $ev['participant_count']])]))) ?></small>
                    </a></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>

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
