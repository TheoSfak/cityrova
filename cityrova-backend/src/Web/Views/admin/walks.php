<?php
/** @var list<array> $walks */
/** @var array $counts */
/** @var string $q */
/** @var string $validation */
/** @var string $status */
/** @var int $page */
/** @var int $pages */
/** @var int $total */
/** @var ?string $flash */
$valLabels = ['valid' => 'Έγκυρη', 'suspicious' => 'Ύποπτη', 'too_short' => 'Πολύ μικρή', 'pending' => 'Σε έλεγχο'];
$stLabels = ['recording' => 'Καταγραφή', 'paused' => 'Παύση', 'processing' => 'Επεξεργασία', 'completed' => 'Ολοκληρώθηκε', 'cancelled' => 'Ακυρώθηκε', 'failed' => 'Απέτυχε'];
$queryBase = array_filter(['q' => $q, 'validation' => $validation, 'status' => $status], static fn ($v) => $v !== '');
?>
<header class="page-head">
    <div>
        <h1><?= e(__('admin.walks')) ?> <span class="muted">(<?= (int) $total ?>)</span></h1>
        <p class="muted">Έλεγχος καταγραφών GPS, anti-cheat, επανυπολογισμός διαδρομών και moderation δημοσιευμένων διαδρομών.</p>
    </div>
    <form class="filters" method="get" action="<?= e(url('/admin/walks')) ?>">
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="@username ή #session" aria-label="Αναζήτηση">
        <select name="validation" aria-label="Έλεγχος">
            <option value="">Όλοι οι έλεγχοι</option>
            <?php foreach ($valLabels as $k => $label): ?>
                <option value="<?= e($k) ?>"<?= $validation === $k ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="status" aria-label="Κατάσταση">
            <option value="">Όλες οι καταστάσεις</option>
            <?php foreach ($stLabels as $k => $label): ?>
                <option value="<?= e($k) ?>"<?= $status === $k ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
        <button class="btn btn--quiet" type="submit">Αναζήτηση</button>
        <a class="btn btn--quiet" href="<?= e(url('/admin/walks/export', $queryBase)) ?>">Εξαγωγή CSV</a>
        <?php if ($queryBase): ?><a class="btn btn--quiet" href="<?= e(url('/admin/walks')) ?>">Καθαρισμός</a><?php endif; ?>
    </form>
</header>

<section class="stat-strip">
    <span><strong><?= (int) ($counts['total'] ?? 0) ?></strong> σύνολο</span>
    <span><strong><?= (int) ($counts['live'] ?? 0) ?></strong> ζωντανές τώρα</span>
    <span><strong><?= (int) ($counts['suspicious'] ?? 0) ?></strong> ύποπτες</span>
    <span><strong><?= (int) ($counts['too_short'] ?? 0) ?></strong> πολύ μικρές</span>
    <span><strong><?= (int) ($counts['failed'] ?? 0) ?></strong> αποτυχημένες</span>
</section>

<?php if ($flash): ?><p class="alert" role="status"><?= e($flash) ?></p><?php endif; ?>

<?php if (!$walks): ?>
    <p class="empty">Δεν βρέθηκαν βόλτες.</p>
<?php else: ?>
<div class="table-wrap">
<table class="table table--rows">
    <thead><tr><th>#</th><th>Περιπατητής</th><th>Πόλη</th><th class="num">Απόσταση</th><th class="num">Σημεία</th><th>Κατάσταση</th><th>Έλεγχος</th><th>Διαδρομή</th><th>Έναρξη (UTC)</th><th>Ενέργειες</th></tr></thead>
    <tbody>
    <?php foreach ($walks as $w): ?>
        <tr>
            <td class="num">#<?= (int) $w['id'] ?></td>
            <td><a href="<?= e(url('/admin/users/' . (int) $w['user_id'])) ?>">@<?= e((string) ($w['username'] ?? $w['user_id'])) ?></a></td>
            <td><?= e($w['city_name'] ?? '—') ?></td>
            <td class="num"><?= e(number_format(((int) $w['distance_meters']) / 1000, 2, ',', '.')) ?> km<br><span class="muted small"><?= (int) round(((int) $w['active_duration_seconds']) / 60) ?> λ.</span></td>
            <td class="num small"><?= (int) $w['accepted_point_count'] ?> / <?= (int) $w['point_count'] ?></td>
            <td><span class="badge"><?= e($stLabels[$w['status']] ?? $w['status']) ?></span></td>
            <td><span class="badge badge--<?= e($w['validation_status']) ?>"><?= e($valLabels[$w['validation_status']] ?? $w['validation_status']) ?></span></td>
            <td class="small">
                <?php if ($w['route_id']): ?>
                    <span class="badge badge--<?= e($w['route_moderation_status']) ?>"><?= e($w['route_visibility']) ?></span>
                    <?php if ($w['route_visibility'] === 'public' && $w['route_moderation_status'] === 'visible'): ?>
                        <a href="<?= e(url('/r/' . $w['route_slug'])) ?>" target="_blank" rel="noopener">/r/…</a>
                    <?php endif; ?>
                <?php else: ?>—<?php endif; ?>
            </td>
            <td class="small"><?= e(substr((string) $w['started_at'], 0, 16)) ?></td>
            <td>
                <div class="actions">
                    <form method="post" action="<?= e(url('/admin/walks/' . (int) $w['id'] . '/reprocess')) ?>" class="inline">
                        <?= \Cityrova\Core\Csrf::field() ?>
                        <button class="btn btn--quiet btn--small" type="submit">Επανυπολογισμός</button>
                    </form>
                    <?php if ($w['validation_status'] !== 'valid'): ?>
                        <form method="post" action="<?= e(url('/admin/walks/' . (int) $w['id'] . '/validation')) ?>" class="inline">
                            <?= \Cityrova\Core\Csrf::field() ?>
                            <input type="hidden" name="validation_status" value="valid">
                            <button class="btn btn--ok btn--small" type="submit">Έγκριση</button>
                        </form>
                    <?php else: ?>
                        <form method="post" action="<?= e(url('/admin/walks/' . (int) $w['id'] . '/validation')) ?>" class="inline" data-confirm="Σήμανση της βόλτας #<?= (int) $w['id'] ?> ως ύποπτης;">
                            <?= \Cityrova\Core\Csrf::field() ?>
                            <input type="hidden" name="validation_status" value="suspicious">
                            <button class="btn btn--danger btn--small" type="submit">Ύποπτη</button>
                        </form>
                    <?php endif; ?>
                    <?php if ($w['route_id']): ?>
                        <form method="post" action="<?= e(url('/admin/walks/' . (int) $w['id'] . '/route-moderation')) ?>" class="inline">
                            <?= \Cityrova\Core\Csrf::field() ?>
                            <input type="hidden" name="moderation_status" value="<?= $w['route_moderation_status'] === 'removed' ? 'visible' : 'removed' ?>">
                            <button class="btn btn--quiet btn--small" type="submit"><?= $w['route_moderation_status'] === 'removed' ? 'Επαναφ. διαδρομής' : 'Απόκρυψη διαδρομής' ?></button>
                        </form>
                    <?php endif; ?>
                </div>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php if ($pages > 1): ?>
<nav class="pager">
    <?php if ($page > 1): ?><a href="<?= e(url('/admin/walks', $queryBase + ['page' => $page - 1])) ?>">Προηγούμενη</a><?php endif; ?>
    <span>Σελίδα <?= $page ?> από <?= $pages ?></span>
    <?php if ($page < $pages): ?><a href="<?= e(url('/admin/walks', $queryBase + ['page' => $page + 1])) ?>">Επόμενη</a><?php endif; ?>
</nav>
<?php endif; ?>
<?php endif; ?>
