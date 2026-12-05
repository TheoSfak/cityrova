<?php
/** @var array $rows */
/** @var bool $hasMore */
/** @var int $page */
/** @var string $action */
?>
<header class="page-head">
    <h1><?= e(__('admin.audit')) ?></h1>
    <form class="filters" method="get" action="<?= e(url('/admin/audit')) ?>">
        <input type="search" name="action" value="<?= e($action) ?>" placeholder="π.χ. auth.login" aria-label="Ενέργεια">
        <button class="btn btn--quiet" type="submit">Φιλτράρισμα</button>
    </form>
</header>
<?php if (!$rows): ?>
    <p class="empty">Καμία καταγραφή.</p>
<?php else: ?>
<table class="table table--rows">
    <thead><tr><th>#</th><th>Πότε (UTC)</th><th>Ενέργεια</th><th>Από</th><th>Στόχος</th><th>Λεπτομέρειες</th><th>IP</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
        <tr>
            <td class="num"><?= (int) $r['id'] ?></td>
            <td><?= e($r['created_at']) ?></td>
            <td><code><?= e($r['action']) ?></code></td>
            <td><?= $r['actor_user_id'] ? '<a href="' . e(url('/admin/users/' . (int) $r['actor_user_id'])) . '">@' . e($r['actor_username'] ?? ('#' . $r['actor_user_id'])) . '</a>' : '<span class="muted">σύστημα</span>' ?></td>
            <td><?= $r['target_type'] ? e($r['target_type']) . ' #' . (int) $r['target_id'] : '' ?></td>
            <td class="small"><?= e((string) $r['metadata_json']) ?></td>
            <td class="small"><?= e((string) $r['ip_address']) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<nav class="pager">
    <?php if ($page > 1): ?><a href="<?= e(url('/admin/audit', ['action' => $action, 'page' => $page - 1])) ?>">Νεότερα</a><?php endif; ?>
    <span>Σελίδα <?= $page ?></span>
    <?php if ($hasMore): ?><a href="<?= e(url('/admin/audit', ['action' => $action, 'page' => $page + 1])) ?>">Παλαιότερα</a><?php endif; ?>
</nav>
<?php endif; ?>
