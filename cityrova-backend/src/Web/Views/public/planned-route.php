<?php
/** @var array $route a shared drawn route from PlannedRouteService::publicBySlug */
/** @var string $playUrl */
/** @var ?array $tour its published walking tour, if any (TourService::publicForRoute) */
/** @var ?array $here the stop whose QR code was scanned (?stop=N), if any */
$here ??= null;
use Cityrova\Modules\Walk\Geo;
use Cityrova\Support\RouteSvg;

$svg = RouteSvg::project([Geo::decode($route['polyline'])], 640, 440, 36);
$minutes = max(1, (int) round($route['estimated_seconds'] / 60));
$time = $minutes >= 60 ? intdiv($minutes, 60) . ':' . str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT) : (string) $minutes;
$km = number_format($route['distance_meters'] / 1000, 1, ',', '.');
$stickers = array_values(array_filter([
    ['🗺️', __('public.km', ['n' => $km]), 'lemon'],
    ['⏱️', __('og.minutes', ['n' => $minutes]), 'mint'],
    $route['ascent_meters'] ? ['⛰️', '↑ ' . $route['ascent_meters'] . ' m', 'pink'] : null,
]));
?>
<div class="panel panel--sky shared-panel">
<div class="panel__inner">
<section class="profile route-page">
    <div class="profile__card">
        <?= \Cityrova\Core\View::partial('public/_stickers', ['stickers' => $stickers]) ?>
        <p class="route-page__kicker"><?= e($tour ? __('public.tour_kicker') : __('public.plan_kicker')) ?><?= $route['city'] ? ' · <a href="' . e(url('/explore/' . $route['city']['slug'])) . '">' . e(city_name($route['city'])) . '</a>' : '' ?></p>
        <h1 class="profile__name"><?= e($tour['title'] ?? $route['title']) ?></h1>
        <p class="walk__organizer"><span><?= e($tour ? __('public.tour_by', ['name' => $tour['author']['display_name'] ?? '']) : __('public.plan_by', ['name' => $route['author']['display_name'] ?? ''])) ?></span></p>
        <?php if ($here): ?>
            <div class="tour-here" role="status">
                <p class="tour-here__kicker">📍 <?= e(__('public.tour_here_kicker', ['n' => $here['position']])) ?></p>
                <p class="tour-here__title"><?= e($here['title']) ?></p>
                <p><?= e(__('public.tour_here_text')) ?></p>
            </div>
        <?php endif; ?>
        <?php if ($tour && $tour['intro']): ?><p class="tour-intro"><?= nl2br(e($tour['intro'])) ?></p><?php endif; ?>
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
                <?php foreach ($svg['paths'] as $d): ?><path d="<?= e($d) ?>" class="route-map__line route-map__line--plan"/><?php endforeach; ?>
                <?php if ($svg['start']): ?>
                    <circle cx="<?= $svg['start']['x'] ?>" cy="<?= $svg['start']['y'] ?>" r="7" class="route-map__end"/>
                    <circle cx="<?= $svg['end']['x'] ?>" cy="<?= $svg['end']['y'] ?>" r="7" class="route-map__end route-map__end--finish"/>
                <?php endif; ?>
            </svg>
            <figcaption><?= e(__('public.plan_note')) ?><?= $route['follows_streets'] ? '' : ' ' . e(__('public.plan_straight')) ?></figcaption>
        </figure>
        <dl class="route-stats">
            <div><dt><?= e(__('public.route_distance')) ?></dt><dd><?= e(number_format($route['distance_meters'] / 1000, 2, ',', '.')) ?> <small>km</small></dd></div>
            <div><dt><?= e(__('public.curated_estimated')) ?></dt><dd><?= e($time) ?> <small><?= $minutes >= 60 ? 'h' : 'min' ?></small></dd></div>
            <?php if ($route['ascent_meters']): ?>
                <div><dt><?= e(__('public.plan_ascent')) ?></dt><dd><?= (int) $route['ascent_meters'] ?> <small>m</small></dd></div>
            <?php endif; ?>
        </dl>
        <?php if ($tour): ?>
            <section class="tour-stops">
                <h2><?= e(__('public.tour_stops', ['n' => count($tour['stops'])])) ?></h2>
                <ol><?php foreach ($tour['stops'] as $s): ?><li id="stop-<?= (int) $s['position'] ?>"<?= $here && $here['position'] === $s['position'] ? ' class="is-here" aria-current="location"' : '' ?>><span aria-hidden="true"><?= $here && $here['position'] === $s['position'] ? '📍' : '🔒' ?></span> <?= e($s['title']) ?></li><?php endforeach; ?></ol>
                <p><?= e(__('public.tour_locked')) ?></p>
            </section>
        <?php endif; ?>
    </div>
</section>
</div>
</div>
<?= \Cityrova\Core\View::partial('site/_download', ['playUrl' => $playUrl, 'qrSvg' => $qrSvg]) ?>
