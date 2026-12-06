<?php /** @var bool $ok */ ?>
<div class="form-page">
    <?php if ($ok): ?>
        <h1><?= e(__('web.verified_title')) ?></h1>
        <p><?= e(__('web.verified_body')) ?></p>
        <p><a class="button" href="<?= e(\Cityrova\Support\PlayStore::url()) ?>"><?= e(__('web.open_play')) ?></a></p>
    <?php else: ?>
        <h1><?= e(__('web.verify_invalid_title')) ?></h1>
        <p><?= e(__('web.verify_invalid_body')) ?></p>
    <?php endif; ?>
</div>
