<?php
/** @var list<array> $merchants */
/** @var array $summary */
/** @var list<array> $cities */
/** @var string $q */
/** @var string $status */
/** @var int $cityId */
/** @var bool $pendingOnly */
/** @var ?string $flash */
$states = ['lead' => 'Ενδιαφέρον', 'active' => 'Συνεργάτης', 'paused' => 'Σε παύση', 'ended' => 'Έληξε'];
$today = (new DateTimeImmutable('today', new DateTimeZone('Europe/Athens')))->format('Y-m-d');
$hasFilters = $q !== '' || $status !== '' || $cityId > 0 || $pendingOnly;
?>
<header class="page-head">
    <div>
        <h1><?= e(__('admin.merchants')) ?></h1>
        <p class="muted">Καταστήματα που δίνουν κουπόνια στα σεντούκια θησαυρού και στα επιτεύγματα.</p>
    </div>
    <form class="filters" method="get" action="<?= e(url('/admin/merchants')) ?>">
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="Όνομα, email ή πόλη" aria-label="Αναζήτηση">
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
        <label class="small"><input type="checkbox" name="pending" value="1"<?= $pendingOnly ? ' checked' : '' ?>> Προς έγκριση</label>
        <button class="btn btn--quiet" type="submit">Αναζήτηση</button>
        <a class="btn btn--quiet" href="<?= e(url('/admin/merchants/export', array_filter(['q' => $q, 'status' => $status, 'city_id' => $cityId ?: null, 'pending' => $pendingOnly ? '1' : null], static fn ($v) => $v !== '' && $v !== null))) ?>">Εξαγωγή CSV</a>
        <?php if ($hasFilters): ?><a class="btn btn--quiet" href="<?= e(url('/admin/merchants')) ?>">Καθαρισμός</a><?php endif; ?>
    </form>
</header>
<?php if ($flash): ?><p class="alert" role="status"><?= e($flash) ?></p><?php endif; ?>

<section class="stat-strip">
    <span><strong><?= (int) ($summary['leads'] ?? 0) ?></strong> ενδιαφερόμενα</span>
    <span><strong><?= (int) ($summary['active'] ?? 0) ?></strong> ενεργοί συνεργάτες</span>
    <span><strong><?= (int) ($summary['pending_offers'] ?? 0) ?></strong> προσφορές προς έγκριση</span>
    <span><strong><?= (int) ($summary['redeemed'] ?? 0) ?></strong> / <?= (int) ($summary['coupons'] ?? 0) ?> κουπόνια εξαργυρώθηκαν</span>
</section>

<section class="card">
    <h2>Νέο κατάστημα</h2>
    <form method="post" action="<?= e(url('/admin/merchants')) ?>" class="inline">
        <?= \Cityrova\Core\Csrf::field() ?>
        <input type="text" name="name" maxlength="120" placeholder="Όνομα καταστήματος" required>
        <button class="btn" type="submit">Προσθήκη</button>
    </form>
</section>

<div class="table-wrap">
<table class="table table--rows">
    <thead><tr><th>Κατάστημα</th><th>Κατάσταση</th><th>Έως</th><th class="num">Προς έγκριση</th><th class="num">Ενεργές</th><th class="num">Κουπόνια</th><th class="num">Εξαργυρώθηκαν</th></tr></thead>
    <tbody>
    <?php foreach ($merchants as $m):
        $until = max((string) $m['free_until'], (string) $m['paid_until']); ?>
        <tr>
            <td><a href="<?= e(url('/admin/merchants/' . (int) $m['id'])) ?>"><?= e($m['name']) ?></a><span class="muted"> · <?= e($m['city_name'] ?? $m['city_text'] ?? '') ?></span></td>
            <td><span class="badge<?= $m['status'] === 'active' ? ' badge--active' : ($m['status'] === 'lead' ? ' badge--warn' : '') ?>"><?= e($states[$m['status']] ?? $m['status']) ?></span></td>
            <td class="small"><?= $until !== '' ? e(date('d/m/Y', strtotime($until))) . ($m['free_until'] !== null && $m['free_until'] >= $today ? ' (δωρεάν)' : '') . ($until < $today ? ' <span class="badge badge--warn">έληξε</span>' : '') : '–' ?></td>
            <td class="num"><?= (int) $m['pending'] ? '<span class="badge badge--warn">' . (int) $m['pending'] . '</span>' : '0' ?></td>
            <td class="num"><?= (int) $m['active_offers'] ?></td>
            <td class="num"><?= (int) $m['coupons'] ?></td>
            <td class="num"><?= (int) $m['redeemed'] ?></td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$merchants): ?><tr><td colspan="7" class="muted">Κανένα κατάστημα με αυτά τα κριτήρια.</td></tr><?php endif; ?>
    </tbody>
</table>
</div>
