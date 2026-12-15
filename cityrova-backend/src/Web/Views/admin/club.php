<?php
/** @var array $club */
/** @var ?string $city */
/** @var ?array $creator */
/** @var array $members */
/** @var array $posts */
/** @var array $counts */
/** @var array $errors */
/** @var array $old */
/** @var ?string $flash */
$states = ['active' => 'Ενεργό', 'archived' => 'Αρχειοθετημένο', 'removed' => 'Αφαιρέθηκε (moderation)'];
$err = static fn (string $k): string => isset($errors[$k]) ? '<span class="error">' . e($errors[$k]) . '</span>' : '';
$min = \Cityrova\Modules\Club\ClubService::DELETE_REASON_MIN;
$max = \Cityrova\Modules\Club\ClubService::DELETE_REASON_MAX;
$told = $counts['notify'] + ($creator && $creator['status'] === 'active' ? 1 : 0);
?>
<header class="page-head">
    <div>
        <p class="crumbs"><a href="<?= e(url('/admin/clubs')) ?>">← <?= e(__('admin.clubs')) ?></a></p>
        <h1><?= e($club['name']) ?></h1>
        <p class="muted"><?= e((string) $city) ?> · <?= $club['visibility'] === 'private' ? 'ιδιωτικό' : 'ανοιχτό' ?> · <span class="badge badge--<?= e($club['status']) ?>"><?= e($states[$club['status']] ?? $club['status']) ?></span> · /clubs/<?= e($club['slug']) ?></p>
    </div>
    <?php if ($club['status'] === 'active'): ?>
        <a class="btn btn--quiet btn--small" href="<?= e(url('/clubs/' . $club['slug'])) ?>" target="_blank" rel="noopener">Δημόσια σελίδα</a>
    <?php endif; ?>
</header>
<?php if ($flash): ?><p class="alert" role="status"><?= e($flash) ?></p><?php endif; ?>

<div class="columns">
    <section class="panel">
        <h2>Στοιχεία &amp; Έλεγχος κατάστασης</h2>
        <p><?= $club['description'] !== null ? nl2br(e($club['description'])) : '<span class="muted">Χωρίς περιγραφή.</span>' ?></p>
        <p>Δημιουργός: <?= $creator ? '<a href="' . e(url('/admin/users/' . (int) $creator['id'])) . '">@' . e((string) $creator['username']) . '</a>' . ($creator['status'] !== 'active' ? ' <span class="muted">(' . e($creator['status']) . ')</span>' : '') : '<span class="muted">δεν υπάρχει πια</span>' ?></p>
        <ul>
            <li><?= (int) $counts['members'] ?> ενεργά μέλη, <?= (int) $counts['pending'] ?> αιτήματα συμμετοχής</li>
            <li><?= (int) $counts['posts'] ?> αναρτήσεις με <?= (int) $counts['comments'] ?> σχόλια και <?= (int) $counts['photos'] ?> φωτογραφίες</li>
            <li><?= (int) $counts['challenges'] ?> προκλήσεις του club</li>
            <li><?= (int) $counts['walks'] ?> προσεχείς ομαδικές βόλτες</li>
        </ul>
        <div class="actions">
            <?php foreach (['active' => 'Ενεργοποίηση', 'archived' => 'Αρχειοθέτηση', 'removed' => 'Απόκρυψη (moderation)'] as $to => $label): ?>
                <?php if ($club['status'] !== $to): ?>
                    <form method="post" action="<?= e(url('/admin/clubs/' . (int) $club['id'] . '/status')) ?>" class="inline">
                        <?= \Cityrova\Core\Csrf::field() ?>
                        <input type="hidden" name="status" value="<?= $to ?>">
                        <button class="btn btn--small <?= $to === 'removed' ? 'btn--danger' : 'btn--quiet' ?>" type="submit"><?= e($label) ?></button>
                    </form>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
    </section>

    <section class="panel">
        <h2>Μέλη (<?= count($members) ?>)</h2>
        <?php if (!$members): ?><p class="muted">Κανένα ενεργό μέλος.</p><?php else: ?>
        <table class="table">
            <thead><tr><th>Χρήστης</th><th>Ρόλος</th><th>Από</th></tr></thead>
            <tbody>
            <?php foreach ($members as $mb): ?>
                <tr>
                    <td><a href="<?= e(url('/admin/users/' . (int) $mb['user_id'])) ?>">@<?= e((string) $mb['username']) ?></a> <span class="muted small"><?= e((string) $mb['display_name']) ?></span></td>
                    <td><span class="badge"><?= e($mb['role']) ?></span></td>
                    <td class="small"><?= e(substr((string) ($mb['joined_at'] ?? ''), 0, 10)) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </section>
</div>

<section class="panel">
    <h2>Πρόσφατες αναρτήσεις club (<?= count($posts) ?>)</h2>
    <?php if (!$posts): ?><p class="muted">Καμία ανάρτηση.</p><?php else: ?>
    <table class="table">
        <thead><tr><th>#</th><th>Από</th><th>Περιεχόμενο</th><th>Κατάσταση</th><th>Πότε</th></tr></thead>
        <tbody>
        <?php foreach ($posts as $po): ?>
            <tr>
                <td class="num">#<?= (int) $po['id'] ?></td>
                <td>@<?= e((string) ($po['username'] ?? '—')) ?></td>
                <td class="small clip"><?= e(mb_substr((string) ($po['text_content'] ?: '[' . $po['post_type'] . ']'), 0, 120)) ?></td>
                <td><span class="badge badge--<?= e($po['moderation_status']) ?>"><?= e($po['moderation_status']) ?></span></td>
                <td class="small"><?= e(substr((string) $po['created_at'], 0, 16)) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
</section>

<section class="card">
    <h2>Οριστική διαγραφή</h2>
    <p><strong>Δεν αναιρείται.</strong> Διαγράφονται το club, τα μέλη και τα αιτήματα, οι αναρτήσεις με τα σχόλια, τις αντιδράσεις και τις φωτογραφίες τους, οι προκλήσεις του club και η εικόνα του. Οι ομαδικές βόλτες του club δεν ακυρώνονται: μένουν σε όσους δήλωσαν συμμετοχή, και όσες ήταν μόνο για μέλη γίνονται ιδιωτικές.</p>
    <p>Ειδοποίηση με τον λόγο θα πάρουν <strong><?= (int) $told ?></strong> άτομα: ο δημιουργός και τα ενεργά μέλη. Η διαγραφή γράφεται στο αρχείο ενεργειών.</p>
    <form method="post" action="<?= e(url('/admin/clubs/' . (int) $club['id'] . '/delete')) ?>" class="stack">
        <?= \Cityrova\Core\Csrf::field() ?>
        <label>Λόγος <span class="muted">υποχρεωτικός, <?= $min ?> έως <?= $max ?> χαρακτήρες· θα τον δουν ο δημιουργός και τα μέλη</span>
            <textarea name="reason" rows="3" minlength="<?= $min ?>" maxlength="<?= $max ?>" required><?= e((string) ($old['reason'] ?? '')) ?></textarea><?= $err('reason') ?></label>
        <label>Γράψε το όνομα του club για επιβεβαίωση: <strong><?= e($club['name']) ?></strong>
            <input type="text" name="confirm_name" autocomplete="off" required><?= $err('confirm_name') ?></label>
        <div class="actions"><button class="btn btn--danger" type="submit">Οριστική διαγραφή του club</button></div>
    </form>
</section>
