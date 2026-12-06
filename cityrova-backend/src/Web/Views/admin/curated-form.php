<?php
/** @var ?array $route */ /** @var array $old */ /** @var array $errors */ /** @var array $cities */ /** @var ?string $flash */ /** @var array $photoUrls */
$team = $route === null || $route['source'] === 'team';
$v = static fn (string $k, mixed $d = '') => $old[$k] ?? ($route[$k] ?? $d);
$err = static fn (string $k): string => isset($errors[$k]) ? '<span class="alert alert--error small">' . e($errors[$k]) . '</span>' : '';
$action = $route ? url('/admin/curated/' . (int) $route['route_id']) : url('/admin/curated');
?>
<header class="page-head">
    <div>
        <p class="crumbs"><a href="<?= e(url('/admin/curated')) ?>"><?= e(__('admin.curated')) ?></a></p>
        <h1><?= e($route ? ($route['title'] ?: '(χωρίς τίτλο)') : 'Νέα διαδρομή από GPX') ?></h1>
    </div>
    <?php if ($route && $route['status'] === 'published' && $route['visibility'] === 'public'): ?>
        <a class="btn btn--quiet" href="<?= e(absolute_url('/r/' . $route['slug'])) ?>" target="_blank" rel="noopener">Δημόσια σελίδα</a>
    <?php endif; ?>
</header>
<?php if ($flash): ?><p class="alert" role="status"><?= e($flash) ?></p><?php endif; ?>
<?php if ($errors): ?><p class="alert alert--error" role="alert"><?= e(__('errors.validation')) ?></p><?php endif; ?>

<div class="columns">
<section class="panel">
    <h2><?= $team ? 'Στοιχεία διαδρομής' : 'Διαδρομή χρήστη @' . e((string) $route['username']) ?></h2>
    <?php if (!$team): ?>
        <p class="muted small">Ο τίτλος, η περιγραφή και η γραμμή είναι του χρήστη. Αν κάνει τη διαδρομή ιδιωτική ή διαγράψει τον λογαριασμό του, φεύγει αυτόματα από τις επιλεγμένες.</p>
        <p><strong><?= e($route['title'] ?: '(χωρίς τίτλο)') ?></strong></p>
    <?php endif; ?>
    <form method="post" action="<?= e($action) ?>" enctype="multipart/form-data" class="stack">
        <?= \Cityrova\Core\Csrf::field() ?>
        <?php if ($team): ?>
            <label>Τίτλος <input type="text" name="title" value="<?= e((string) $v('title')) ?>" maxlength="120" required><?= $err('title') ?></label>
            <label>Περιγραφή <textarea name="description" rows="5" maxlength="2000"><?= e((string) $v('description')) ?></textarea><?= $err('description') ?></label>
            <label>Πόλη
                <select name="city_id" required>
                    <?php foreach ($cities as $c): ?>
                        <option value="<?= (int) $c['id'] ?>"<?= (int) $v('city_id', 1) === (int) $c['id'] ? ' selected' : '' ?>><?= e($c['name']) ?></option>
                    <?php endforeach; ?>
                </select><?= $err('city_id') ?>
            </label>
            <label>Αρχείο GPX <?= $route ? '<span class="muted">(μόνο για αντικατάσταση της γραμμής)</span>' : '' ?>
                <input type="file" name="gpx" accept=".gpx,application/gpx+xml,application/xml,text/xml"<?= $route ? '' : ' required' ?>><?= $err('gpx') ?>
            </label>
        <?php endif; ?>
        <label>Δυσκολία
            <select name="difficulty">
                <?php foreach (['easy', 'moderate', 'hard'] as $d): ?>
                    <option value="<?= $d ?>"<?= $v('difficulty', 'easy') === $d ? ' selected' : '' ?>><?= e(__('difficulty.' . $d)) ?></option>
                <?php endforeach; ?>
            </select><?= $err('difficulty') ?>
        </label>
        <label>Εκτιμώμενος χρόνος (λεπτά) <span class="muted">κενό = από την απόσταση, με 4,3 km/h</span>
            <input type="number" name="estimated_minutes" min="1" max="1440" value="<?= e((string) $v('estimated_minutes')) ?>"><?= $err('estimated_minutes') ?>
        </label>
        <label>Σειρά εμφάνισης <input type="number" name="sort_order" min="-999" max="999" value="<?= e((string) $v('sort_order', 0)) ?>"><?= $err('sort_order') ?></label>
        <label>Κατάσταση
            <select name="status">
                <option value="draft"<?= $v('status', 'draft') === 'draft' ? ' selected' : '' ?>>Πρόχειρη (δεν φαίνεται)</option>
                <option value="published"<?= $v('status', 'draft') === 'published' ? ' selected' : '' ?>>Δημοσιευμένη</option>
            </select><?= $err('status') ?>
        </label>
        <div class="actions"><button class="btn" type="submit">Αποθήκευση</button></div>
    </form>
</section>

<?php if ($route): ?>
<section class="panel">
    <h2>Φωτογραφίες</h2>
    <p class="muted small">Επανακωδικοποιούνται και χάνουν τα μεταδεδομένα (EXIF, GPS) στον worker πριν εμφανιστούν. Έως <?= \Cityrova\Modules\Walk\CuratedRouteService::MAX_PHOTOS ?>.</p>
    <?php if ($route['photos']): ?>
        <ul class="photo-grid">
            <?php foreach ($route['photos'] as $p): ?>
                <li>
                    <?php if ($p['status'] === 'ready' && !empty($photoUrls[(int) $p['id']])): ?>
                        <img src="<?= e($photoUrls[(int) $p['id']]) ?>" alt="" width="160" height="120">
                    <?php else: ?>
                        <span class="badge"><?= $p['status'] === 'failed' ? 'απέτυχε' : 'σε επεξεργασία' ?></span>
                    <?php endif; ?>
                    <?php if ((int) $route['cover_media_id'] === (int) $p['media_id']): ?><span class="badge badge--active">εξώφυλλο</span><?php else: ?>
                        <form class="inline" method="post" action="<?= e(url('/admin/curated/' . (int) $route['route_id'] . '/photos/' . (int) $p['id'] . '/cover')) ?>"><?= \Cityrova\Core\Csrf::field() ?><button class="btn btn--small btn--quiet" type="submit">Εξώφυλλο</button></form>
                    <?php endif; ?>
                    <form class="inline" method="post" action="<?= e(url('/admin/curated/' . (int) $route['route_id'] . '/photos/' . (int) $p['id'] . '/delete')) ?>"><?= \Cityrova\Core\Csrf::field() ?><button class="btn btn--small btn--danger" type="submit">Διαγραφή</button></form>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <form method="post" action="<?= e(url('/admin/curated/' . (int) $route['route_id'] . '/photos')) ?>" enctype="multipart/form-data" class="stack">
        <?= \Cityrova\Core\Csrf::field() ?>
        <label>Νέες φωτογραφίες <input type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple required></label>
        <div class="actions"><button class="btn btn--quiet" type="submit">Ανέβασμα</button></div>
    </form>

    <h3>Αφαίρεση</h3>
    <form method="post" action="<?= e(url('/admin/curated/' . (int) $route['route_id'] . '/delete')) ?>" data-confirm="<?= $team ? 'Η διαδρομή της ομάδας θα διαγραφεί οριστικά μαζί με τις φωτογραφίες της.' : 'Η διαδρομή θα μείνει στον χρήστη, αλλά θα φύγει από τις επιλεγμένες.' ?>">
        <?= \Cityrova\Core\Csrf::field() ?>
        <button class="btn btn--danger" type="submit"><?= $team ? 'Διαγραφή διαδρομής' : 'Αφαίρεση από τις επιλεγμένες' ?></button>
    </form>
</section>
<?php endif; ?>
</div>
