<?php
/** @var array $m */
/** @var list<array> $offers */
/** @var list<array> $pending */
/** @var list<array> $recentCoupons */
/** @var list<array> $cities */
/** @var array<string,string> $achievements */
/** @var string $link */
/** @var array $errors */
/** @var array $old */
/** @var ?string $flash */
$states = ['lead' => 'Ενδιαφέρον', 'active' => 'Συνεργάτης', 'paused' => 'Σε παύση', 'ended' => 'Έληξε'];
$offerStates = ['pending' => 'Περιμένει έγκριση', 'active' => 'Ενεργή', 'paused' => 'Σε παύση', 'ended' => 'Έληξε', 'rejected' => 'Απορρίφθηκε'];
$categories = ['cafe' => 'Καφέ', 'food' => 'Φαγητό', 'bakery' => 'Φούρνος', 'sweets' => 'Γλυκά', 'bar' => 'Μπαρ', 'shop' => 'Κατάστημα', 'sport' => 'Άθληση', 'beauty' => 'Ομορφιά', 'culture' => 'Πολιτισμός', 'other' => 'Άλλο'];
$v = static fn (string $k, mixed $d = '') => $old[$k] ?? $d;
$err = static fn (string $k): string => isset($errors[$k]) ? '<span class="error">' . e($errors[$k]) . '</span>' : '';
$today = (new DateTimeImmutable('today', new DateTimeZone('Europe/Athens')))->format('Y-m-d');
$coords = $m['lat'] !== null ? rtrim(rtrim((string) $m['lat'], '0'), '.') . ', ' . rtrim(rtrim((string) $m['lng'], '0'), '.') : '';
$base = url('/admin/merchants/' . (int) $m['id']);
?>
<header class="page-head">
    <div>
        <p class="crumbs"><a href="<?= e(url('/admin/merchants')) ?>">← <?= e(__('admin.merchants')) ?></a></p>
        <h1><?= e($m['name']) ?> <span class="badge badge--<?= e($m['status']) ?>"><?= e($states[$m['status']] ?? $m['status']) ?></span></h1>
    </div>
</header>
<?php if ($flash): ?><p class="alert" role="status"><?= e($flash) ?></p><?php endif; ?>

<?php if ($m['message']): ?>
<section class="card">
    <h2>Το μήνυμά τους από τη φόρμα</h2>
    <p><?= nl2br(e((string) $m['message'])) ?></p>
    <p class="muted small">Πόλη που έγραψαν: <?= e((string) $m['city_text']) ?> · <?= e(date('d/m/Y H:i', strtotime($m['created_at'] . ' UTC'))) ?></p>
</section>
<?php endif; ?>

<?php if ($pending): ?>
<section class="card">
    <div class="page-head">
        <h2>Προσφορές που περιμένουν έγκριση (<?= count($pending) ?>)</h2>
        <?php if (count($pending) > 1): ?>
            <form method="post" action="<?= e($base . '/offers/approve-all') ?>" data-confirm="Έγκριση όλων των εκκρεμών προσφορών;">
                <?= \Cityrova\Core\Csrf::field() ?>
                <button class="btn btn--ok btn--small" type="submit">Έγκριση όλων</button>
            </form>
        <?php endif; ?>
    </div>
    <?php foreach ($pending as $o): ?>
        <div class="stack">
            <p><strong><?= e($o['title_el']) ?></strong><?= $o['title_en'] ? ' <span class="muted">· ' . e($o['title_en']) . '</span>' : '' ?></p>
            <?php if ($o['details_el']): ?><p><?= nl2br(e($o['details_el'])) ?></p><?php endif; ?>
            <p class="small muted"><?= (int) $o['stock'] ?> κουπόνια · <?= e(date('d/m/Y', strtotime($o['starts_on']))) ?> – <?= e(date('d/m/Y', strtotime($o['ends_on']))) ?> · ισχύς <?= (int) $o['valid_days'] ?> ημ. · έως <?= (int) $o['per_user'] ?>/πελάτη <?= e(['week' => 'την εβδομάδα', 'month' => 'τον μήνα', 'offer' => 'σε όλη την προσφορά'][$o['per_period']] ?? '') ?> · <?= $o['in_chests'] ? '🎁 σεντούκια' : '' ?> <?= $o['achievement_code'] ? '🏅 ' . e($achievements[$o['achievement_code']] ?? $o['achievement_code']) : '' ?></p>
            <div>
                <form class="inline" method="post" action="<?= e($base . '/offers/' . (int) $o['id'] . '/status') ?>"><?= \Cityrova\Core\Csrf::field() ?><input type="hidden" name="status" value="active"><button class="btn btn--small btn--ok" type="submit">Έγκριση</button></form>
                <form class="inline" method="post" action="<?= e($base . '/offers/' . (int) $o['id'] . '/status') ?>"><?= \Cityrova\Core\Csrf::field() ?><input type="hidden" name="status" value="rejected"><button class="btn btn--small btn--danger" type="submit">Απόρριψη</button></form>
            </div>
        </div>
    <?php endforeach; ?>
</section>
<?php endif; ?>

<section class="card">
    <h2>Η σελίδα του καταστήματος</h2>
    <p>Ο σύνδεσμος λειτουργεί σαν κωδικός: από εκεί το κατάστημα φτιάχνει προσφορές και εξαργυρώνει κουπόνια.</p>
    <p><input type="text" class="w-full" readonly value="<?= e($link) ?>" data-select-all aria-label="Σύνδεσμος καταστήματος"></p>
    <p class="small muted">
        <?= $m['link_sent_at'] ? 'Στάλθηκε με email στις ' . e(date('d/m/Y H:i', strtotime($m['link_sent_at'] . ' UTC'))) . '.' : 'Δεν έχει σταλεί ακόμα.' ?>
        · Κωδικός πρόσβασης: <?= !empty($m['password_set_at']) ? 'ορίστηκε (' . e(substr((string) $m['password_set_at'], 0, 10)) . ')' : 'όχι ακόμα' ?>
        <?= !empty($m['last_login_at']) ? ' · Τελευταία είσοδος: ' . e(substr((string) $m['last_login_at'], 0, 16)) . ' UTC' : '' ?>
    </p>
    <div class="actions">
        <button class="btn btn--small btn--quiet" type="button" data-copy="<?= e($link) ?>">Αντιγραφή συνδέσμου</button>
        <form class="inline" method="post" action="<?= e($base . '/link') ?>"><?= \Cityrova\Core\Csrf::field() ?><button class="btn btn--small" type="submit">Στείλε τον σύνδεσμο στο <?= e((string) ($m['contact_email'] ?: '…')) ?></button></form>
        <form class="inline" method="post" action="<?= e($base . '/token') ?>" data-confirm="Ο παλιός σύνδεσμος θα σταματήσει να λειτουργεί. Συνέχεια;"><?= \Cityrova\Core\Csrf::field() ?><button class="btn btn--small btn--quiet" type="submit">Νέος σύνδεσμος</button></form>
    </div>
</section>

<?php if ($m['free_until'] && !(int) $m['free_extended']): ?>
<section class="card">
    <h2>Παράταση δωρεάν περιόδου</h2>
    <p>Μία φορά: <?= \Cityrova\Web\Controllers\Admin\MerchantAdminController::FREE_MONTHS ?> μήνες ακόμα, από τις <?= e(date('d/m/Y', strtotime(max((string) $m['free_until'], $today)))) ?>.</p>
    <form class="inline" method="post" action="<?= e($base . '/extend') ?>"><?= \Cityrova\Core\Csrf::field() ?><button class="btn btn--small" type="submit">+<?= \Cityrova\Web\Controllers\Admin\MerchantAdminController::FREE_MONTHS ?> μήνες δωρεάν</button></form>
</section>
<?php endif; ?>

<section class="card">
    <h2>Στοιχεία και συνεργασία</h2>
    <form method="post" action="<?= e($base) ?>" class="stack">
        <?= \Cityrova\Core\Csrf::field() ?>
        <div class="form-grid form-grid--2">
            <label>Κατάσταση
                <select name="status"><?php foreach ($states as $k => $label): ?><option value="<?= $k ?>"<?= $m['status'] === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></label>
            <label>Πληρωμένο έως <span class="muted">μετά την πληρωμή (εκτός εφαρμογής)</span> <input type="date" name="paid_until" value="<?= e((string) $m['paid_until']) ?>"></label>
            <label>Όνομα <input type="text" name="name" value="<?= e($m['name']) ?>" maxlength="120" required></label>
            <label>Είδος <select name="category"><?php foreach ($categories as $k => $label): ?><option value="<?= $k ?>"<?= $m['category'] === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></label>
            <label>Πόλη
                <select name="city_id"><option value="">—</option><?= \Cityrova\Core\View::render('admin/_city-options', ['cities' => $cities, 'selected' => (string) $m['city_id']], null) ?></select></label>
            <label>Διεύθυνση <input type="text" name="address" value="<?= e((string) $m['address']) ?>" maxlength="200"></label>
            <label>Συντεταγμένες <span class="muted">π.χ. 35.3387, 25.1442 · για σεντούκι</span> <input type="text" name="coords" value="<?= e($coords) ?>"></label>
            <label>Υπεύθυνος <input type="text" name="contact_name" value="<?= e((string) $m['contact_name']) ?>" maxlength="120"></label>
            <label>Email <input type="email" name="contact_email" value="<?= e((string) $m['contact_email']) ?>" maxlength="190"></label>
            <label>Τηλέφωνο <input type="text" name="contact_phone" value="<?= e((string) $m['contact_phone']) ?>" maxlength="40"></label>
        </div>
        <p class="small">Δωρεάν περίοδος: <?php if ($m['free_until']): ?><strong>έως <?= e(date('d/m/Y', strtotime($m['free_until']))) ?></strong><?= (int) $m['free_extended'] ? ' <span class="muted">(με την παράταση)</span>' : '' ?>
            <?php elseif ($m['status'] === 'active'): ?>καμία<?php else: ?><span class="muted">ξεκινά αυτόματα (<?= \Cityrova\Web\Controllers\Admin\MerchantAdminController::FREE_MONTHS ?> μήνες) όταν γίνει «Συνεργάτης»</span><?php endif; ?></p>
        <?php if ($m['free_until']): ?><label class="check"><input type="checkbox" name="free_stop" value="1"> Σταμάτα τη δωρεάν περίοδο</label><?php endif; ?>
        <label>Σημειώσεις (μόνο για την ομάδα) <textarea name="notes" rows="3"><?= e((string) $m['notes']) ?></textarea></label>
        <div class="actions"><button class="btn" type="submit">Αποθήκευση</button></div>
    </form>
</section>

<div class="columns">
<section class="card">
    <h2>Προσφορές</h2>
    <table class="table table--rows">
        <thead><tr><th>Προσφορά</th><th>Κατάσταση</th><th>Διάρκεια</th><th class="num">Δόθηκαν</th><th class="num">Εξαργ.</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($offers as $o): ?>
            <tr>
                <td><?= e($o['title_el']) ?><span class="muted small"> <?= $o['in_chests'] ? '🎁' : '' ?><?= $o['achievement_code'] ? ' 🏅 ' . e($achievements[$o['achievement_code']] ?? $o['achievement_code']) : '' ?></span></td>
                <td><?= e($offerStates[$o['status']] ?? $o['status']) ?></td>
                <td class="small"><?= e(date('d/m/y', strtotime($o['starts_on']))) ?> – <?= e(date('d/m/y', strtotime($o['ends_on']))) ?></td>
                <td class="num"><?= (int) $o['issued'] ?> / <?= (int) $o['stock'] ?></td>
                <td class="num"><?= (int) $o['redeemed'] ?></td>
                <td>
                    <?php foreach (['active' => ['paused' => 'Παύση', 'ended' => 'Τέλος'], 'paused' => ['active' => 'Συνέχεια', 'ended' => 'Τέλος'], 'rejected' => ['active' => 'Έγκριση'], 'ended' => ['active' => 'Επαναφορά']][$o['status']] ?? [] as $to => $label): ?>
                        <form class="inline" method="post" action="<?= e($base . '/offers/' . (int) $o['id'] . '/status') ?>"><?= \Cityrova\Core\Csrf::field() ?><input type="hidden" name="status" value="<?= $to ?>"><button class="btn btn--small btn--quiet" type="submit"><?= e($label) ?></button></form>
                    <?php endforeach; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$offers): ?><tr><td colspan="6" class="muted">Καμία προσφορά ακόμα.</td></tr><?php endif; ?>
        </tbody>
    </table>
</section>

<section class="card">
    <h2>Πρόσφατα κουπόνια (<?= count($recentCoupons) ?>)</h2>
    <?php if (!$recentCoupons): ?><p class="muted">Κανένα κουπόνι ακόμα.</p><?php else: ?>
    <table class="table">
        <thead><tr><th>Κωδικός</th><th>Χρήστης</th><th>Προσφορά</th><th>Κατάσταση</th></tr></thead>
        <tbody>
        <?php foreach ($recentCoupons as $uc): ?>
            <tr>
                <td><code><?= e($uc['code']) ?></code></td>
                <td><?= $uc['username'] ? '@' . e($uc['username']) : '—' ?></td>
                <td class="small"><?= e($uc['offer_title']) ?></td>
                <td class="small">
                    <?php if ($uc['redeemed_at']): ?>
                        <span class="badge badge--active">Εξαργυρώθηκε <?= e(substr((string) $uc['redeemed_at'], 0, 10)) ?></span>
                    <?php elseif ($uc['expires_at'] < gmdate('Y-m-d H:i:s')): ?>
                        <span class="badge badge--warn">Έληξε</span>
                    <?php else: ?>
                        <span class="badge">Ενεργό</span>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
</section>
</div>

<section class="card" id="new-offer">
    <h2>Νέα προσφορά από την ομάδα <span class="muted small">(ενεργή αμέσως)</span></h2>
    <form method="post" action="<?= e($base . '/offers') ?>" class="stack">
        <?= \Cityrova\Core\Csrf::field() ?>
        <div class="form-grid form-grid--2">
            <label>Τίτλος <input type="text" name="title_el" value="<?= e((string) $v('title_el')) ?>" maxlength="120" required><?= $err('title_el') ?></label>
            <label>Τίτλος (αγγλικά) <input type="text" name="title_en" value="<?= e((string) $v('title_en')) ?>" maxlength="120"></label>
            <label>Όροι / προϊόν <textarea name="details_el" rows="2" maxlength="500"><?= e((string) $v('details_el')) ?></textarea><?= $err('details_el') ?></label>
            <label>Όροι (αγγλικά) <textarea name="details_en" rows="2" maxlength="500"><?= e((string) $v('details_en')) ?></textarea></label>
            <label>Κουπόνια <input type="number" name="stock" min="1" max="<?= \Cityrova\Modules\Rewards\RewardService::MAX_STOCK ?>" value="<?= e((string) $v('stock', '50')) ?>" required><?= $err('stock') ?></label>
            <label>Ισχύς κουπονιού (ημέρες) <input type="number" name="valid_days" min="1" max="<?= \Cityrova\Modules\Rewards\RewardService::MAX_VALID_DAYS ?>" value="<?= e((string) $v('valid_days', '7')) ?>" required><?= $err('valid_days') ?></label>
            <label>Από <input type="date" name="starts_on" value="<?= e((string) $v('starts_on', $today)) ?>" required><?= $err('starts_on') ?></label>
            <label>Έως <input type="date" name="ends_on" value="<?= e((string) $v('ends_on', (new DateTimeImmutable($today))->modify('+1 month')->format('Y-m-d'))) ?>" required><?= $err('ends_on') ?></label>
        </div>
        <label>Ανά πελάτη <input type="number" name="per_user" min="1" max="<?= \Cityrova\Modules\Rewards\RewardService::MAX_PER_USER ?>" value="<?= e((string) $v('per_user', '1')) ?>" required>
            <select name="per_period"><?php foreach (['week' => 'την εβδομάδα', 'month' => 'τον μήνα', 'offer' => 'σε όλη την προσφορά'] as $k => $label): ?><option value="<?= e($k) ?>"<?= $v('per_period', 'month') === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select><?= $err('per_user') ?></label>
        <label class="check"><input type="checkbox" name="in_chests" value="1"<?= $old === [] || !empty($old['in_chests']) ? ' checked' : '' ?>> Σε σεντούκια</label><?= $err('in_chests') ?>
        <label>Δώρο για επίτευγμα
            <select name="achievement_code"><option value="">Κανένα</option><?php foreach ($achievements as $c => $label): ?><option value="<?= e($c) ?>"<?= $v('achievement_code') === $c ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select><?= $err('achievement_code') ?></label>
        <div class="actions"><button class="btn" type="submit">Δημιουργία</button></div>
    </form>
</section>
