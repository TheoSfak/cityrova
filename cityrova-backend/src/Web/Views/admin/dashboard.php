<?php
/** @var array $stats */
/** @var array $jobs */
/** @var array $byCity */
/** @var array $recent */
$tiles = [
    ['label' => 'Χρήστες', 'value' => $stats['users_total'] ?? 0, 'note' => ($stats['users_new_7d'] ?? 0) . ' νέοι τις τελευταίες 7 ημέρες'],
    ['label' => 'Ενεργοί', 'value' => $stats['users_active'] ?? 0, 'note' => ($stats['users_unverified'] ?? 0) . ' χωρίς επιβεβαιωμένο email'],
    ['label' => 'Σε αναστολή', 'value' => $stats['users_suspended'] ?? 0, 'note' => null],
    ['label' => 'Προς διαγραφή', 'value' => $stats['users_pending_deletion'] ?? 0, 'note' => 'σε περίοδο χάριτος'],
    ['label' => 'Εργασίες σε ουρά', 'value' => $jobs['queued'] ?? 0, 'note' => ($jobs['failed'] ?? 0) . ' αποτυχημένες'],
];
?>
<header class="page-head">
    <h1><?= e(__('admin.dashboard')) ?></h1>
</header>

<section class="tiles">
    <?php foreach ($tiles as $tile): ?>
        <div class="tile">
            <p class="tile__value"><?= number_format((int) $tile['value'], 0, ',', '.') ?></p>
            <p class="tile__label"><?= e($tile['label']) ?></p>
            <?php if ($tile['note']): ?><p class="tile__note"><?= e($tile['note']) ?></p><?php endif; ?>
        </div>
    <?php endforeach; ?>
</section>

<div class="columns">
    <section class="panel">
        <h2>Μέλη ανά πόλη</h2>
        <table class="table">
            <tbody>
            <?php foreach ($byCity as $row): ?>
                <tr><td><?= e($row['name']) ?></td><td class="num"><?= (int) $row['members'] ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </section>
    <section class="panel">
        <h2>Πρόσφατη δραστηριότητα</h2>
        <?php if (!$recent): ?><p class="muted">Καμία καταγραφή ακόμα.</p><?php endif; ?>
        <ul class="events">
            <?php foreach ($recent as $row): ?>
                <li>
                    <code><?= e($row['action']) ?></code>
                    <span class="muted"><?= e($row['actor_username'] ?? 'σύστημα') ?><?= $row['target_id'] ? ' → ' . e($row['target_type']) . ' #' . (int) $row['target_id'] : '' ?></span>
                    <time datetime="<?= e(iso8601($row['created_at'])) ?>"><?= e($row['created_at']) ?> UTC</time>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
</div>
