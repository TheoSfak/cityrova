<?php
/** @var list<array> $challenges */
/** @var list<array> $cities */
/** @var string $kind */
/** @var string $status */
/** @var string $q */
/** @var array $errors */
/** @var array $old */
/** @var ?string $flash */
$v = static fn (string $k, mixed $d = '') => $old[$k] ?? $d;
$err = static fn (string $k): string => isset($errors[$k]) ? '<span class="error">' . e($errors[$k]) . '</span>' : '';
$metrics = ['distance' => 'Απόσταση (km)', 'walks' => 'Αριθμός βολτών', 'active_minutes' => 'Λεπτά περπατήματος', 'active_days' => 'Ημέρες με βόλτα', 'streak_days' => 'Συνεχόμενες ημέρες'];
$kinds = ['official' => 'Επίσημη', 'club' => 'Club', 'buddies' => 'Buddies'];
$states = ['active' => 'Ενεργή', 'cancelled' => 'Ακυρώθηκε', 'removed' => 'Αφαιρέθηκε'];
$hasFilters = $kind !== '' || $status !== '' || $q !== '';
?>
<header class="page-head">
    <div>
        <h1><?= e(__('admin.challenges')) ?></h1>
        <p class="muted">Οι επίσημες προκλήσεις είναι ανοιχτές σε όλους. Μετρούν μόνο ολοκληρωμένες βόλτες που πέρασαν τον έλεγχο, μέσα στις ημερομηνίες της πρόκλησης (και στην πόλη, αν οριστεί).</p>
    </div>
    <form class="filters" method="get" action="<?= e(url('/admin/challenges')) ?>">
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="Τίτλος πρόκλησης" aria-label="Αναζήτηση">
        <select name="kind" aria-label="Είδος">
            <option value="">Όλα τα είδη</option>
            <?php foreach ($kinds as $k => $label): ?>
                <option value="<?= e($k) ?>"<?= $kind === $k ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="status" aria-label="Κατάσταση">
            <option value="">Όλες οι καταστάσεις</option>
            <?php foreach ($states as $k => $label): ?>
                <option value="<?= e($k) ?>"<?= $status === $k ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
        <button class="btn btn--quiet" type="submit">Φιλτράρισμα</button>
        <?php if ($hasFilters): ?><a class="btn btn--quiet" href="<?= e(url('/admin/challenges')) ?>">Καθαρισμός</a><?php endif; ?>
    </form>
</header>
<?php if ($flash): ?><p class="alert" role="status"><?= e($flash) ?></p><?php endif; ?>

<section class="card">
    <h2>Νέα επίσημη πρόκληση</h2>
    <form method="post" action="<?= e(url('/admin/challenges')) ?>" class="stack">
        <?= \Cityrova\Core\Csrf::field() ?>
        <div class="form-grid form-grid--2">
            <label>Τίτλος <input type="text" name="title" value="<?= e((string) $v('title')) ?>" maxlength="120" required><?= $err('title') ?></label>
            <label>Μέτρο
                <select name="metric">
                    <?php foreach ($metrics as $key => $label): ?>
                        <option value="<?= $key ?>"<?= $v('metric', 'distance') === $key ? ' selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select><?= $err('metric') ?>
            </label>
            <label>Στόχος <span class="muted">km για απόσταση, αλλιώς αριθμός</span>
                <input type="number" name="goal_value" min="1" step="any" value="<?= e((string) $v('goal_value')) ?>" required><?= $err('goal_value') ?>
            </label>
            <label>Πόλη <span class="muted">προαιρετικά</span>
                <select name="city_id">
                    <option value="">Όλες οι πόλεις</option>
                    <?= \Cityrova\Core\View::render('admin/_city-options', ['cities' => $cities, 'selected' => (string) $v('city_id')], null) ?>
                </select><?= $err('city_id') ?>
            </label>
            <label>Έναρξη (ώρα Ελλάδας) <input type="datetime-local" name="starts_at" value="<?= e((string) $v('starts_at')) ?>" required><?= $err('starts_at') ?></label>
            <label>Λήξη (ώρα Ελλάδας) <input type="datetime-local" name="ends_at" value="<?= e((string) $v('ends_at')) ?>" required><?= $err('ends_at') ?></label>
        </div>
        <label>Περιγραφή <textarea name="description" rows="2" maxlength="1000"><?= e((string) $v('description')) ?></textarea><?= $err('description') ?></label>
        <div class="actions"><button class="btn" type="submit">Δημιουργία</button></div>
    </form>
</section>

<div class="table-wrap">
<table class="table table--rows">
    <thead><tr><th>Πρόκληση</th><th>Είδος</th><th>Στόχος</th><th>Διάρκεια (UTC)</th><th class="num">Συμμετέχοντες</th><th>Κατάσταση</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($challenges as $c): ?>
        <tr>
            <td>
                <a href="<?= e(url('/admin/challenges/' . (int) $c['id'])) ?>"><strong><?= e($c['title']) ?></strong></a>
                <?= $c['city_name'] ? ' <span class="muted">· ' . e($c['city_name']) . '</span>' : '' ?>
                <?= $c['club_name'] ? ' <span class="muted">· ' . e($c['club_name']) . '</span>' : '' ?>
            </td>
            <td><?= e($kinds[$c['kind']] ?? $c['kind']) ?></td>
            <td><?= e($c['metric'] === 'distance' ? number_format($c['goal_value'] / 1000, 1, ',', '.') . ' km' : $c['goal_value'] . ' · ' . ($metrics[$c['metric']] ?? $c['metric'])) ?></td>
            <td class="small"><?= e(substr((string) $c['starts_at'], 0, 16)) ?> → <?= e(substr((string) $c['ends_at'], 0, 16)) ?></td>
            <td class="num"><?= (int) $c['participant_count'] ?></td>
            <td><span class="badge badge--<?= e($c['status']) ?>"><?= e($states[$c['status']] ?? $c['status']) ?></span></td>
            <td>
                <?php foreach ($c['status'] === 'active' ? ['cancelled' => 'Ακύρωση', 'removed' => 'Αφαίρεση'] : ['active' => 'Επαναφορά'] as $to => $label): ?>
                    <form class="inline" method="post" action="<?= e(url('/admin/challenges/' . (int) $c['id'] . '/status')) ?>"><?= \Cityrova\Core\Csrf::field() ?><input type="hidden" name="status" value="<?= $to ?>"><button class="btn btn--small <?= $to === 'active' ? 'btn--quiet' : 'btn--danger' ?>" type="submit"><?= e($label) ?></button></form>
                <?php endforeach; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$challenges): ?><tr><td colspan="7" class="muted">Καμία πρόκληση ακόμα.</td></tr><?php endif; ?>
    </tbody>
</table>
</div>
