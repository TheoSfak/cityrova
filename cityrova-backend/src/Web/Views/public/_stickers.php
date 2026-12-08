<?php
/**
 * Tilted fact stickers on a shared page's card. They repeat facts the page already states in
 * text, so screen readers skip them. @var array<int, array{0: string, 1: string, 2: string}> $stickers emoji, text, colour
 */
if (!$stickers) {
    return;
}
?>
<ul class="card-stickers" aria-hidden="true">
    <?php foreach ($stickers as [$emoji, $text, $colour]): ?>
        <li class="sticker sticker--<?= e($colour) ?>"><?= e($emoji) ?> <?= e($text) ?></li>
    <?php endforeach; ?>
</ul>
