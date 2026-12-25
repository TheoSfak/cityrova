<?php
/** @var array $club */
/** @var array $posts */
/** @var string $playUrl */
$initials = mb_strtoupper(mb_substr((string) $club['name'], 0, 2));
$stickers = array_values(array_filter([["👥", (int) $club["member_count"] === 1 ? __("public.sticker_member_one") : __("public.sticker_members", ["n" => (int) $club["member_count"]]), "pink"], [$club["visibility"] === "public" ? "🔓" : "🔒", __($club["visibility"] === "public" ? "public.sticker_open" : "public.sticker_closed"), "lemon"]]));
?>
<div class="panel panel--mint shared-panel">
<div class="panel__inner">
<section class="profile profile--club">
    <div class="profile__card">
        <?= \Cityrova\Core\View::partial('public/_stickers', ['stickers' => $stickers]) ?>
        <?php if ($club['avatar_url']): ?>
            <img class="profile__avatar profile__avatar--club" src="<?= e($club['avatar_url']) ?>" alt="" width="112" height="112">
        <?php else: ?>
            <span class="profile__avatar profile__avatar--club profile__avatar--letter" aria-hidden="true"><?= e($initials) ?></span>
        <?php endif; ?>
        <h1 class="profile__name"><?= e($club['name']) ?></h1>
        <p class="profile__handle"><?= e(__('public.walking_club')) ?><?= $club['city'] ? ' · ' . e(city_name($club['city'])) : '' ?></p>
        <?php if ($club['description']): ?><p class="profile__bio"><?= nl2br(e($club['description'])) ?></p><?php endif; ?>
        <dl class="profile__counts">
            <div><dt><?= e(__('public.members')) ?></dt><dd><?= (int) $club['member_count'] ?></dd></div>
            <div><dt><?= e(__('public.club_type')) ?></dt><dd><?= e($club['visibility'] === 'public' ? __('public.club_open') : __('public.club_closed')) ?></dd></div>
        </dl>
        <a class="play-button" href="<?= e($playUrl) ?>">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 2.8v18.4c0 .5.5.8.9.6l10.4-9.8L4.9 2.2c-.4-.2-.9.1-.9.6Z" fill="#fff"/><path d="m15.3 12 3 2.8 2.9-1.6c.7-.4.7-1.4 0-1.8L18.3 9.8 15.3 12Z" fill="#F2C230"/></svg>
            <span><small><?= e(__('public.join_in_app')) ?></small> <?= e(__('public.open_app')) ?></span>
        </a>
        <?= \Cityrova\Core\View::partial('site/_open_web', ['open' => page_path()]) ?>
    </div>
    <div class="profile__feed">
        <h2><?= e(__('public.club_posts')) ?></h2>
        <?php if ($club['visibility'] !== 'public'): ?>
            <?= \Cityrova\Core\View::partial('public/_empty', ['emoji' => '🔒', 'text' => __('public.club_private_note')]) ?>
        <?php elseif (!$posts): ?>
            <?= \Cityrova\Core\View::partial('public/_empty', ['emoji' => '💬', 'text' => __('public.club_no_posts')]) ?>
        <?php else: ?>
            <ul class="feed">
                <?php foreach ($posts as $post): ?><?= \Cityrova\Core\View::partial('public/_post', ['post' => $post]) ?><?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>
</section>
</div>
</div>
<?= \Cityrova\Core\View::partial('site/_download', ['playUrl' => $playUrl, 'qrSvg' => $qrSvg]) ?>
