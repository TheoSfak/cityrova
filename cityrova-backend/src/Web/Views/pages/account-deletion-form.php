<?php
/** @var bool $sent */
/** @var array $errors */
/** @var array $old */
/** @var int $graceDays */
?>
<section class="panel panel--blush form-panel">
    <div class="panel__inner split form-split">
<div class="form-page">
    <h1><?= e(__('web.deletion_title')) ?></h1>
    <p><?= e(__('web.deletion_intro')) ?></p>

    <h2><?= e(__('web.deletion_what')) ?></h2>
    <ul class="deletion-list">
        <li><span aria-hidden="true">👤</span><p><?= e(__('web.deletion_item1')) ?></p></li>
        <li><span aria-hidden="true">🗺️</span><p><?= e(__('web.deletion_item2')) ?></p></li>
        <li><span aria-hidden="true">👥</span><p><?= e(__('web.deletion_item3')) ?></p></li>
    </ul>
    <p class="sticker sticker--mint deletion-grace" aria-hidden="true">⏳ <?= e(__('web.deletion_grace_sticker', ['days' => (int) $graceDays])) ?></p>
    <p><?= e(__('web.deletion_grace', ['days' => (int) $graceDays])) ?></p>

    <?php if ($sent): ?>
        <div class="notice" role="status">
            <p><strong><?= e(__('web.check_email')) ?></strong> <?= e(__('web.deletion_sent')) ?></p>
        </div>
    <?php endif; ?>

    <form class="form" method="post" action="<?= e(url('/account-deletion')) ?>" novalidate>
        <?= \Cityrova\Core\Csrf::field() ?>
        <div class="field<?= isset($errors['email']) ? ' field--invalid' : '' ?>">
            <label for="email"><?= e(__('web.deletion_email')) ?></label>
            <input id="email" name="email" type="email" autocomplete="email" required value="<?= e($old['email'] ?? '') ?>"<?= isset($errors['email']) ? ' aria-describedby="email-error" aria-invalid="true"' : '' ?>>
            <?php if (isset($errors['email'])): ?><span class="field__error" id="email-error"><?= e($errors['email']) ?></span><?php endif; ?>
            <span class="field__hint"><?= e(__('web.deletion_hint')) ?></span>
        </div>
        <button class="button" type="submit"><?= e(__('web.deletion_send')) ?></button>
    </form>
</div>
        <?= \Cityrova\Core\View::partial('site/_form_stage', ['emoji' => '🗑️', 'steps' => [__('web.steps_deletion_1'), __('web.steps_deletion_2'), __('web.steps_deletion_3', ['days' => (int) $graceDays])], 'here' => $sent ? 2 : 1]) ?>
    </div>
</section>
