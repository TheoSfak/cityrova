<?php
/** @var list<array> $clubs */
/** @var string $q */
/** @var ?string $flash */
$states = ['active' => 'Ενεργό', 'archived' => 'Αρχειοθετημένο', 'removed' => 'Αφαιρέθηκε (moderation)'];
?>
<header class="page-head">
    <div>
        <h1><?= e(__('admin.clubs')) ?> <span class="muted">(<?= count($clubs) ?>)</span></h1>
        <p class="muted">Τα Walking Clubs της εφαρμογής. Άνοιξε ένα για να δεις τι περιέχει και, αν χρειάζεται, να το διαγράψεις οριστικά. Ο λόγος της διαγραφής πηγαίνει στον δημιουργό και στα μέλη.</p>
    </div>
    <form class="filters" method="get" action="<?= e(url('/admin/clubs')) ?>">
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="Όνομα ή slug" aria-label="Αναζήτηση">
        <button class="btn btn--quiet" type="submit">Αναζήτηση</button>
    </form>
</header>
<?php if ($flash): ?><p class="alert" role="status"><?= e($flash) ?></p><?php endif; ?>

<table class="table table--rows">
    <thead><tr><th>Club</th><th>Δημιουργός</th><th>Κατάσταση</th><th class="num">Μέλη</th><th class="num">Αναρτήσεις</th><th class="num">Αναφορές</th><th>Δημιουργήθηκε</th></tr></thead>
    <tbody>
    <?php foreach ($clubs as $c): ?>
        <tr>
            <td><a href="<?= e(url('/admin/clubs/' . (int) $c['id'])) ?>"><?= e($c['name']) ?></a><span class="muted"> · <?= e((string) $c['city_name']) ?><?= $c['visibility'] === 'private' ? ' · ιδιωτικό' : '' ?></span></td>
            <td><?= $c['creator_username'] !== null ? '@' . e($c['creator_username']) : '<span class="muted">–</span>' ?></td>
            <td><span class="badge<?= $c['status'] === 'active' ? ' badge--active' : ' badge--warn' ?>"><?= e($states[$c['status']] ?? $c['status']) ?></span></td>
            <td class="num"><?= (int) $c['member_count'] ?></td>
            <td class="num"><?= (int) $c['post_count'] ?></td>
            <td class="num"><?= (int) $c['open_reports'] ? '<strong>' . (int) $c['open_reports'] . '</strong>' : '0' ?></td>
            <td class="small"><?= e(date('d/m/Y', strtotime((string) $c['created_at']))) ?></td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$clubs): ?><tr><td colspan="7" class="muted"><?= $q !== '' ? 'Δεν βρέθηκε club με αυτό το όνομα.' : 'Κανένα club ακόμα.' ?></td></tr><?php endif; ?>
    </tbody>
</table>
