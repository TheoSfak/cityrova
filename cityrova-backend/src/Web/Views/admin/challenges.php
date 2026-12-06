<?php
/** @var list<array> $challenges */
/** @var list<array> $cities */
/** @var array $errors */
/** @var array $old */
/** @var ?string $flash */
$v = static fn (string $k, mixed $d = '') => $old[$k] ?? $d;
$err = static fn (string $k): string => isset($errors[$k]) ? '<span class="error">' . e($errors[$k]) . '</span>' : '';
$metrics = ['distance' => 'Απόσταση (km)', 'walks' => 'Αριθμός βολτών', 'active_minutes' => 'Λεπτά περπατήματος', 'active_days' => 'Ημέρες με βόλτα', 'streak_days' => 'Συνεχόμενες ημέρες'];
$kinds = ['official' => 'Επίσημη', 'club' => 'Club', 'buddies' => 'Buddies'];
$states = ['active' => 'Ενεργή', 'cancelled' => 'Ακυρώθηκε', 'removed' => 'Αφαιρέθηκε'];
?>
<header class="page-head">
    <div>
        <h1><?= e(__('admin.challenges')) ?></h1>
        <p class="muted">Οι επίσημες προκλήσεις είναι ανοιχτές σε όλους. Μετρούν μόνο ολοκληρωμένες βόλτες που πέρασαν τον έλεγχο, μέσα στις ημερομηνίες της πρόκλησης (και στην πόλη, αν οριστεί). Οι κατατάξεις φαίνονται μόνο σε όσους συμμετέχουν, και μόνο όσοι το επιλέγουν εμφανίζονται.</p>
    </div>
</header>
<?php if ($flash): ?><p class="alert" role="status"><?= e($flash) ?></p><?php endif; ?>

<section class="card">
    <h2>Νέα επίσημη πρόκληση</h2>
    <form method="post" action="<?= e(url('/admin/challenges')) ?>" class="stack">
        <?= \Cityrova\Core\Csrf::field() ?>
        <label>Τίτλος <input type="text" name="title" value="<?= e((string) $v('title')) ?>" maxlength="120" required><?= $err('title') ?></label>
        <label>Περιγραφή <textarea name="description" rows="3" maxlength="1000"><?= e((string) $v('description')) ?></textarea><?= $err('description') ?></label>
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
        <label>Έναρξη (ώρα Ελλάδας) <input type="datetime-local" name="starts_at" value="<?= e((string) $v('starts_at')) ?>" required><?= $err('starts_at') ?></label>
        <label>Λήξη (ώρα Ελλάδας) <input type="datetime-local" name="ends_at" value="<?= e((string) $v('ends_at')) ?>" required><?= $err('ends_at') ?></label>
        <label>Πόλη <span class="muted">προαιρετικά: μετρούν μόνο βόλτες σε αυτή την πόλη</span>
            <select name="city_id">
                <option value="">Όλες οι πόλεις</option>
                <?php foreach ($cities as $c): ?>
                    <option value="<?= (int) $c['id'] ?>"<?= (string) $v('city_id') === (string) $c['id'] ? ' selected' : '' ?>><?= e($c['name']) ?></option>
                <?php endforeach; ?>
            </select><?= $err('city_id') ?>
        </label>
        <div class="actions"><button class="btn" type="submit">Δημιουργία</button></div>
    </form>
</section>

<table class="table table--rows">
    <thead><tr><th>Πρόκληση</th><th>Είδος</th><th>Στόχος</th><th>Διάρκεια (UTC)</th><th class="num">Συμμετέχοντες</th><th>Κατάσταση</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($challenges as $c): ?>
        <tr>
            <td><?= e($c['title']) ?><?= $c['city_name'] ? ' <span class="muted">· ' . e($c['city_name']) . '</span>' : '' ?><?= $c['club_name'] ? ' <span class="muted">· ' . e($c['club_name']) . '</span>' : '' ?></td>
            <td><?= e($kinds[$c['kind']] ?? $c['kind']) ?></td>
            <td><?= e($c['metric'] === 'distance' ? number_format($c['goal_value'] / 1000, 1, ',', '.') . ' km' : $c['goal_value'] . ' · ' . ($metrics[$c['metric']] ?? $c['metric'])) ?></td>
            <td class="small"><?= e(substr((string) $c['starts_at'], 0, 16)) ?> → <?= e(substr((string) $c['ends_at'], 0, 16)) ?></td>
            <td class="num"><?= (int) $c['participant_count'] ?></td>
            <td><?= e($states[$c['status']] ?? $c['status']) ?></td>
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
