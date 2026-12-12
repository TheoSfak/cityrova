<?php
/** @var array $shop */
/** @var list<array> $offers */
/** @var ?array $result */
/** @var array $errors */
/** @var array $old */
/** @var ?string $code */
/** @var array<string,string> $achievements */
/** @var bool $live */
$token = (string) $shop['redeem_token'];
$v = static fn (string $k, mixed $d = '') => $old[$k] ?? $d;
$err = static fn (string $k): string => isset($errors[$k]) ? '<span class="error">' . e($errors[$k]) . '</span>' : '';
$states = ['pending' => 'Περιμένει έγκριση', 'active' => 'Ενεργή', 'paused' => 'Σε παύση', 'ended' => 'Έληξε', 'rejected' => 'Δεν εγκρίθηκε'];
$messages = [
    'ok' => ['ok', '✅ Το κουπόνι εξαργυρώθηκε. Δώσε την προσφορά στον πελάτη.'],
    'used' => ['bad', '⛔ Αυτό το κουπόνι έχει ήδη χρησιμοποιηθεί.'],
    'expired' => ['bad', '⌛ Αυτό το κουπόνι έχει λήξει.'],
    'unknown' => ['bad', '❓ Δεν βρέθηκε κουπόνι του καταστήματός σου με αυτόν τον κωδικό.'],
    'offer_sent' => ['ok', '📨 Η προσφορά στάλθηκε. Θα εμφανιστεί στην εφαρμογή μόλις την εγκρίνουμε (συνήθως μέσα σε μία εργάσιμη ημέρα).'],
];
$today = (new DateTimeImmutable('today', new DateTimeZone('Europe/Athens')))->format('Y-m-d');
?>
<h1><?= e($shop['name']) ?></h1>
<?php if (!$live): ?><p class="alert">Η συνεργασία σου δεν είναι ενεργή αυτή τη στιγμή, οπότε οι προσφορές σου δεν εμφανίζονται στην εφαρμογή. Τα κουπόνια που έχουν ήδη δοθεί εξαργυρώνονται κανονικά.</p><?php endif; ?>
<?php if ($shop['free_until'] !== null && $shop['free_until'] >= $today): ?><p class="muted">🎉 Δωρεάν συμμετοχή έως <?= e(date('d/m/Y', strtotime((string) $shop['free_until']))) ?>.</p><?php endif; ?>

<?php if ($result && isset($messages[$result['result']])): [$tone, $text] = $messages[$result['result']]; ?>
    <p class="shop__result shop__result--<?= $tone ?>" role="status"><?= e($text) ?><?php if (!empty($result['title'])): ?><br><strong><?= e($result['title']) ?></strong> · <?= e($result['code']) ?><?php endif; ?></p>
<?php endif; ?>

<section class="card" id="redeem">
    <h2>Εξαργύρωση κουπονιού</h2>
    <p class="muted">Ο πελάτης σού δείχνει το κουπόνι στην εφαρμογή. Σάρωσε το QR με την κάμερα του κινητού σου ή γράψε τον κωδικό των 8 χαρακτήρων.</p>
    <form method="post" action="<?= e(url('/m/' . $token . '/redeem')) ?>" class="stack">
        <?= \Cityrova\Core\Csrf::field() ?>
        <label>Κωδικός <input class="shop__input" type="text" name="code" value="<?= e((string) $code) ?>" maxlength="12" autocomplete="off" autocapitalize="characters" required placeholder="π.χ. K7MP2XQA"></label>
        <div class="actions"><button class="btn" type="submit">Εξαργύρωση</button></div>
    </form>
</section>

<?php $per = ['week' => 'την εβδομάδα', 'month' => 'τον μήνα', 'offer' => 'σε όλη την προσφορά']; ?>
<section class="card" id="offers">
    <h2>Οι προσφορές σου</h2>
    <?php if (!$offers): ?><p class="muted">Δεν έχεις φτιάξει ακόμα προσφορά. Φτιάξε την πρώτη σου παρακάτω.</p><?php endif; ?>
    <?php foreach ($offers as $o): ?>
        <div class="shop__offer">
            <p><strong><?= e($o['title_el']) ?></strong> <span class="badge"><?= e($states[$o['status']] ?? $o['status']) ?></span></p>
            <p class="small muted"><?= e(date('d/m/Y', strtotime((string) $o['starts_on']))) ?> – <?= e(date('d/m/Y', strtotime((string) $o['ends_on']))) ?> · <?= $o['in_chests'] ? '🎁 σε σεντούκια' : '' ?><?= $o['in_chests'] && $o['achievement_code'] ? ' · ' : '' ?><?= $o['achievement_code'] ? '🏅 ' . e($achievements[$o['achievement_code']] ?? $o['achievement_code']) : '' ?> · 👤 έως <?= (int) $o['per_user'] ?> ανά πελάτη <?= e($per[$o['per_period']] ?? '') ?></p>
            <ul class="shop__nums">
                <li><strong><?= (int) $o['issued'] ?> / <?= (int) $o['stock'] ?></strong><span>κουπόνια δόθηκαν</span></li>
                <li><strong><?= (int) $o['redeemed'] ?></strong><span>εξαργυρώθηκαν</span></li>
                <li><strong><?= (int) $o['issued_month'] ?> · <?= (int) $o['redeemed_month'] ?></strong><span>αυτόν τον μήνα</span></li>
            </ul>
            <?php foreach (['active' => ['paused' => 'Παύση', 'ended' => 'Τέλος'], 'paused' => ['active' => 'Συνέχεια', 'ended' => 'Τέλος'], 'pending' => ['ended' => 'Ακύρωση']][$o['status']] ?? [] as $to => $label): ?>
                <form class="inline" method="post" action="<?= e(url('/m/' . $token . '/offers/' . (int) $o['id'] . '/status')) ?>"><?= \Cityrova\Core\Csrf::field() ?><input type="hidden" name="status" value="<?= $to ?>"><button class="btn btn--small btn--quiet" type="submit"><?= e($label) ?></button></form>
            <?php endforeach; ?>
        </div>
    <?php endforeach; ?>
    <p class="small muted">Βλέπεις μόνο αριθμούς. Το CITYROVA δεν σου δείχνει ποιοι πήραν ή χρησιμοποίησαν κουπόνι.</p>
</section>

<?php if ($shop['status'] === 'active'): ?>
<section class="card" id="new-offer">
    <h2>Νέα προσφορά</h2>
    <form method="post" action="<?= e(url('/m/' . $token . '/offers')) ?>" class="stack">
        <?= \Cityrova\Core\Csrf::field() ?>
        <label>Τι κερδίζει ο πελάτης <span class="muted">π.χ. «-20% σε όλους τους καφέδες» ή «Δωρεάν κουλούρι με κάθε καφέ»</span>
            <input type="text" name="title_el" value="<?= e((string) $v('title_el')) ?>" maxlength="120" required><?= $err('title_el') ?></label>
        <label>Σε ποιο προϊόν και με ποιους όρους <span class="muted">προαιρετικά: π.χ. «Ισχύει για ένα ρόφημα, όχι μαζί με άλλη προσφορά»</span>
            <textarea name="details_el" rows="3" maxlength="500"><?= e((string) $v('details_el')) ?></textarea><?= $err('details_el') ?></label>
        <details>
            <summary>Στα αγγλικά (προαιρετικά, για ξένους επισκέπτες)</summary>
            <label>Τίτλος <input type="text" name="title_en" value="<?= e((string) $v('title_en')) ?>" maxlength="120"></label>
            <label>Όροι <textarea name="details_en" rows="2" maxlength="500"><?= e((string) $v('details_en')) ?></textarea></label>
        </details>
        <label>Πόσα κουπόνια συνολικά <span class="muted">1–<?= \Cityrova\Modules\Rewards\RewardService::MAX_STOCK ?></span>
            <input type="number" name="stock" min="1" max="<?= \Cityrova\Modules\Rewards\RewardService::MAX_STOCK ?>" value="<?= e((string) $v('stock', '50')) ?>" required><?= $err('stock') ?></label>
        <fieldset>
            <legend>Πόσα κουπόνια μπορεί να πάρει ο ίδιος πελάτης <span class="muted">(κάθε κουπόνι χρησιμοποιείται μία φορά)</span></legend>
            <div class="row">
                <label>Έως <input type="number" name="per_user" min="1" max="<?= \Cityrova\Modules\Rewards\RewardService::MAX_PER_USER ?>" value="<?= e((string) $v('per_user', '1')) ?>" required></label>
                <label>κουπόνια
                    <select name="per_period">
                        <?php foreach ($per as $k => $label): ?><option value="<?= e($k) ?>"<?= $v('per_period', 'month') === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
                    </select></label>
            </div><?= $err('per_user') ?>
            <p class="small muted">Παράδειγμα: «1 σε όλη την προσφορά» σημαίνει ότι ο πελάτης το παίρνει μία φορά, μέχρι να βγάλεις νέα προσφορά.</p>
        </fieldset>
        <label>Από <input type="date" name="starts_on" value="<?= e((string) $v('starts_on', $today)) ?>" required><?= $err('starts_on') ?></label>
        <label>Έως <span class="muted">έως 6 μήνες</span> <input type="date" name="ends_on" value="<?= e((string) $v('ends_on', (new DateTimeImmutable($today))->modify('+1 month')->format('Y-m-d'))) ?>" required><?= $err('ends_on') ?></label>
        <label>Κάθε κουπόνι ισχύει για <span class="muted">ημέρες από τη στιγμή που το κερδίζει κάποιος</span>
            <input type="number" name="valid_days" min="1" max="<?= \Cityrova\Modules\Rewards\RewardService::MAX_VALID_DAYS ?>" value="<?= e((string) $v('valid_days', '7')) ?>" required><?= $err('valid_days') ?></label>
        <fieldset>
            <legend>Πού το βρίσκουν</legend>
            <label class="check"><input type="checkbox" name="in_chests" value="1"<?= $old === [] || !empty($old['in_chests']) ? ' checked' : '' ?>> 🎁 Σε σεντούκι θησαυρού στο κατάστημά σου <span class="muted">(το βλέπουν όσοι περπατούν έως 2 χλμ. μακριά)</span></label><?= $err('in_chests') ?>
            <label>🏅 Και ως δώρο για ένα επίτευγμα <span class="muted">(προαιρετικά: το παίρνει όποιος το κερδίσει, στην πόλη σου)</span>
                <select name="achievement_code">
                    <option value="">Κανένα</option>
                    <?php foreach ($achievements as $c => $label): ?><option value="<?= e($c) ?>"<?= $v('achievement_code') === $c ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
                </select><?= $err('achievement_code') ?></label>
        </fieldset>
        <p class="small muted">Η προσφορά εμφανίζεται μόλις την εγκρίνουμε. Με την αποστολή αποδέχεσαι τους <a href="<?= e(url('/partners')) ?>#terms">όρους συνεργασίας</a> και δεσμεύεσαι να τιμάς τα κουπόνια που δίνονται.</p>
        <div class="actions"><button class="btn" type="submit">Αποστολή για έγκριση</button></div>
    </form>
</section>
<?php endif; ?>
