<?php /** @var ?string $error */ /** @var string $email */ ?>
<main class="login">
    <p class="login__brand">CITYROVA <span>admin</span></p>
    <h1><?= e(__('admin.login_title')) ?></h1>
    <?php if ($error): ?><p class="alert alert--error" role="alert"><?= e($error) ?></p><?php endif; ?>
    <form method="post" action="<?= e(url('/admin/login')) ?>" class="stack">
        <?= \Cityrova\Core\Csrf::field() ?>
        <label>Email<input type="email" name="email" value="<?= e($email) ?>" autocomplete="username" required autofocus></label>
        <label><?= e(__('admin.password')) ?><input type="password" name="password" autocomplete="current-password" required></label>
        <button type="submit" class="btn"><?= e(__('admin.login')) ?></button>
    </form>
</main>
