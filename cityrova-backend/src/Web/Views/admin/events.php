<?php
/** @var list<array> $events */
/** @var list<array> $cities */
/** @var string $q */
/** @var string $status */
/** @var int $cityId */
/** @var ?string $flash */
$states = ['scheduled' => 'Προγραμματισμένη', 'cancelled' => 'Ακυρώθηκε', 'completed' => 'Ολοκληρώθηκε', 'removed' => 'Αφαιρέθηκε'];
$hasFilters = $q !== '' || $status !== '' || $cityId > 0;
?>
<header class="page-head">
    <div>
        <h1><?= e(__('admin.events')) ?> <span class="muted">(<?= count($events) ?>)</span></h1>
        <p class="muted">Ομαδικές βόλτες: έλεγχος συμμετεχόντων, ακύρωση ή απόκρυψη προβληματικών εκδηλώσεων.</p>
    </div>
    <form class="filters" method="get" action="<?= e(url('/admin/events')) ?>">
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="Τίτλος, σημείο ή @διοργανωτής" aria-label="Αναζήτηση">
        <select name="status" aria-label="Κατάσταση">
            <option value="">Όλες οι καταστάσεις</option>
            <?php foreach ($states as $k => $label): ?>
                <option value="<?= e($k) ?>"<?= $status === $k ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="city_id" aria-label="Πόλη">
            <option value="">Όλες οι πόλεις</option>
            <?= \Cityrova\Core\View::render('admin/_city-options', ['cities' => $cities, 'selected' => (string) $cityId], null) ?>
        </select>
        <button class="btn btn--quiet" type="submit">Αναζήτηση</button>
        <?php if ($hasFilters): ?><a class="btn btn--quiet" href="<?= e(url('/admin/events')) ?>">Καθαρισμός</a><?php endif; ?>
    </form>
</header>
<?php if ($flash): ?><p class="alert" role="status"><?= e($flash) ?></p><?php endif; ?>

<?php if (!$events): ?>
    <p class="empty">Δεν βρέθηκαν ομαδικές βόλτες.</p>
<?php else: ?>
<div class="table-wrap">
<table class="table table--rows">
    <thead><tr><th>Ομαδική βόλτα</th><th>Διοργανωτής</th><th>Πόλη</th><th>Σημείο συνάντησης</th><th>Έναρξη (UTC)</th><th class="num">Συμμ.</th><th>Κατάσταση</th></tr></thead>
    <tbody>
    <?php foreach ($events as $ev): ?>
        <tr>
            <td>
                <a href="<?= e(url('/admin/events/' . (int) $ev['id'])) ?>"><strong><?= e($ev['title']) ?></strong></a>
                <?php if ($ev['club_name']): ?><br><span class="muted small">Club: <?= e($ev['club_name']) ?></span><?php endif; ?>
            </td>
            <td><?= $ev['organizer_username'] ? '<a href="' . e(url('/admin/users/' . (int) $ev['organizer_user_id'])) . '">@' . e($ev['organizer_username']) . '</a>' : '—' ?></td>
            <td><?= e($ev['city_name'] ?? '—') ?></td>
            <td class="small clip"><?= e($ev['meeting_point_label']) ?></td>
            <td class="small"><?= e(substr((string) $ev['starts_at'], 0, 16)) ?></td>
            <td class="num"><?= (int) $ev['participant_count'] ?></td>
            <td><span class="badge badge--<?= e($ev['status']) ?>"><?= e($states[$ev['status']] ?? $ev['status']) ?></span></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php endif; ?>
