<?php
/** @var array $c */
/** @var list<array> $participants */
/** @var list<array> $cities */
/** @var array $errors */
/** @var array $old */
/** @var ?string $flash */
$metrics = ['distance' => 'Απόσταση (km)', 'walks' => 'Αριθμός βολτών', 'active_minutes' => 'Λεπτά περπατήματος', 'active_days' => 'Ημέρες με βόλτα', 'streak_days' => 'Συνεχόμενες ημέρες'];
$kinds = ['official' => 'Επίσημη', 'club' => 'Club', 'buddies' => 'Buddies'];
$states = ['active' => 'Ενεργή', 'cancelled' => 'Ακυρώθηκε', 'removed' => 'Αφαιρέθηκε'];
$v = static fn (string $k, mixed $d = '') => $old[$k] ?? $d;
$err = static fn (string $k): string => isset($errors[$k]) ? '<span class="error">' . e($errors[$k]) . '</span>' : '';
$goalDefault = $c['metric'] === 'distance' ? (string) ($c['goal_value'] / 1000) : (string) $c['goal_value'];
$endsLocal = (new DateTimeImmutable($c['ends_at'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Europe/Athens'))->format('Y-m-d\TH:i');
?>
<header class="page-head">
    <div>
        <p class="crumbs"><a href="<?= e(url('/admin/challenges')) ?>">← <?= e(__('admin.challenges')) ?></a></p>
        <h1><?= e($c['title']) ?> <span class="badge badge--<?= e($c['status']) ?>"><?= e($states[$c['status']] ?? $c['status']) ?></span></h1>
        <p class="muted"><?= e($kinds[$c['kind']] ?? $c['kind']) ?> · <?= e($metrics[$c['metric']] ?? $c['metric']) ?><?= $c['city_name'] ? ' · ' . e($c['city_name']) : '' ?><?= $c['club_name'] ? ' · ' . e($c['club_name']) : '' ?></p>
    </div>
    <div class="page-head__actions">
        <?php foreach ($c['status'] === 'active' ? ['cancelled' => 'Ακύρωση', 'removed' => 'Αφαίρεση'] : ['active' => 'Επαναφορά'] as $to => $label): ?>
            <form class="inline" method="post" action="<?= e(url('/admin/challenges/' . (int) $c['id'] . '/status')) ?>">
                <?= \Cityrova\Core\Csrf::field() ?>
                <input type="hidden" name="status" value="<?= $to ?>">
                <input type="hidden" name="back" value="detail">
                <button class="btn btn--small <?= $to === 'active' ? 'btn--quiet' : 'btn--danger' ?>" type="submit"><?= e($label) ?></button>
            </form>
        <?php endforeach; ?>
    </div>
</header>

<?php if ($flash): ?><p class="alert" role="status"><?= e($flash) ?></p><?php endif; ?>

<div class="columns">
    <section class="panel">
        <h2>Επεξεργασία πρόκλησης</h2>
        <form method="post" action="<?= e(url('/admin/challenges/' . (int) $c['id'])) ?>" class="stack">
            <?= \Cityrova\Core\Csrf::field() ?>
            <label>Τίτλος <input type="text" name="title" value="<?= e((string) $v('title', $c['title'])) ?>" maxlength="120" required><?= $err('title') ?></label>
            <label>Περιγραφή <textarea name="description" rows="3" maxlength="1000"><?= e((string) $v('description', (string) ($c['description'] ?? ''))) ?></textarea><?= $err('description') ?></label>
            <label>Στόχος (<?= e($c['metric'] === 'distance' ? 'km' : $c['metric']) ?>)
                <input type="number" name="goal_value" min="1" step="any" value="<?= e((string) $v('goal_value', $goalDefault)) ?>" required><?= $err('goal_value') ?>
            </label>
            <label>Λήξη (ώρα Ελλάδας) <input type="datetime-local" name="ends_at" value="<?= e((string) $v('ends_at', $endsLocal)) ?>" required><?= $err('ends_at') ?></label>
            <?php if ($c['kind'] === 'official'): ?>
            <label>Πόλη
                <select name="city_id">
                    <option value="">Όλες οι πόλεις</option>
                    <?= \Cityrova\Core\View::render('admin/_city-options', ['cities' => $cities, 'selected' => (string) $v('city_id', (string) ($c['city_id'] ?? ''))], null) ?>
                </select><?= $err('city_id') ?>
            </label>
            <?php endif; ?>
            <div class="actions"><button class="btn" type="submit">Αποθήκευση &amp; επανυπολογισμός</button></div>
        </form>
    </section>

    <section class="panel">
        <h2>Κατάταξη συμμετεχόντων (<?= count($participants) ?>)</h2>
        <?php if (!$participants): ?><p class="muted">Κανένας συμμετέχων ακόμα.</p><?php else: ?>
        <table class="table">
            <thead><tr><th>#</th><th>Χρήστης</th><th>Κατάσταση</th><th class="num">Πρόοδος</th><th>Ολοκλήρωση</th></tr></thead>
            <tbody>
            <?php foreach ($participants as $idx => $p): ?>
                <tr>
                    <td class="num"><?= $idx + 1 ?></td>
                    <td><a href="<?= e(url('/admin/users/' . (int) $p['user_id'])) ?>">@<?= e((string) $p['username']) ?></a></td>
                    <td><span class="badge"><?= e($p['status']) ?></span></td>
                    <td class="num"><?= e($c['metric'] === 'distance' ? number_format(((int) $p['progress_value']) / 1000, 1, ',', '.') . ' km' : (string) (int) $p['progress_value']) ?></td>
                    <td class="small"><?= $p['completed_at'] ? '<span class="badge badge--active">✓ ' . e(substr((string) $p['completed_at'], 0, 10)) . '</span>' : '—' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </section>
</div>
