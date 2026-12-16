<?php
/** @var array $mail MailSettings::current() without the password */
/** @var array $routing RoutingService::status() */
/** @var ?string $gaId Analytics::id() */
/** @var array $ops */
/** @var array $diagnostics */
/** @var array $admin */
/** @var array $old */
/** @var array $errors */
/** @var ?string $flash */
/** @var ?string $testError */
$v = static fn (string $k, mixed $d) => array_key_exists($k, $old) ? $old[$k] : $d;
$err = static fn (string $k): string => isset($errors[$k]) ? '<span class="error">' . e($errors[$k]) . '</span>' : '';
$enabled = $old ? !empty($old['smtp_enabled']) : $mail['driver'] === 'smtp';
$encryptions = ['ssl' => 'SSL (θύρα 465)', 'tls' => 'STARTTLS (θύρα 587)', 'none' => 'Καμία (μόνο για δοκιμές)'];
$fmtBytes = static function (int $b): string {
    if ($b < 1024) return $b . ' B';
    if ($b < 1048576) return number_format($b / 1024, 1, ',', '.') . ' KB';
    return number_format($b / 1048576, 2, ',', '.') . ' MB';
};
?>
<header class="page-head">
    <div>
        <h1><?= e(__('admin.settings')) ?></h1>
        <p class="muted">Ό,τι αποθηκεύεται εδώ ισχύει αντί για την αντίστοιχη γραμμή του <code>.env</code>.</p>
    </div>
</header>
<?php if ($flash): ?><p class="alert" role="status"><?= e($flash) ?></p><?php endif; ?>
<?php if ($testError): ?><p class="alert alert--error" role="alert">Το δοκιμαστικό email δεν στάλθηκε: <?= e($testError) ?></p><?php endif; ?>

<section class="card" id="ops">
    <h2>Λειτουργικός έλεγχος &amp; Ανακοίνωση εφαρμογής</h2>
    <p class="muted">Άμεσοι διακόπτες λειτουργίας πλατφόρμας και προαιρετικό banner ανακοίνωσης στη ροή της εφαρμογής.</p>
    <form method="post" action="<?= e(url('/admin/settings/ops')) ?>" class="stack">
        <?= \Cityrova\Core\Csrf::field() ?>
        <label class="check">
            <input type="checkbox" name="registration_enabled" value="1"<?= !empty($ops['registration_enabled']) ? ' checked' : '' ?>>
            Επιτρέπονται νέες εγγραφές (email/password)
        </label>
        <label>Εσωτερική σημείωση ομάδας (team runbook / κατάσταση)
            <textarea name="team_note" rows="2" maxlength="1000" placeholder="π.χ. Προγραμματισμένη συντήρηση Κυριακή 03:00"><?= e((string) ($ops['team_note'] ?? '')) ?></textarea>
        </label>
        <h3>Banner ανακοίνωσης στην εφαρμογή</h3>
        <label class="check">
            <input type="checkbox" name="announcement_enabled" value="1"<?= !empty($ops['announcement_enabled']) ? ' checked' : '' ?>>
            Εμφάνιση banner ανακοίνωσης στη ροή των χρηστών
        </label>
        <div class="form-grid form-grid--2">
            <label>Τίτλος ανακοίνωσης
                <input type="text" name="announcement_title" value="<?= e((string) ($ops['announcement_title'] ?? '')) ?>" maxlength="120" placeholder="π.χ. Νέα πρόκληση Σαββατοκύριακου!">
            </label>
            <label>Ύφος (tone)
                <select name="announcement_tone">
                    <option value="info"<?= ($ops['announcement_tone'] ?? 'info') === 'info' ? ' selected' : '' ?>>Πληροφορία (teal)</option>
                    <option value="promo"<?= ($ops['announcement_tone'] ?? '') === 'promo' ? ' selected' : '' ?>>Πρόσκληση / Event (lemon)</option>
                    <option value="warn"<?= ($ops['announcement_tone'] ?? '') === 'warn' ? ' selected' : '' ?>>Ειδοποίηση / Συντήρηση (warn)</option>
                </select>
            </label>
        </div>
        <label>Κείμενο ανακοίνωσης
            <textarea name="announcement_body" rows="2" maxlength="500" placeholder="Σύντομο μήνυμα που κλείνει από τον χρήστη."><?= e((string) ($ops['announcement_body'] ?? '')) ?></textarea>
        </label>
        <h3>Προϋποθέσεις δημιουργίας &amp; Ξεναγών</h3>
        <div class="form-grid form-grid--2">
            <label>Ελάχιστες έγκυρες βόλτες — Ιδιωτική ομαδική βόλτα
                <input type="number" name="gate_event_private_walks" min="0" max="100" value="<?= (int) ($ops['gates']['gate_event_private_walks'] ?? 1) ?>">
            </label>
            <label>Ελάχιστες έγκυρες βόλτες — Δημόσια / Club βόλτα
                <input type="number" name="gate_event_public_walks" min="0" max="100" value="<?= (int) ($ops['gates']['gate_event_public_walks'] ?? 3) ?>">
            </label>
            <label>Ελάχιστες έγκυρες βόλτες — Walking Club
                <input type="number" name="gate_club_walks" min="0" max="100" value="<?= (int) ($ops['gates']['gate_club_walks'] ?? 5) ?>">
            </label>
            <label>Ελάχιστες έγκυρες βόλτες — Αίτηση ξεναγού
                <input type="number" name="gate_guide_walks" min="0" max="100" value="<?= (int) ($ops['gates']['gate_guide_walks'] ?? 10) ?>">
            </label>
            <label>Ελάχιστες σχεδιασμένες διαδρομές — Αίτηση ξεναγού
                <input type="number" name="gate_guide_routes" min="0" max="20" value="<?= (int) ($ops['gates']['gate_guide_routes'] ?? 1) ?>">
            </label>
        </div>
        <div class="actions"><button class="btn" type="submit">Αποθήκευση ελέγχων</button></div>
    </form>
</section>

<section class="card" id="diagnostics">
    <h2>Υγεία συστήματος &amp; Διαγνωστικά</h2>
    <div class="columns">
        <div>
            <dl class="facts">
                <dt>Περιβάλλον</dt><dd><code><?= e($diagnostics['app_env']) ?></code> · <?= e($diagnostics['app_url']) ?></dd>
                <dt>PHP / MariaDB</dt><dd><?= e($diagnostics['php_version']) ?> · <?= e($diagnostics['db_version']) ?></dd>
                <dt>Push driver</dt><dd><code><?= e($diagnostics['push_driver']) ?></code></dd>
                <dt>Google Sign-In</dt><dd><?= (int) $diagnostics['google_clients'] ?> client ID(s)</dd>
                <dt>Rate limits</dt>
                <dd>
                    <?= (int) $diagnostics['rate_limits'] ?> ενεργές εγγραφές
                    <?php if (($diagnostics['rate_limits'] ?? 0) > 0): ?>
                        <form method="post" action="<?= e(url('/admin/settings/rate-limits/clear')) ?>" class="inline" data-confirm="Καθαρισμός όλων των rate limits;">
                            <?= \Cityrova\Core\Csrf::field() ?>
                            <button class="btn btn--small btn--quiet" type="submit">Καθαρισμός</button>
                        </form>
                    <?php endif; ?>
                </dd>
            </dl>
        </div>
        <div>
            <h3>Χρήση αποθηκευτικού χώρου</h3>
            <table class="table">
                <thead><tr><th>Φάκελος</th><th class="num">Αρχεία</th><th class="num">Μέγεθος</th></tr></thead>
                <tbody>
                <?php foreach ($diagnostics['storage'] as $dir => $st): ?>
                    <tr><td><code>storage/<?= e($dir) ?></code></td><td class="num"><?= (int) $st['files'] ?></td><td class="num"><?= e($fmtBytes((int) $st['bytes'])) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php if ($diagnostics['system_state']): ?>
        <h3>Κατάσταση προγραμματισμένων εργασιών (<code>system_state</code>)</h3>
        <table class="table">
            <thead><tr><th>Κλειδί</th><th>Τιμή</th><th>Ενημερώθηκε (UTC)</th></tr></thead>
            <tbody>
            <?php foreach ($diagnostics['system_state'] as $st): ?>
                <tr><td><code><?= e($st['state_key']) ?></code></td><td class="small"><?= e($st['state_value']) ?></td><td class="small"><?= e($st['updated_at']) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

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
        <div class="form-grid form-grid--2">
            <label>Κύριο email αποστολής (From) <span class="muted">π.χ. no-reply@cityrova.gr</span>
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
        </div>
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
