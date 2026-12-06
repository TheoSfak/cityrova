<?php
/** @var array $r a curated route from CuratedRouteService */
use Cityrova\Modules\Walk\Geo;
use Cityrova\Support\RouteSvg;

$km = number_format($r['distance_meters'] / 1000, 1, ',', '.');
$svg = $r['cover'] ? null : RouteSvg::project(array_map([Geo::class, 'decode'], $r['polyline']), 320, 200, 18);
?>
<li class="curated-card">
    <a class="curated-card__link" href="<?= e($r['web_url']) ?>">
        <?php if ($r['cover']): ?>
            <img class="curated-card__media" src="<?= e($r['cover']['thumb_url'] ?? $r['cover']['url']) ?>" alt="" loading="lazy" width="320" height="200">
        <?php else: ?>
            <svg class="curated-card__media" viewBox="0 0 320 200" aria-hidden="true">
                <rect width="320" height="200" class="route-map__land"/>
                <?php foreach ($svg['paths'] as $d): ?><path d="<?= e($d) ?>" class="route-map__casing"/><?php endforeach; ?>
                <?php foreach ($svg['paths'] as $d): ?><path d="<?= e($d) ?>" class="curated-card__line"/><?php endforeach; ?>
                <?php if ($svg['start']): ?><circle cx="<?= $svg['start']['x'] ?>" cy="<?= $svg['start']['y'] ?>" r="6" class="curated-card__start"/><?php endif; ?>
            </svg>
        <?php endif; ?>
        <span class="curated-card__body">
            <strong class="curated-card__title"><?= e($r['title'] ?: __('public.curated_kicker')) ?></strong>
            <span class="curated-card__meta">
                <?= e($km) ?> km<?php if ($r['estimated_minutes']): ?> · <?= e(__('explore.minutes', ['n' => $r['estimated_minutes']])) ?><?php endif; ?>
                <span class="chip chip--quiet"><?= e(__('difficulty.' . $r['difficulty'])) ?></span>
            </span>
            <span class="curated-card__by"><?= $r['author'] ? e(__('explore.by_user', ['name' => $r['author']['display_name']])) : e(__('explore.by_team')) ?></span>
        </span>
    </a>
</li>
