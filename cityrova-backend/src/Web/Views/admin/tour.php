<?php
/** @var array $t */
/** @var list<array> $stops */
/** @var array $stats */
/** @var ?string $flash */
?>
<header class="page-head">
    <div>
        <p class="crumbs"><a href="<?= e(url('/admin/tours')) ?>">← <?= e(__('admin.tours')) ?></a></p>
        <h1><?= e($t['title']) ?>
            <span class="badge badge--<?= e($t['status']) ?>"><?= $t['status'] === 'published' ? 'Δημοσιευμένη' : 'Πρόχειρη' ?></span>
            <?php if ($t['moderation_status'] === 'removed'): ?><span class="badge badge--removed">Αφαιρέθηκε</span><?php endif; ?>
        </h1>
        <p class="muted">Ξεναγός: <a href="<?= e(url('/admin/users/' . (int) $t['user_id'])) ?>">@<?= e((string) $t['guide_username']) ?></a> · <?= e((string) ($t['city_name'] ?? '—')) ?> · <?= e(number_format(((int) $t['distance_meters']) / 1000, 1, ',', '.')) ?> km</p>
    </div>
    <div class="page-head__actions">
        <?php if ($t['status'] === 'published' && $t['moderation_status'] === 'visible' && $t['route_slug']): ?>
            <a class="btn btn--quiet btn--small" href="<?= e(url('/r/' . $t['route_slug'])) ?>" target="_blank" rel="noopener">Δημόσια σελίδα</a>
        <?php endif; ?>
        <?php if ($t['status'] === 'published'): ?>
            <form method="post" action="<?= e(url('/admin/tours/' . (int) $t['id'] . '/moderate')) ?>" class="inline">
                <?= \Cityrova\Core\Csrf::field() ?><input type="hidden" name="action" value="unpublish">
                <button class="btn btn--quiet btn--small" type="submit">Επιστροφή σε πρόχειρη</button>
            </form>
        <?php endif; ?>
        <?php if ($t['moderation_status'] === 'visible'): ?>
            <form method="post" action="<?= e(url('/admin/tours/' . (int) $t['id'] . '/moderate')) ?>" class="inline" data-confirm="Αφαίρεση ξενάγησης (moderation);">
                <?= \Cityrova\Core\Csrf::field() ?><input type="hidden" name="action" value="remove">
                <button class="btn btn--danger btn--small" type="submit">Αφαίρεση (moderation)</button>
            </form>
        <?php else: ?>
            <form method="post" action="<?= e(url('/admin/tours/' . (int) $t['id'] . '/moderate')) ?>" class="inline">
                <?= \Cityrova\Core\Csrf::field() ?><input type="hidden" name="action" value="restore">
                <button class="btn btn--ok btn--small" type="submit">Επαναφορά</button>
            </form>
        <?php endif; ?>
    </div>
</header>
<?php if ($flash): ?><p class="alert" role="status"><?= e($flash) ?></p><?php endif; ?>

<section class="stat-strip">
    <span><strong><?= count($stops) ?></strong> στάσεις</span>
    <span><strong><?= (int) ($stats['started'] ?? 0) ?></strong> ξεκίνησαν</span>
    <span><strong><?= (int) ($stats['completed'] ?? 0) ?></strong> ολοκλήρωσαν</span>
    <span><strong><?= $stats['avg_rating'] !== null ? e((string) $stats['avg_rating']) . ' ★' : '—' ?></strong> (<?= (int) ($stats['ratings_count'] ?? 0) ?> αξιολογήσεις)</span>
</section>

<?php if ($t['intro']): ?>
<section class="panel">
    <h2>Εισαγωγή</h2>
    <p><?= nl2br(e($t['intro'])) ?></p>
</section>
<?php endif; ?>

<section class="panel">
    <h2>Στάσεις (<?= count($stops) ?>)</h2>
    <?php if (!$stops): ?><p class="muted">Καμία στάση ακόμα.</p><?php else: ?>
    <table class="table">
        <thead><tr><th>#</th><th>Τίτλος</th><th>Ιστορία</th><th>Ερώτηση (quiz)</th><th class="num">Ξεκλειδώματα</th><th>Ενέργειες</th></tr></thead>
        <tbody>
        <?php foreach ($stops as $s): ?>
            <tr>
                <td class="num"><?= (int) $s['position'] ?></td>
                <td><strong><?= e($s['title']) ?></strong><br><span class="small muted"><?= e((string) $s['latitude']) ?>, <?= e((string) $s['longitude']) ?></span></td>
                <td class="small clip"><?= e(mb_substr((string) $s['story'], 0, 220)) ?></td>
                <td class="small"><?= $s['quiz_question'] ? e($s['quiz_question']) : '—' ?></td>
                <td class="num"><?= (int) $s['unlocks'] ?></td>
                <td>
                    <form method="post" action="<?= e(url('/admin/tours/' . (int) $t['id'] . '/stops/' . (int) $s['id'] . '/delete')) ?>" class="inline" data-confirm="Διαγραφή στάσης;">
                        <?= \Cityrova\Core\Csrf::field() ?>
                        <button class="btn btn--danger btn--small" type="submit">Διαγραφή</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
</section>

<section class="panel" id="add-stop">
    <h2>Studio στάσεων — Προσθήκη νέας στάσης</h2>
    <p class="muted small">Οι συντεταγμένες πρέπει να βρίσκονται κοντά στην επιλεγμένη διαδρομή (έως 80 μ.).</p>
    <form method="post" action="<?= e(url('/admin/tours/' . (int) $t['id'] . '/stops')) ?>" class="form form--wide">
        <?= \Cityrova\Core\Csrf::field() ?>
        <div class="grid">
            <label>Τίτλος στάσης <input type="text" name="title" maxlength="120" required></label>
            <label>Γεωγρ. πλάτος (lat) <input type="text" name="lat" placeholder="37.9755" value="<?= e((string) ($stops[0]['latitude'] ?? '')) ?>" required></label>
            <label>Γεωγρ. μήκος (lng) <input type="text" name="lng" placeholder="23.7348" value="<?= e((string) ($stops[0]['longitude'] ?? '')) ?>" required></label>
        </div>
        <label>Ιστορία / Αφήγηση <textarea name="story" rows="3" maxlength="2000" required></textarea></label>
        <div class="grid">
            <label>Ερώτηση quiz (προαιρετικό) <input type="text" name="quiz_question" maxlength="200"></label>
            <label>Επιλογές quiz (μία ανά γραμμή, 2–4) <textarea name="quiz_options" rows="2"></textarea></label>
            <label>Σωστή απάντηση (0 = 1η επιλογή) <input type="number" name="quiz_answer" min="0" max="3" value="0"></label>
        </div>
        <div class="actions"><button class="btn" type="submit">Προσθήκη στάσης</button></div>
    </form>
</section>
