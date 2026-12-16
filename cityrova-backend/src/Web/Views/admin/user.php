<?php
/** @var array $admin */
/** @var array $user */
/** @var ?array $profile */
/** @var array $cities */
/** @var list<string> $roles */
/** @var array $activity */
/** @var array $recentWalks */
/** @var array $recentPosts */
/** @var array $clubs */
/** @var array $sessions */
/** @var array $consents */
/** @var array $audit */
/** @var ?array $deletion */
/** @var ?string $flash */
use Cityrova\Core\Csrf;
use Cityrova\Modules\Admin\RoleService;

$adminRoles = $admin['roles'];
$isSelf = (int) $admin['id'] === (int) $user['id'];
$canManage = RoleService::can($adminRoles, 'users.manage');
$statusLabels = ['active' => 'Ενεργός', 'suspended' => 'Σε αναστολή', 'pending_deletion' => 'Προς διαγραφή'];
$km = number_format(($activity['meters'] ?? 0) / 1000, 1, ',', '.');
?>
<header class="page-head">
    <div>
        <p class="crumbs"><a href="<?= e(url('/admin/users')) ?>"><?= e(__('admin.users')) ?></a></p>
        <h1>
            <?= e($profile['display_name'] ?? ('#' . $user['id'])) ?>
            <span class="muted">@<?= e($profile['username'] ?? '') ?></span>
            <?php if (!empty($isGuide)): ?><span class="badge badge--sea">Ξεναγός</span><?php endif; ?>
        </h1>
    </div>
    <div class="page-head__actions">
        <?php if (($profile['profile_visibility'] ?? '') === 'public' && !empty($profile['username'])): ?>
            <a class="btn btn--quiet btn--small" href="<?= e(url('/@' . $profile['username'])) ?>" target="_blank" rel="noopener">Δημόσιο προφίλ</a>
        <?php endif; ?>
        <span class="badge badge--<?= e($user['status']) ?>"><?= e($statusLabels[$user['status']] ?? $user['status']) ?></span>
    </div>
</header>

<?php if ($flash): ?><p class="alert" role="status"><?= e($flash) ?></p><?php endif; ?>
<?php if ($deletion): ?>
    <div class="alert alert--warn">
        Η διαγραφή έχει προγραμματιστεί για <?= e($deletion['scheduled_for']) ?> UTC (πηγή: <?= e($deletion['source']) ?>).
        <?php if ($canManage): ?>
            <form method="post" action="<?= e(url('/admin/users/' . (int) $user['id'] . '/cancel-deletion')) ?>" class="inline" data-confirm="Ακύρωση της προγραμματισμένης διαγραφής και επαναφορά σε ενεργό λογαριασμό;">
                <?= Csrf::field() ?>
                <button class="btn btn--small btn--quiet" type="submit">Ακύρωση διαγραφής</button>
            </form>
        <?php endif; ?>
    </div>
<?php endif; ?>

<section class="stat-strip">
    <span><strong><?= (int) ($activity['walks'] ?? 0) ?></strong> βόλτες (<strong><?= e($km) ?> km</strong> έγκυρα)</span>
    <span><strong><?= (int) ($activity['posts'] ?? 0) ?></strong> αναρτήσεις</span>
    <span><strong><?= (int) ($activity['clubs'] ?? 0) ?></strong> clubs</span>
    <span><strong><?= number_format((int) ($activity['points'] ?? 0), 0, ',', '.') ?></strong> πόντοι</span>
    <span><strong><?= (int) ($activity['coupons'] ?? 0) ?></strong> κουπόνια</span>
    <span><strong><?= (int) ($activity['open_reports'] ?? 0) ?></strong> ανοιχτές / <?= (int) ($activity['total_reports'] ?? 0) ?> σύνολο αναφορές</span>
</section>

<div class="columns">
    <section class="panel">
        <h2>Λογαριασμός</h2>
        <dl class="facts">
            <dt>ID</dt><dd><?= (int) $user['id'] ?></dd>
            <dt>Email</dt>
            <dd>
                <?= e($user['email']) ?>
                <?= $user['email_verified_at'] ? '<span class="badge badge--active">επιβεβαιωμένο</span>' : '<span class="badge badge--warn">μη επιβεβαιωμένο</span>' ?>
            </dd>
            <dt>Σύνδεση</dt><dd><?= $user['password_hash'] ? 'Email/κωδικός' : '' ?><?= $user['password_hash'] && $user['google_sub'] ? ', ' : '' ?><?= $user['google_sub'] ? 'Google' : '' ?></dd>
            <dt>Πόλη</dt><dd><?= e($profile['city'] ?? '—') ?></dd>
            <dt>Προφίλ</dt><dd><?= e($profile['profile_visibility'] ?? '') ?></dd>
            <dt>Bio</dt><dd><?= !empty($profile['bio']) ? nl2br(e((string) $profile['bio'])) : '<span class="muted">—</span>' ?></dd>
            <dt>Εγγραφή</dt><dd><?= e($user['created_at']) ?> UTC</dd>
            <dt>Τελευταία σύνδεση</dt><dd><?= e($user['last_login_at'] ?? '—') ?></dd>
            <dt>Ρόλοι</dt><dd><?= $roles ? e(implode(', ', $roles)) : '—' ?></dd>
        </dl>
        <p class="muted small">Η ημερομηνία γέννησης δεν εμφανίζεται εδώ (ιδιωτικό στοιχείο).</p>
    </section>

    <section class="panel">
        <h2>Ενέργειες</h2>
        <div class="actions">
            <?php if ($canManage && !$isSelf && in_array($user['status'], ['active', 'suspended'], true)): ?>
                <form method="post" action="<?= e(url('/admin/users/' . (int) $user['id'] . '/status')) ?>" class="inline" data-confirm="<?= $user['status'] === 'active' ? 'Αναστολή του λογαριασμού; Ο χρήστης θα αποσυνδεθεί από όλες τις συσκευές.' : 'Επανενεργοποίηση του λογαριασμού;' ?>">
                    <?= Csrf::field() ?>
                    <input type="hidden" name="status" value="<?= $user['status'] === 'active' ? 'suspended' : 'active' ?>">
                    <button class="btn <?= $user['status'] === 'active' ? 'btn--danger' : 'btn--ok' ?>" type="submit"><?= $user['status'] === 'active' ? 'Αναστολή λογαριασμού' : 'Επανενεργοποίηση' ?></button>
                </form>
            <?php endif; ?>
            <?php if ($canManage && empty($user['email_verified_at']) && $user['email']): ?>
                <form method="post" action="<?= e(url('/admin/users/' . (int) $user['id'] . '/verify-email')) ?>" class="inline" data-confirm="Χειροκίνητη επιβεβαίωση email για αυτόν τον λογαριασμό;">
                    <?= Csrf::field() ?>
                    <button class="btn btn--quiet" type="submit">Επιβεβαίωση email</button>
                </form>
            <?php endif; ?>
            <?php if ($canManage): ?>
                <form method="post" action="<?= e(url('/admin/users/' . (int) $user['id'] . '/logout-all')) ?>" class="inline" data-confirm="Αποσύνδεση από όλες τις συσκευές;">
                    <?= Csrf::field() ?>
                    <button class="btn btn--quiet" type="submit">Αποσύνδεση από όλες τις συσκευές</button>
                </form>
            <?php endif; ?>
        </div>

        <?php if ($canManage): ?>
            <h3>Ξεναγός</h3>
            <p class="muted small">Οι πιστοποιημένοι ξεναγοί γράφουν ξεναγήσεις με στάσεις στην εφαρμογή και έχουν το σήμα «Ξεναγός» στο προφίλ τους.</p>
            <form method="post" action="<?= e(url('/admin/users/' . (int) $user['id'] . '/guide')) ?>" class="inline" data-confirm="<?= !empty($isGuide) ? 'Να μην είναι πια ξεναγός; Οι ξεναγήσεις του μένουν.' : 'Πιστοποίηση ως ξεναγού;' ?>">
                <?= Csrf::field() ?>
                <input type="hidden" name="action" value="<?= !empty($isGuide) ? 'revoke' : 'grant' ?>">
                <button class="btn btn--small <?= !empty($isGuide) ? '' : 'btn--quiet' ?>" type="submit"><?= !empty($isGuide) ? '✓ Ξεναγός · Αφαίρεση' : 'Πιστοποίηση ως ξεναγού' ?></button>
            </form>
            <?php $isTrusted = !empty($profile['creator_trusted_at']); ?>
            <form method="post" action="<?= e(url('/admin/users/' . (int) $user['id'] . '/creator-trust')) ?>" class="inline">
                <?= Csrf::field() ?>
                <input type="hidden" name="action" value="<?= $isTrusted ? 'revoke' : 'grant' ?>">
                <button class="btn btn--small <?= $isTrusted ? '' : 'btn--quiet' ?>" type="submit"><?= $isTrusted ? '✓ Αξιόπιστος διοργανωτής · Αφαίρεση' : 'Αξιόπιστος διοργανωτής (clubs/βόλτες)' ?></button>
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

        <?php if ($canManage && $profile): ?>
            <h3>Επεξεργασία / Moderation προφίλ</h3>
            <form method="post" action="<?= e(url('/admin/users/' . (int) $user['id'] . '/profile')) ?>" class="stack">
                <?= Csrf::field() ?>
                <div class="form-grid">
                    <label>Εμφανιζόμενο όνομα
                        <input type="text" name="display_name" value="<?= e((string) $profile['display_name']) ?>" minlength="2" maxlength="60" required>
                    </label>
                    <label>Πόλη
                        <select name="city_id">
                            <option value="">—</option>
                            <?= \Cityrova\Core\View::render('admin/_city-options', ['cities' => $cities, 'selected' => (string) ($profile['city_id'] ?? '')], null) ?>
                        </select>
                    </label>
                    <label>Ορατότητα προφίλ
                        <select name="profile_visibility">
                            <option value="private"<?= ($profile['profile_visibility'] ?? '') === 'private' ? ' selected' : '' ?>>Ιδιωτικό</option>
                            <option value="public"<?= ($profile['profile_visibility'] ?? '') === 'public' ? ' selected' : '' ?>>Δημόσιο</option>
                        </select>
                    </label>
                </div>
                <label>Bio <textarea name="bio" rows="2" maxlength="300"><?= e((string) ($profile['bio'] ?? '')) ?></textarea></label>
                <label class="check"><input type="checkbox" name="clear_bio" value="1"> Καθαρισμός bio (διαγραφή κειμένου)</label>
                <div class="actions"><button class="btn btn--small" type="submit">Αποθήκευση προφίλ</button></div>
            </form>
        <?php endif; ?>
    </section>
</div>

<div class="columns">
    <section class="panel">
        <h2>Πρόσφατες βόλτες (<?= count($recentWalks) ?>)</h2>
        <?php if (!$recentWalks): ?><p class="muted">Καμία βόλτα ακόμα.</p><?php else: ?>
        <table class="table">
            <thead><tr><th>#</th><th>Κατάσταση</th><th>Έλεγχος</th><th class="num">km</th><th>Πότε (UTC)</th></tr></thead>
            <tbody>
            <?php foreach ($recentWalks as $w): ?>
                <tr>
                    <td class="num"><?= $canManage ? '<a href="' . e(url('/admin/walks', ['q' => '#' . (int) $w['id']])) . '">#' . (int) $w['id'] . '</a>' : '#' . (int) $w['id'] ?></td>
                    <td><span class="badge"><?= e($w['status']) ?></span></td>
                    <td><span class="badge badge--<?= e($w['validation_status']) ?>"><?= e($w['validation_status']) ?></span></td>
                    <td class="num"><?= e(number_format(((int) $w['distance_meters']) / 1000, 2, ',', '.')) ?></td>
                    <td class="small"><?= e(substr((string) $w['started_at'], 0, 16)) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </section>

    <section class="panel">
        <h2>Πρόσφατες αναρτήσεις &amp; Clubs</h2>
        <?php if ($clubs): ?>
            <p class="small"><strong>Clubs:</strong>
                <?php foreach ($clubs as $i => $cl): ?>
                    <?= $i > 0 ? ' · ' : '' ?><a href="<?= e(url('/admin/clubs/' . (int) $cl['id'])) ?>"><?= e($cl['name']) ?></a> (<?= e($cl['role']) ?>)
                <?php endforeach; ?>
            </p>
        <?php endif; ?>
        <?php if (!$recentPosts): ?><p class="muted">Καμία ανάρτηση.</p><?php else: ?>
        <table class="table">
            <thead><tr><th>#</th><th>Κείμενο</th><th>Κατάσταση</th><th>Πότε</th></tr></thead>
            <tbody>
            <?php foreach ($recentPosts as $po): ?>
                <tr>
                    <td class="num">#<?= (int) $po['id'] ?></td>
                    <td class="small clip"><?= e(mb_substr((string) ($po['text_content'] ?: '[' . $po['post_type'] . ']'), 0, 90)) ?></td>
                    <td><span class="badge badge--<?= e($po['moderation_status']) ?>"><?= e($po['moderation_status']) ?></span></td>
                    <td class="small"><?= e(substr((string) $po['created_at'], 0, 10)) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </section>
</div>

<div class="columns">
    <section class="panel">
        <h2>Ενεργές συνεδρίες (<?= count($sessions) ?>)</h2>
        <?php if (!$sessions): ?><p class="muted">Καμία ενεργή συνεδρία.</p><?php else: ?>
        <table class="table">
            <thead><tr><th>Συσκευή</th><th>IP</th><th>Από</th><th>Τελευταία χρήση</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($sessions as $s): ?>
                <tr>
                    <td><?= e($s['device_name'] ?? '—') ?></td>
                    <td class="small"><?= e($s['ip_address'] ?? '') ?></td>
                    <td class="small"><?= e($s['created_at']) ?></td>
                    <td class="small"><?= e($s['last_used_at'] ?? '—') ?></td>
                    <td>
                        <?php if ($canManage): ?>
                        <form method="post" action="<?= e(url('/admin/users/' . (int) $user['id'] . '/sessions/' . (int) $s['id'] . '/revoke')) ?>" data-confirm="Τερματισμός αυτής της συνεδρίας;">
                            <?= Csrf::field() ?>
                            <button class="btn btn--small btn--quiet" type="submit">Τερματισμός</button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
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
                <tr><td><?= e($c['consent_type']) ?></td><td><?= e($c['version']) ?></td><td><?= e($c['source']) ?></td><td class="small"><?= e($c['accepted_at']) ?></td></tr>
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
