<?php
/** @var array $route */
/** @var string $routeTitle */
/** @var string $playUrl */
use Cityrova\Modules\Walk\Geo;
use Cityrova\Support\Dates;
use Cityrova\Support\RouteSvg;

$author = $route['author'];
$initial = mb_strtoupper(mb_substr((string) ($author['display_name'] ?? ''), 0, 1));
$pieces = array_map([Geo::class, 'decode'], $route['polyline_shareable']);
$pinned = array_values(array_filter($route['moments'], static fn ($m) => $m['pin'] !== null));
$svg = RouteSvg::project($pieces, 640, 440, 36, array_map(static fn ($m) => $m['pin'], $pinned));
$minutes = (int) round($route['duration_seconds'] / 60);
$time = $minutes >= 60 ? intdiv($minutes, 60) . ':' . str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT) : (string) $minutes;
$pace = $route['average_pace_sec_per_km'];
$stickers = array_values(array_filter([["🗺️", __("public.km", ["n" => number_format($route["distance_meters"] / 1000, 1, ",", ".")]), "lemon"], ["⏱️", $time . " " . ($minutes >= 60 ? "h" : "min"), "pink"]]));
?>
<div class="panel panel--sky shared-panel">
<div class="panel__inner">
<section class="profile route-page">
    <div class="profile__card">
        <?= \Cityrova\Core\View::partial('public/_stickers', ['stickers' => $stickers]) ?>
        <p class="route-page__kicker"><?= !empty($route['curated']) ? e(__('public.curated_kicker')) . ' · ' : '' ?><?= e(Dates::full($route['started_at'], $route['city']['timezone'] ?? null)) ?><?= $route['city'] ? ' · ' . e(\Cityrova\Modules\City\CityService::label($route['city'])) : '' ?></p>
        <h1 class="profile__name"><?= e($routeTitle) ?></h1>
        <p class="walk__organizer">
            <?php if (!empty($author['avatar_url'])): ?>
                <img class="avatar avatar--img" src="<?= e($author['avatar_url']) ?>" alt="" width="36" height="36">
            <?php else: ?>
                <span class="avatar" aria-hidden="true"><?= e($initial) ?></span>
            <?php endif; ?>
            <span><?= e(__('public.route_by')) ?> <a href="<?= e(absolute_url('/@' . $author['username'])) ?>"><strong><?= e($author['display_name']) ?></strong></a></span>
        </p>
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
            <svg viewBox="0 0 640 440" role="img" aria-label="<?= e(__('public.route_map_label', ['title' => $routeTitle])) ?>">
                <rect width="640" height="440" class="route-map__land"/>
                <?php foreach ($svg['paths'] as $d): ?>
                    <path d="<?= e($d) ?>" class="route-map__casing"/>
                <?php endforeach; ?>
                <?php foreach ($svg['paths'] as $d): ?>
                    <path d="<?= e($d) ?>" class="route-map__line"/>
                <?php endforeach; ?>
                <?php if ($svg['start']): ?>
                    <circle cx="<?= $svg['start']['x'] ?>" cy="<?= $svg['start']['y'] ?>" r="7" class="route-map__end"/>
                    <circle cx="<?= $svg['end']['x'] ?>" cy="<?= $svg['end']['y'] ?>" r="7" class="route-map__end route-map__end--finish"/>
                <?php endif; ?>
                <?php foreach ($svg['pins'] as $i => $p): ?>
                    <g class="route-map__pin" transform="translate(<?= $p['x'] ?> <?= $p['y'] ?>)">
                        <circle r="11"/><text y="4" text-anchor="middle"><?= $i + 1 ?></text>
                    </g>
                <?php endforeach; ?>
            </svg>
            <figcaption><?= e(__('public.route_masked_note')) ?></figcaption>
        </figure>
        <dl class="route-stats">
            <div><dt><?= e(__('public.route_distance')) ?></dt><dd><?= e(number_format($route['distance_meters'] / 1000, 2, ',', '.')) ?> <small>km</small></dd></div>
            <div><dt><?= e(__('public.route_time')) ?></dt><dd><?= e($time) ?> <small><?= $minutes >= 60 ? 'h' : 'min' ?></small></dd></div>
            <?php if ($pace): ?>
                <div><dt><?= e(__('public.route_pace')) ?></dt><dd><?= intdiv($pace, 60) ?>'<?= str_pad((string) ($pace % 60), 2, '0', STR_PAD_LEFT) ?>" <small>/km</small></dd></div>
            <?php endif; ?>
            <?php if (!empty($route['curated'])): ?>
                <div><dt><?= e(__('public.curated_difficulty')) ?></dt><dd class="route-stats__word"><?= e(__('difficulty.' . $route['curated']['difficulty'])) ?></dd></div>
            <?php endif; ?>
        </dl>
        <?php if ($route['moments']): ?>
            <h2><?= e(__('public.route_moments')) ?></h2>
            <ol class="route-moments">
                <?php $n = 0; foreach ($route['moments'] as $m): ?>
                    <li>
                        <?php if ($m['photo'] && $m['photo']['thumb_url']): ?>
                            <img src="<?= e($m['photo']['url']) ?>" alt="<?= e($m['caption'] ?? '') ?>" loading="lazy" width="<?= (int) ($m['photo']['width'] ?? 480) ?>" height="<?= (int) ($m['photo']['height'] ?? 360) ?>">
                        <?php endif; ?>
                        <p>
                            <?php if ($m['pin'] !== null): ?><b class="route-moments__num"><?= ++$n ?></b><?php endif; ?>
                            <?php if ($m['vibe_tag']): ?><span class="chip"><?= e(__('vibe.' . $m['vibe_tag'])) ?></span><?php endif; ?>
                            <?php if ($m['caption']): ?><span class="route-moments__caption"><?= e($m['caption']) ?></span><?php endif; ?>
                        </p>
                    </li>
                <?php endforeach; ?>
            </ol>
        <?php endif; ?>
        <?php if (!empty($route['curated']['photos'])): ?>
            <h2><?= e(__('public.curated_photos')) ?></h2>
            <ol class="route-moments">
                <?php foreach ($route['curated']['photos'] as $p): ?>
                    <li><img src="<?= e($p['url']) ?>" alt="<?= e($p['caption'] ?? '') ?>" loading="lazy" width="<?= (int) ($p['width'] ?? 480) ?>" height="<?= (int) ($p['height'] ?? 360) ?>"></li>
                <?php endforeach; ?>
            </ol>
        <?php endif; ?>
    </div>
</section>
</div>
</div>
<?= \Cityrova\Core\View::partial('site/_download', ['playUrl' => $playUrl, 'qrSvg' => $qrSvg]) ?>
