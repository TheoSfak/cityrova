<?php
/** @var string $type */
/** @var int $id */
/** @var array $preview */
/** @var array $reports */
/** @var ?string $flash */
$stateLabels = ['visible' => 'Ορατό', 'flagged' => 'Επισημασμένο', 'removed' => 'Αφαιρέθηκε', 'active' => 'Ενεργό', 'suspended' => 'Σε αναστολή', 'archived' => 'Αρχειοθετημένο', 'cancelled' => 'Ακυρώθηκε', 'expired' => 'Έληξε', 'pending_deletion' => 'Προς διαγραφή', 'deleted' => 'Διαγράφηκε', 'missing' => 'Δεν υπάρχει', 'open' => 'Ανοιχτή', 'actioned' => 'Με ενέργεια', 'dismissed' => 'Απορρίφθηκε', 'scheduled' => 'Προγραμματισμένη', 'completed' => 'Ολοκληρώθηκε'];
$typeLabels = ['user' => 'Χρήστης', 'post' => 'Ανάρτηση', 'comment' => 'Σχόλιο', 'club' => 'Club', 'ping' => 'Πρόσκληση για βόλτα', 'ping_message' => 'Μήνυμα βόλτας', 'route' => 'Διαδρομή', 'event' => 'Ομαδική βόλτα', 'event_message' => 'Μήνυμα ομαδικής βόλτας', 'dm_message' => 'Προσωπικό μήνυμα', 'challenge' => 'Πρόκληση', 'tour' => 'Ξενάγηση'];
$reasonLabels = [
    'spam' => 'Spam', 'harassment' => 'Παρενόχληση', 'hate' => 'Μίσος', 'violence' => 'Βία', 'nudity' => 'Γυμνό',
    'unsafe_location' => 'Επικίνδυνη τοποθεσία', 'impersonation' => 'Πλαστοπροσωπία', 'underage' => 'Ανήλικος', 'other' => 'Άλλο',
];
$hasOpen = (bool) array_filter($reports, static fn ($r) => $r['status'] === 'open');
$removed = in_array($preview['state'], ['removed'], true);
?>
<header class="page-head">
    <h1><?= e($typeLabels[$type] ?? $type) ?> #<?= (int) $id ?> <span class="badge"><?= e($stateLabels[$preview['state']] ?? $preview['state']) ?></span></h1>
    <a class="btn btn--quiet" href="<?= e(url('/admin/moderation')) ?>">Πίσω στην ουρά</a>
</header>
<?php if ($flash): ?><p class="alert" role="status"><?= e($flash) ?></p><?php endif; ?>

<section class="panel">
    <h2>Περιεχόμενο</h2>
    <blockquote class="quote"><?= nl2br(e((string) ($preview['text'] ?? 'Το περιεχόμενο δεν υπάρχει πια.'))) ?></blockquote>
    <?php
    // What reporters saw, when the text has changed since (edited or deleted after the report).
    $then = array_values(array_unique(array_filter(
        array_map(static fn ($r) => $r['content_snapshot'] ?? null, $reports),
        static fn ($s) => $s !== null && $s !== '' && mb_substr($s, 0, 500) !== ($preview['text'] ?? null)
    )));
    ?>
    <?php foreach ($then as $s): ?>
        <p class="muted">Το κείμενο άλλαξε ή διαγράφηκε μετά την αναφορά. Όπως ήταν τότε:</p>
        <blockquote class="quote"><?= nl2br(e(mb_substr((string) $s, 0, 500))) ?></blockquote>
    <?php endforeach; ?>
    <?php if ($preview['owner']): ?>
        <p>Κάτοχος: <a href="<?= e(url('/admin/users/' . (int) $preview['owner']['id'])) ?>">@<?= e((string) $preview['owner']['username']) ?></a>
            <span class="badge badge--<?= e($preview['owner']['status']) ?>"><?= e($stateLabels[$preview['owner']['status']] ?? $preview['owner']['status']) ?></span></p>
    <?php endif; ?>
</section>

<section class="panel">
    <h2>Ενέργεια</h2>
    <form method="post" action="<?= e(url('/admin/moderation/' . $type . '/' . $id)) ?>" class="stack">
        <?= \Cityrova\Core\Csrf::field() ?>
        <label>Σημείωση (προαιρετική, μένει στο ιστορικό)
            <input type="text" name="note" maxlength="500">
        </label>
        <div class="actions">
            <?php if ($hasOpen): ?><button class="btn btn--quiet" type="submit" name="action" value="dismiss">Απόρριψη αναφορών</button><?php endif; ?>
            <?php if ($type !== 'user' && !$removed): ?><button class="btn btn--danger" type="submit" name="action" value="remove_content" data-confirm="Να αφαιρεθεί το περιεχόμενο;">Αφαίρεση περιεχομένου</button><?php endif; ?>
            <?php if ($type !== 'user' && $removed): ?><button class="btn btn--quiet" type="submit" name="action" value="restore_content">Επαναφορά περιεχομένου</button><?php endif; ?>
            <?php if (($preview['owner']['status'] ?? '') === 'active'): ?><button class="btn btn--danger" type="submit" name="action" value="suspend_user" data-confirm="Αναστολή του λογαριασμού και αποσύνδεση από όλες τις συσκευές;">Αναστολή χρήστη</button><?php endif; ?>
        </div>
    </form>
    <?php if ($type === 'club' && $preview['state'] !== 'missing' && \Cityrova\Modules\Admin\RoleService::can($admin['roles'] ?? [], 'clubs.manage')): ?>
        <p class="small">Η αφαίρεση κρύβει το club και αναιρείται. Για <a href="<?= e(url('/admin/clubs/' . (int) $id)) ?>">οριστική διαγραφή με λόγο προς τα μέλη</a>, άνοιξε τη σελίδα του club.</p>
    <?php endif; ?>
</section>

<section class="panel">
    <h2>Αναφορές (<?= count($reports) ?>)</h2>
    <table class="table table--rows">
        <thead><tr><th>Από</th><th>Λόγος</th><th>Λεπτομέρειες</th><th>Κατάσταση</th><th>Ημερομηνία</th></tr></thead>
        <tbody>
        <?php foreach ($reports as $r): ?>
            <tr>
                <td><?= $r['reporter_username'] ? '@' . e($r['reporter_username']) : '—' ?></td>
                <td><?= e($reasonLabels[$r['reason']] ?? $r['reason']) ?></td>
                <td><?= e((string) $r['details']) ?></td>
                <td><?= e($stateLabels[$r['status']] ?? $r['status']) ?></td>
                <td><time><?= e(substr((string) $r['created_at'], 0, 16)) ?></time></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</section>
