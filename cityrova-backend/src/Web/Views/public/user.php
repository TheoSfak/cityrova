<?php
/** @var array $profile */
/** @var array $posts */
/** @var string $playUrl */
$initial = mb_strtoupper(mb_substr((string) $profile['display_name'], 0, 1));
$stickers = array_values(array_filter([$profile["city"] ? ["📍", city_name($profile["city"]), "pink"] : null, ["👟", __("public.sticker_walked"), "sky"]]));
?>
<div class="panel panel--lemon shared-panel">
<div class="panel__inner">
<section class="profile profile--user">
    <div class="profile__card">
        <?= \Cityrova\Core\View::partial('public/_stickers', ['stickers' => $stickers]) ?>
        <?php if ($profile['avatar_url']): ?>
            <img class="profile__avatar" src="<?= e($profile['avatar_url']) ?>" alt="" width="112" height="112">
        <?php else: ?>
            <span class="profile__avatar profile__avatar--letter" aria-hidden="true"><?= e($initial) ?></span>
        <?php endif; ?>
        <h1 class="profile__name"><?= e($profile['display_name']) ?></h1>
        <p class="profile__handle">@<?= e($profile['username']) ?><?= $profile['city'] ? ' · ' . e(city_name($profile['city'])) : '' ?></p>
        <?php if ($profile['bio']): ?><p class="profile__bio"><?= nl2br(e($profile['bio'])) ?></p><?php endif; ?>
        <dl class="profile__counts">
            <div><dt><?= e(__('public.followers')) ?></dt><dd><?= (int) $profile['counts']['followers'] ?></dd></div>
            <div><dt><?= e(__('public.following')) ?></dt><dd><?= (int) $profile['counts']['following'] ?></dd></div>
            <div><dt><?= e(__('public.posts')) ?></dt><dd><?= (int) $profile['counts']['posts'] ?></dd></div>
        </dl>
        <a class="play-button" href="<?= e($playUrl) ?>">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 2.8v18.4c0 .5.5.8.9.6l10.4-9.8L4.9 2.2c-.4-.2-.9.1-.9.6Z" fill="#fff"/><path d="m15.3 12 3 2.8 2.9-1.6c.7-.4.7-1.4 0-1.8L18.3 9.8 15.3 12Z" fill="#F2C230"/></svg>
            <span><small><?= e(__('public.follow_in_app')) ?></small> <?= e(__('public.open_app')) ?></span>
        </a>
    </div>
    <div class="profile__feed">
        <h2><?= e(__('public.recent_posts')) ?></h2>
        <?php if (!$posts): ?>
            <?= \Cityrova\Core\View::partial('public/_empty', ['emoji' => '👟', 'text' => __('public.no_public_posts', ['name' => $profile['display_name']])]) ?>
        <?php else: ?>
            <ul class="feed">
                <?php foreach ($posts as $post): ?><?= \Cityrova\Core\View::partial('public/_post', ['post' => $post]) ?><?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>
</section>
</div>
</div>
<?= \Cityrova\Core\View::partial('site/_download', ['playUrl' => $playUrl, 'qrSvg' => $qrSvg, 'credit' => false]) ?>
