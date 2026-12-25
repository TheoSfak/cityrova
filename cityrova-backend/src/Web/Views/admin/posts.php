<?php
/** @var list<array> $posts */
/** @var array $counts */
/** @var string $q */
/** @var string $modStatus */
/** @var string $type */
/** @var string $visibility */
/** @var int $page */
/** @var int $pages */
/** @var int $total */
/** @var ?string $flash */
$typeLabels = ['photo' => 'Φωτογραφία', 'text' => 'Κείμενο', 'route' => 'Διαδρομή', 'co_walk' => 'Μαζί βόλτα', 'walk_invitation' => 'Πρόσκληση', 'club_announcement' => 'Club ανακοίνωση', 'achievement' => 'Επίτευγμα', 'walk_recap' => 'Ανάμνηση ομαδικής βόλτας'];
$modLabels = ['visible' => 'Ορατή', 'flagged' => 'Επισημασμένη', 'removed' => 'Αφαιρέθηκε'];
$queryBase = array_filter(['q' => $q, 'moderation' => $modStatus, 'type' => $type, 'visibility' => $visibility], static fn ($v) => $v !== '');
?>
<header class="page-head">
    <div>
        <h1><?= e(__('admin.posts')) ?> <span class="muted">(<?= (int) $total ?>)</span></h1>
        <p class="muted">Αναζήτηση και άμεσο moderation αναρτήσεων κοινότητας (ακόμα και χωρίς αναφορά).</p>
    </div>
    <form class="filters" method="get" action="<?= e(url('/admin/posts')) ?>">
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="Κείμενο, @username ή #id" aria-label="Αναζήτηση">
        <select name="moderation" aria-label="Κατάσταση">
            <option value="">Όλες οι καταστάσεις</option>
            <?php foreach ($modLabels as $k => $label): ?>
                <option value="<?= e($k) ?>"<?= $modStatus === $k ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="type" aria-label="Είδος">
            <option value="">Όλα τα είδη</option>
            <?php foreach ($typeLabels as $k => $label): ?>
                <option value="<?= e($k) ?>"<?= $type === $k ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
        <button class="btn btn--quiet" type="submit">Αναζήτηση</button>
        <?php if ($queryBase): ?><a class="btn btn--quiet" href="<?= e(url('/admin/posts')) ?>">Καθαρισμός</a><?php endif; ?>
    </form>
</header>

<nav class="tabs">
    <a class="tab" href="<?= e(url('/admin/posts')) ?>"<?= $modStatus === '' ? ' aria-current="page"' : '' ?>>Όλες</a>
    <a class="tab" href="<?= e(url('/admin/posts', ['moderation' => 'flagged'])) ?>"<?= $modStatus === 'flagged' ? ' aria-current="page"' : '' ?>>Επισημασμένες <span class="tab__count"><?= (int) ($counts['flagged'] ?? 0) ?></span></a>
    <a class="tab" href="<?= e(url('/admin/posts', ['moderation' => 'removed'])) ?>"<?= $modStatus === 'removed' ? ' aria-current="page"' : '' ?>>Αφαιρεμένες <span class="tab__count"><?= (int) ($counts['removed'] ?? 0) ?></span></a>
    <a class="tab" href="<?= e(url('/admin/posts', ['moderation' => 'visible'])) ?>"<?= $modStatus === 'visible' ? ' aria-current="page"' : '' ?>>Ορατές <span class="tab__count"><?= (int) ($counts['visible'] ?? 0) ?></span></a>
</nav>

<?php if ($flash): ?><p class="alert" role="status"><?= e($flash) ?></p><?php endif; ?>

<?php if (!$posts): ?>
    <p class="empty">Δεν βρέθηκαν αναρτήσεις.</p>
<?php else: ?>
<div class="table-wrap">
<table class="table table--rows">
    <thead><tr><th>#</th><th>Συγγραφέας</th><th>Είδος</th><th>Περιεχόμενο</th><th>Ορατότητα</th><th>Κατάσταση</th><th>Πότε (UTC)</th><th>Ενέργεια</th></tr></thead>
    <tbody>
    <?php foreach ($posts as $po): ?>
        <tr>
            <td class="num">#<?= (int) $po['id'] ?></td>
            <td>
                <a href="<?= e(url('/admin/users/' . (int) $po['user_id'])) ?>">@<?= e((string) ($po['username'] ?? $po['user_id'])) ?></a>
                <?php if ($po['club_name']): ?><br><span class="muted small"><?= e($po['club_name']) ?></span><?php endif; ?>
            </td>
            <td class="small"><?= e($typeLabels[$po['post_type']] ?? $po['post_type']) ?></td>
            <td class="clip"><?= e(mb_substr((string) ($po['text_content'] ?: '—'), 0, 180)) ?></td>
            <td class="small"><?= e($po['visibility']) ?></td>
            <td><span class="badge badge--<?= e($po['moderation_status']) ?>"><?= e($modLabels[$po['moderation_status']] ?? $po['moderation_status']) ?></span></td>
            <td class="small"><?= e(substr((string) $po['created_at'], 0, 16)) ?></td>
            <td>
                <div class="actions">
                <?php if ($po['moderation_status'] !== 'removed'): ?>
                    <form method="post" action="<?= e(url('/admin/posts/' . (int) $po['id'] . '/moderate')) ?>" class="inline" data-confirm="Αφαίρεση της ανάρτησης #<?= (int) $po['id'] ?>;">
                        <?= \Cityrova\Core\Csrf::field() ?>
                        <input type="hidden" name="action" value="remove">
                        <button class="btn btn--danger btn--small" type="submit">Αφαίρεση</button>
                    </form>
                <?php endif; ?>
                <?php if ($po['moderation_status'] !== 'visible'): ?>
                    <form method="post" action="<?= e(url('/admin/posts/' . (int) $po['id'] . '/moderate')) ?>" class="inline">
                        <?= \Cityrova\Core\Csrf::field() ?>
                        <input type="hidden" name="action" value="restore">
                        <button class="btn btn--quiet btn--small" type="submit">Επαναφορά</button>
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
    <?php if ($page > 1): ?><a href="<?= e(url('/admin/posts', $queryBase + ['page' => $page - 1])) ?>">Προηγούμενη</a><?php endif; ?>
    <span>Σελίδα <?= $page ?> από <?= $pages ?></span>
    <?php if ($page < $pages): ?><a href="<?= e(url('/admin/posts', $queryBase + ['page' => $page + 1])) ?>">Επόμενη</a><?php endif; ?>
</nav>
<?php endif; ?>
<?php endif; ?>
