<?php
/** @var array $admin */
/** @var array $user */
/** @var ?array $profile */
/** @var list<string> $roles */
/** @var array $sessions */
/** @var array $consents */
/** @var array $audit */
/** @var ?array $deletion */
/** @var ?string $flash */
use Cityrova\Core\Csrf;
use Cityrova\Modules\Admin\RoleService;

$adminRoles = $admin['roles'];
$isSelf = (int) $admin['id'] === (int) $user['id'];
$statusLabels = ['active' => 'Ενεργός', 'suspended' => 'Σε αναστολή', 'pending_deletion' => 'Προς διαγραφή'];
?>
<header class="page-head">
    <div>
        <p class="crumbs"><a href="<?= e(url('/admin/users')) ?>"><?= e(__('admin.users')) ?></a></p>
        <h1><?= e($profile['display_name'] ?? ('#' . $user['id'])) ?> <span class="muted">@<?= e($profile['username'] ?? '') ?></span></h1>
    </div>
    <span class="badge badge--<?= e($user['status']) ?>"><?= e($statusLabels[$user['status']] ?? $user['status']) ?></span>
</header>

<?php if ($flash): ?><p class="alert" role="status"><?= e($flash) ?></p><?php endif; ?>
<?php if ($deletion): ?><p class="alert alert--warn">Η διαγραφή έχει προγραμματιστεί για <?= e($deletion['scheduled_for']) ?> UTC (πηγή: <?= e($deletion['source']) ?>).</p><?php endif; ?>

<div class="columns">
    <section class="panel">
        <h2>Λογαριασμός</h2>
        <dl class="facts">
            <dt>ID</dt><dd><?= (int) $user['id'] ?></dd>
            <dt>Email</dt><dd><?= e($user['email']) ?> <?= $user['email_verified_at'] ? '<span class="badge">επιβεβαιωμένο</span>' : '<span class="badge badge--warn">μη επιβεβαιωμένο</span>' ?></dd>
            <dt>Σύνδεση</dt><dd><?= $user['password_hash'] ? 'Email/κωδικός' : '' ?><?= $user['password_hash'] && $user['google_sub'] ? ', ' : '' ?><?= $user['google_sub'] ? 'Google' : '' ?></dd>
            <dt>Πόλη</dt><dd><?= e($profile['city'] ?? '—') ?></dd>
            <dt>Προφίλ</dt><dd><?= e($profile['profile_visibility'] ?? '') ?></dd>
            <dt>Εγγραφή</dt><dd><?= e($user['created_at']) ?> UTC</dd>
            <dt>Τελευταία σύνδεση</dt><dd><?= e($user['last_login_at'] ?? '—') ?></dd>
            <dt>Ρόλοι</dt><dd><?= $roles ? e(implode(', ', $roles)) : '—' ?></dd>
        </dl>
        <p class="muted small">Η ημερομηνία γέννησης δεν εμφανίζεται εδώ (ιδιωτικό στοιχείο).</p>
    </section>

    <section class="panel">
        <h2>Ενέργειες</h2>
        <?php if (RoleService::can($adminRoles, 'users.manage') && !$isSelf && in_array($user['status'], ['active', 'suspended'], true)): ?>
            <form method="post" action="<?= e(url('/admin/users/' . (int) $user['id'] . '/status')) ?>" class="inline" data-confirm="<?= $user['status'] === 'active' ? 'Αναστολή του λογαριασμού; Ο χρήστης θα αποσυνδεθεί από όλες τις συσκευές.' : 'Επανενεργοποίηση του λογαριασμού;' ?>">
                <?= Csrf::field() ?>
                <input type="hidden" name="status" value="<?= $user['status'] === 'active' ? 'suspended' : 'active' ?>">
                <button class="btn <?= $user['status'] === 'active' ? 'btn--danger' : '' ?>" type="submit"><?= $user['status'] === 'active' ? 'Αναστολή λογαριασμού' : 'Επανενεργοποίηση' ?></button>
            </form>
        <?php endif; ?>
        <?php if (RoleService::can($adminRoles, 'users.manage')): ?>
            <form method="post" action="<?= e(url('/admin/users/' . (int) $user['id'] . '/logout-all')) ?>" class="inline" data-confirm="Αποσύνδεση από όλες τις συσκευές;">
                <?= Csrf::field() ?>
                <button class="btn btn--quiet" type="submit">Αποσύνδεση από όλες τις συσκευές</button>
            </form>
        <?php endif; ?>

        <?php if (RoleService::can($adminRoles, 'users.manage')): ?>
            <h3>Ξεναγός</h3>
            <p class="muted small">Οι πιστοποιημένοι ξεναγοί γράφουν ξεναγήσεις με στάσεις στην εφαρμογή και έχουν το σήμα «Ξεναγός» στο προφίλ τους.</p>
            <form method="post" action="<?= e(url('/admin/users/' . (int) $user['id'] . '/guide')) ?>" class="inline" data-confirm="<?= !empty($isGuide) ? 'Να μην είναι πια ξεναγός; Οι ξεναγήσεις του μένουν.' : 'Πιστοποίηση ως ξεναγού;' ?>">
                <?= Csrf::field() ?>
                <input type="hidden" name="action" value="<?= !empty($isGuide) ? 'revoke' : 'grant' ?>">
                <button class="btn btn--small <?= !empty($isGuide) ? '' : 'btn--quiet' ?>" type="submit"><?= !empty($isGuide) ? '✓ Ξεναγός · Αφαίρεση' : 'Πιστοποίηση ως ξεναγού' ?></button>
            </form>
        <?php endif; ?>

        <?php if (RoleService::can($adminRoles, 'roles.manage')): ?>
            <h3>Ρόλοι διαχείρισης</h3>
            <div class="roles">
            <?php foreach (RoleService::ROLES as $role): $has = in_array($role, $roles, true); ?>
                <form method="post" action="<?= e(url('/admin/users/' . (int) $user['id'] . '/roles')) ?>" class="inline" data-confirm="<?= $has ? 'Αφαίρεση' : 'Ανάθεση' ?> ρόλου <?= e($role) ?>;">
                    <?= Csrf::field() ?>
                    <input type="hidden" name="role" value="<?= e($role) ?>">
                    <input type="hidden" name="action" value="<?= $has ? 'revoke' : 'grant' ?>">
                    <button class="btn btn--small <?= $has ? '' : 'btn--quiet' ?>" type="submit"><?= $has ? 'Αφαίρεση ' : 'Ανάθεση ' ?><?= e($role) ?></button>
                </form>
            <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
</div>

<div class="columns">
    <section class="panel">
        <h2>Ενεργές συνεδρίες (<?= count($sessions) ?>)</h2>
        <?php if (!$sessions): ?><p class="muted">Καμία ενεργή συνεδρία.</p><?php else: ?>
        <table class="table">
            <thead><tr><th>Συσκευή</th><th>IP</th><th>Από</th><th>Τελευταία χρήση</th></tr></thead>
            <tbody>
            <?php foreach ($sessions as $s): ?>
                <tr><td><?= e($s['device_name'] ?? '—') ?></td><td><?= e($s['ip_address'] ?? '') ?></td><td><?= e($s['created_at']) ?></td><td><?= e($s['last_used_at'] ?? '—') ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </section>
    <section class="panel">
        <h2>Συγκαταθέσεις</h2>
        <?php if (!$consents): ?><p class="muted">Καμία καταγραφή.</p><?php else: ?>
        <table class="table">
            <thead><tr><th>Τύπος</th><th>Έκδοση</th><th>Πηγή</th><th>Πότε</th></tr></thead>
            <tbody>
            <?php foreach ($consents as $c): ?>
                <tr><td><?= e($c['consent_type']) ?></td><td><?= e($c['version']) ?></td><td><?= e($c['source']) ?></td><td><?= e($c['accepted_at']) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </section>
</div>

<section class="panel">
    <h2>Ιστορικό ελέγχου</h2>
    <ul class="events">
        <?php foreach ($audit as $row): ?>
            <li><code><?= e($row['action']) ?></code><span class="muted"><?= (int) $row['actor_user_id'] === (int) $user['id'] ? 'ο ίδιος' : ('από #' . (int) $row['actor_user_id']) ?></span><time><?= e($row['created_at']) ?> UTC</time></li>
        <?php endforeach; ?>
    </ul>
</section>
