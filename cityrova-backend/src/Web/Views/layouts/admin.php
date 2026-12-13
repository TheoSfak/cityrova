<?php
/** @var string $content */
/** @var array $admin */
$nav = $nav ?? '';
$roles = $admin['roles'] ?? [];
$can = static fn (string $p): bool => \Cityrova\Modules\Admin\RoleService::can($roles, $p);
?><!DOCTYPE html>
<html lang="el">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= e($title ?? 'Admin') ?> | CITYROVA Admin</title>
    <link rel="icon" href="<?= e(asset('img/favicon.svg')) ?>" type="image/svg+xml">
    <link rel="stylesheet" href="<?= e(asset('css/admin.css')) ?>">
    <script src="<?= e(asset('js/admin.js')) ?>" defer></script>
</head>
<body>
<div class="admin">
    <aside class="admin__side">
        <a class="admin__brand" href="<?= e(url('/admin')) ?>">CITYROVA <span>admin</span></a>
        <nav class="admin__nav">
            <a href="<?= e(url('/admin')) ?>"<?= $nav === 'dashboard' ? ' aria-current="page"' : '' ?>><?= e(__('admin.dashboard')) ?></a>
            <?php if ($can('users.view')): ?><a href="<?= e(url('/admin/users')) ?>"<?= $nav === 'users' ? ' aria-current="page"' : '' ?>><?= e(__('admin.users')) ?></a><?php endif; ?>
            <?php if ($can('moderation.manage')): ?><a href="<?= e(url('/admin/moderation')) ?>"<?= $nav === 'moderation' ? ' aria-current="page"' : '' ?>><?= e(__('admin.moderation')) ?></a><?php endif; ?>
            <?php if ($can('clubs.manage')): ?><a href="<?= e(url('/admin/clubs')) ?>"<?= $nav === 'clubs' ? ' aria-current="page"' : '' ?>><?= e(__('admin.clubs')) ?></a><?php endif; ?>
            <?php if ($can('routes.curate')): ?><a href="<?= e(url('/admin/curated')) ?>"<?= $nav === 'curated' ? ' aria-current="page"' : '' ?>><?= e(__('admin.curated')) ?></a><?php endif; ?>
            <?php if ($can('routes.curate')): ?><a href="<?= e(url('/admin/heatmaps')) ?>"<?= $nav === 'heatmaps' ? ' aria-current="page"' : '' ?>><?= e(__('admin.heatmaps')) ?></a><?php endif; ?>
            <?php if ($can('challenges.manage')): ?><a href="<?= e(url('/admin/challenges')) ?>"<?= $nav === 'challenges' ? ' aria-current="page"' : '' ?>><?= e(__('admin.challenges')) ?></a><?php endif; ?>
            <?php if ($can('merchants.manage')): ?><a href="<?= e(url('/admin/merchants')) ?>"<?= $nav === 'merchants' ? ' aria-current="page"' : '' ?>><?= e(__('admin.merchants')) ?></a><?php endif; ?>
            <?php if ($can('audit.view')): ?><a href="<?= e(url('/admin/audit')) ?>"<?= $nav === 'audit' ? ' aria-current="page"' : '' ?>><?= e(__('admin.audit')) ?></a><?php endif; ?>
            <?php if ($can('jobs.manage')): ?><a href="<?= e(url('/admin/jobs')) ?>"<?= $nav === 'jobs' ? ' aria-current="page"' : '' ?>><?= e(__('admin.jobs')) ?></a><?php endif; ?>
            <?php if ($can('settings.manage')): ?><a href="<?= e(url('/admin/settings')) ?>"<?= $nav === 'settings' ? ' aria-current="page"' : '' ?>><?= e(__('admin.settings')) ?></a><?php endif; ?>
        </nav>
        <div class="admin__me">
            <p><?= e($admin['email'] ?? '') ?><br><span><?= e(implode(', ', $roles)) ?></span></p>
            <form method="post" action="<?= e(url('/admin/logout')) ?>">
                <?= \Cityrova\Core\Csrf::field() ?>
                <button type="submit" class="link-button"><?= e(__('admin.logout')) ?></button>
            </form>
        </div>
    </aside>
    <main class="admin__main">
        <?= $content ?>
    </main>
</div>
</body>
</html>
