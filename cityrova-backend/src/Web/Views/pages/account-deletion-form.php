<?php
/** @var bool $sent */
/** @var array $errors */
/** @var array $old */
/** @var int $graceDays */
?>
<div class="form-page">
    <h1>Διαγραφή λογαριασμού</h1>
    <p>Μπορείς να διαγράψεις τον λογαριασμό σου στο CITYROVA και από εδώ, χωρίς την εφαρμογή. Μέσα στην εφαρμογή θα το βρεις στο Προφίλ, στην ενότητα Ασφάλεια και απόρρητο.</p>

    <h2>Τι θα διαγραφεί</h2>
    <ul>
        <li>Το προφίλ σου, το email σου και ο κωδικός σου.</li>
        <li>Οι διαδρομές, οι βόλτες, τα posts, τα σχόλια και οι φωτογραφίες σου.</li>
        <li>Η συμμετοχή σου σε clubs και ομαδικές βόλτες.</li>
    </ul>
    <p>Ο λογαριασμός απενεργοποιείται αμέσως και διαγράφεται οριστικά μετά από <strong><?= (int) $graceDays ?> ημέρες</strong>. Αν αλλάξεις γνώμη μέσα σε αυτό το διάστημα, συνδέσου ξανά και ακύρωσε τη διαγραφή. Κρατάμε μόνο ό,τι μας υποχρεώνει ο νόμος, π.χ. την απόδειξη ότι αποδέχτηκες τους όρους, χωρίς να συνδέεται πια με εσένα.</p>

    <?php if ($sent): ?>
        <div class="notice" role="status">
            <p><strong>Έλεγξε το email σου.</strong> Αν υπάρχει λογαριασμός με αυτό το email, σου στείλαμε σύνδεσμο επιβεβαίωσης. Ισχύει για 24 ώρες.</p>
        </div>
    <?php endif; ?>

    <form class="form" method="post" action="<?= e(url('/account-deletion')) ?>" novalidate>
        <?= \Cityrova\Core\Csrf::field() ?>
        <div class="field<?= isset($errors['email']) ? ' field--invalid' : '' ?>">
            <label for="email">Email του λογαριασμού</label>
            <input id="email" name="email" type="email" autocomplete="email" required value="<?= e($old['email'] ?? '') ?>"<?= isset($errors['email']) ? ' aria-describedby="email-error" aria-invalid="true"' : '' ?>>
            <?php if (isset($errors['email'])): ?><span class="field__error" id="email-error"><?= e($errors['email']) ?></span><?php endif; ?>
            <span class="field__hint">Θα σου στείλουμε σύνδεσμο για να επιβεβαιώσεις ότι ο λογαριασμός είναι δικός σου. Ισχύει και για λογαριασμούς Google.</span>
        </div>
        <button class="button" type="submit">Αποστολή συνδέσμου επιβεβαίωσης</button>
    </form>
</div>
