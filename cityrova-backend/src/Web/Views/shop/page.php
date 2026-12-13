<?php
/** @var array $shop */
/** @var list<array> $offers */
/** @var array $stats */
/** @var list<array> $history */
/** @var ?array $result */
/** @var array $errors */
/** @var array $old */
/** @var array<string,string> $achievements */
/** @var bool $live */
use Cityrova\Modules\Rewards\RewardService as RS;

$v = static fn (string $k, mixed $d = '') => $old[$k] ?? $d;
$err = static fn (string $k): string => isset($errors[$k]) ? '<span class="error">' . e($errors[$k]) . '</span>' : '';
$when = static fn (?string $t): string => $t ? date('d/m/Y H:i', strtotime($t)) : '';
$states = ['pending' => __('shop.st_pending'), 'active' => __('shop.st_active'), 'paused' => __('shop.st_paused'), 'ended' => __('shop.st_ended'), 'rejected' => __('shop.st_rejected')];
$per = ['week' => __('shop.per_week'), 'month' => __('shop.per_month'), 'offer' => __('shop.per_offer')];
$today = (new DateTimeImmutable('today', new DateTimeZone('Europe/Athens')))->format('Y-m-d');
$banners = [
    'ok' => ['ok', '✅', __('shop.r_ok')],
    'used' => ['bad', '⛔', __('shop.v_used', ['at' => $when($result['at'] ?? null)])],
    'expired' => ['warn', '⌛', __('shop.v_expired', ['at' => $when($result['expires_at'] ?? null)])],
    'other_shop' => ['grey', '🏪', __('shop.v_other_shop')],
    'unknown' => ['grey', '❓', __('shop.v_unknown')],
    'offer_sent' => ['ok', '📨', __('shop.r_offer_sent')],
    'password_set' => ['ok', '🔑', __('shop.r_password_set')],
    'password_error' => ['bad', '🔑', __((string) ($result['error'] ?? 'shop.pw_short'), ['min' => \Cityrova\Modules\Rewards\PartnerAccount::MIN_PASSWORD])],
];
$maxDay = max(1, ...array_column($stats['days'], 'redeemed'));
$rate = $stats['issued'] > 0 ? (int) round(100 * $stats['redeemed'] / $stats['issued']) : null;
$fmtDay = static fn (string $d): string => date('d/m', strtotime($d));
?>
<h1><?= e($shop['name']) ?></h1>
<?php if (!$live): ?><p class="alert"><?= e(__('shop.not_live')) ?></p><?php endif; ?>
<?php if ($shop['free_until'] !== null && $shop['free_until'] >= $today): ?><p class="muted"><?= e(__('shop.free_until', ['date' => date('d/m/Y', strtotime((string) $shop['free_until']))])) ?></p><?php endif; ?>

<?php if ($result && isset($banners[$result['result']])): [$tone, $icon, $text] = $banners[$result['result']]; ?>
    <section class="card shop__verdict shop__verdict--<?= $tone ?>" role="status">
        <p class="shop__verdict-icon" aria-hidden="true"><?= $icon ?></p>
        <p class="shop__verdict-text"><?= e($text) ?></p>
        <?php if (!empty($result['title'])): ?><p class="shop__verdict-title"><?= e((string) $result['title']) ?></p><?php endif; ?>
        <?php if (!empty($result['code'])): ?><p class="small"><?= e((string) $result['code']) ?></p><?php endif; ?>
    </section>
<?php endif; ?>

<section class="card shop__scan" id="scan">
    <h2><?= e(__('shop.scan_title')) ?></h2>
    <button class="btn shop__big" type="button" data-scan data-base="<?= e(url('/m/c/')) ?>" hidden>📷 <?= e(__('shop.scan_button')) ?></button>
    <div class="shop__scanner" data-scanner hidden>
        <video playsinline muted></video>
        <p class="small" data-scan-status><?= e(__('shop.scan_aim')) ?></p>
        <button class="btn btn--quiet" type="button" data-scan-stop><?= e(__('shop.scan_close')) ?></button>
    </div>
    <p class="small muted" data-scan-error hidden><?= e(__('shop.scan_no_camera')) ?></p>
    <p class="small muted"><?= e(__('shop.scan_hint')) ?></p>
    <form method="get" action="<?= e(url('/m/check')) ?>" class="shop__type">
        <label><?= e(__('shop.type_code')) ?> <input class="shop__input" type="text" name="code" maxlength="12" autocomplete="off" autocapitalize="characters" required placeholder="K7MP2XQA"></label>
        <button class="btn" type="submit"><?= e(__('shop.check')) ?></button>
    </form>
</section>

<section class="card" id="today">
    <h2><?= e(__('shop.today')) ?></h2>
    <ul class="shop__nums">
        <li><strong><?= (int) $stats['today']['redeemed'] ?></strong><span><?= e(__('shop.n_redeemed_today')) ?></span></li>
        <li><strong><?= (int) $stats['today']['issued'] ?></strong><span><?= e(__('shop.n_issued_today')) ?></span></li>
        <li><strong><?= (int) $stats['open'] ?></strong><span><?= e(__('shop.n_open')) ?></span></li>
    </ul>
</section>

<section class="card" id="stats">
    <h2><?= e(__('shop.stats')) ?></h2>
    <ul class="shop__nums">
        <li><strong><?= (int) $stats['issued'] ?></strong><span><?= e(__('shop.n_issued')) ?></span></li>
        <li><strong><?= (int) $stats['redeemed'] ?></strong><span><?= e(__('shop.n_redeemed')) ?></span></li>
        <li><strong><?= (int) $stats['customers'] ?></strong><span><?= e(__('shop.n_customers')) ?></span></li>
        <?php if ($rate !== null): ?><li><strong><?= $rate ?>%</strong><span><?= e(__('shop.n_rate')) ?></span></li><?php endif; ?>
    </ul>
    <h3 class="small"><?= e(__('shop.chart_title', ['n' => count($stats['days'])])) ?></h3>
    <div class="shop__chart" role="img" aria-label="<?= e(__('shop.chart_title', ['n' => count($stats['days'])])) ?>">
        <?php foreach ($stats['days'] as $d): $tip = $fmtDay($d['day']) . ': ' . __('shop.chart_tip', ['r' => $d['redeemed'], 'i' => $d['issued']]); ?>
            <span class="shop__bar" title="<?= e($tip) ?>" tabindex="0" aria-label="<?= e($tip) ?>"><i class="h<?= $d['redeemed'] ? max(5, 5 * (int) round(20 * $d['redeemed'] / $maxDay)) : 0 ?>"></i></span>
        <?php endforeach; ?>
    </div>
    <p class="shop__axis small muted"><span><?= e($fmtDay($stats['days'][0]['day'])) ?></span><span><?= e(__('shop.today')) ?></span></p>
    <details>
        <summary class="small"><?= e(__('shop.chart_table')) ?></summary>
        <table class="table small">
            <thead><tr><th><?= e(__('shop.day')) ?></th><th><?= e(__('shop.n_issued')) ?></th><th><?= e(__('shop.n_redeemed')) ?></th></tr></thead>
            <tbody><?php foreach (array_reverse($stats['days']) as $d): if (!$d['issued'] && !$d['redeemed']) { continue; } ?>
                <tr><td><?= e($fmtDay($d['day'])) ?></td><td><?= (int) $d['issued'] ?></td><td><?= (int) $d['redeemed'] ?></td></tr>
            <?php endforeach; ?></tbody>
        </table>
    </details>
    <p class="small muted"><?= e(__('shop.counts_only')) ?></p>
</section>

<section class="card" id="history">
    <h2><?= e(__('shop.history')) ?></h2>
    <?php if (!$history): ?><p class="muted"><?= e(__('shop.history_none')) ?></p><?php else: ?>
        <ul class="shop__history">
            <?php foreach ($history as $h): ?>
                <li><span>✅ <?= e($when($h['at'])) ?></span><strong><?= e($h['title']) ?></strong><code><?= e($h['code']) ?></code></li>
            <?php endforeach; ?>
        </ul>
        <p class="small muted"><?= e(__('shop.history_hint', ['n' => RS::HISTORY])) ?></p>
    <?php endif; ?>
</section>

<section class="card" id="offers">
    <h2><?= e(__('shop.offers')) ?></h2>
    <?php if (!$offers): ?><p class="muted"><?= e(__('shop.offers_none')) ?></p><?php endif; ?>
    <?php foreach ($offers as $o): ?>
        <div class="shop__offer">
            <p><strong><?= e($o['title_el']) ?></strong> <span class="badge"><?= e($states[$o['status']] ?? $o['status']) ?></span></p>
            <p class="small muted"><?= e(date('d/m/Y', strtotime((string) $o['starts_on']))) ?> – <?= e(date('d/m/Y', strtotime((string) $o['ends_on']))) ?><?= $o['in_chests'] ? ' · 🎁 ' . e(__('shop.in_chests')) : '' ?><?= $o['achievement_code'] ? ' · 🏅 ' . e($achievements[$o['achievement_code']] ?? $o['achievement_code']) : '' ?> · 👤 <?= e(__('shop.per_customer', ['n' => (int) $o['per_user'], 'period' => $per[$o['per_period']] ?? ''])) ?></p>
            <ul class="shop__nums">
                <li><strong><?= (int) $o['issued'] ?> / <?= (int) $o['stock'] ?></strong><span><?= e(__('shop.n_issued')) ?></span></li>
                <li><strong><?= (int) $o['redeemed'] ?></strong><span><?= e(__('shop.n_redeemed')) ?></span></li>
                <li><strong><?= (int) $o['issued_month'] ?> · <?= (int) $o['redeemed_month'] ?></strong><span><?= e(__('shop.this_month')) ?></span></li>
            </ul>
            <?php foreach (['active' => ['paused' => __('shop.do_pause'), 'ended' => __('shop.do_end')], 'paused' => ['active' => __('shop.do_resume'), 'ended' => __('shop.do_end')], 'pending' => ['ended' => __('shop.do_cancel')]][$o['status']] ?? [] as $to => $label): ?>
                <form class="inline" method="post" action="<?= e(url('/m/offers/' . (int) $o['id'] . '/status')) ?>"><?= \Cityrova\Core\Csrf::field() ?><input type="hidden" name="status" value="<?= $to ?>"><button class="btn btn--small btn--quiet" type="submit"><?= e($label) ?></button></form>
            <?php endforeach; ?>
        </div>
    <?php endforeach; ?>
</section>

<?php if ($shop['status'] === 'active'): ?>
<section class="card" id="new-offer">
    <details<?= $errors || !$offers ? ' open' : '' ?>>
    <summary><h2 class="inline"><?= e(__('shop.new_offer')) ?></h2></summary>
    <form method="post" action="<?= e(url('/m/offers')) ?>" class="stack">
        <?= \Cityrova\Core\Csrf::field() ?>
        <label><?= e(__('shop.f_title')) ?> <span class="muted"><?= e(__('shop.f_title_hint')) ?></span>
            <input type="text" name="title_el" value="<?= e((string) $v('title_el')) ?>" maxlength="120" required><?= $err('title_el') ?></label>
        <label><?= e(__('shop.f_details')) ?> <span class="muted"><?= e(__('shop.f_details_hint')) ?></span>
            <textarea name="details_el" rows="3" maxlength="500"><?= e((string) $v('details_el')) ?></textarea><?= $err('details_el') ?></label>
        <details>
            <summary><?= e(__('shop.f_english')) ?></summary>
            <label><?= e(__('shop.f_title_en')) ?> <input type="text" name="title_en" value="<?= e((string) $v('title_en')) ?>" maxlength="120"></label>
            <label><?= e(__('shop.f_details_en')) ?> <textarea name="details_en" rows="2" maxlength="500"><?= e((string) $v('details_en')) ?></textarea></label>
        </details>
        <label><?= e(__('shop.f_stock')) ?> <span class="muted">1–<?= RS::MAX_STOCK ?></span>
            <input type="number" name="stock" min="1" max="<?= RS::MAX_STOCK ?>" value="<?= e((string) $v('stock', '50')) ?>" required><?= $err('stock') ?></label>
        <fieldset>
            <legend><?= e(__('shop.f_per_user')) ?> <span class="muted"><?= e(__('shop.f_per_user_hint')) ?></span></legend>
            <div class="row">
                <label><?= e(__('shop.f_up_to')) ?> <input type="number" name="per_user" min="1" max="<?= RS::MAX_PER_USER ?>" value="<?= e((string) $v('per_user', '1')) ?>" required></label>
                <label><?= e(__('shop.f_coupons')) ?>
                    <select name="per_period">
                        <?php foreach ($per as $k => $label): ?><option value="<?= e($k) ?>"<?= $v('per_period', 'month') === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
                    </select></label>
            </div><?= $err('per_user') ?>
            <p class="small muted"><?= e(__('shop.f_per_user_example')) ?></p>
        </fieldset>
        <label><?= e(__('shop.f_from')) ?> <input type="date" name="starts_on" value="<?= e((string) $v('starts_on', $today)) ?>" required><?= $err('starts_on') ?></label>
        <label><?= e(__('shop.f_to')) ?> <span class="muted"><?= e(__('shop.f_to_hint')) ?></span> <input type="date" name="ends_on" value="<?= e((string) $v('ends_on', (new DateTimeImmutable($today))->modify('+1 month')->format('Y-m-d'))) ?>" required><?= $err('ends_on') ?></label>
        <label><?= e(__('shop.f_valid')) ?> <span class="muted"><?= e(__('shop.f_valid_hint')) ?></span>
            <input type="number" name="valid_days" min="1" max="<?= RS::MAX_VALID_DAYS ?>" value="<?= e((string) $v('valid_days', '7')) ?>" required><?= $err('valid_days') ?></label>
        <fieldset>
            <legend><?= e(__('shop.f_where')) ?></legend>
            <label class="check"><input type="checkbox" name="in_chests" value="1"<?= $old === [] || !empty($old['in_chests']) ? ' checked' : '' ?>> 🎁 <?= e(__('shop.f_in_chests')) ?> <span class="muted"><?= e(__('shop.f_in_chests_hint', ['m' => RS::PASS_M])) ?></span></label><?= $err('in_chests') ?>
            <label>🏅 <?= e(__('shop.f_achievement')) ?> <span class="muted"><?= e(__('shop.f_achievement_hint')) ?></span>
                <select name="achievement_code">
                    <option value=""><?= e(__('shop.f_none')) ?></option>
                    <?php foreach ($achievements as $c => $label): ?><option value="<?= e($c) ?>"<?= $v('achievement_code') === $c ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
                </select><?= $err('achievement_code') ?></label>
        </fieldset>
        <p class="small muted"><?= e(__('shop.f_terms')) ?> <a href="<?= e(url('/partners')) ?>#terms"><?= e(__('shop.terms')) ?></a></p>
        <div class="actions"><button class="btn" type="submit"><?= e(__('shop.f_send')) ?></button></div>
    </form>
    </details>
</section>
<?php endif; ?>

<section class="card" id="account">
    <h2><?= e(__('shop.account')) ?></h2>
    <?php if (filter_var((string) $shop['contact_email'], FILTER_VALIDATE_EMAIL)): ?>
        <p><?= e(__('shop.account_email')) ?> <strong><?= e((string) $shop['contact_email']) ?></strong></p>
        <p class="small muted"><?= e($shop['password_hash'] ? __('shop.pw_is_set', ['date' => date('d/m/Y', strtotime((string) $shop['password_set_at'] . ' UTC')), 'url' => preg_replace('#^https?://#', '', absolute_url('/m'))]) : __('shop.pw_not_set')) ?></p>
        <details<?= $shop['password_hash'] ? '' : ' open' ?>>
            <summary><?= e($shop['password_hash'] ? __('shop.pw_change') : __('shop.pw_set')) ?></summary>
            <form method="post" action="<?= e(url('/m/password')) ?>" class="stack">
                <?= \Cityrova\Core\Csrf::field() ?>
                <input type="email" name="username" value="<?= e((string) $shop['contact_email']) ?>" autocomplete="username" hidden>
                <label><?= e(__('shop.pw_new', ['min' => \Cityrova\Modules\Rewards\PartnerAccount::MIN_PASSWORD])) ?> <input type="password" name="password" minlength="<?= \Cityrova\Modules\Rewards\PartnerAccount::MIN_PASSWORD ?>" autocomplete="new-password" required></label>
                <label><?= e(__('shop.pw_repeat_label')) ?> <input type="password" name="password_repeat" autocomplete="new-password" required></label>
                <div class="actions"><button class="btn" type="submit"><?= e(__('shop.pw_save')) ?></button></div>
            </form>
        </details>
    <?php else: ?>
        <p class="muted"><?= e(__('shop.pw_no_email')) ?></p>
    <?php endif; ?>
    <form method="post" action="<?= e(url('/m/logout')) ?>" class="actions"><?= \Cityrova\Core\Csrf::field() ?><button class="btn btn--quiet btn--small" type="submit"><?= e(__('shop.logout')) ?></button></form>
</section>
