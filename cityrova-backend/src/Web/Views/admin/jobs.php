<?php /** @var array $jobs */ /** @var ?string $flash */ ?>
<header class="page-head">
    <h1><?= e(__('admin.jobs')) ?></h1>
</header>
<p class="muted">Τα workers τρέχουν με <code>php bin/worker.php</code>. Οι εργασίες που ολοκληρώνονται αφαιρούνται από τη λίστα.</p>
<?php if ($flash): ?><p class="alert" role="status"><?= e($flash) ?></p><?php endif; ?>
<?php if (!$jobs): ?>
    <p class="empty">Η ουρά είναι άδεια.</p>
<?php else: ?>
<table class="table table--rows">
    <thead><tr><th>#</th><th>Ουρά</th><th>Εργασία</th><th>Προσπάθειες</th><th>Διαθέσιμη από</th><th>Κατάσταση</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($jobs as $j): ?>
        <tr>
            <td class="num"><?= (int) $j['id'] ?></td>
            <td><?= e($j['queue']) ?></td>
            <td><code><?= e($j['job']) ?></code></td>
            <td class="num"><?= (int) $j['attempts'] ?></td>
            <td><?= e($j['available_at']) ?></td>
            <td>
                <?php if ($j['failed_at']): ?>
                    <span class="badge badge--suspended">απέτυχε</span>
                    <div class="small muted"><?= e(mb_substr((string) $j['last_error'], 0, 160)) ?></div>
                <?php elseif ($j['reserved_at']): ?>
                    <span class="badge">εκτελείται</span>
                <?php else: ?>
                    <span class="badge badge--active">σε αναμονή</span>
                <?php endif; ?>
            </td>
            <td>
                <?php if ($j['failed_at']): ?>
                <form method="post" action="<?= e(url('/admin/jobs/' . (int) $j['id'] . '/retry')) ?>">
                    <?= \Cityrova\Core\Csrf::field() ?>
                    <button class="btn btn--small" type="submit">Επανάληψη</button>
                </form>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>
