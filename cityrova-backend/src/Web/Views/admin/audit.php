<?php
/** @var array $rows */
/** @var bool $hasMore */
/** @var int $page */
/** @var string $action */
/** @var string $targetType */
/** @var string $actor */
/** @var int $targetId */
/** @var list<string> $targetTypes */

$targetUrl = static function (?string $type, ?int $id): ?string {
    if (!$type || !$id) {
        return null;
    }
    return match ($type) {
        'user' => url('/admin/users/' . $id),
        'club' => url('/admin/clubs/' . $id),
        'merchant' => url('/admin/merchants/' . $id),
        'challenge' => url('/admin/challenges/' . $id),
        'event' => url('/admin/events/' . $id),
        'tour' => url('/admin/tours/' . $id),
        'city' => url('/admin/cities/' . $id),
        default => null,
    };
};
?>
<header class="page-head">
    <div>
        <h1><?= e(__('admin.audit')) ?></h1>
        <p class="muted">Αμετάβλητο ιστορικό ενεργειών ασφαλείας, διαχείρισης και moderation.</p>
    </div>
    <form class="filters" method="get" action="<?= e(url('/admin/audit')) ?>">
        <input type="search" name="action" value="<?= e($action) ?>" placeholder="Ενέργεια (π.χ. admin., moderation)" aria-label="Ενέργεια">
        <select name="target_type" aria-label="Τύπος στόχου">
            <option value="">Όλοι οι στόχοι</option>
            <?php foreach ($targetTypes as $tt): ?>
                <option value="<?= e($tt) ?>"<?= $targetType === $tt ? ' selected' : '' ?>><?= e($tt) ?></option>
            <?php endforeach; ?>
        </select>
        <input type="text" name="actor" value="<?= e($actor) ?>" placeholder="Χρήστης (@username ή #id)" size="18" aria-label="Χρήστης">
        <input type="number" name="target_id" value="<?= $targetId > 0 ? $targetId : '' ?>" placeholder="ID στόχου" min="1" aria-label="ID στόχου">
        <button class="btn btn--quiet" type="submit">Φιλτράρισμα</button>
        <?php if ($action !== '' || $targetType !== '' || $actor !== '' || $targetId > 0): ?>
            <a class="btn btn--quiet" href="<?= e(url('/admin/audit')) ?>">Καθαρισμός</a>
        <?php endif; ?>
    </form>
</header>
<?php if (!$rows): ?>
    <p class="empty">Καμία καταγραφή με αυτά τα κριτήρια.</p>
<?php else: ?>
<div class="table-wrap">
<table class="table table--rows">
    <thead><tr><th>#</th><th>Πότε (UTC)</th><th>Ενέργεια</th><th>Από</th><th>Στόχος</th><th>Λεπτομέρειες</th><th>IP</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r):
        $meta = $r['metadata_json'] ? json_decode((string) $r['metadata_json'], true) : null;
        $tUrl = $targetUrl($r['target_type'] ?? null, isset($r['target_id']) ? (int) $r['target_id'] : null);
    ?>
        <tr>
            <td class="num"><?= (int) $r['id'] ?></td>
            <td class="small"><?= e($r['created_at']) ?></td>
            <td><code><?= e($r['action']) ?></code></td>
            <td><?= $r['actor_user_id'] ? '<a href="' . e(url('/admin/users/' . (int) $r['actor_user_id'])) . '">@' . e($r['actor_username'] ?? ('#' . $r['actor_user_id'])) . '</a>' : '<span class="muted">σύστημα</span>' ?></td>
            <td>
                <?php if ($r['target_type']): ?>
                    <?php if ($tUrl): ?>
                        <a href="<?= e($tUrl) ?>"><?= e($r['target_type']) ?> #<?= (int) $r['target_id'] ?></a>
                    <?php else: ?>
                        <?= e($r['target_type']) ?><?= $r['target_id'] ? ' #' . (int) $r['target_id'] : '' ?>
                    <?php endif; ?>
                <?php endif; ?>
            </td>
            <td class="small">
                <?php if (is_array($meta) && $meta): ?>
                    <div class="kv-pills">
                        <?php foreach ($meta as $k => $v): ?>
                            <span class="kv-pill"><strong><?= e((string) $k) ?>:</strong> <?= e(is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE)) ?></span>
                        <?php endforeach; ?>
                    </div>
                <?php elseif ($r['metadata_json']): ?>
                    <?= e((string) $r['metadata_json']) ?>
                <?php endif; ?>
            </td>
            <td class="small muted"><?= e((string) $r['ip_address']) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<nav class="pager">
    <?php
    $q = array_filter(['action' => $action, 'target_type' => $targetType, 'actor' => $actor, 'target_id' => $targetId ?: null], static fn ($v) => $v !== '' && $v !== null);
    ?>
    <?php if ($page > 1): ?><a href="<?= e(url('/admin/audit', $q + ['page' => $page - 1])) ?>">Νεότερα</a><?php endif; ?>
    <span>Σελίδα <?= $page ?></span>
    <?php if ($hasMore): ?><a href="<?= e(url('/admin/audit', $q + ['page' => $page + 1])) ?>">Παλαιότερα</a><?php endif; ?>
</nav>
<?php endif; ?>
