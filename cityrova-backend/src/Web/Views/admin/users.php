<?php
/** @var array $users */
/** @var array $cities */
/** @var string $q */
/** @var string $status */
/** @var int $cityId */
/** @var string $role */
/** @var string $verified */
/** @var string $sort */
/** @var int $page */
/** @var int $pages */
/** @var int $total */
$statusLabels = ['active' => 'Ενεργός', 'suspended' => 'Αναστολή', 'pending_deletion' => 'Προς διαγραφή'];
$roleLabels = ['any_admin' => 'Οποιοσδήποτε ρόλος', 'super_admin' => 'super_admin', 'admin' => 'admin', 'moderator' => 'moderator', 'guide' => 'Ξεναγός'];
$sortLabels = ['newest' => 'Νεότεροι', 'last_login' => 'Τελευταία σύνδεση', 'oldest' => 'Παλαιότεροι'];
$queryBase = array_filter(['q' => $q, 'status' => $status, 'city_id' => $cityId ?: null, 'role' => $role, 'verified' => $verified, 'sort' => $sort !== 'newest' ? $sort : ''], static fn ($v) => $v !== '' && $v !== null);
?>
<header class="page-head">
    <h1><?= e(__('admin.users')) ?> <span class="muted">(<?= (int) $total ?>)</span></h1>
    <form class="filters" method="get" action="<?= e(url('/admin/users')) ?>">
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="Email, @username, όνομα ή #ID" aria-label="Αναζήτηση">
        <select name="status" aria-label="Κατάσταση">
            <option value="">Όλες οι καταστάσεις</option>
            <?php foreach ($statusLabels as $value => $label): ?>
                <option value="<?= e($value) ?>"<?= $status === $value ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="city_id" aria-label="Πόλη">
            <option value="">Όλες οι πόλεις</option>
            <?= \Cityrova\Core\View::render('admin/_city-options', ['cities' => $cities, 'selected' => (string) $cityId], null) ?>
        </select>
        <select name="role" aria-label="Ρόλος">
            <option value="">Όλοι οι ρόλοι</option>
            <?php foreach ($roleLabels as $value => $label): ?>
                <option value="<?= e($value) ?>"<?= $role === $value ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="verified" aria-label="Email">
            <option value="">Email (όλα)</option>
            <option value="verified"<?= $verified === 'verified' ? ' selected' : '' ?>>Επιβεβαιωμένο</option>
            <option value="unverified"<?= $verified === 'unverified' ? ' selected' : '' ?>>Μη επιβεβαιωμένο</option>
        </select>
        <select name="sort" aria-label="Ταξινόμηση">
            <?php foreach ($sortLabels as $value => $label): ?>
                <option value="<?= e($value) ?>"<?= $sort === $value ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
        <button class="btn btn--quiet" type="submit">Αναζήτηση</button>
        <a class="btn btn--quiet" href="<?= e(url('/admin/users/export', $queryBase)) ?>">Εξαγωγή CSV</a>
        <?php if ($queryBase): ?>
            <a class="btn btn--quiet" href="<?= e(url('/admin/users')) ?>">Καθαρισμός</a>
        <?php endif; ?>
    </form>
</header>

<?php if (!$users): ?>
    <p class="empty">Δεν βρέθηκαν χρήστες με αυτά τα κριτήρια.</p>
<?php else: ?>
<div class="table-wrap">
<table class="table table--rows">
    <thead><tr><th>#</th><th>Χρήστης</th><th>Email</th><th>Πόλη</th><th class="num">Βόλτες</th><th>Κατάσταση</th><th>Ρόλοι</th><th>Τελ. σύνδεση</th><th>Εγγραφή</th></tr></thead>
    <tbody>
    <?php foreach ($users as $u): ?>
        <tr>
            <td class="num"><?= (int) $u['id'] ?></td>
            <td>
                <a href="<?= e(url('/admin/users/' . (int) $u['id'])) ?>"><strong><?= e($u['display_name'] ?? '—') ?></strong></a>
                <br><span class="muted">@<?= e($u['username'] ?? '') ?></span>
                <?php if (!empty($u['guide_since'])): ?><span class="badge badge--sea">Ξεναγός</span><?php endif; ?>
            </td>
            <td><?= e($u['email']) ?><?= $u['email_verified_at'] ? '' : ' <span class="badge badge--warn">μη επιβεβαιωμένο</span>' ?><?= $u['google'] ? ' <span class="badge">Google</span>' : '' ?></td>
            <td><?= e($u['city'] ?? '—') ?></td>
            <td class="num"><?= (int) $u['walks_count'] ?></td>
            <td><span class="badge badge--<?= e($u['status']) ?>"><?= e($statusLabels[$u['status']] ?? $u['status']) ?></span></td>
            <td><?= e($u['roles'] ?? '') ?></td>
            <td class="small muted"><?= $u['last_login_at'] ? e(substr((string) $u['last_login_at'], 0, 16)) : '—' ?></td>
            <td class="small"><time><?= e(substr((string) $u['created_at'], 0, 10)) ?></time></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php if ($pages > 1): ?>
<nav class="pager" aria-label="Σελίδες">
    <?php if ($page > 1): ?><a href="<?= e(url('/admin/users', $queryBase + ['page' => $page - 1])) ?>">Προηγούμενη</a><?php endif; ?>
    <span>Σελίδα <?= $page ?> από <?= $pages ?></span>
    <?php if ($page < $pages): ?><a href="<?= e(url('/admin/users', $queryBase + ['page' => $page + 1])) ?>">Επόμενη</a><?php endif; ?>
</nav>
<?php endif; ?>
<?php endif; ?>
