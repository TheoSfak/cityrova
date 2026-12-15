<?php
/** @var array $jobs */
/** @var array $counts */
/** @var string $status */
/** @var string $jobType */
/** @var list<string> $types */
/** @var ?string $flash */
$tabs = [
    'all' => ['Όλες', $counts['total'] ?? 0],
    'failed' => ['Αποτυχημένες', $counts['failed'] ?? 0],
    'queued' => ['Σε αναμονή', $counts['queued'] ?? 0],
    'running' => ['Εκτελούνται', $counts['running'] ?? 0],
];
?>
<header class="page-head">
    <div>
        <h1><?= e(__('admin.jobs')) ?></h1>
        <p class="muted">Τα workers τρέχουν με <code>php bin/worker.php</code>. Οι ολοκληρωμένες εργασίες αφαιρούνται αυτόματα.</p>
    </div>
    <div class="page-head__actions">
        <form method="post" action="<?= e(url('/admin/jobs/housekeeping')) ?>" class="inline">
            <?= \Cityrova\Core\Csrf::field() ?>
            <button class="btn btn--quiet btn--small" type="submit">Εκτέλεση καθαρισμού τώρα</button>
        </form>
        <?php if (($counts['failed'] ?? 0) > 0): ?>
            <form method="post" action="<?= e(url('/admin/jobs/retry-failed')) ?>" class="inline" data-confirm="Επανάληψη όλων των αποτυχημένων εργασιών;">
                <?= \Cityrova\Core\Csrf::field() ?>
                <button class="btn btn--small" type="submit">Επανάληψη όλων (<?= (int) $counts['failed'] ?>)</button>
            </form>
            <form method="post" action="<?= e(url('/admin/jobs/purge-failed')) ?>" class="inline" data-confirm="Οριστική διαγραφή όλων των αποτυχημένων εργασιών;">
                <?= \Cityrova\Core\Csrf::field() ?>
                <button class="btn btn--danger btn--small" type="submit">Διαγραφή αποτυχημένων</button>
            </form>
        <?php endif; ?>
    </div>
</header>

<?php if ($flash): ?><p class="alert" role="status"><?= e($flash) ?></p><?php endif; ?>

<nav class="tabs" aria-label="Κατάσταση εργασιών">
    <?php foreach ($tabs as $key => [$label, $count]): ?>
        <a class="tab" href="<?= e(url('/admin/jobs', ['status' => $key, 'job' => $jobType])) ?>"<?= $status === $key ? ' aria-current="page"' : '' ?>>
            <?= e($label) ?> <span class="tab__count"><?= (int) $count ?></span>
        </a>
    <?php endforeach; ?>
    <?php if ($types): ?>
    <form method="get" action="<?= e(url('/admin/jobs')) ?>" class="inline">
        <input type="hidden" name="status" value="<?= e($status) ?>">
        <select name="job" aria-label="Τύπος εργασίας">
            <option value="">Όλοι οι τύποι</option>
            <?php foreach ($types as $t): ?>
                <option value="<?= e($t) ?>"<?= $jobType === $t ? ' selected' : '' ?>><?= e($t) ?></option>
            <?php endforeach; ?>
        </select>
        <button class="btn btn--quiet btn--small" type="submit">Φιλτράρισμα</button>
    </form>
    <?php endif; ?>
</nav>

<?php if (!$jobs): ?>
    <p class="empty">Η ουρά είναι άδεια με αυτά τα κριτήρια.</p>
<?php else: ?>
<form method="post" action="<?= e(url('/admin/jobs/bulk')) ?>" id="jobs-bulk-form">
    <?= \Cityrova\Core\Csrf::field() ?>
    <div class="toolbar">
        <span class="small muted">Επιλεγμένες: <strong data-bulk-count="jobs">0</strong></span>
        <div class="actions">
            <button class="btn btn--quiet btn--small" type="submit" name="action" value="retry">Επανάληψη επιλεγμένων</button>
            <button class="btn btn--danger btn--small" type="submit" name="action" value="delete" data-confirm="Διαγραφή των επιλεγμένων εργασιών;">Διαγραφή επιλεγμένων</button>
        </div>
    </div>
    <div class="table-wrap">
    <table class="table table--rows">
        <thead>
            <tr>
                <th><input type="checkbox" data-check-all="jobs" aria-label="Επιλογή όλων"></th>
                <th>#</th>
                <th>Ουρά</th>
                <th>Εργασία</th>
                <th class="num">Προσπ.</th>
                <th>Διαθέσιμη (UTC)</th>
                <th>Κατάσταση</th>
                <th>Ενέργειες</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($jobs as $j): ?>
            <tr>
                <td><input type="checkbox" name="ids[]" value="<?= (int) $j['id'] ?>" data-check-item="jobs" aria-label="Επιλογή εργασίας #<?= (int) $j['id'] ?>"></td>
                <td class="num"><?= (int) $j['id'] ?></td>
                <td><?= e($j['queue']) ?></td>
                <td><code><?= e($j['job']) ?></code></td>
                <td class="num"><?= (int) $j['attempts'] ?></td>
                <td class="small"><?= e($j['available_at']) ?></td>
                <td>
                    <?php if ($j['failed_at']): ?>
                        <span class="badge badge--failed">απέτυχε</span>
                        <div class="small muted clip"><?= e(mb_substr((string) $j['last_error'], 0, 220)) ?></div>
                    <?php elseif ($j['reserved_at']): ?>
                        <span class="badge badge--warn">εκτελείται</span>
                        <div class="small muted"><?= e((string) $j['reserved_by']) ?></div>
                    <?php else: ?>
                        <span class="badge badge--active">σε αναμονή</span>
                    <?php endif; ?>
                </td>
                <td>
                    <div class="actions">
                        <?php if ($j['failed_at']): ?>
                            <button class="btn btn--small" type="submit" form="retry-job-<?= (int) $j['id'] ?>">Επανάληψη</button>
                        <?php endif; ?>
                        <button class="btn btn--quiet btn--small" type="submit" form="delete-job-<?= (int) $j['id'] ?>" data-confirm="Διαγραφή εργασίας #<?= (int) $j['id'] ?>;">Διαγραφή</button>
                    </div>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</form>
<?php foreach ($jobs as $j): ?>
    <?php if ($j['failed_at']): ?>
        <form id="retry-job-<?= (int) $j['id'] ?>" method="post" action="<?= e(url('/admin/jobs/' . (int) $j['id'] . '/retry')) ?>"><?= \Cityrova\Core\Csrf::field() ?></form>
    <?php endif; ?>
    <form id="delete-job-<?= (int) $j['id'] ?>" method="post" action="<?= e(url('/admin/jobs/' . (int) $j['id'] . '/delete')) ?>"><?= \Cityrova\Core\Csrf::field() ?></form>
<?php endforeach; ?>
<?php endif; ?>
