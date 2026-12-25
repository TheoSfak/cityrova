<?php
/** @var array $event */
/** @var string $playUrl */
use Cityrova\Support\Dates;

$organizer = $event['organizer'];
$initial = mb_strtoupper(mb_substr((string) $organizer['display_name'], 0, 1));
$zone = $event['city']['timezone'] ?? null; // the walk's own city time
$local = Dates::local($event['starts_at'], $zone);
$phaseNote = match ($event['phase']) {
    'cancelled' => __('public.walk_cancelled'),
    'ended' => __('public.walk_ended'),
    'live' => __('public.walk_live'),
    default => null,
};
$facts = [__('public.minutes', ['n' => $event['expected_duration_minutes']])];
if ($event['expected_distance_meters']) {
    $facts[] = __('public.km', ['n' => number_format($event['expected_distance_meters'] / 1000, 1, ',', '.')]);
}
$max = $event['max_participants'];
$stickers = array_values(array_filter([["🚶", __("public.sticker_walk"), "lemon"], $event["phase"] === "live" ? ["🔴", __("public.sticker_live"), "pink"] : ($event["phase"] === "upcoming" && $max !== null && !$event["is_full"] ? ["🎟️", (int) $event["spots_left"] === 1 ? __("public.sticker_spot_one") : __("public.sticker_spots", ["n" => (int) $event["spots_left"]]), "mint"] : null)]));
?>
<div class="panel panel--blush shared-panel">
<div class="panel__inner">
<section class="profile walk">
    <div class="profile__card">
        <?= \Cityrova\Core\View::partial('public/_stickers', ['stickers' => $stickers]) ?>
        <p class="walk-stamp<?= $event['phase'] === 'cancelled' ? ' walk-stamp--off' : '' ?>">
            <span><?= e(Dates::dayName($event['starts_at'], $zone)) ?></span>
            <strong><?= e($local->format('j')) ?></strong>
            <span><?= e(Dates::monthName($event['starts_at'], $zone)) ?> · <?= e($local->format('H:i')) ?></span>
        </p>
        <h1 class="profile__name"><?= e($event['title']) ?></h1>
        <p class="profile__handle"><?= e(__('public.walk_invitation')) ?><?= $event['city'] ? ' · ' . e(\Cityrova\Modules\City\CityService::label($event['city'])) : '' ?><?= $event['club'] ? ' · ' . e($event['club']['name']) : '' ?></p>
        <p class="walk__organizer">
            <?php if ($organizer['avatar_url']): ?>
                <img class="avatar avatar--img" src="<?= e($organizer['avatar_url']) ?>" alt="" width="36" height="36">
            <?php else: ?>
                <span class="avatar" aria-hidden="true"><?= e($initial) ?></span>
            <?php endif; ?>
            <span><?= e(__('public.walk_organizer')) ?> <strong><?= e($organizer['display_name']) ?></strong></span>
        </p>
        <?php if ($phaseNote): ?>
            <p class="walk__phase walk__phase--<?= e($event['phase']) ?>"><?= e($phaseNote) ?></p>
        <?php endif; ?>
        <?php if ($event['phase'] !== 'cancelled'): ?>
            <a class="play-button" href="<?= e($playUrl) ?>">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 2.8v18.4c0 .5.5.8.9.6l10.4-9.8L4.9 2.2c-.4-.2-.9.1-.9.6Z" fill="#fff"/><path d="m15.3 12 3 2.8 2.9-1.6c.7-.4.7-1.4 0-1.8L18.3 9.8 15.3 12Z" fill="#F2C230"/></svg>
                <span><small><?= e(__($event['phase'] === 'upcoming' ? 'public.walk_join_in_app' : 'public.walk_view_in_app')) ?></small> <?= e(__('public.open_app')) ?></span>
            </a>
            <?= \Cityrova\Core\View::partial('site/_open_web', ['open' => page_path()]) ?>
        <?php endif; ?>
    </div>
    <div class="profile__feed">
        <ol class="walk-route">
            <li>
                <span><?= e(__('public.walk_meeting')) ?></span>
                <strong><?= e($event['meeting_point']['label']) ?></strong>
                <small><?= e(__('public.walk_meeting_note')) ?></small>
            </li>
            <li>
                <span><?= e(__('public.walk_when')) ?></span>
                <strong><time datetime="<?= e($event['starts_at']) ?>"><?= e(Dates::full($event['starts_at'], $zone)) ?></time></strong>
            </li>
            <li>
                <span><?= e(__('public.walk_duration')) ?></span>
                <strong><?= e(implode(' · ', $facts)) ?></strong>
                <small><?= e(__('public.walk_pace')) ?>: <?= e(__('public.pace_' . $event['pace'])) ?></small>
            </li>
        </ol>
        <?php if ($event['description']): ?>
            <p class="walk__description"><?= nl2br(e($event['description'])) ?></p>
        <?php endif; ?>
        <div class="walk-spots">
            <p><strong><?= e(__('public.walk_going', ['n' => $event['participant_count']])) ?></strong>
                <?php if ($max !== null): ?>
                    <span><?= $event['is_full'] ? e(__('public.walk_full')) : e(__('public.walk_spots_left', ['n' => $event['spots_left'], 'max' => $max])) ?></span>
                <?php endif; ?>
            </p>
            <?php if ($max !== null): ?>
                <div class="walk-spots__bar" role="presentation"><i style="width: <?= (int) round(min(1, $event['participant_count'] / $max) * 100) ?>%"></i></div>
            <?php endif; ?>
            <?php if ($event['requires_approval']): ?><p class="walk-spots__note"><?= e(__('public.walk_approval')) ?></p><?php endif; ?>
        </div>
    </div>
</section>
</div>
</div>
<?= \Cityrova\Core\View::partial('site/_download', ['playUrl' => $playUrl, 'qrSvg' => $qrSvg]) ?>
