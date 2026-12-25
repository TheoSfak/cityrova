<?php /** @var bool $ok */ ?>
<section class="panel panel--sky form-panel">
    <div class="panel__inner split form-split">
<div class="form-page">
    <?php if ($ok): ?>
        <p class="sticker sticker--lemon form-sticker" aria-hidden="true">🎉 <?= e(__('web.sticker_email_confirmed')) ?></p>
        <h1><?= e(__('web.verified_title')) ?></h1>
        <p><?= e(__('web.verified_body')) ?></p>
        <p><a class="button" href="<?= e(\Cityrova\Support\PlayStore::url()) ?>"><?= e(__('web.open_play')) ?></a></p>
        <?= \Cityrova\Core\View::partial('site/_open_web') ?>
    <?php else: ?>
        <h1><?= e(__('web.verify_invalid_title')) ?></h1>
        <p><?= e(__('web.verify_invalid_body')) ?></p>
    <?php endif; ?>
</div>
        <?= \Cityrova\Core\View::partial('site/_form_stage', ['emoji' => $ok ? '💌' : '🔗', 'steps' => $ok
            ? [__('web.steps_verified_1'), __('web.steps_verified_2'), __('web.steps_verified_3')]
            : [__('web.steps_verify_again_1'), __('web.steps_verify_again_2'), __('web.steps_verify_again_3')], 'here' => $ok ? 2 : 1]) ?>
    </div>
</section>
