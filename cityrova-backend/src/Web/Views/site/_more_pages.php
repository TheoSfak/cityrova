<?php
/** "Where to next?": cards to the other public pages, without the one we are on. @var string $page */
$pages = [
    'how-it-works' => ['🚶', __('site.nav_how'), __('site.more_how')],
    'organisers' => ['📣', __('site.nav_organisers'), __('site.more_organisers')],
    'partners' => ['🎁', __('site.nav_partners'), __('site.more_partners')],
    'explore' => ['🗺️', __('site.nav_explore'), __('site.more_explore')],
    'safety' => ['🛡️', __('site.nav_safety'), __('site.more_safety')],
    'help' => ['💬', __('site.nav_help'), __('site.more_help')],
    'about' => ['💗', __('site.nav_about'), __('site.more_about')],
];
unset($pages[$page]);
?>
<nav class="panel panel--sky more-pages" aria-labelledby="more-title">
    <div class="panel__inner">
        <h2 id="more-title"><?= e(__('site.more_title')) ?></h2>
        <ul class="more-pages__list">
            <?php foreach ($pages as $slug => [$emoji, $label, $line]): ?>
                <li><a href="<?= e(url('/' . $slug)) ?>"><span class="more-pages__emoji" aria-hidden="true"><?= $emoji ?></span><strong><?= e($label) ?></strong><span><?= e($line) ?></span></a></li>
            <?php endforeach; ?>
        </ul>
    </div>
</nav>
