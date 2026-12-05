<?php /** @var int $status */ /** @var string $message */ ?>
<div class="error-page">
    <p class="error-page__code"><?= (int) $status ?></p>
    <h1><?= e($message) ?></h1>
    <p><a class="button" href="<?= e(url('/')) ?>"><?= e(__('site.back_home')) ?></a></p>
</div>
