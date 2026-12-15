<?php
/** @var string $content */
/** @var array $admin */
$nav = $nav ?? '';
$roles = $admin['roles'] ?? [];
$can = static fn (string $p): bool => \Cityrova\Modules\Admin\RoleService::can($roles, $p);
$badges = \Cityrova\Modules\Admin\AdminNav::badges($roles);
$link = static function (string $path, string $key, string $label, int $count = 0, string $tone = 'warn') use ($nav): string {
    $current = $nav === $key ? ' aria-current="page"' : '';
    $pill = $count > 0 ? ' <span class="nav-pill nav-pill--' . e($tone) . '">' . ($count > 99 ? '99+' : $count) . '</span>' : '';
    return '<a href="' . e(url($path)) . '"' . $current . '><span>' . e($label) . '</span>' . $pill . '</a>';
};
?><!DOCTYPE html>
<html lang="el">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= e($title ?? 'Admin') ?> | CITYROVA Backoffice</title>
    <link rel="icon" href="<?= e(asset('img/favicon.svg')) ?>" type="image/svg+xml">
    <link rel="stylesheet" href="<?= e(asset('css/admin.css')) ?>">
    <script src="<?= e(asset('js/admin.js')) ?>" defer></script>
</head>
<body>
<div class="admin">
    <aside class="admin__side" id="admin-sidebar">
        <div class="admin__head">
            <a class="admin__brand" href="<?= e(url('/admin')) ?>">CITYROVA <span>backoffice</span></a>
            <button type="button" class="admin__toggle" id="sidebar-toggle" aria-expanded="false" aria-controls="admin-nav">Μενού</button>
        </div>
        <nav class="admin__nav" id="admin-nav" aria-label="Διαχείριση">
            <div class="nav-group">
                <p class="nav-group__label">Κύριο</p>
                <?= $link('/admin', 'dashboard', __('admin.dashboard')) ?>
                <?php if ($can('users.view')): ?><?= $link('/admin/users', 'users', __('admin.users')) ?><?php endif; ?>
                <?php if ($can('moderation.manage')): ?><?= $link('/admin/moderation', 'moderation', __('admin.moderation'), $badges['reports_open'], 'danger') ?><?php endif; ?>
            </div>

            <?php if ($can('moderation.manage') || $can('users.manage') || $can('clubs.manage') || $can('routes.curate') || $can('challenges.manage')): ?>
            <div class="nav-group">
                <p class="nav-group__label">Κοινότητα &amp; Δραστηριότητα</p>
                <?php if ($can('moderation.manage')): ?><?= $link('/admin/posts', 'posts', __('admin.posts')) ?><?php endif; ?>
                <?php if ($can('users.manage')): ?><?= $link('/admin/walks', 'walks', __('admin.walks'), $badges['walks_suspicious'], 'warn') ?><?php endif; ?>
                <?php if ($can('clubs.manage')): ?><?= $link('/admin/clubs', 'clubs', __('admin.clubs')) ?><?php endif; ?>
                <?php if ($can('clubs.manage')): ?><?= $link('/admin/events', 'events', __('admin.events')) ?><?php endif; ?>
                <?php if ($can('routes.curate')): ?><?= $link('/admin/tours', 'tours', __('admin.tours')) ?><?php endif; ?>
                <?php if ($can('challenges.manage')): ?><?= $link('/admin/challenges', 'challenges', __('admin.challenges')) ?><?php endif; ?>
            </div>
            <?php endif; ?>

            <?php if ($can('routes.curate') || $can('merchants.manage')): ?>
            <div class="nav-group">
                <p class="nav-group__label">Χάρτης &amp; Συνεργάτες</p>
                <?php if ($can('routes.curate')): ?><?= $link('/admin/curated', 'curated', __('admin.curated')) ?><?php endif; ?>
                <?php if ($can('routes.curate')): ?><?= $link('/admin/heatmaps', 'heatmaps', __('admin.heatmaps')) ?><?php endif; ?>
                <?php if ($can('routes.curate')): ?><?= $link('/admin/cities', 'cities', __('admin.cities')) ?><?php endif; ?>
                <?php if ($can('merchants.manage')): ?><?= $link('/admin/merchants', 'merchants', __('admin.merchants'), $badges['merchants_attention'], 'warn') ?><?php endif; ?>
            </div>
            <?php endif; ?>

            <?php if ($can('audit.view') || $can('jobs.manage') || $can('settings.manage')): ?>
            <div class="nav-group">
                <p class="nav-group__label">Σύστημα</p>
                <?php if ($can('jobs.manage')): ?><?= $link('/admin/jobs', 'jobs', __('admin.jobs'), $badges['jobs_failed'], 'danger') ?><?php endif; ?>
                <?php if ($can('audit.view')): ?><?= $link('/admin/audit', 'audit', __('admin.audit')) ?><?php endif; ?>
                <?php if ($can('settings.manage')): ?><?= $link('/admin/settings', 'settings', __('admin.settings')) ?><?php endif; ?>
            </div>
            <?php endif; ?>
        </nav>
        <div class="admin__me">
            <p><?= e($admin['email'] ?? '') ?><br><span><?= e(implode(', ', $roles)) ?></span></p>
            <div class="admin__me-actions">
                <a class="link-button" href="<?= e(url('/')) ?>" target="_blank" rel="noopener">Δημόσιο site</a>
                <form method="post" action="<?= e(url('/admin/logout')) ?>">
                    <?= \Cityrova\Core\Csrf::field() ?>
                    <button type="submit" class="link-button"><?= e(__('admin.logout')) ?></button>
                </form>
            </div>
        </div>
    </aside>
    <main class="admin__main">
        <?= $content ?>
    </main>
</div>
</body>
</html>
