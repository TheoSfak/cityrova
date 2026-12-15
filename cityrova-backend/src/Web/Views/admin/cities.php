<?php
/** @var list<array> $cities */
/** @var list<array> $countries */
/** @var string $q */
/** @var string $country */
/** @var string $active */
/** @var ?string $flash */
$hasFilters = $q !== '' || $country !== '' || $active !== '';
?>
<header class="page-head">
    <div>
        <h1><?= e(__('admin.cities')) ?> <span class="muted">(<?= count($cities) ?>)</span></h1>
        <p class="muted">Διαχείριση ενεργών πόλεων, συντεταγμένων, γειτονιών, σημείων ενδιαφέροντος και εργασιών χάρτη.</p>
    </div>
    <form class="filters" method="get" action="<?= e(url('/admin/cities')) ?>">
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="Όνομα ή slug" aria-label="Αναζήτηση">
        <select name="country" aria-label="Χώρα">
            <option value="">Όλες οι χώρες</option>
            <?php foreach ($countries as $co): ?>
                <option value="<?= e($co['code']) ?>"<?= $country === $co['code'] ? ' selected' : '' ?>><?= e($co['name']) ?> (<?= e($co['code']) ?>)</option>
            <?php endforeach; ?>
        </select>
        <select name="active" aria-label="Κατάσταση">
            <option value="">Όλες</option>
            <option value="1"<?= $active === '1' ? ' selected' : '' ?>>Ενεργές</option>
            <option value="0"<?= $active === '0' ? ' selected' : '' ?>>Ανενεργές</option>
        </select>
        <button class="btn btn--quiet" type="submit">Αναζήτηση</button>
        <?php if ($hasFilters): ?><a class="btn btn--quiet" href="<?= e(url('/admin/cities')) ?>">Καθαρισμός</a><?php endif; ?>
    </form>
</header>
<?php if ($flash): ?><p class="alert" role="status"><?= e($flash) ?></p><?php endif; ?>

<section class="card">
    <h2>Προσθήκη νέας πόλης</h2>
    <form method="post" action="<?= e(url('/admin/cities')) ?>" class="stack">
        <?= \Cityrova\Core\Csrf::field() ?>
        <div class="form-grid">
            <label>Όνομα (Ελληνικά) <input type="text" name="name" maxlength="120" required></label>
            <label>Όνομα (Αγγλικά) <input type="text" name="name_en" maxlength="120"></label>
            <label>Χώρα
                <select name="country_code">
                    <?php foreach ($countries as $co): ?>
                        <option value="<?= e($co['code']) ?>"<?= $co['code'] === 'GR' ? ' selected' : '' ?>><?= e($co['name']) ?> (<?= e($co['code']) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Ζώνη ώρας <input type="text" name="timezone" value="Europe/Athens" required></label>
            <label>Γεωγρ. πλάτος (lat) <input type="number" step="any" name="center_lat" placeholder="37.9838"></label>
            <label>Γεωγρ. μήκος (lng) <input type="number" step="any" name="center_lng" placeholder="23.7275"></label>
            <label>Πληθυσμός <input type="number" min="0" name="population" placeholder="664000"></label>
        </div>
        <div class="actions"><button class="btn" type="submit">Προσθήκη πόλης</button></div>
    </form>
</section>

<div class="table-wrap">
<table class="table table--rows">
    <thead><tr><th>Πόλη</th><th>Χώρα / Ζώνη</th><th>Κατάσταση</th><th class="num">Μέλη</th><th class="num">Clubs</th><th class="num">Επιλ.</th><th class="num">Γειτονιές</th><th class="num">Σημεία</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($cities as $ci): ?>
        <tr>
            <td>
                <a href="<?= e(url('/admin/cities/' . (int) $ci['id'])) ?>"><strong><?= e($ci['name']) ?></strong></a>
                <?php if ($ci['name_en']): ?><span class="muted small"> · <?= e($ci['name_en']) ?></span><?php endif; ?>
                <br><code class="small"><?= e($ci['slug']) ?></code>
            </td>
            <td class="small"><?= e($ci['country_code']) ?> · <?= e($ci['timezone']) ?></td>
            <td><span class="badge <?= (int) $ci['is_active'] ? 'badge--active' : 'badge--suspended' ?>"><?= (int) $ci['is_active'] ? 'Ενεργή' : 'Ανενεργή' ?></span></td>
            <td class="num"><?= (int) $ci['members'] ?></td>
            <td class="num"><?= (int) $ci['clubs'] ?></td>
            <td class="num"><?= (int) $ci['curated'] ?></td>
            <td class="num"><?= (int) $ci['districts'] ?></td>
            <td class="num"><?= (int) $ci['places'] ?></td>
            <td><a class="btn btn--quiet btn--small" href="<?= e(url('/explore/' . $ci['slug'])) ?>" target="_blank" rel="noopener">Explore</a></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
