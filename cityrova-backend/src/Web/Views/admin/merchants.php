<?php
/** @var list<array> $merchants */
/** @var ?string $flash */
$states = ['lead' => 'Ενδιαφέρον', 'active' => 'Συνεργάτης', 'paused' => 'Σε παύση', 'ended' => 'Έληξε'];
$today = (new DateTimeImmutable('today', new DateTimeZone('Europe/Athens')))->format('Y-m-d');
?>
<header class="page-head">
    <div>
        <h1><?= e(__('admin.merchants')) ?></h1>
        <p class="muted">Καταστήματα που δίνουν κουπόνια στα σεντούκια θησαυρού και στα επιτεύγματα. Οι φόρμες ενδιαφέροντος από τη σελίδα «Συνεργασίες» μπαίνουν εδώ ως «Ενδιαφέρον». Κάνε ένα κατάστημα συνεργάτη με δωρεάν αρχή ή πληρωμένη περίοδο, βάλε πόλη και συντεταγμένες, και στείλε του τον σύνδεσμο της σελίδας του. Εκεί φτιάχνει μόνο του τις προσφορές του, που περιμένουν την έγκρισή σου.</p>
    </div>
</header>
<?php if ($flash): ?><p class="alert" role="status"><?= e($flash) ?></p><?php endif; ?>

<section class="card">
    <h2>Νέο κατάστημα</h2>
    <form method="post" action="<?= e(url('/admin/merchants')) ?>" class="inline">
        <?= \Cityrova\Core\Csrf::field() ?>
        <input type="text" name="name" maxlength="120" placeholder="Όνομα καταστήματος" required>
        <button class="btn" type="submit">Προσθήκη</button>
    </form>
</section>

<table class="table table--rows">
    <thead><tr><th>Κατάστημα</th><th>Κατάσταση</th><th>Έως</th><th class="num">Προς έγκριση</th><th class="num">Ενεργές</th><th class="num">Κουπόνια</th><th class="num">Εξαργυρώθηκαν</th></tr></thead>
    <tbody>
    <?php foreach ($merchants as $m):
        $until = max((string) $m['free_until'], (string) $m['paid_until']); ?>
        <tr>
            <td><a href="<?= e(url('/admin/merchants/' . (int) $m['id'])) ?>"><?= e($m['name']) ?></a><span class="muted"> · <?= e($m['city_name'] ?? $m['city_text'] ?? '') ?></span></td>
            <td><span class="badge<?= $m['status'] === 'active' ? ' badge--active' : ($m['status'] === 'lead' ? ' badge--warn' : '') ?>"><?= e($states[$m['status']] ?? $m['status']) ?></span></td>
            <td class="small"><?= $until !== '' ? e(date('d/m/Y', strtotime($until))) . ($m['free_until'] !== null && $m['free_until'] >= $today ? ' (δωρεάν)' : '') . ($until < $today ? ' <span class="badge badge--warn">έληξε</span>' : '') : '–' ?></td>
            <td class="num"><?= (int) $m['pending'] ? '<strong>' . (int) $m['pending'] . '</strong>' : '0' ?></td>
            <td class="num"><?= (int) $m['active_offers'] ?></td>
            <td class="num"><?= (int) $m['coupons'] ?></td>
            <td class="num"><?= (int) $m['redeemed'] ?></td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$merchants): ?><tr><td colspan="7" class="muted">Κανένα κατάστημα ακόμα.</td></tr><?php endif; ?>
    </tbody>
</table>
