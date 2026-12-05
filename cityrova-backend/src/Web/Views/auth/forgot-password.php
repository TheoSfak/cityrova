<?php
/** @var bool $sent */
/** @var array $errors */
/** @var array $old */
?>
<div class="form-page">
    <h1>Ξέχασες τον κωδικό σου;</h1>
    <p>Γράψε το email του λογαριασμού σου και θα σου στείλουμε σύνδεσμο για να ορίσεις νέο κωδικό.</p>

    <?php if ($sent): ?>
        <div class="notice" role="status">
            <p><strong>Έλεγξε το email σου.</strong> Αν υπάρχει λογαριασμός με αυτό το email, σου στείλαμε σύνδεσμο. Ισχύει για 1 ώρα.</p>
        </div>
    <?php endif; ?>

    <form class="form" method="post" action="<?= e(url('/forgot-password')) ?>" novalidate>
        <?= \Cityrova\Core\Csrf::field() ?>
        <div class="field<?= isset($errors['email']) ? ' field--invalid' : '' ?>">
            <label for="email">Email</label>
            <input id="email" name="email" type="email" autocomplete="email" required value="<?= e($old['email'] ?? '') ?>">
            <?php if (isset($errors['email'])): ?><span class="field__error"><?= e($errors['email']) ?></span><?php endif; ?>
        </div>
        <button class="button" type="submit">Αποστολή συνδέσμου</button>
    </form>
</div>
