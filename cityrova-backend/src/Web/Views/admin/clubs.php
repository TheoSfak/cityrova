<?php
/** @var list<array> $clubs */
/** @var list<array> $cities */
/** @var string $q */
/** @var string $status */
/** @var string $visibility */
/** @var int $cityId */
/** @var bool $reported */
/** @var ?string $flash */
$states = ['active' => 'Ενεργό', 'archived' => 'Αρχειοθετημένο', 'removed' => 'Αφαιρέθηκε (moderation)'];
$hasFilters = $q !== '' || $status !== '' || $visibility !== '' || $cityId > 0 || $reported;
?>
<header class="page-head">
    <div>
        <h1><?= e(__('admin.clubs')) ?> <span class="muted">(<?= count($clubs) ?>)</span></h1>
        <p class="muted">Τα Walking Clubs της εφαρμογής. Διαχείριση κατάστασης, έλεγχος μελών/αναρτήσεων και οριστική διαγραφή.</p>
    </div>
    <form class="filters" method="get" action="<?= e(url('/admin/clubs')) ?>">
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="Όνομα ή slug" aria-label="Αναζήτηση">
        <select name="status" aria-label="Κατάσταση">
            <option value="">Όλες οι καταστάσεις</option>
            <?php foreach ($states as $k => $label): ?>
                <option value="<?= e($k) ?>"<?= $status === $k ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="visibility" aria-label="Ορατότητα">
            <option value="">Όλα</option>
            <option value="public"<?= $visibility === 'public' ? ' selected' : '' ?>>Ανοιχτά</option>
            <option value="private"<?= $visibility === 'private' ? ' selected' : '' ?>>Ιδιωτικά</option>
        </select>
        <select name="city_id" aria-label="Πόλη">
            <option value="">Όλες οι πόλεις</option>
            <?= \Cityrova\Core\View::render('admin/_city-options', ['cities' => $cities, 'selected' => (string) $cityId], null) ?>
        </select>
        <label class="small"><input type="checkbox" name="reported" value="1"<?= $reported ? ' checked' : '' ?>> Με αναφορές</label>
        <button class="btn btn--quiet" type="submit">Αναζήτηση</button>
        <?php if ($hasFilters): ?><a class="btn btn--quiet" href="<?= e(url('/admin/clubs')) ?>">Καθαρισμός</a><?php endif; ?>
    </form>
</header>
<?php if ($flash): ?><p class="alert" role="status"><?= e($flash) ?></p><?php endif; ?>

<div class="table-wrap">
<table class="table table--rows">
    <thead><tr><th>Club</th><th>Δημιουργός</th><th>Κατάσταση</th><th class="num">Μέλη</th><th class="num">Αναρτήσεις</th><th class="num">Αναφορές</th><th>Δημιουργήθηκε</th></tr></thead>
    <tbody>
    <?php foreach ($clubs as $c): ?>
        <tr>
            <td><a href="<?= e(url('/admin/clubs/' . (int) $c['id'])) ?>"><?= e($c['name']) ?></a><span class="muted"> · <?= e((string) $c['city_name']) ?><?= $c['visibility'] === 'private' ? ' · ιδιωτικό' : '' ?></span></td>
            <td><?= $c['creator_username'] !== null ? '@' . e($c['creator_username']) : '<span class="muted">–</span>' ?></td>
            <td><span class="badge<?= $c['status'] === 'active' ? ' badge--active' : ' badge--warn' ?>"><?= e($states[$c['status']] ?? $c['status']) ?></span></td>
            <td class="num"><?= (int) $c['member_count'] ?></td>
            <td class="num"><?= (int) $c['post_count'] ?></td>
            <td class="num"><?= (int) $c['open_reports'] ? '<strong>' . (int) $c['open_reports'] . '</strong>' : '0' ?></td>
            <td class="small"><?= e(date('d/m/Y', strtotime((string) $c['created_at']))) ?></td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$clubs): ?><tr><td colspan="7" class="muted"><?= $hasFilters ? 'Δεν βρέθηκε club με αυτά τα κριτήρια.' : 'Κανένα club ακόμα.' ?></td></tr><?php endif; ?>
    </tbody>
</table>
</div>
