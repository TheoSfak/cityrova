<?php
/** @var array $club */
/** @var ?string $city */
/** @var ?array $creator */
/** @var array $counts */
/** @var array $errors */
/** @var array $old */
/** @var ?string $flash */
$states = ['active' => 'Ενεργό', 'archived' => 'Αρχειοθετημένο', 'removed' => 'Αφαιρέθηκε (moderation)'];
$err = static fn (string $k): string => isset($errors[$k]) ? '<span class="error">' . e($errors[$k]) . '</span>' : '';
$min = \Cityrova\Modules\Club\ClubService::DELETE_REASON_MIN;
$max = \Cityrova\Modules\Club\ClubService::DELETE_REASON_MAX;
$told = $counts['notify'] + ($creator && $creator['status'] === 'active' ? 1 : 0);
?>
<p><a href="<?= e(url('/admin/clubs')) ?>">‹ <?= e(__('admin.clubs')) ?></a></p>
<header class="page-head">
    <div>
        <h1><?= e($club['name']) ?></h1>
        <p class="muted"><?= e((string) $city) ?> · <?= $club['visibility'] === 'private' ? 'ιδιωτικό' : 'ανοιχτό' ?> · <?= e($states[$club['status']] ?? $club['status']) ?> · /clubs/<?= e($club['slug']) ?></p>
    </div>
</header>
<?php if ($flash): ?><p class="alert" role="status"><?= e($flash) ?></p><?php endif; ?>

<section class="card">
    <h2>Στοιχεία</h2>
    <p><?= $club['description'] !== null ? nl2br(e($club['description'])) : '<span class="muted">Χωρίς περιγραφή.</span>' ?></p>
    <p>Δημιουργός: <?= $creator ? '<a href="' . e(url('/admin/users/' . (int) $creator['id'])) . '">@' . e((string) $creator['username']) . '</a>' . ($creator['status'] !== 'active' ? ' <span class="muted">(' . e($creator['status']) . ')</span>' : '') : '<span class="muted">δεν υπάρχει πια</span>' ?></p>
    <ul>
        <li><?= (int) $counts['members'] ?> ενεργά μέλη, <?= (int) $counts['pending'] ?> αιτήματα συμμετοχής</li>
        <li><?= (int) $counts['posts'] ?> αναρτήσεις με <?= (int) $counts['comments'] ?> σχόλια και <?= (int) $counts['photos'] ?> φωτογραφίες</li>
        <li><?= (int) $counts['challenges'] ?> προκλήσεις του club</li>
        <li><?= (int) $counts['walks'] ?> προσεχείς ομαδικές βόλτες</li>
    </ul>
</section>

<section class="card">
    <h2>Οριστική διαγραφή</h2>
    <p><strong>Δεν αναιρείται.</strong> Διαγράφονται το club, τα μέλη και τα αιτήματα, οι αναρτήσεις με τα σχόλια, τις αντιδράσεις και τις φωτογραφίες τους, οι προκλήσεις του club και η εικόνα του. Οι ομαδικές βόλτες του club δεν ακυρώνονται: μένουν σε όσους δήλωσαν συμμετοχή, και όσες ήταν μόνο για μέλη γίνονται ιδιωτικές.</p>
    <p>Ειδοποίηση με τον λόγο θα πάρουν <strong><?= (int) $told ?></strong> άτομα: ο δημιουργός και τα ενεργά μέλη. Η διαγραφή γράφεται στο αρχείο ενεργειών.</p>
    <form method="post" action="<?= e(url('/admin/clubs/' . (int) $club['id'] . '/delete')) ?>" class="stack">
        <?= \Cityrova\Core\Csrf::field() ?>
        <label>Λόγος <span class="muted">υποχρεωτικός, <?= $min ?> έως <?= $max ?> χαρακτήρες· θα τον δουν ο δημιουργός και τα μέλη</span>
            <textarea name="reason" rows="3" minlength="<?= $min ?>" maxlength="<?= $max ?>" required><?= e((string) ($old['reason'] ?? '')) ?></textarea><?= $err('reason') ?></label>
        <label>Γράψε το όνομα του club για επιβεβαίωση: <strong><?= e($club['name']) ?></strong>
            <input type="text" name="confirm_name" autocomplete="off" required><?= $err('confirm_name') ?></label>
        <div class="actions"><button class="btn btn--danger" type="submit">Οριστική διαγραφή του club</button></div>
    </form>
</section>
