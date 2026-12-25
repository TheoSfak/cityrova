<?php
/** @var array $route a team curated route from CuratedRouteService */
/** @var string $playUrl */
use Cityrova\Modules\Walk\Geo;
use Cityrova\Support\RouteSvg;

$pieces = array_map([Geo::class, 'decode'], $route['polyline']);
$svg = RouteSvg::project($pieces, 640, 440, 36);
$minutes = (int) ($route['estimated_minutes'] ?? 0);
$time = $minutes >= 60 ? intdiv($minutes, 60) . ':' . str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT) : (string) $minutes;
$stickers = [['🗺️', __('public.km', ['n' => number_format($route['distance_meters'] / 1000, 1, ',', '.')]), 'lemon'], ['⛰️', __('difficulty.' . $route['difficulty']), 'mint']];
?>
<div class="panel panel--sky shared-panel">
<div class="panel__inner">
<section class="profile route-page">
    <div class="profile__card">
        <?= \Cityrova\Core\View::partial('public/_stickers', ['stickers' => $stickers]) ?>
        <p class="route-page__kicker"><?= e(__('public.curated_kicker')) ?><?= $route['city'] ? ' · <a href="' . e(url('/explore/' . $route['city']['slug'])) . '">' . e(city_name($route['city'])) . '</a>' : '' ?></p>
        <h1 class="profile__name"><?= e($route['title']) ?></h1>
        <p class="walk__organizer"><span><?= e(__('explore.by_team')) ?></span></p>
        <?php if ($route['description']): ?>
            <p class="walk__description"><?= nl2br(e($route['description'])) ?></p>
        <?php endif; ?>
        <a class="play-button" href="<?= e($playUrl) ?>">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 2.8v18.4c0 .5.5.8.9.6l10.4-9.8L4.9 2.2c-.4-.2-.9.1-.9.6Z" fill="#fff"/><path d="m15.3 12 3 2.8 2.9-1.6c.7-.4.7-1.4 0-1.8L18.3 9.8 15.3 12Z" fill="#F2C230"/></svg>
            <span><small><?= e(__('public.route_view_in_app')) ?></small> <?= e(__('public.open_app')) ?></span>
        </a>
        <?= \Cityrova\Core\View::partial('site/_open_web', ['open' => page_path()]) ?>
    </div>
    <div class="profile__feed">
        <figure class="route-map">
            <svg viewBox="0 0 640 440" role="img" aria-label="<?= e(__('public.route_map_label', ['title' => $route['title']])) ?>">
                <rect width="640" height="440" class="route-map__land"/>
                <?php foreach ($svg['paths'] as $d): ?><path d="<?= e($d) ?>" class="route-map__casing"/><?php endforeach; ?>
                <?php foreach ($svg['paths'] as $d): ?><path d="<?= e($d) ?>" class="route-map__line"/><?php endforeach; ?>
                <?php if ($svg['start']): ?>
                    <circle cx="<?= $svg['start']['x'] ?>" cy="<?= $svg['start']['y'] ?>" r="7" class="route-map__end"/>
                    <circle cx="<?= $svg['end']['x'] ?>" cy="<?= $svg['end']['y'] ?>" r="7" class="route-map__end route-map__end--finish"/>
                <?php endif; ?>
            </svg>
            <figcaption><?= e(__('public.curated_full_note')) ?></figcaption>
        </figure>
        <dl class="route-stats">
            <div><dt><?= e(__('public.route_distance')) ?></dt><dd><?= e(number_format($route['distance_meters'] / 1000, 2, ',', '.')) ?> <small>km</small></dd></div>
            <?php if ($minutes): ?>
                <div><dt><?= e(__('public.curated_estimated')) ?></dt><dd><?= e($time) ?> <small><?= $minutes >= 60 ? 'h' : 'min' ?></small></dd></div>
            <?php endif; ?>
            <div><dt><?= e(__('public.curated_difficulty')) ?></dt><dd class="route-stats__word"><?= e(__('difficulty.' . $route['difficulty'])) ?></dd></div>
        </dl>
        <?php if (!empty($route['photos'])): ?>
            <h2><?= e(__('public.curated_photos')) ?></h2>
            <ol class="route-moments">
                <?php foreach ($route['photos'] as $p): ?>
                    <li>
                        <img src="<?= e($p['url']) ?>" alt="<?= e($p['caption'] ?? '') ?>" loading="lazy" width="<?= (int) ($p['width'] ?? 480) ?>" height="<?= (int) ($p['height'] ?? 360) ?>">
                        <?php if ($p['caption']): ?><p><span class="route-moments__caption"><?= e($p['caption']) ?></span></p><?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ol>
        <?php endif; ?>
    </div>
</section>
</div>
</div>
<?= \Cityrova\Core\View::partial('site/_download', ['playUrl' => $playUrl, 'qrSvg' => $qrSvg]) ?>
