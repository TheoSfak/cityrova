<?php
/** @var ?string $flash @var array $errors @var array $old */
$support = config('app.support_email');
$entity = (string) config('app.legal_entity', 'CITYROVA');
$o = static fn (string $k): string => e((string) ($old[$k] ?? ''));
$bad = static fn (string $k): string => isset($errors[$k]) ? ' field--invalid' : '';
$categories = ['cafe' => 'Καφέ', 'food' => 'Φαγητό', 'bakery' => 'Φούρνος', 'sweets' => 'Γλυκά', 'bar' => 'Μπαρ', 'shop' => 'Κατάστημα', 'sport' => 'Άθληση', 'beauty' => 'Ομορφιά', 'culture' => 'Πολιτισμός', 'other' => 'Κάτι άλλο'];
?>
<section class="panel panel--lemon page-hero" aria-labelledby="page-title">
    <div class="panel__inner split">
        <div>
            <h1 id="page-title">Για καταστήματα και επιχειρήσεις</h1>
            <p class="lede">Κάθε μέρα, όσοι περπατούν με το CITYROVA ψάχνουν τα σεντούκια θησαυρού της πόλης τους. Βάλε ένα σεντούκι στο κατάστημά σου, με ένα αληθινό δώρο ή μια έκπτωση, και φέρε τους μέχρι την πόρτα σου.</p>
            <ul class="page-hero__stickers" aria-label="Με λίγα λόγια">
                <li class="sticker sticker--pink">🎁 Σεντούκια στο κατάστημά σου</li>
                <li class="sticker">🏅 Δώρα για επιτεύγματα</li>
                <li class="sticker sticker--mint">🎉 Δωρεάν για αρχή</li>
            </ul>
        </div>
        <div class="page-hero__stage">
            <figure class="ticket">
                <figcaption class="ticket__head"><strong>🎁 Βρήκες ένα σεντούκι!</strong><span>Καφέ της γειτονιάς</span></figcaption>
                <dl>
                    <div><dt aria-hidden="true">☕</dt><dd>-20% σε όλους τους καφέδες</dd><dd>Ισχύει 7 ημέρες. Δείξε το κουπόνι στο ταμείο.</dd></div>
                    <div><dt aria-hidden="true">🔳</dt><dd>K7MP2XQA</dd><dd>Ένας κωδικός και ένα QR, για μία χρήση.</dd></div>
                </dl>
            </figure>
        </div>
    </div>
</section>

<section class="panel panel--sky" aria-labelledby="how-title">
    <div class="panel__inner">
        <div class="section-head">
            <h2 id="how-title">Πώς δουλεύει.</h2>
            <p class="sticker sticker--pink section-head__sticker" aria-hidden="true">👟 Περπατούν, βρίσκουν, έρχονται</p>
        </div>
        <ul class="tiles">
            <li class="tile"><span class="tile__icon" aria-hidden="true">🗺️</span><h3>1. Ένα σεντούκι στην πόρτα σου</h3><p>Όταν η βόλτα κάποιου περνά από τον δρόμο σου (έως 250 μ. από το κατάστημα), εμφανίζεται στον χάρτη του ένα σεντούκι με το όνομα του καταστήματός σου. Για να το ανοίξει, πρέπει να έρθει μέχρι την πόρτα σου.</p></li>
            <li class="tile"><span class="tile__icon" aria-hidden="true">🎟️</span><h3>2. Ένα κουπόνι για μία χρήση</h3><p>Μέσα βρίσκουν το δώρο σου: ένα κουπόνι με κωδικό και QR, που ισχύει όσες ημέρες ορίσεις. Εσύ ορίζεις πόσα κουπόνια παίρνει ο ίδιος πελάτης: π.χ. ένα τον μήνα, ένα την εβδομάδα ή μία φορά σε όλη την προσφορά.</p></li>
            <li class="tile"><span class="tile__icon" aria-hidden="true">✅</span><h3>3. Εξαργύρωση στο ταμείο</h3><p>Σαρώνεις το QR με την κάμερα του κινητού σου και βλέπεις αμέσως, με μεγάλα γράμματα και χρώμα: <strong>έγκυρο</strong>, <strong>έχει ήδη χρησιμοποιηθεί</strong>, <strong>έληξε</strong> ή <strong>είναι άλλου καταστήματος</strong>. Αν είναι έγκυρο, ένα πάτημα και τελείωσες. Χωρίς εφαρμογή και χωρίς μηχάνημα.</p></li>
        </ul>
    </div>
</section>

<section class="panel panel--mint" aria-labelledby="you-title">
    <div class="panel__inner split">
        <div>
            <h2 id="you-title">Εσύ αποφασίζεις.</h2>
            <p class="lede">Σου στέλνουμε με email τον σύνδεσμο για τη σελίδα του καταστήματός σου. Εκεί βάζεις και κωδικό, για να μπαίνεις από όποιο κινητό ή υπολογιστή θέλεις με το email σου. Από εκεί φτιάχνεις μόνος σου τις προσφορές σου, όποτε θέλεις.</p>
            <ul class="check-list">
                <li><strong>Τι δίνεις:</strong> μια έκπτωση, ένα δώρο ή κάτι μόνο για όσους περπατούν.</li>
                <li><strong>Σε ποιο προϊόν</strong> και με ποιους όρους.</li>
                <li><strong>Πόσα κουπόνια:</strong> από 1 έως 1.000. Όταν τελειώσουν, η προσφορά σταματά μόνη της.</li>
                <li><strong>Πότε:</strong> από πότε έως πότε, και πόσες ημέρες ισχύει κάθε κουπόνι.</li>
                <li><strong>Πού:</strong> σε σεντούκι στο κατάστημά σου, ως δώρο για ένα επίτευγμα (π.χ. «50 χλμ. περπάτημα»: το κερδίζει όποιος το πετύχει, ακόμα κι αν δεν πέρασε από το κατάστημά σου), ή και στα δύο.</li>
                <li><strong>Παρέες:</strong> όταν περπατούν μαζί 2 έως 4 άτομα, ο καθένας βρίσκει το δικό του σεντούκι και παίρνει το δικό του κουπόνι, γιατί ο καθένας είναι πελάτης σου. Το όριο ανά πελάτη και ο συνολικός αριθμός κουπονιών που ορίζεις ισχύουν πάντα.</li>
            </ul>
            <p>Κάθε νέα προσφορά την ελέγχουμε πριν εμφανιστεί στην εφαρμογή, συνήθως μέσα σε μία εργάσιμη ημέρα.</p>
        </div>
        <figure class="ticket">
            <figcaption class="ticket__head"><strong>Η σελίδα του καταστήματός σου</strong><span>Τι βλέπεις</span></figcaption>
            <dl>
                <div><dt aria-hidden="true">📷</dt><dd>Σάρωση</dd><dd>Ένα κουμπί για την κάμερα και καθαρή απάντηση για κάθε κουπόνι.</dd></div>
                <div><dt aria-hidden="true">📊</dt><dd>Στατιστικά</dd><dd>Κουπόνια που δόθηκαν και εξαργυρώθηκαν, ανά ημέρα και ανά προσφορά, και πόσοι πελάτες ήρθαν.</dd></div>
                <div><dt aria-hidden="true">🧾</dt><dd>Ιστορικό</dd><dd>Οι τελευταίες εξαργυρώσεις, με ημέρα και ώρα. Ένα κουπόνι που χρησιμοποιήθηκε δεν ξαναπερνά.</dd></div>
                <div><dt aria-hidden="true">⏸️</dt><dd>Έλεγχος</dd><dd>Βάζεις μια προσφορά σε παύση ή τη σταματάς με ένα πάτημα.</dd></div>
                <div><dt aria-hidden="true">🔒</dt><dd>Ιδιωτικότητα</dd><dd>Δεν βλέπεις ποιοι πήραν κουπόνι ούτε πού περπατούν. Δεν μοιραζόμαστε ποτέ στοιχεία χρηστών.</dd></div>
            </dl>
        </figure>
    </div>
</section>

<section class="panel panel--blush" aria-labelledby="price-title">
    <div class="panel__inner">
        <div class="section-head">
            <h2 id="price-title">Δωρεάν για αρχή.</h2>
            <p class="sticker sticker--lemon section-head__sticker" aria-hidden="true">🎉 3 μήνες δωρεάν</p>
        </div>
        <ul class="tiles tiles--two">
            <li class="tile"><span class="tile__icon" aria-hidden="true">🎉</span><h3>Οι νέοι συνεργάτες ξεκινούν δωρεάν</h3><p>Για να δεις πώς δουλεύει στην πόλη σου, η συμμετοχή είναι δωρεάν για τους πρώτους 3 μήνες. Αν χρειαστείς περισσότερο χρόνο, μπορούμε να την παρατείνουμε μία φορά για άλλους 3 μήνες.</p></li>
            <li class="tile"><span class="tile__icon" aria-hidden="true">🤝</span><h3>Μετά, μια μικρή μηνιαία συνδρομή</h3><p>Μετά τη δωρεάν περίοδο, αν θέλεις να συνεχίσεις, πληρώνεις μια μικρή μηνιαία συνδρομή που συμφωνούμε από πριν, με τιμολόγιο. Χωρίς δέσμευση: σταματάς όποτε θέλεις. Το κόστος του δώρου σου το ορίζεις εσύ.</p></li>
        </ul>
    </div>
</section>

<section class="panel panel--lemon form-panel" id="join" aria-labelledby="join-title">
    <div class="panel__inner split form-split">
        <div class="form-page">
            <h2 id="join-title">Θέλεις να μπεις;</h2>
            <p>Είσαι ήδη συνεργάτης; <a href="<?= e(url('/m')) ?>">Σύνδεση στη σελίδα του καταστήματος</a>.</p>
            <p>Γράψε μας λίγα λόγια για το κατάστημά σου και θα επικοινωνήσουμε μαζί σου. Ή στείλε μας email στο <a href="mailto:<?= e($support) ?>"><?= e($support) ?></a>.</p>
            <?php if ($flash): ?><div class="notice" role="status"><p><strong><?= e($flash) ?></strong></p></div><?php endif; ?>
            <?php if (isset($errors['form'])): ?><div class="notice notice--error" role="alert"><p><?= e($errors['form']) ?></p></div><?php endif; ?>
            <form class="form" method="post" action="<?= e(url('/partners')) ?>#join">
                <?= \Cityrova\Core\Csrf::field() ?>
                <div class="field field--trap" aria-hidden="true"><label for="website">Website</label><input id="website" name="website" type="text" tabindex="-1" autocomplete="off"></div>
                <div class="field<?= $bad('name') ?>"><label for="p-name">Όνομα καταστήματος</label><input id="p-name" name="name" maxlength="120" required value="<?= $o('name') ?>"></div>
                <div class="field"><label for="p-cat">Είδος</label>
                    <select id="p-cat" name="category"><?php foreach ($categories as $k => $label): ?><option value="<?= $k ?>"<?= ($old['category'] ?? '') === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
                <div class="field<?= $bad('city') ?>"><label for="p-city">Πόλη</label><input id="p-city" name="city" maxlength="120" required value="<?= $o('city') ?>"></div>
                <div class="field"><label for="p-addr">Διεύθυνση</label><input id="p-addr" name="address" maxlength="200" value="<?= $o('address') ?>"></div>
                <div class="field"><label for="p-who">Το όνομά σου</label><input id="p-who" name="contact_name" maxlength="120" autocomplete="name" value="<?= $o('contact_name') ?>"></div>
                <div class="field<?= $bad('contact') ?>"><label for="p-mail">Email</label><input id="p-mail" name="contact_email" type="email" maxlength="190" autocomplete="email" value="<?= $o('contact_email') ?>"></div>
                <div class="field<?= $bad('contact') ?>"><label for="p-tel">Τηλέφωνο</label><input id="p-tel" name="contact_phone" type="tel" maxlength="40" autocomplete="tel" value="<?= $o('contact_phone') ?>"></div>
                <div class="field"><label for="p-msg">Τι θα ήθελες να προσφέρεις; <span class="field__hint">προαιρετικά</span></label><textarea id="p-msg" name="message" rows="4" maxlength="2000"><?= $o('message') ?></textarea></div>
                <p class="field__hint">Χρησιμοποιούμε αυτά τα στοιχεία μόνο για να επικοινωνήσουμε μαζί σου για τη συνεργασία. Δες την <a href="<?= e(url('/privacy')) ?>">πολιτική απορρήτου</a>.</p>
                <button class="button" type="submit">Αποστολή</button>
            </form>
        </div>
        <?= \Cityrova\Core\View::partial('site/_form_stage', ['emoji' => '🤝', 'steps' => ['Μας γράφεις για το κατάστημά σου.', 'Ξεκινάς με 3 μήνες δωρεάν και σου στέλνουμε τον σύνδεσμο της σελίδας σου.', 'Φτιάχνεις την πρώτη σου προσφορά και το σεντούκι σου μπαίνει στον χάρτη.'], 'here' => $flash ? 2 : 1]) ?>
    </div>
</section>

<section class="panel panel--plain" id="terms" aria-labelledby="terms-title">
    <div class="panel__inner partner-terms"><div class="sheet prose">
        <h2 id="terms-title">Όροι συνεργασίας για καταστήματα</h2>
        <p>Αυτοί οι όροι ισχύουν για κάθε κατάστημα ή επιχείρηση («ο συνεργάτης») που δίνει κουπόνια ή δώρα μέσω του CITYROVA (που παρέχει η <?= e($entity) ?>). Με την αποστολή μιας προσφοράς από τη σελίδα του καταστήματος, ο συνεργάτης τους αποδέχεται.</p>
        <h3>1. Η συνεργασία</h3>
        <p>Το CITYROVA εμφανίζει τις εγκεκριμένες προσφορές του συνεργάτη σε σεντούκια θησαυρού στο κατάστημα, σε όσους η βόλτα περνά κοντά του, και, αν το επιλέξει, ως δώρα για επιτεύγματα, σε όσους τα κερδίζουν, όπου κι αν βρίσκονται. Κάθε άτομο, ακόμα κι όταν περπατά με παρέα, παίρνει το δικό του κουπόνι, μέσα στο όριο ανά πελάτη της προσφοράς. Δεν εγγυόμαστε συγκεκριμένο αριθμό επισκέψεων, κουπονιών ή πωλήσεων.</p>
        <h3>2. Οι προσφορές</h3>
        <ul>
            <li>Ο συνεργάτης ορίζει την προσφορά, τους όρους της, τον αριθμό των κουπονιών και τις ημερομηνίες. Είναι υπεύθυνος για το προϊόν ή την υπηρεσία που προσφέρει και για την τήρηση της νομοθεσίας (π.χ. τιμές, φορολογία, καταναλωτικό δίκαιο).</li>
            <li>Η προσφορά πρέπει να είναι αληθινή, σαφής και νόμιμη. Δεν επιτρέπονται προσφορές για προϊόντα καπνού, τυχερά παίγνια, ή αλκοόλ που απευθύνονται σε ανηλίκους, ούτε παραπλανητικό ή προσβλητικό περιεχόμενο.</li>
            <li>Ελέγχουμε κάθε προσφορά πριν εμφανιστεί και μπορούμε να την απορρίψουμε ή να την αφαιρέσουμε όποτε δεν τηρεί αυτούς τους όρους.</li>
            <li>Ο συνεργάτης δεσμεύεται να εξαργυρώνει κάθε έγκυρο κουπόνι που δόθηκε, έως τη λήξη του, ακόμα κι αν στο μεταξύ έβαλε την προσφορά σε παύση ή τη σταμάτησε.</li>
        </ul>
        <h3>3. Τα δεδομένα των χρηστών</h3>
        <p>Ο συνεργάτης βλέπει μόνο αριθμούς (κουπόνια που δόθηκαν και εξαργυρώθηκαν, ανά ημέρα, πόσοι πελάτες εξαργύρωσαν) και τις εξαργυρώσεις του με ημέρα, ώρα και μισό κωδικό. Δεν του δίνουμε ονόματα, στοιχεία επικοινωνίας, τοποθεσίες ή διαδρομές χρηστών. Ο συνεργάτης δεν ζητά από τους πελάτες στοιχεία ως προϋπόθεση για την εξαργύρωση.</p>
        <h3>4. Ο σύνδεσμος και ο κωδικός του καταστήματος</h3>
        <p>Ο σύνδεσμος της σελίδας του καταστήματος και ο κωδικός που βάζει ο συνεργάτης λειτουργούν σαν κλειδιά. Ο συνεργάτης τα κρατά εμπιστευτικά και μας ενημερώνει αμέσως αν χαθούν, για να τα αντικαταστήσουμε.</p>
        <h3>5. Χρεώσεις</h3>
        <p>Οι νέοι συνεργάτες ξεκινούν με δωρεάν περίοδο 3 μηνών, από την ημέρα που ενεργοποιείται η συνεργασία, την οποία μπορούμε να παρατείνουμε μία φορά για άλλους 3 μήνες. Μετά, η συμμετοχή συνεχίζεται μόνο αν ο συνεργάτης το θέλει, με μηνιαία συνδρομή που συμφωνείται εκ των προτέρων και τιμολογείται. Αν δεν ανανεωθεί, οι προσφορές σταματούν να εμφανίζονται, ενώ τα κουπόνια που έχουν ήδη δοθεί εξαργυρώνονται κανονικά.</p>
        <h3>6. Λήξη</h3>
        <p>Ο συνεργάτης μπορεί να σταματήσει τη συνεργασία οποιαδήποτε στιγμή, με ένα email. Μπορούμε να τη σταματήσουμε κι εμείς, ειδικά αν παραβιάζονται αυτοί οι όροι ή αν κουπόνια δεν εξαργυρώνονται.</p>
        <h3>7. Ευθύνη</h3>
        <p>Το CITYROVA είναι η πλατφόρμα που εμφανίζει τις προσφορές. Για την ποιότητα, τη διαθεσιμότητα και την παροχή του προϊόντος ή της υπηρεσίας ευθύνεται ο συνεργάτης. Στο μέτρο που το επιτρέπει ο νόμος, δεν ευθυνόμαστε για διαφωνίες μεταξύ συνεργάτη και πελάτη.</p>
        <h3>8. Εφαρμοστέο δίκαιο</h3>
        <p>Οι όροι διέπονται από το ελληνικό δίκαιο. Για απορίες: <a href="mailto:<?= e($support) ?>"><?= e($support) ?></a>.</p>
    </div></div>
</section>
