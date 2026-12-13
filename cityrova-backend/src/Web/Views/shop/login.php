<?php
/** @var ?string $error */
/** @var ?string $notice */
/** @var string $email */
/** @var ?string $next */
?>
<?php if ($next): ?>
<section class="card shop__verdict shop__verdict--info">
    <p class="shop__verdict-icon" aria-hidden="true">🔳</p>
    <p class="shop__code"><?= e(substr($next, 0, 4) . ' ' . substr($next, 4)) ?></p>
    <p><?= e(__('shop.login_for_code')) ?></p>
</section>
<?php endif; ?>
<section class="card">
    <h1><?= e(__('shop.login_title')) ?></h1>
    <?php if ($error): ?><p class="shop__result shop__result--bad" role="alert"><?= e($error) ?></p><?php endif; ?>
    <?php if ($notice): ?><p class="shop__result shop__result--ok" role="status"><?= e($notice) ?></p><?php endif; ?>
    <form method="post" action="<?= e(url('/m/login')) ?>" class="stack">
        <?= \Cityrova\Core\Csrf::field() ?>
        <?php if ($next): ?><input type="hidden" name="next" value="<?= e($next) ?>"><?php endif; ?>
        <label><?= e(__('shop.email')) ?> <input type="email" name="email" value="<?= e($email) ?>" autocomplete="username" required></label>
        <label><?= e(__('shop.password')) ?> <input type="password" name="password" autocomplete="current-password" required></label>
        <label class="check"><input type="checkbox" name="remember" value="1" checked> <?= e(__('shop.remember')) ?></label>
        <div class="actions"><button class="btn shop__big" type="submit"><?= e(__('shop.login')) ?></button></div>
    </form>
    <p class="small muted"><?= e(__('shop.login_link_hint')) ?></p>
</section>
<section class="card">
    <details>
        <summary><?= e(__('shop.forgot')) ?></summary>
        <p class="small muted"><?= e(__('shop.forgot_hint')) ?></p>
        <form method="post" action="<?= e(url('/m/forgot')) ?>" class="stack">
            <?= \Cityrova\Core\Csrf::field() ?>
            <label><?= e(__('shop.email')) ?> <input type="email" name="email" value="<?= e($email) ?>" required></label>
            <div class="actions"><button class="btn btn--quiet" type="submit"><?= e(__('shop.forgot_send')) ?></button></div>
        </form>
    </details>
    <p class="small muted"><?= e(__('shop.not_partner')) ?> <a href="<?= e(url('/partners')) ?>"><?= e(__('shop.become_partner')) ?></a></p>
</section>
