<?php
/** @var array $mail MailSettings::current() without the password */
/** @var array $routing RoutingService::status() */
/** @var ?string $gaId Analytics::id() */
/** @var array $admin */
/** @var array $old */
/** @var array $errors */
/** @var ?string $flash */
/** @var ?string $testError */
$v = static fn (string $k, mixed $d) => array_key_exists($k, $old) ? $old[$k] : $d;
$err = static fn (string $k): string => isset($errors[$k]) ? '<span class="error">' . e($errors[$k]) . '</span>' : '';
$enabled = $old ? !empty($old['smtp_enabled']) : $mail['driver'] === 'smtp';
$encryptions = ['ssl' => 'SSL (θύρα 465)', 'tls' => 'STARTTLS (θύρα 587)', 'none' => 'Καμία (μόνο για δοκιμές)'];
?>
<header class="page-head">
    <div>
        <h1><?= e(__('admin.settings')) ?></h1>
        <p class="muted">Ό,τι αποθηκεύεται εδώ ισχύει αντί για την αντίστοιχη γραμμή του <code>.env</code>.</p>
    </div>
</header>
<?php if ($flash): ?><p class="alert" role="status"><?= e($flash) ?></p><?php endif; ?>
<?php if ($testError): ?><p class="alert alert--error" role="alert">Το δοκιμαστικό email δεν στάλθηκε: <?= e($testError) ?></p><?php endif; ?>

<section class="card">
    <h2>Email (SMTP)</h2>
    <p class="muted">Από εδώ φεύγουν τα email επιβεβαίωσης λογαριασμού, επαναφοράς κωδικού και ειδοποιήσεων.
        Κατάσταση τώρα:
        <?php if ($mail['driver'] === 'smtp' && $mail['host'] !== ''): ?>
            <span class="badge badge--active">αποστολή μέσω <?= e($mail['host']) ?></span>
        <?php else: ?>
            <span class="badge badge--suspended">δεν στέλνονται email</span> (γράφονται στο <code>storage/mail</code>)
        <?php endif; ?>
    </p>
    <?php if ($mail['password_unreadable']): ?>
        <p class="alert alert--error" role="alert">Ο αποθηκευμένος κωδικός SMTP δεν διαβάζεται πια (άλλαξε το JWT_SECRET). Γράψτε τον ξανά.</p>
    <?php endif; ?>
    <form method="post" action="<?= e(url('/admin/settings/mail')) ?>" class="stack" autocomplete="off">
        <?= \Cityrova\Core\Csrf::field() ?>
        <label class="check"><input type="checkbox" name="smtp_enabled" value="1"<?= $enabled ? ' checked' : '' ?>> Αποστολή email μέσω SMTP</label>
        <label>Κύριο email αποστολής (From) <span class="muted">το βλέπουν οι παραλήπτες ως αποστολέα, π.χ. no-reply@cityrova.gr</span>
            <input type="email" name="from_address" value="<?= e((string) $v('from_address', $mail['from_address'])) ?>" maxlength="255" required><?= $err('from_address') ?>
        </label>
        <label>Όνομα αποστολέα
            <input type="text" name="from_name" value="<?= e((string) $v('from_name', $mail['from_name'])) ?>" maxlength="100" required><?= $err('from_name') ?>
        </label>
        <label>Διακομιστής SMTP <span class="muted">Hostinger: smtp.hostinger.com</span>
            <input type="text" name="host" value="<?= e((string) $v('host', $mail['host'])) ?>" maxlength="255" placeholder="smtp.hostinger.com" spellcheck="false"><?= $err('host') ?>
        </label>
        <label>Κρυπτογράφηση
            <select name="encryption">
                <?php foreach ($encryptions as $key => $label): ?>
                    <option value="<?= $key ?>"<?= $v('encryption', $mail['encryption']) === $key ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select><?= $err('encryption') ?>
        </label>
        <label>Θύρα <span class="muted">Hostinger: 465 με SSL</span>
            <input type="number" name="port" min="1" max="65535" value="<?= e((string) $v('port', $mail['port'])) ?>" required><?= $err('port') ?>
        </label>
        <label>Όνομα χρήστη SMTP <span class="muted">συνήθως ολόκληρη η διεύθυνση του mailbox</span>
            <input type="text" name="username" value="<?= e((string) $v('username', $mail['username'])) ?>" maxlength="255" autocomplete="off" spellcheck="false"><?= $err('username') ?>
        </label>
        <label>Κωδικός SMTP
            <span class="muted"><?= $mail['has_password'] ? 'Υπάρχει αποθηκευμένος κωδικός· αφήστε το κενό για να τον κρατήσετε.' : 'Δεν υπάρχει αποθηκευμένος κωδικός.' ?> Αποθηκεύεται κρυπτογραφημένος και δεν εμφανίζεται ξανά.</span>
            <input type="password" name="password" value="" maxlength="255" autocomplete="new-password"><?= $err('password') ?>
        </label>
        <?php if ($mail['has_password']): ?>
            <label class="check"><input type="checkbox" name="clear_password" value="1"> Διαγραφή του αποθηκευμένου κωδικού</label>
        <?php endif; ?>
        <div class="actions"><button class="btn" type="submit">Αποθήκευση</button></div>
    </form>
</section>

<section class="card">
    <h2>Δοκιμαστικό email</h2>
    <p class="muted">Στέλνεται αμέσως με τις αποθηκευμένες ρυθμίσεις, χωρίς την ουρά, και δείχνει το σφάλμα του διακομιστή αν αποτύχει.</p>
    <form method="post" action="<?= e(url('/admin/settings/mail/test')) ?>" class="stack">
        <?= \Cityrova\Core\Csrf::field() ?>
        <label>Προς <input type="email" name="test_to" value="<?= e((string) ($admin['email'] ?? '')) ?>" maxlength="255" required></label>
        <div class="actions"><button class="btn btn--quiet" type="submit">Αποστολή δοκιμαστικού</button></div>
    </form>
</section>

<section class="card">
    <h2>Σχεδίαση διαδρομών (openrouteservice)</h2>
    <p class="muted">Με κλειδί, οι διαδρομές που σχεδιάζουν οι χρήστες ακολουθούν δρόμους και μονοπάτια και δείχνουν τις ανηφόρες.
        Χωρίς κλειδί, τα σημεία ενώνονται με ευθείες. Κλειδί δωρεάν στο <a href="https://openrouteservice.org/dev/#/signup" target="_blank" rel="noopener">openrouteservice.org</a> (2.000 διαδρομές τη μέρα· η εφαρμογή σταματά στις <?= (int) $routing['daily_limit'] ?>).
        Κατάσταση τώρα:
        <?php if ($routing['enabled']): ?>
            <span class="badge badge--active">ακολουθούν δρόμους</span> (κλειδί <?= $routing['source'] === 'saved' ? 'αποθηκευμένο εδώ' : 'από το <code>.env</code>' ?>)
        <?php else: ?>
            <span class="badge badge--suspended">ευθείες γραμμές</span>
        <?php endif; ?>
    </p>
    <?php if ($routing['unreadable']): ?>
        <p class="alert alert--error" role="alert">Το αποθηκευμένο κλειδί δεν διαβάζεται πια (άλλαξε το JWT_SECRET). Γράψτε το ξανά.</p>
    <?php endif; ?>
    <form method="post" action="<?= e(url('/admin/settings/routing')) ?>" class="stack" autocomplete="off">
        <?= \Cityrova\Core\Csrf::field() ?>
        <label>Κλειδί API <span class="muted"><?= $routing['source'] === 'saved' ? 'Υπάρχει αποθηκευμένο κλειδί· αφήστε το κενό για να το κρατήσετε.' : 'Αποθηκεύεται κρυπτογραφημένο και δεν εμφανίζεται ξανά.' ?></span>
            <input type="password" name="ors_key" value="" maxlength="200" autocomplete="off" spellcheck="false"><?= $err('ors_key') ?>
        </label>
        <?php if ($routing['source'] === 'saved'): ?>
            <label class="check"><input type="checkbox" name="clear_key" value="1"> Διαγραφή του αποθηκευμένου κλειδιού</label>
        <?php endif; ?>
        <div class="actions"><button class="btn" type="submit">Αποθήκευση</button></div>
    </form>
</section>

<section class="card" id="analytics">
    <h2>Στατιστικά επισκεψιμότητας (Google Analytics)</h2>
    <p class="muted">Το αναγνωριστικό μέτρησης (Measurement ID) της ροής ιστού στο Google Analytics 4: Διαχείριση → Ροές δεδομένων → cityrova.gr, μοιάζει με <code>G-XXXXXXXXXX</code>.
        Ο ιστότοπος δείχνει σε κάθε επισκέπτη μήνυμα για cookies και φορτώνει το Google Analytics μόνο αν πατήσει «Αποδοχή».
        Δεν φορτώνεται ποτέ στο admin, στην επαναφορά κωδικού, στην επιβεβαίωση email και στη διαγραφή λογαριασμού, και η εφαρμογή δεν το χρησιμοποιεί.
        Κατάσταση τώρα:
        <?php if ($gaId): ?>
            <span class="badge badge--active">ενεργό (<?= e($gaId) ?>)</span>
        <?php else: ?>
            <span class="badge badge--suspended">ανενεργό</span>
        <?php endif; ?>
    </p>
    <form method="post" action="<?= e(url('/admin/settings/analytics')) ?>" class="stack" autocomplete="off">
        <?= \Cityrova\Core\Csrf::field() ?>
        <label>Αναγνωριστικό μέτρησης <span class="muted">αφήστε το κενό για να το απενεργοποιήσετε</span>
            <input type="text" name="ga_id" value="<?= e((string) $v('ga_id', $gaId ?? '')) ?>" maxlength="30" placeholder="G-XXXXXXXXXX" spellcheck="false" autocapitalize="characters"><?= $err('ga_id') ?>
        </label>
        <div class="actions"><button class="btn" type="submit">Αποθήκευση</button></div>
    </form>
</section>
