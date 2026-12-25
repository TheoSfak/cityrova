<?php
/** One public post on the web: only what its author shows to everyone; comments stay in the app. */
/** @var array $post */
/** @var string $playUrl */
/** @var string $qrSvg */
$route = $post['walk']['route'] ?? null;
?>
<div class="panel panel--lemon shared-panel">
<div class="panel__inner">
    <ul class="feed shared-post">
        <?= \Cityrova\Core\View::partial('public/_post', ['post' => $post]) ?>
    </ul>
    <?php if (!empty($route['web_url'])): ?><p><a href="<?= e($route['web_url']) ?>"><?= e(__('public.post_route')) ?></a></p><?php endif; ?>
    <p><a href="<?= e(url('/@' . $post['author']['username'])) ?>"><?= e(__('public.post_more', ['name' => $post['author']['display_name']])) ?></a></p>
    <a class="play-button" href="<?= e($playUrl) ?>">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 2.8v18.4c0 .5.5.8.9.6l10.4-9.8L4.9 2.2c-.4-.2-.9.1-.9.6Z" fill="#fff"/><path d="m15.3 12 3 2.8 2.9-1.6c.7-.4.7-1.4 0-1.8L18.3 9.8 15.3 12Z" fill="#F2C230"/></svg>
        <span><small><?= e(__('public.post_answer')) ?></small> <?= e(__('public.open_app')) ?></span>
    </a>
    <?= \Cityrova\Core\View::partial('site/_open_web', ['open' => page_path()]) ?>
</div>
</div>
<?= \Cityrova\Core\View::partial('site/_download', ['playUrl' => $playUrl, 'qrSvg' => $qrSvg]) ?>
