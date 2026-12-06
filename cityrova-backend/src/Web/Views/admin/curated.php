<?php
/** @var array $routes */ /** @var ?string $flash */ /** @var array $errors */ /** @var string $link */
$statusLabel = ['draft' => 'Πρόχειρη', 'published' => 'Δημοσιευμένη'];
?>
<header class="page-head">
    <div>
        <h1><?= e(__('admin.curated')) ?></h1>
        <p class="muted">Διαδρομές για τον χάρτη και την Εξερεύνηση από την πρώτη μέρα. Της ομάδας: από αρχείο GPX, ολόκληρη η διαδρομή είναι δημόσια. Της κοινότητας: η δημόσια διαδρομή ενός χρήστη, όπως τη δημοσίευσε (με κομμένη αρχή, τέλος και ζώνες απορρήτου).</p>
    </div>
    <a class="btn" href="<?= e(url('/admin/curated/new')) ?>">Νέα διαδρομή από GPX</a>
</header>
<?php if ($flash): ?><p class="alert" role="status"><?= e($flash) ?></p><?php endif; ?>

<section class="panel">
    <h2>Πρόταση διαδρομής χρήστη</h2>
    <form method="post" action="<?= e(url('/admin/curated/feature')) ?>" class="filters">
        <?= \Cityrova\Core\Csrf::field() ?>
        <input type="text" name="link" value="<?= e($link) ?>" placeholder="https://…/r/…" aria-label="Σύνδεσμος δημόσιας διαδρομής" size="48" required>
        <button class="btn btn--quiet" type="submit">Προσθήκη στις επιλεγμένες</button>
    </form>
    <?php if (!empty($errors['link'])): ?><p class="alert alert--error"><?= e($errors['link']) ?></p><?php endif; ?>
</section>

<?php if (!$routes): ?>
    <p class="empty">Δεν υπάρχουν ακόμη επιλεγμένες διαδρομές.</p>
<?php else: ?>
<table class="table table--rows">
    <thead><tr><th>Διαδρομή</th><th>Πόλη</th><th>Πηγή</th><th class="num">km</th><th class="num">Φωτ.</th><th>Κατάσταση</th><th class="num">Σειρά</th></tr></thead>
    <tbody>
    <?php foreach ($routes as $r): ?>
        <tr>
            <td><a href="<?= e(url('/admin/curated/' . (int) $r['route_id'])) ?>"><?= e($r['title'] ?: '(χωρίς τίτλο)') ?></a></td>
            <td><?= e($r['city_name'] ?? '—') ?></td>
            <td><?= $r['source'] === 'team' ? 'Ομάδα' : 'Κοινότητα · @' . e((string) $r['username']) ?></td>
            <td class="num"><?= e(number_format($r['distance_meters'] / 1000, 1, ',', '.')) ?></td>
            <td class="num"><?= (int) $r['photo_count'] ?></td>
            <td>
                <span class="badge <?= $r['status'] === 'published' && $r['visibility'] === 'public' ? 'badge--active' : '' ?>"><?= e($statusLabel[$r['status']]) ?></span>
                <?php if ($r['status'] === 'published' && $r['visibility'] !== 'public'): ?><span class="badge badge--warn">ο χρήστης την έκανε ιδιωτική</span><?php endif; ?>
            </td>
            <td class="num"><?= (int) $r['sort_order'] ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>
