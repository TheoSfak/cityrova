<?php
/** @var array $items */
/** @var array $counts */
/** @var string $status */
/** @var string $type */
/** @var string $reason */
/** @var ?string $flash */
$stateLabels = ['visible' => 'Ορατό', 'flagged' => 'Επισημασμένο', 'removed' => 'Αφαιρέθηκε', 'active' => 'Ενεργό', 'suspended' => 'Σε αναστολή', 'archived' => 'Αρχειοθετημένο', 'cancelled' => 'Ακυρώθηκε', 'expired' => 'Έληξε', 'pending_deletion' => 'Προς διαγραφή', 'deleted' => 'Διαγράφηκε', 'missing' => 'Δεν υπάρχει', 'open' => 'Ανοιχτή', 'actioned' => 'Με ενέργεια', 'dismissed' => 'Απορρίφθηκε', 'scheduled' => 'Προγραμματισμένη', 'completed' => 'Ολοκληρώθηκε'];
$typeLabels = ['user' => 'Χρήστης', 'post' => 'Ανάρτηση', 'comment' => 'Σχόλιο', 'club' => 'Club', 'ping' => 'Πρόσκληση για βόλτα', 'ping_message' => 'Μήνυμα βόλτας', 'route' => 'Διαδρομή', 'event' => 'Ομαδική βόλτα', 'event_message' => 'Μήνυμα ομαδικής βόλτας', 'dm_message' => 'Προσωπικό μήνυμα', 'challenge' => 'Πρόκληση', 'tour' => 'Ξενάγηση'];
$reasonLabels = ['spam' => 'Spam', 'harassment' => 'Παρενόχληση', 'hate' => 'Μίσος', 'violence' => 'Βία', 'nudity' => 'Γυμνό', 'unsafe_location' => 'Επικίνδυνη τοποθεσία', 'impersonation' => 'Πλαστοπροσωπία', 'underage' => 'Ανήλικος', 'other' => 'Άλλο'];
$statusLabels = ['open' => 'Ανοιχτές', 'actioned' => 'Με ενέργεια', 'dismissed' => 'Απορρίφθηκαν'];
?>
<header class="page-head">
    <div>
        <h1><?= e(__('admin.moderation')) ?></h1>
        <p class="muted">Αναφορές χρηστών ομαδοποιημένες ανά στόχο.</p>
    </div>
    <form class="filters" method="get" action="<?= e(url('/admin/moderation')) ?>">
        <input type="hidden" name="status" value="<?= e($status) ?>">
        <select name="type" aria-label="Τύπος">
            <option value="">Όλοι οι τύποι</option>
            <?php foreach ($typeLabels as $k => $label): ?>
                <option value="<?= e($k) ?>"<?= $type === $k ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="reason" aria-label="Λόγος">
            <option value="">Όλοι οι λόγοι</option>
            <?php foreach ($reasonLabels as $k => $label): ?>
                <option value="<?= e($k) ?>"<?= $reason === $k ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
        <button class="btn btn--quiet" type="submit">Φιλτράρισμα</button>
        <?php if ($type !== '' || $reason !== ''): ?>
            <a class="btn btn--quiet" href="<?= e(url('/admin/moderation', ['status' => $status])) ?>">Καθαρισμός</a>
        <?php endif; ?>
    </form>
</header>

<nav class="tabs" aria-label="Κατάσταση αναφορών">
    <?php foreach ($statusLabels as $value => $label): ?>
        <a class="tab" href="<?= e(url('/admin/moderation', ['status' => $value, 'type' => $type, 'reason' => $reason])) ?>"<?= $status === $value ? ' aria-current="page"' : '' ?>>
            <?= e($label) ?> <span class="tab__count"><?= (int) ($counts[$value] ?? 0) ?></span>
        </a>
    <?php endforeach; ?>
</nav>

<?php if ($flash): ?><p class="alert" role="status"><?= e($flash) ?></p><?php endif; ?>

<?php if (!$items): ?>
    <p class="empty"><?= $status === 'open' ? 'Δεν υπάρχουν ανοιχτές αναφορές.' : 'Δεν υπάρχουν αναφορές εδώ.' ?></p>
<?php else: ?>
<?php if ($status === 'open'): ?>
<form method="post" action="<?= e(url('/admin/moderation/bulk-dismiss')) ?>">
    <?= \Cityrova\Core\Csrf::field() ?>
    <div class="toolbar">
        <span class="small muted">Επιλεγμένα: <strong data-bulk-count="mod">0</strong></span>
        <div class="actions">
            <input type="text" name="note" placeholder="Προαιρετική σημείωση" maxlength="500">
            <button class="btn btn--quiet btn--small" type="submit" data-confirm="Απόρριψη όλων των ανοιχτών αναφορών για τα επιλεγμένα στοιχεία;">Μαζική απόρριψη</button>
        </div>
    </div>
<?php endif; ?>
<div class="table-wrap">
<table class="table table--rows">
    <thead>
        <tr>
            <?php if ($status === 'open'): ?><th><input type="checkbox" data-check-all="mod" aria-label="Επιλογή όλων"></th><?php endif; ?>
            <th>Τύπος</th><th>Περιεχόμενο</th><th>Κάτοχος</th><th class="num">Αναφορές</th><th>Λόγοι</th><th>Τελευταία</th>
        </tr>
    </thead>
    <tbody>
    <?php foreach ($items as $item): ?>
        <tr>
            <?php if ($status === 'open'): ?>
                <td><input type="checkbox" name="targets[]" value="<?= e($item['target_type'] . ':' . (int) $item['target_id']) ?>" data-check-item="mod" aria-label="Επιλογή"></td>
            <?php endif; ?>
            <td>
                <a href="<?= e(url('/admin/moderation/' . $item['target_type'] . '/' . (int) $item['target_id'])) ?>"><strong><?= e($typeLabels[$item['target_type']] ?? $item['target_type']) ?> #<?= (int) $item['target_id'] ?></strong></a>
                <?php if (in_array($item['preview']['state'], ['flagged', 'removed', 'suspended'], true)): ?><br><span class="badge badge--warn"><?= e($stateLabels[$item['preview']['state']] ?? $item['preview']['state']) ?></span><?php endif; ?>
            </td>
            <td class="clip"><?= e(mb_substr((string) $item['preview']['text'], 0, 140)) ?></td>
            <td><?= $item['preview']['owner'] ? '<a href="' . e(url('/admin/users/' . (int) $item['preview']['owner']['id'])) . '">@' . e((string) $item['preview']['owner']['username']) . '</a>' : '—' ?></td>
            <td class="num"><?= (int) $item['reports'] ?></td>
            <td><?= e(str_replace(',', ', ', (string) $item['reasons'])) ?></td>
            <td class="small"><time><?= e(substr((string) $item['last_at'], 0, 16)) ?></time></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php if ($status === 'open'): ?></form><?php endif; ?>
<?php endif; ?>
