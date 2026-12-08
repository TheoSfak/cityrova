<?php
/** The playful side of a form page: a big emoji tile and, when the task has steps, where you are in them. */
/** @var string $emoji */
/** @var list<string> $steps already translated */
/** @var ?int $here 1-based step the person is on, or null */
$steps ??= [];
$here ??= null;
?>
<aside class="form-stage"<?= $steps ? ' aria-labelledby="form-stage-title"' : ' aria-hidden="true"' ?>>
    <span class="form-stage__tile" aria-hidden="true"><?= $emoji ?></span>
    <?php if ($steps): ?>
        <h2 class="form-stage__title" id="form-stage-title"><?= e(__('web.steps_title')) ?></h2>
        <ol class="form-stage__steps">
            <?php foreach ($steps as $i => $step): $n = $i + 1; ?>
                <li class="form-stage__step<?= $n === $here ? ' is-here' : '' ?>"<?= $n === $here ? ' aria-current="step"' : '' ?>>
                    <span class="form-stage__num" aria-hidden="true"><?= $n ?></span>
                    <span class="form-stage__text"><?= e($step) ?><?php if ($n === $here): ?> <span class="sticker sticker--pink form-stage__here"><?= e(__('web.step_here')) ?></span><?php endif; ?></span>
                </li>
            <?php endforeach; ?>
        </ol>
    <?php endif; ?>
</aside>
