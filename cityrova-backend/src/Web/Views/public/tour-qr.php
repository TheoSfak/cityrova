<?php
/** @var array $tour TourService::publicForRoute */
/** @var array $route the tour's shared route */
/** @var list<array{kind:string,title:string,url:string,n:?int,svg:string}> $codes */
$guide = $tour['author']['display_name'] ?? '';
?>
<header class="qr-sheet__head">
    <div>
        <p class="qr-sheet__kicker">CITYROVA</p>
        <h1><?= e(__('qr.title', ['title' => $tour['title']])) ?></h1>
        <p><?= e(__('qr.lede')) ?></p>
    </div>
    <div class="qr-sheet__actions">
        <button type="button" data-print>🖨️ <?= e(__('qr.print')) ?></button>
        <a href="<?= e($route['web_url']) ?>"><?= e(__('qr.back')) ?></a>
    </div>
</header>
<main class="qr-cards">
    <?php foreach ($codes as $c): ?>
        <article class="qr-card qr-card--<?= e($c['kind']) ?>">
            <p class="qr-card__kicker"><?= e($c['kind'] === 'start' ? __('qr.start') : __('qr.stop', ['n' => $c['n']])) ?></p>
            <h2><?= e($c['title']) ?></h2>
            <div class="qr-card__code"><?= $c['svg'] ?></div>
            <p class="qr-card__scan"><?= e($c['kind'] === 'start' ? __('qr.start_scan') : __('qr.stop_scan')) ?></p>
            <p class="qr-card__foot"><span><?= e(__('qr.by', ['name' => $guide])) ?></span><span>cityrova.gr</span></p>
        </article>
    <?php endforeach; ?>
</main>
