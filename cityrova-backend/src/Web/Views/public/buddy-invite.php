<?php
/** A Walking Buddy invite opened on the web. @var array $invite @var string $who @var string $playUrl @var string $intentUrl @var string $qrSvg */
$inviter = $invite['inviter'];
$initial = mb_strtoupper(mb_substr($who, 0, 1));
?>
<div class="panel panel--lemon shared-panel">
<div class="panel__inner">
<section class="profile profile--user">
    <div class="profile__card">
        <?= \Cityrova\Core\View::partial('public/_stickers', ['stickers' => [['👟', 'Walking Buddies', 'sky']]]) ?>
        <?php if ($inviter['avatar_url']): ?>
            <img class="profile__avatar" src="<?= e($inviter['avatar_url']) ?>" alt="" width="112" height="112">
        <?php else: ?>
            <span class="profile__avatar profile__avatar--letter" aria-hidden="true"><?= e($initial) ?></span>
        <?php endif; ?>
        <h1 class="profile__name"><?= e(__('buddy_invite.page_title', ['name' => $who])) ?></h1>
        <p class="profile__handle">@<?= e($inviter['username']) ?></p>
        <p class="profile__bio"><?= e(__('buddy_invite.lede')) ?></p>
        <a class="play-button" href="<?= e($playUrl) ?>">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 2.8v18.4c0 .5.5.8.9.6l10.4-9.8L4.9 2.2c-.4-.2-.9.1-.9.6Z" fill="#fff"/><path d="m15.3 12 3 2.8 2.9-1.6c.7-.4.7-1.4 0-1.8L18.3 9.8 15.3 12Z" fill="#F2C230"/></svg>
            <span><small><?= e(__('site.dl_get_it')) ?></small> Google Play</span>
        </a>
        <?= \Cityrova\Core\View::partial('site/_open_web', ['open' => page_path()]) ?>
        <p class="profile__handle" style="margin-top:1rem"><?= e(__('buddy_invite.have_app')) ?>
            <a href="<?= e($intentUrl) ?>"><?= e(__('buddy_invite.open_app')) ?></a></p>
    </div>
    <div class="profile__feed">
        <ol class="invite-steps">
            <li><?= e(__('buddy_invite.step_install')) ?></li>
            <li><?= e(__('buddy_invite.step_tap')) ?></li>
        </ol>
    </div>
</section>
</div>
</div>
<?= \Cityrova\Core\View::partial('site/_download', ['playUrl' => $playUrl, 'qrSvg' => $qrSvg]) ?>
