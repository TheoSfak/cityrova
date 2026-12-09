<?php
/** @var array $items */
/** @var string $status */
/** @var ?string $flash */
$stateLabels = ['visible' => 'Ορατό', 'flagged' => 'Επισημασμένο', 'removed' => 'Αφαιρέθηκε', 'active' => 'Ενεργό', 'suspended' => 'Σε αναστολή', 'archived' => 'Αρχειοθετημένο', 'cancelled' => 'Ακυρώθηκε', 'expired' => 'Έληξε', 'pending_deletion' => 'Προς διαγραφή', 'deleted' => 'Διαγράφηκε', 'missing' => 'Δεν υπάρχει', 'open' => 'Ανοιχτή', 'actioned' => 'Με ενέργεια', 'dismissed' => 'Απορρίφθηκε', 'scheduled' => 'Προγραμματισμένη', 'completed' => 'Ολοκληρώθηκε'];
$typeLabels = ['user' => 'Χρήστης', 'post' => 'Ανάρτηση', 'comment' => 'Σχόλιο', 'club' => 'Club', 'ping' => 'Πρόσκληση για βόλτα', 'ping_message' => 'Μήνυμα βόλτας', 'route' => 'Διαδρομή', 'event' => 'Ομαδική βόλτα', 'event_message' => 'Μήνυμα ομαδικής βόλτας', 'dm_message' => 'Προσωπικό μήνυμα', 'challenge' => 'Πρόκληση', 'tour' => 'Ξενάγηση'];
$statusLabels = ['open' => 'Ανοιχτές', 'actioned' => 'Με ενέργεια', 'dismissed' => 'Απορρίφθηκαν'];
?>
<header class="page-head">
    <h1><?= e(__('admin.moderation')) ?></h1>
    <nav class="filters" aria-label="Κατάσταση αναφορών">
        <?php foreach ($statusLabels as $value => $label): ?>
            <a class="btn btn--quiet" href="<?= e(url('/admin/moderation', ['status' => $value])) ?>"<?= $status === $value ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
        <?php endforeach; ?>
    </nav>
</header>
<?php if ($flash): ?><p class="alert" role="status"><?= e($flash) ?></p><?php endif; ?>

<?php if (!$items): ?>
    <p class="empty"><?= $status === 'open' ? 'Δεν υπάρχουν ανοιχτές αναφορές.' : 'Δεν υπάρχουν αναφορές εδώ.' ?></p>
<?php else: ?>
<table class="table table--rows">
    <thead><tr><th>Τύπος</th><th>Περιεχόμενο</th><th>Κάτοχος</th><th>Αναφορές</th><th>Λόγοι</th><th>Τελευταία</th></tr></thead>
    <tbody>
    <?php foreach ($items as $item): ?>
        <tr>
            <td><a href="<?= e(url('/admin/moderation/' . $item['target_type'] . '/' . (int) $item['target_id'])) ?>"><strong><?= e($typeLabels[$item['target_type']] ?? $item['target_type']) ?> #<?= (int) $item['target_id'] ?></strong></a>
                <?php if (in_array($item['preview']['state'], ['flagged', 'removed', 'suspended'], true)): ?><br><span class="badge badge--warn"><?= e($stateLabels[$item['preview']['state']] ?? $item['preview']['state']) ?></span><?php endif; ?></td>
            <td class="clip"><?= e(mb_substr((string) $item['preview']['text'], 0, 140)) ?></td>
            <td><?= $item['preview']['owner'] ? '@' . e((string) $item['preview']['owner']['username']) : '—' ?></td>
            <td class="num"><?= (int) $item['reports'] ?></td>
            <td><?= e(str_replace(',', ', ', (string) $item['reasons'])) ?></td>
            <td><time><?= e(substr((string) $item['last_at'], 0, 16)) ?></time></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>
