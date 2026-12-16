<?php
/** @var callable(string):bool $can */
/** @var array $users */
/** @var array $walks */
/** @var array $community */
/** @var array $ops */
/** @var array $byCity */
/** @var array $walkTrend */
/** @var array $userTrend */
/** @var list<array{label:string, count:int, pct:int}> $funnel */
/** @var array $recent */

$fmt = static fn (int $n): string => number_format($n, 0, ',', '.');
$km = static fn (int $m): string => number_format($m / 1000, 1, ',', '.') . ' km';

$alerts = [];
if ($can('moderation.manage') && ($ops['reports_open'] ?? 0) > 0) {
    $alerts[] = ['tone' => 'danger', 'href' => url('/admin/moderation'), 'label' => $fmt($ops['reports_open']) . ' ανοιχτές αναφορές'];
}
if ($can('jobs.manage') && ($ops['jobs_failed'] ?? 0) > 0) {
    $alerts[] = ['tone' => 'danger', 'href' => url('/admin/jobs', ['status' => 'failed']), 'label' => $fmt($ops['jobs_failed']) . ' αποτυχημένες εργασίες'];
}
if ($can('merchants.manage') && (($ops['offers_pending'] ?? 0) > 0 || ($ops['merchant_leads'] ?? 0) > 0)) {
    $alerts[] = ['tone' => 'warn', 'href' => url('/admin/merchants'), 'label' => $fmt($ops['offers_pending']) . ' προσφορές προς έγκριση · ' . $fmt($ops['merchant_leads']) . ' αιτήματα καταστημάτων'];
}
if ($can('users.manage') && ($walks['suspicious'] ?? 0) > 0) {
    $alerts[] = ['tone' => 'warn', 'href' => url('/admin/walks', ['validation' => 'suspicious']), 'label' => $fmt($walks['suspicious']) . ' ύποπτες βόλτες'];
}
if ($can('routes.curate') && ($ops['guide_apps_pending'] ?? 0) > 0) {
    $alerts[] = ['tone' => 'warn', 'href' => url('/admin/tours'), 'label' => $fmt($ops['guide_apps_pending']) . ' αιτήσεις ξεναγών'];
}
?>
<header class="page-head">
    <div>
        <h1><?= e(__('admin.dashboard')) ?></h1>
        <p class="muted">Συνολική εικόνα πλατφόρμας, δραστηριότητας και λειτουργικών ελέγχων.</p>
    </div>
    <div class="page-head__actions">
        <?php if ($can('users.view')): ?><a class="btn btn--quiet btn--small" href="<?= e(url('/admin/users')) ?>">Χρήστες</a><?php endif; ?>
        <?php if ($can('challenges.manage')): ?><a class="btn btn--quiet btn--small" href="<?= e(url('/admin/challenges')) ?>">Νέα πρόκληση</a><?php endif; ?>
        <?php if ($can('routes.curate')): ?><a class="btn btn--small" href="<?= e(url('/admin/curated/new')) ?>">Νέα διαδρομή GPX</a><?php endif; ?>
    </div>
</header>

<?php if ($alerts): ?>
<div class="alert-strip" role="region" aria-label="Εκκρεμότητες">
    <?php foreach ($alerts as $a): ?>
        <a class="alert-chip alert-chip--<?= e($a['tone']) ?>" href="<?= e($a['href']) ?>">! <?= e($a['label']) ?></a>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<section class="tiles">
    <div class="tile tile--sea">
        <?php if ($can('users.view')): ?><a href="<?= e(url('/admin/users')) ?>"><?php endif; ?>
        <p class="tile__value"><?= $fmt($users['total'] ?? 0) ?></p>
        <p class="tile__label">Χρήστες</p>
        <p class="tile__note">+<?= $fmt($users['new_7d'] ?? 0) ?> / 7 ημ. · +<?= $fmt($users['new_24h'] ?? 0) ?> / 24ω</p>
        <?php if ($can('users.view')): ?></a><?php endif; ?>
    </div>
    <div class="tile tile--ok">
        <?php if ($can('users.view')): ?><a href="<?= e(url('/admin/users', ['status' => 'active'])) ?>"><?php endif; ?>
        <p class="tile__value"><?= $fmt($users['active'] ?? 0) ?></p>
        <p class="tile__label">Ενεργοί λογαριασμοί</p>
        <p class="tile__note"><?= $fmt($users['unverified'] ?? 0) ?> χωρίς email · <?= $fmt($users['suspended'] ?? 0) ?> αναστολή</p>
        <?php if ($can('users.view')): ?></a><?php endif; ?>
    </div>
    <div class="tile tile--sea">
        <?php if ($can('users.manage')): ?><a href="<?= e(url('/admin/walks')) ?>"><?php endif; ?>
        <p class="tile__value"><?= $fmt($walks['valid_total'] ?? 0) ?></p>
        <p class="tile__label">Έγκυρες βόλτες</p>
        <p class="tile__note"><?= $fmt($walks['valid_7d'] ?? 0) ?> / 7 ημ. · <?= $km($walks['meters_total'] ?? 0) ?></p>
        <?php if ($can('users.manage')): ?></a><?php endif; ?>
    </div>
    <div class="tile tile--ok">
        <p class="tile__value"><?= $fmt($walks['live_now'] ?? 0) ?></p>
        <p class="tile__label">Ζωντανές βόλτες τώρα</p>
        <p class="tile__note"><?= $km($walks['meters_7d'] ?? 0) ?> τις τελευταίες 7 ημ.</p>
    </div>
    <div class="tile">
        <?php if ($can('moderation.manage')): ?><a href="<?= e(url('/admin/posts')) ?>"><?php endif; ?>
        <p class="tile__value"><?= $fmt($community['posts_7d'] ?? 0) ?></p>
        <p class="tile__label">Αναρτήσεις (7 ημ.)</p>
        <p class="tile__note"><?= $fmt($community['clubs_active'] ?? 0) ?> clubs · <?= $fmt($community['events_upcoming'] ?? 0) ?> προσεχείς βόλτες</p>
        <?php if ($can('moderation.manage')): ?></a><?php endif; ?>
    </div>
    <div class="tile">
        <?php if ($can('routes.curate')): ?><a href="<?= e(url('/admin/tours')) ?>"><?php endif; ?>
        <p class="tile__value"><?= $fmt($community['tours_published'] ?? 0) ?></p>
        <p class="tile__label">Δημοσιευμένες ξεναγήσεις</p>
        <p class="tile__note"><?= $fmt($community['challenges_active'] ?? 0) ?> ενεργές προκλήσεις</p>
        <?php if ($can('routes.curate')): ?></a><?php endif; ?>
    </div>
    <div class="tile<?= ($ops['merchants_active'] ?? 0) > 0 ? ' tile--ok' : '' ?>">
        <?php if ($can('merchants.manage')): ?><a href="<?= e(url('/admin/merchants')) ?>"><?php endif; ?>
        <p class="tile__value"><?= $fmt($ops['merchants_active'] ?? 0) ?></p>
        <p class="tile__label">Ενεργοί συνεργάτες</p>
        <p class="tile__note"><?= $fmt($ops['coupons_redeemed'] ?? 0) ?> / <?= $fmt($ops['coupons_issued'] ?? 0) ?> κουπόνια εξαργυρώθηκαν</p>
        <?php if ($can('merchants.manage')): ?></a><?php endif; ?>
    </div>
    <div class="tile<?= ($ops['jobs_failed'] ?? 0) > 0 ? ' tile--danger' : ' tile--ok' ?>">
        <?php if ($can('jobs.manage')): ?><a href="<?= e(url('/admin/jobs')) ?>"><?php endif; ?>
        <p class="tile__value"><?= $fmt($ops['jobs_queued'] ?? 0) ?></p>
        <p class="tile__label">Εργασίες σε ουρά</p>
        <p class="tile__note"><?= $fmt($ops['jobs_failed'] ?? 0) ?> αποτυχημένες · <?= $fmt($users['pending_deletion'] ?? 0) ?> προς διαγραφή</p>
        <?php if ($can('jobs.manage')): ?></a><?php endif; ?>
    </div>
</section>

<div class="columns">
    <section class="panel">
        <h2>Βόλτες ανά ημέρα (τελευταίες 7 ημέρες)</h2>
        <div class="bars">
            <?php foreach ($walkTrend as $d): ?>
                <div class="bar-row">
                    <span class="muted"><?= e($d['label']) ?></span>
                    <div class="bar-track"><div class="bar-fill" data-pct="<?= (int) $d['pct'] ?>"></div></div>
                    <strong class="num"><?= (int) $d['count'] ?></strong>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
    <section class="panel">
        <h2>Νέοι χρήστες ανά ημέρα (τελευταίες 7 ημέρες)</h2>
        <div class="bars">
            <?php foreach ($userTrend as $d): ?>
                <div class="bar-row">
                    <span class="muted"><?= e($d['label']) ?></span>
                    <div class="bar-track"><div class="bar-fill bar-fill--accent" data-pct="<?= (int) $d['pct'] ?>"></div></div>
                    <strong class="num"><?= (int) $d['count'] ?></strong>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
</div>

<section class="panel">
    <h2>Χοάνη ενεργοποίησης χρηστών</h2>
    <div class="bars">
        <?php foreach ($funnel as $f): ?>
            <div class="bar-row">
                <span class="muted"><?= e($f['label']) ?></span>
                <div class="bar-track"><div class="bar-fill" data-pct="<?= (int) $f['pct'] ?>"></div></div>
                <strong class="num"><?= $fmt($f['count']) ?> <span class="muted small">(<?= (int) $f['pct'] ?>%)</span></strong>
            </div>
        <?php endforeach; ?>
    </div>
</section>

<div class="columns">
    <section class="panel">
        <h2>Κύριες πόλεις</h2>
        <table class="table">
            <thead><tr><th>Πόλη</th><th class="num">Μέλη</th><th class="num">Clubs</th><th class="num">Επιλ. διαδρομές</th></tr></thead>
            <tbody>
            <?php foreach ($byCity as $row): ?>
                <tr>
                    <td>
                        <?php if ($can('routes.curate')): ?>
                            <a href="<?= e(url('/admin/cities/' . (int) $row['id'])) ?>"><?= e($row['name']) ?></a>
                        <?php else: ?>
                            <?= e($row['name']) ?>
                        <?php endif; ?>
                    </td>
                    <td class="num"><?= (int) $row['members'] ?></td>
                    <td class="num"><?= (int) $row['clubs'] ?></td>
                    <td class="num"><?= (int) $row['curated'] ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </section>
    <section class="panel">
        <h2>Πρόσφατη δραστηριότητα</h2>
        <?php if (!$recent): ?><p class="muted">Καμία καταγραφή ακόμα.</p><?php endif; ?>
        <ul class="events">
            <?php foreach ($recent as $row): ?>
                <li>
                    <code><?= e($row['action']) ?></code>
                    <span class="muted"><?= $row['actor_user_id'] ? '@' . e($row['actor_username'] ?? ('#' . $row['actor_user_id'])) : 'σύστημα' ?><?= $row['target_id'] ? ' → ' . e($row['target_type']) . ' #' . (int) $row['target_id'] : '' ?></span>
                    <time datetime="<?= e(iso8601($row['created_at'])) ?>"><?= e($row['created_at']) ?> UTC</time>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
</div>
