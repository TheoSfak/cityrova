<?php
/** @var list<array> $tours */
/** @var list<array> $applications */
/** @var list<array> $cities */
/** @var string $q */
/** @var string $status */
/** @var string $moderation */
/** @var int $cityId */
/** @var ?string $flash */
$hasFilters = $q !== '' || $status !== '' || $moderation !== '' || $cityId > 0;
?>
<header class="page-head">
    <div>
        <h1><?= e(__('admin.tours')) ?> <span class="muted">(<?= count($tours) ?>)</span></h1>
        <p class="muted">Ξεναγήσεις με στάσεις από πιστοποιημένους ξεναγούς.</p>
    </div>
    <form class="filters" method="get" action="<?= e(url('/admin/tours')) ?>">
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="Τίτλος ή @ξεναγός" aria-label="Αναζήτηση">
        <select name="status" aria-label="Κατάσταση">
            <option value="">Όλες</option>
            <option value="published"<?= $status === 'published' ? ' selected' : '' ?>>Δημοσιευμένες</option>
            <option value="draft"<?= $status === 'draft' ? ' selected' : '' ?>>Πρόχειρες</option>
        </select>
        <select name="moderation" aria-label="Moderation">
            <option value="">Moderation (όλα)</option>
            <option value="visible"<?= $moderation === 'visible' ? ' selected' : '' ?>>Ορατές</option>
            <option value="removed"<?= $moderation === 'removed' ? ' selected' : '' ?>>Αφαιρεμένες</option>
        </select>
        <select name="city_id" aria-label="Πόλη">
            <option value="">Όλες οι πόλεις</option>
            <?= \Cityrova\Core\View::render('admin/_city-options', ['cities' => $cities, 'selected' => (string) $cityId], null) ?>
        </select>
        <button class="btn btn--quiet" type="submit">Αναζήτηση</button>
        <?php if ($hasFilters): ?><a class="btn btn--quiet" href="<?= e(url('/admin/tours')) ?>">Καθαρισμός</a><?php endif; ?>
    </form>
</header>
<?php if ($flash): ?><p class="alert" role="status"><?= e($flash) ?></p><?php endif; ?>

<?php if (!empty($applications)): ?>
<section class="panel">
    <h2>Αιτήσεις ξεναγών (<?= count(array_filter($applications, static fn ($a) => $a['status'] === 'pending')) ?> σε αναμονή)</h2>
    <table class="table table--rows">
        <thead><tr><th>Χρήστης</th><th>Πόλη</th><th>Περιγραφή / Θεματολογία</th><th>Κατάσταση</th><th>Ενέργειες</th></tr></thead>
        <tbody>
        <?php foreach ($applications as $a): ?>
            <tr>
                <td><a href="<?= e(url('/admin/users/' . (int) $a['user_id'])) ?>"><strong><?= e((string) $a['display_name']) ?></strong></a><br><span class="muted small">@<?= e((string) $a['username']) ?></span></td>
                <td><?= e($a['city_name'] ?? '—') ?></td>
                <td class="small"><?= e((string) $a['pitch']) ?><?php if (!empty($a['sample_topics'])): ?><br><span class="muted">Θέματα: <?= e((string) $a['sample_topics']) ?></span><?php endif; ?></td>
                <td><span class="badge<?= $a['status'] === 'approved' ? ' badge--active' : ($a['status'] === 'pending' ? ' badge--warn' : '') ?>"><?= e($a['status']) ?></span></td>
                <td>
                    <?php if ($a['status'] === 'pending'): ?>
                        <form method="post" action="<?= e(url('/admin/guide-applications/' . (int) $a['id'] . '/review')) ?>" class="inline">
                            <?= \Cityrova\Core\Csrf::field() ?><input type="hidden" name="decision" value="approve">
                            <button class="btn btn--ok btn--small" type="submit">Έγκριση</button>
                        </form>
                        <form method="post" action="<?= e(url('/admin/guide-applications/' . (int) $a['id'] . '/review')) ?>" class="inline">
                            <?= \Cityrova\Core\Csrf::field() ?><input type="hidden" name="decision" value="decline">
                            <button class="btn btn--danger btn--small" type="submit">Απόρριψη</button>
                        </form>
                    <?php else: ?>
                        <span class="muted small"><?= e((string) ($a['reviewed_at'] ?? '')) ?></span>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</section>
<?php endif; ?>

<?php if (!$tours): ?>
    <p class="empty">Δεν βρέθηκαν ξεναγήσεις.</p>
<?php else: ?>
<div class="table-wrap">
<table class="table table--rows">
    <thead><tr><th>Ξενάγηση</th><th>Ξεναγός</th><th>Πόλη</th><th class="num">Στάσεις</th><th class="num">Ολοκληρώσεις</th><th class="num">Βαθμολογία</th><th>Κατάσταση</th></tr></thead>
    <tbody>
    <?php foreach ($tours as $t): ?>
        <tr>
            <td><a href="<?= e(url('/admin/tours/' . (int) $t['id'])) ?>"><strong><?= e($t['title']) ?></strong></a><br><span class="muted small"><?= e(number_format(((int) $t['distance_meters']) / 1000, 1, ',', '.')) ?> km</span></td>
            <td><a href="<?= e(url('/admin/users/' . (int) $t['user_id'])) ?>">@<?= e((string) $t['guide_username']) ?></a></td>
            <td><?= e($t['city_name'] ?? '—') ?></td>
            <td class="num"><?= (int) $t['stops_count'] ?></td>
            <td class="num"><?= (int) $t['completions'] ?></td>
            <td class="num"><?= $t['avg_rating'] !== null ? e((string) $t['avg_rating']) . ' ★' : '—' ?></td>
            <td>
                <span class="badge badge--<?= e($t['status']) ?>"><?= $t['status'] === 'published' ? 'Δημοσιευμένη' : 'Πρόχειρη' ?></span>
                <?php if ($t['moderation_status'] === 'removed'): ?><span class="badge badge--removed">Αφαιρέθηκε</span><?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php endif; ?>
