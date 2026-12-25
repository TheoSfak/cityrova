<?php
/** @var string $token */
/** @var bool $valid */
/** @var bool $done */
/** @var array $errors */
$min = (int) config('auth.password_min', 10);
?>
<section class="panel panel--mint form-panel">
    <div class="panel__inner split form-split">
<div class="form-page">
    <h1><?= e(__('web.reset_title')) ?></h1>
    <?php if ($done): ?>
        <p class="sticker sticker--lemon form-sticker" aria-hidden="true">🎉 <?= e(__('web.sticker_password_saved')) ?></p>
        <div class="notice" role="status">
            <p><strong><?= e(__('web.reset_done_strong')) ?></strong> <?= e(__('web.reset_done')) ?></p>
        </div>
        <p><a class="button" href="<?= e(url('/app/login')) ?>"><?= e(__('site.nav_login')) ?></a></p>
    <?php elseif (!$valid): ?>
        <div class="notice notice--error" role="alert">
            <p><strong><?= e(__('web.link_invalid_strong')) ?></strong> <?= e(__('web.link_invalid')) ?></p>
        </div>
        <p><a class="button" href="<?= e(url('/forgot-password')) ?>"><?= e(__('web.request_new_link')) ?></a></p>
    <?php else: ?>
        <form class="form" method="post" action="<?= e(url('/reset-password')) ?>" novalidate>
            <?= \Cityrova\Core\Csrf::field() ?>
            <input type="hidden" name="token" value="<?= e($token) ?>">
            <div class="field<?= isset($errors['password']) ? ' field--invalid' : '' ?>">
                <label for="password"><?= e(__('web.new_password')) ?></label>
                <input id="password" name="password" type="password" autocomplete="new-password" minlength="<?= $min ?>" required>
                <span class="field__hint"><?= e(__('web.min_chars', ['n' => $min])) ?></span>
                <?php if (isset($errors['password'])): ?><span class="field__error"><?= e($errors['password']) ?></span><?php endif; ?>
            </div>
            <div class="field<?= isset($errors['password_confirmation']) ? ' field--invalid' : '' ?>">
                <label for="password_confirmation"><?= e(__('web.repeat_password')) ?></label>
                <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" required>
                <?php if (isset($errors['password_confirmation'])): ?><span class="field__error"><?= e($errors['password_confirmation']) ?></span><?php endif; ?>
            </div>
            <button class="button" type="submit"><?= e(__('web.save_password')) ?></button>
        </form>
    <?php endif; ?>
</div>
        <?= \Cityrova\Core\View::partial('site/_form_stage', ['emoji' => '🔐', 'steps' => [__('web.steps_forgot_1'), __('web.steps_forgot_2'), __('web.steps_forgot_3')], 'here' => $done || $valid ? 3 : 1]) ?>
    </div>
</section>
