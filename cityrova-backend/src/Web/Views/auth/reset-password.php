<?php
/** @var string $token */
/** @var bool $valid */
/** @var bool $done */
/** @var array $errors */
$min = (int) config('auth.password_min', 10);
?>
<div class="form-page">
    <h1>Νέος κωδικός</h1>
    <?php if ($done): ?>
        <div class="notice" role="status">
            <p><strong>Ο κωδικός σου άλλαξε.</strong> Για ασφάλεια σε αποσυνδέσαμε από όλες τις συσκευές. Συνδέσου ξανά στην εφαρμογή με τον νέο κωδικό.</p>
        </div>
    <?php elseif (!$valid): ?>
        <div class="notice notice--error" role="alert">
            <p><strong>Ο σύνδεσμος δεν ισχύει πια.</strong> Μπορεί να έληξε ή να έχει ήδη χρησιμοποιηθεί.</p>
        </div>
        <p><a class="button" href="<?= e(url('/forgot-password')) ?>">Ζήτησε νέο σύνδεσμο</a></p>
    <?php else: ?>
        <form class="form" method="post" action="<?= e(url('/reset-password')) ?>" novalidate>
            <?= \Cityrova\Core\Csrf::field() ?>
            <input type="hidden" name="token" value="<?= e($token) ?>">
            <div class="field<?= isset($errors['password']) ? ' field--invalid' : '' ?>">
                <label for="password">Νέος κωδικός</label>
                <input id="password" name="password" type="password" autocomplete="new-password" minlength="<?= $min ?>" required>
                <span class="field__hint">Τουλάχιστον <?= $min ?> χαρακτήρες.</span>
                <?php if (isset($errors['password'])): ?><span class="field__error"><?= e($errors['password']) ?></span><?php endif; ?>
            </div>
            <div class="field<?= isset($errors['password_confirmation']) ? ' field--invalid' : '' ?>">
                <label for="password_confirmation">Επανάληψη κωδικού</label>
                <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" required>
                <?php if (isset($errors['password_confirmation'])): ?><span class="field__error"><?= e($errors['password_confirmation']) ?></span><?php endif; ?>
            </div>
            <button class="button" type="submit">Αποθήκευση κωδικού</button>
        </form>
    <?php endif; ?>
</div>
