<?php /** @var array $status */ /** @var ?string $flash */ ?>
<header class="page-head">
    <div>
        <h1><?= e(__('admin.heatmaps')) ?></h1>
        <p class="muted">Παράγωγο, συγκεντρωτικό σύνολο από τα προσωπικά κελιά H3 (ανάλυση 9). Ένα κελί δημοσιεύεται μόνο με τουλάχιστον <?= (int) $status['k'] ?> διαφορετικούς περιπατητές, από βόλτες που επεξεργάστηκαν πριν από <?= (int) $status['delay_hours'] ?>+ ώρες, μόνο από το κοινοποιήσιμο κομμάτι κάθε διαδρομής και μόνο από όσους δεν έχουν βγει από τον χάρτη της πόλης. Ξαναϋπολογίζεται ολόκληρο κάθε μέρα.</p>
    </div>
    <form method="post" action="<?= e(url('/admin/heatmaps/rebuild')) ?>">
        <?= \Cityrova\Core\Csrf::field() ?>
        <button class="btn" type="submit"<?= $status['queued'] ? ' disabled' : '' ?>><?= $status['queued'] ? 'Στην ουρά…' : 'Υπολογισμός τώρα' ?></button>
    </form>
</header>
<?php if ($flash): ?><p class="alert" role="status"><?= e($flash) ?></p><?php endif; ?>
<p class="muted small">Τελευταίος πλήρης υπολογισμός: <?= e($status['computed_at'] ? $status['computed_at'] . ' UTC' : 'ποτέ') ?></p>
<table class="table table--rows">
    <thead><tr><th>Πόλη</th><th class="num">Κελιά (όλη η περίοδος)</th><th class="num">Δημοσιεύσιμα</th><th>Υπολογίστηκε</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($status['cities'] as $c): ?>
        <tr>
            <td><?= e($c['name']) ?></td>
            <td class="num"><?= (int) $c['cells'] ?></td>
            <td class="num"><?= (int) $c['publishable'] ?></td>
            <td><?= e($c['computed_at'] ?? '—') ?></td>
            <td><a href="<?= e(url('/explore/' . $c['slug'])) ?>" target="_blank" rel="noopener">Εξερεύνηση</a></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
