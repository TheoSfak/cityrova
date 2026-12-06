<?php /** @var array $cities */ ?>
<section class="explore">
    <header class="explore__head">
        <h1 class="explore__title"><?= e(__('explore.index_heading')) ?></h1>
        <p class="explore__lede"><?= e(__('explore.index_lede')) ?></p>
    </header>
    <ul class="city-list">
        <?php foreach ($cities as $c): $n = (int) $c['curated']; ?>
            <li>
                <a class="city-list__link" href="<?= e(url('/explore/' . $c['slug'])) ?>">
                    <strong><?= e($c['name']) ?></strong>
                    <span><?= e($n === 0 ? __('explore.routes_none') : ($n === 1 ? __('explore.routes_one') : __('explore.routes_many', ['n' => $n]))) ?></span>
                </a>
            </li>
        <?php endforeach; ?>
    </ul>
</section>
