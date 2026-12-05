<?php
/** @var array $users */
/** @var string $q */
/** @var string $status */
/** @var int $page */
/** @var int $pages */
/** @var int $total */
$statusLabels = ['active' => 'Ενεργός', 'suspended' => 'Αναστολή', 'pending_deletion' => 'Προς διαγραφή'];
?>
<header class="page-head">
    <h1><?= e(__('admin.users')) ?> <span class="muted">(<?= (int) $total ?>)</span></h1>
    <form class="filters" method="get" action="<?= e(url('/admin/users')) ?>">
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="Email, username ή όνομα" aria-label="Αναζήτηση">
        <select name="status" aria-label="Κατάσταση">
            <option value="">Όλες οι καταστάσεις</option>
            <?php foreach ($statusLabels as $value => $label): ?>
                <option value="<?= e($value) ?>"<?= $status === $value ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
        <button class="btn btn--quiet" type="submit">Αναζήτηση</button>
    </form>
</header>

<?php if (!$users): ?>
    <p class="empty">Δεν βρέθηκαν χρήστες με αυτά τα κριτήρια.</p>
<?php else: ?>
<table class="table table--rows">
    <thead><tr><th>#</th><th>Χρήστης</th><th>Email</th><th>Πόλη</th><th>Κατάσταση</th><th>Ρόλοι</th><th>Εγγραφή</th></tr></thead>
    <tbody>
    <?php foreach ($users as $u): ?>
        <tr>
            <td class="num"><?= (int) $u['id'] ?></td>
            <td><a href="<?= e(url('/admin/users/' . (int) $u['id'])) ?>"><strong><?= e($u['display_name'] ?? '—') ?></strong></a><br><span class="muted">@<?= e($u['username'] ?? '') ?></span></td>
            <td><?= e($u['email']) ?><?= $u['email_verified_at'] ? '' : ' <span class="badge badge--warn">μη επιβεβαιωμένο</span>' ?><?= $u['google'] ? ' <span class="badge">Google</span>' : '' ?></td>
            <td><?= e($u['city'] ?? '') ?></td>
            <td><span class="badge badge--<?= e($u['status']) ?>"><?= e($statusLabels[$u['status']] ?? $u['status']) ?></span></td>
            <td><?= e($u['roles'] ?? '') ?></td>
            <td><time><?= e(substr((string) $u['created_at'], 0, 10)) ?></time></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php if ($pages > 1): ?>
<nav class="pager" aria-label="Σελίδες">
    <?php if ($page > 1): ?><a href="<?= e(url('/admin/users', ['q' => $q, 'status' => $status, 'page' => $page - 1])) ?>">Προηγούμενη</a><?php endif; ?>
    <span>Σελίδα <?= $page ?> από <?= $pages ?></span>
    <?php if ($page < $pages): ?><a href="<?= e(url('/admin/users', ['q' => $q, 'status' => $status, 'page' => $page + 1])) ?>">Επόμενη</a><?php endif; ?>
</nav>
<?php endif; ?>
<?php endif; ?>
