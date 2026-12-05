<?php
/** @var string $token */
/** @var bool $valid */
/** @var ?string $scheduledFor */
/** @var int $graceDays */
?>
<div class="form-page">
    <h1>Διαγραφή λογαριασμού</h1>

    <?php if ($scheduledFor !== null): ?>
        <div class="notice" role="status">
            <p><strong>Η διαγραφή προγραμματίστηκε.</strong> Ο λογαριασμός σου απενεργοποιήθηκε και θα διαγραφεί οριστικά στις <?= e(gmdate('d/m/Y', strtotime($scheduledFor . ' UTC'))) ?>.</p>
            <p>Αν αλλάξεις γνώμη, συνδέσου στην εφαρμογή πριν από αυτή την ημερομηνία και επίλεξε «Ακύρωση διαγραφής».</p>
        </div>
    <?php elseif (!$valid): ?>
        <div class="notice notice--error" role="alert">
            <p><strong>Ο σύνδεσμος δεν ισχύει πια.</strong> Μπορεί να έληξε ή να έχει ήδη χρησιμοποιηθεί.</p>
        </div>
        <p><a class="button" href="<?= e(url('/account-deletion')) ?>">Ζήτησε νέο σύνδεσμο</a></p>
    <?php else: ?>
        <p>Επιβεβαίωσε ότι θέλεις να διαγράψεις τον λογαριασμό σου. Θα αποσυνδεθείς από όλες τις συσκευές, και τα δεδομένα σου θα διαγραφούν οριστικά μετά από <?= (int) $graceDays ?> ημέρες.</p>
        <form class="form" method="post" action="<?= e(url('/account-deletion/confirm')) ?>">
            <?= \Cityrova\Core\Csrf::field() ?>
            <input type="hidden" name="token" value="<?= e($token) ?>">
            <button class="button button--danger" type="submit">Διαγραφή του λογαριασμού μου</button>
        </form>
    <?php endif; ?>
</div>
