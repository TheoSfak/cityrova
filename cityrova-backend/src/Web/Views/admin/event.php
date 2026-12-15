<?php
/** @var array $e */
/** @var list<array> $participants */
/** @var int $chatCount */
/** @var int $albumCount */
/** @var ?string $flash */
$states = ['scheduled' => 'Προγραμματισμένη', 'cancelled' => 'Ακυρώθηκε', 'completed' => 'Ολοκληρώθηκε', 'removed' => 'Αφαιρέθηκε'];
?>
<header class="page-head">
    <div>
        <p class="crumbs"><a href="<?= e(url('/admin/events')) ?>">← <?= e(__('admin.events')) ?></a></p>
        <h1><?= e($e['title']) ?> <span class="badge badge--<?= e($e['status']) ?>"><?= e($states[$e['status']] ?? $e['status']) ?></span></h1>
        <p class="muted"><?= e((string) $e['city_name']) ?> · <?= e($e['visibility']) ?><?= $e['club_name'] ? ' · Club: ' . e($e['club_name']) : '' ?></p>
    </div>
    <div class="page-head__actions">
        <?php if ($e['visibility'] === 'public' && $e['status'] !== 'removed'): ?>
            <a class="btn btn--quiet btn--small" href="<?= e(url('/walks/' . $e['slug'])) ?>" target="_blank" rel="noopener">Δημόσια σελίδα</a>
        <?php endif; ?>
        <?php if ($e['status'] === 'scheduled'): ?>
            <form method="post" action="<?= e(url('/admin/events/' . (int) $e['id'] . '/status')) ?>" class="inline" data-confirm="Ακύρωση της ομαδικής βόλτας;">
                <?= \Cityrova\Core\Csrf::field() ?><input type="hidden" name="action" value="cancel">
                <button class="btn btn--quiet btn--small" type="submit">Ακύρωση βόλτας</button>
            </form>
        <?php endif; ?>
        <?php if ($e['status'] !== 'removed'): ?>
            <form method="post" action="<?= e(url('/admin/events/' . (int) $e['id'] . '/status')) ?>" class="inline" data-confirm="Απόκρυψη της ομαδικής βόλτας (moderation);">
                <?= \Cityrova\Core\Csrf::field() ?><input type="hidden" name="action" value="remove">
                <button class="btn btn--danger btn--small" type="submit">Αφαίρεση (moderation)</button>
            </form>
        <?php else: ?>
            <form method="post" action="<?= e(url('/admin/events/' . (int) $e['id'] . '/status')) ?>" class="inline">
                <?= \Cityrova\Core\Csrf::field() ?><input type="hidden" name="action" value="restore">
                <button class="btn btn--ok btn--small" type="submit">Επαναφορά</button>
            </form>
        <?php endif; ?>
    </div>
</header>

<?php if ($flash): ?><p class="alert" role="status"><?= e($flash) ?></p><?php endif; ?>

<div class="columns">
    <section class="panel">
        <h2>Λεπτομέρειες</h2>
        <dl class="facts">
            <dt>Διοργανωτής</dt><dd><a href="<?= e(url('/admin/users/' . (int) $e['organizer_user_id'])) ?>">@<?= e((string) $e['organizer_username']) ?></a> (<?= e((string) $e['organizer_name']) ?>)</dd>
            <dt>Σημείο</dt><dd><?= e($e['meeting_point_label']) ?> (<?= e((string) $e['meeting_lat']) ?>, <?= e((string) $e['meeting_lng']) ?>)</dd>
            <dt>Ώρα (UTC)</dt><dd><?= e($e['starts_at']) ?> → <?= e($e['ends_at']) ?></dd>
            <dt>Ρυθμός</dt><dd><?= e($e['pace']) ?> · ~<?= (int) $e['expected_duration_minutes'] ?> λ.</dd>
            <dt>Συνομιλία / Άλμπουμ</dt><dd><?= $chatCount ?> μηνύματα · <?= $albumCount ?> φωτογραφίες</dd>
            <dt>Περιγραφή</dt><dd><?= $e['description'] ? nl2br(e($e['description'])) : '<span class="muted">—</span>' ?></dd>
        </dl>
    </section>

    <section class="panel">
        <h2>Συμμετέχοντες (<?= count($participants) ?>)</h2>
        <?php if (!$participants): ?><p class="muted">Κανένας συμμετέχων.</p><?php else: ?>
        <table class="table">
            <thead><tr><th>Χρήστης</th><th>Ρόλος</th><th>Κατάσταση</th></tr></thead>
            <tbody>
            <?php foreach ($participants as $p): ?>
                <tr>
                    <td><a href="<?= e(url('/admin/users/' . (int) $p['user_id'])) ?>">@<?= e((string) $p['username']) ?></a> <span class="muted small"><?= e((string) $p['display_name']) ?></span></td>
                    <td><?= e($p['role']) ?></td>
                    <td><span class="badge"><?= e($p['status']) ?></span></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </section>
</div>
