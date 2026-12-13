<?php
/** @var array $shop */
/** @var array $check */
$r = (string) $check['result'];
$when = static fn (?string $t): string => $t ? date('d/m/Y H:i', strtotime($t)) : '';
$verdicts = [
    'valid' => ['ok', '✅', __('shop.v_valid')],
    'used' => ['bad', '⛔', __('shop.v_used', ['at' => $when($check['at'] ?? null)])],
    'expired' => ['warn', '⌛', __('shop.v_expired', ['at' => $when($check['expires_at'] ?? null)])],
    'other_shop' => ['grey', '🏪', __('shop.v_other_shop')],
    'unknown' => ['grey', '❓', __('shop.v_unknown')],
];
[$tone, $icon, $text] = $verdicts[$r] ?? $verdicts['unknown'];
?>
<section class="card shop__verdict shop__verdict--<?= $tone ?>" role="status">
    <p class="shop__verdict-icon" aria-hidden="true"><?= $icon ?></p>
    <p class="shop__verdict-text"><?= e($text) ?></p>
    <?php if (!empty($check['title'])): ?>
        <p class="shop__verdict-title"><?= e((string) $check['title']) ?></p>
        <?php if (!empty($check['details'])): ?><p><?= e((string) $check['details']) ?></p><?php endif; ?>
    <?php endif; ?>
    <p class="shop__code"><?= e(substr((string) $check['code'], 0, 4) . ' ' . substr((string) $check['code'], 4)) ?></p>
    <?php if ($r === 'valid'): ?>
        <p class="small"><?= e(__('shop.valid_until', ['at' => $when($check['expires_at'] ?? null)])) ?></p>
        <form method="post" action="<?= e(url('/m/redeem')) ?>">
            <?= \Cityrova\Core\Csrf::field() ?>
            <input type="hidden" name="code" value="<?= e((string) $check['code']) ?>">
            <button class="btn shop__big shop__big--go" type="submit"><?= e(__('shop.redeem_now')) ?></button>
        </form>
        <p class="small muted"><?= e(__('shop.redeem_once')) ?></p>
    <?php endif; ?>
</section>
<p class="actions"><a class="btn btn--quiet shop__big" href="<?= e(url('/m')) ?>#scan"><?= e($r === 'valid' ? __('shop.cancel') : __('shop.scan_next')) ?></a></p>
