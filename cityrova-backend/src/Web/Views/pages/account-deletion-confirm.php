<?php
/** @var string $token */
/** @var bool $valid */
/** @var ?string $scheduledFor */
/** @var int $graceDays */
/** @var string $dateIfConfirmed */
?>
<div class="form-page">
    <h1><?= e(__('web.deletion_title')) ?></h1>

    <?php if ($scheduledFor !== null): ?>
        <div class="notice" role="status">
            <p><strong><?= e(__('web.deletion_scheduled_strong')) ?></strong> <?= e(__('web.deletion_scheduled', ['date' => gmdate('d/m/Y', strtotime($scheduledFor . ' UTC'))])) ?></p>
            <p><?= e(__('web.deletion_change_mind')) ?></p>
        </div>
    <?php elseif (!$valid): ?>
        <div class="notice notice--error" role="alert">
            <p><strong><?= e(__('web.link_invalid_strong')) ?></strong> <?= e(__('web.link_invalid')) ?></p>
        </div>
        <p><a class="button" href="<?= e(url('/account-deletion')) ?>"><?= e(__('web.request_new_link')) ?></a></p>
    <?php else: ?>
        <p><?= e(__('web.deletion_confirm_text', ['days' => (int) $graceDays, 'date' => $dateIfConfirmed])) ?></p>
        <form class="form" method="post" action="<?= e(url('/account-deletion/confirm')) ?>">
            <?= \Cityrova\Core\Csrf::field() ?>
            <input type="hidden" name="token" value="<?= e($token) ?>">
            <button class="button button--danger" type="submit"><?= e(__('web.deletion_confirm_button')) ?></button>
        </form>
    <?php endif; ?>
</div>
