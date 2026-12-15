<?php
/** @var array $c */
/** @var array $stats */
/** @var ?array $explore */
/** @var list<array> $countries */
/** @var ?string $flash */
$jobs = [
    'heatmap.city' => ['Επανυπολογισμός Heatmap', 'Υπολογίζει ξανά τα συγκεντρωτικά κελιά H3 της πόλης.'],
    'explore.names' => ['Ονόματα γειτονιών (OSM)', 'Ανακτά ονόματα περιοχών από το OpenStreetMap.'],
    'places.fetch' => ['Ανάκτηση αξιοθέατων (OSM)', 'Φέρνει τοπόσημα/αξιοθέατα για κάρτες τόπων.'],
    'places.stories' => ['Ιστορίες Wikipedia', 'Εμπλουτίζει τα σπάνια τοπόσημα με περίληψη Wikipedia.'],
];
?>
<header class="page-head">
    <div>
        <p class="crumbs"><a href="<?= e(url('/admin/cities')) ?>">← <?= e(__('admin.cities')) ?></a></p>
        <h1><?= e($c['name']) ?> <span class="badge <?= (int) $c['is_active'] ? 'badge--active' : 'badge--suspended' ?>"><?= (int) $c['is_active'] ? 'Ενεργή' : 'Ανενεργή' ?></span></h1>
        <p class="muted"><code><?= e($c['slug']) ?></code> · <?= e($c['country_code']) ?> · <?= e($c['timezone']) ?></p>
    </div>
    <a class="btn btn--quiet btn--small" href="<?= e(url('/explore/' . $c['slug'])) ?>" target="_blank" rel="noopener">Δημόσια σελίδα Explore</a>
</header>
<?php if ($flash): ?><p class="alert" role="status"><?= e($flash) ?></p><?php endif; ?>

<section class="stat-strip">
    <span><strong><?= (int) ($stats['members'] ?? 0) ?></strong> μέλη</span>
    <span><strong><?= (int) ($stats['clubs'] ?? 0) ?></strong> clubs</span>
    <span><strong><?= (int) ($stats['events'] ?? 0) ?></strong> ομαδικές βόλτες</span>
    <span><strong><?= (int) ($stats['tours'] ?? 0) ?></strong> ξεναγήσεις</span>
    <span><strong><?= (int) ($stats['districts'] ?? 0) ?></strong> γειτονιές</span>
    <span><strong><?= (int) ($stats['places'] ?? 0) ?></strong> τοπόσημα</span>
    <span><strong><?= (int) ($stats['heatmap_cells'] ?? 0) ?></strong> κελιά heatmap</span>
</section>

<div class="columns">
    <section class="panel">
        <h2>Στοιχεία πόλης</h2>
        <form method="post" action="<?= e(url('/admin/cities/' . (int) $c['id'])) ?>" class="stack">
            <?= \Cityrova\Core\Csrf::field() ?>
            <label class="check"><input type="checkbox" name="is_active" value="1"<?= (int) $c['is_active'] ? ' checked' : '' ?>> Ενεργή πόλη (εμφανίζεται στην εφαρμογή &amp; στην Εξερεύνηση)</label>
            <div class="form-grid form-grid--2">
                <label>Όνομα (Ελληνικά) <input type="text" name="name" value="<?= e($c['name']) ?>" maxlength="120" required></label>
                <label>Όνομα (Αγγλικά) <input type="text" name="name_en" value="<?= e((string) $c['name_en']) ?>" maxlength="120"></label>
                <label>Χώρα
                    <select name="country_code">
                        <?php foreach ($countries as $co): ?>
                            <option value="<?= e($co['code']) ?>"<?= $c['country_code'] === $co['code'] ? ' selected' : '' ?>><?= e($co['name']) ?> (<?= e($co['code']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Ζώνη ώρας <input type="text" name="timezone" value="<?= e($c['timezone']) ?>" required></label>
                <label>Κέντρο Lat <input type="number" step="any" name="center_lat" value="<?= e((string) $c['center_lat']) ?>"></label>
                <label>Κέντρο Lng <input type="number" step="any" name="center_lng" value="<?= e((string) $c['center_lng']) ?>"></label>
                <label>Πληθυσμός <input type="number" min="0" name="population" value="<?= e((string) $c['population']) ?>"></label>
            </div>
            <div class="actions"><button class="btn" type="submit">Αποθήκευση</button></div>
        </form>
    </section>

    <section class="panel">
        <h2>Εργασίες χάρτη &amp; Εξερεύνησης</h2>
        <?php if ($explore): ?>
            <p class="small muted">Ονόματα γειτονιών: <?= e($explore['names_at'] ?? '—') ?> · Τοπόσημα: <?= e($explore['places_at'] ?? '—') ?> · Ιστορίες: <?= e($explore['stories_at'] ?? '—') ?></p>
        <?php endif; ?>
        <div class="stack">
            <?php foreach ($jobs as $jobKey => [$label, $desc]): ?>
                <div>
                    <form method="post" action="<?= e(url('/admin/cities/' . (int) $c['id'] . '/job')) ?>" class="inline">
                        <?= \Cityrova\Core\Csrf::field() ?>
                        <input type="hidden" name="job" value="<?= e($jobKey) ?>">
                        <button class="btn btn--quiet btn--small" type="submit"><?= e($label) ?></button>
                    </form>
                    <p class="small muted"><?= e($desc) ?></p>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
</div>
