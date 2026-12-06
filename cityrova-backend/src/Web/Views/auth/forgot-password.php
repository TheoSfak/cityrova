<?php
/** @var bool $sent */
/** @var array $errors */
/** @var array $old */
?>
<div class="form-page">
    <h1><?= e(__('web.forgot_title')) ?></h1>
    <p><?= e(__('web.forgot_intro')) ?></p>

    <?php if ($sent): ?>
        <div class="notice" role="status">
            <p><strong><?= e(__('web.check_email')) ?></strong> <?= e(__('web.forgot_sent')) ?></p>
        </div>
    <?php endif; ?>

    <form class="form" method="post" action="<?= e(url('/forgot-password')) ?>" novalidate>
        <?= \Cityrova\Core\Csrf::field() ?>
        <div class="field<?= isset($errors['email']) ? ' field--invalid' : '' ?>">
            <label for="email"><?= e(__('web.email')) ?></label>
            <input id="email" name="email" type="email" autocomplete="email" required value="<?= e($old['email'] ?? '') ?>">
            <?php if (isset($errors['email'])): ?><span class="field__error"><?= e($errors['email']) ?></span><?php endif; ?>
        </div>
        <button class="button" type="submit"><?= e(__('web.send_link')) ?></button>
    </form>
</div>
