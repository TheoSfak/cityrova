<?php
require __DIR__ . '/../../site/_home_media.php';
$support = config('app.support_email');
?>
<section class="panel panel--blush page-hero" aria-labelledby="page-title">
    <div class="panel__inner split">
        <div>
            <h1 id="page-title">Για διοργανωτές</h1>
            <p class="lede">Οργανώνεις βόλτες, έχεις μια ομάδα περπατήματος ή θέλεις να βγάλεις τη γειτονιά σου έξω; Το CITYROVA σού δίνει τα εργαλεία για να οργανώνεις ομαδικές βόλτες και να χτίσεις μια κοινότητα, δωρεάν.</p>
            <ul class="page-hero__stickers" aria-label="Με λίγα λόγια">
                <li class="sticker sticker--lemon">📣 Οργανώνει ο καθένας</li>
                <li class="sticker">🏘️ Walking Clubs</li>
                <li class="sticker sticker--mint">💸 Δωρεάν</li>
            </ul>
        </div>
        <div class="page-hero__stage">
            <div class="collage">
                <figure class="snap"><?= $photo('8121793', 'Τέσσερις φίλοι με καφέδες περπατούν σε ένα μονοπάτι του πάρκου.', false, '(max-width: 900px) 92vw, 600px') ?></figure>
                <figure class="phone"><?= $screen('9_newwalk', 'Μια νέα ομαδική βόλτα: τίτλος, περιγραφή, πότε, πόση ώρα και πόσο μακριά.', false) ?></figure>
                <p class="sticker sticker--pink sticker--a" aria-hidden="true">Εσύ οργανώνεις, οι άλλοι έρχονται</p>
            </div>
        </div>
    </div>
</section>

<section class="panel panel--sky" aria-labelledby="who-title">
    <div class="panel__inner">
        <div class="section-head">
            <h2 id="who-title">Για ποιους είναι.</h2>
            <p class="sticker sticker--pink section-head__sticker" aria-hidden="true">🫶 Ομάδες μικρές και μεγάλες</p>
        </div>
        <ul class="tiles">
            <li class="tile tile--photo"><figure class="tile__photo"><?= $photo('32846940', 'Τέσσερις γυναίκες βγάζουν βόλτα τα σκυλιά τους σε ένα πάρκο.', true, '(max-width: 600px) 92vw, 420px') ?></figure><span class="tile__icon" aria-hidden="true">🫶</span><h3>Φίλοι και γείτονες</h3><p>Για όσους θέλουν να μαζεύουν φίλους και γείτονες για τακτικές βόλτες.</p></li>
            <li class="tile tile--photo"><figure class="tile__photo"><?= $photo('18999129', 'Μια παρέα περπατά σε ένα δεντρόφυτο μονοπάτι ενός πάρκου της πόλης.', true, '(max-width: 600px) 92vw, 420px') ?></figure><span class="tile__icon" aria-hidden="true">🥾</span><h3>Ομάδες περπατήματος</h3><p>Για ομάδες περπατήματος, πεζοπορίας και τρεξίματος που θέλουν ένα σημείο για τις βόλτες και τα μέλη τους.</p></li>
            <li class="tile tile--photo"><figure class="tile__photo"><?= $photo('6126480', 'Επισκέπτες περπατούν σε έναν λιθόστρωτο δρόμο μιας παλιάς πόλης.', true, '(max-width: 600px) 92vw, 420px') ?></figure><span class="tile__icon" aria-hidden="true">🏛️</span><h3>Φορείς</h3><p>Για ξεναγούς, συλλόγους, σχολεία, δήμους και τοπικές επιχειρήσεις που οργανώνουν βόλτες στην πόλη τους.</p></li>
        </ul>
    </div>
</section>

<section class="panel panel--lemon" aria-labelledby="walks-title">
    <div class="panel__inner split">
        <div>
            <h2 id="walks-title">Ομαδικές βόλτες, όπως τις θέλεις.</h2>
            <p class="lede">Όποιος έχει λογαριασμό στο CITYROVA μπορεί να οργανώσει ομαδική βόλτα. Ορίζεις τους κανόνες σε μια σύντομη φόρμα.</p>
            <ul class="numbers">
                <li><strong>15′–90 ημέρες</strong><span>πόσο νωρίτερα μπορείς να την οργανώσεις</span></li>
                <li><strong>2–200</strong><span>θέσεις, ή χωρίς όριο</span></li>
                <li><strong>4</strong><span>τρόποι να διαλέξεις ποιος τη βλέπει</span></li>
                <li><strong>48 ώρες</strong><span>μένει ανοιχτή η συνομιλία μετά τη βόλτα</span></li>
            </ul>
        </div>
        <figure class="ticket">
            <figcaption class="ticket__head"><strong>Η ομαδική σου βόλτα</strong><span>Τι αποφασίζεις</span></figcaption>
            <dl>
                <div><dt aria-hidden="true">📍</dt><dd>Πότε και πού</dd><dd>Ημερομηνία και ώρα, από 15 λεπτά έως 90 ημέρες μπροστά, και ένα δημόσιο σημείο συνάντησης. Το σημείο συνάντησης δεν μπορεί να είναι σπίτι.</dd></div>
                <div><dt aria-hidden="true">👟</dt><dd>Ρυθμό και απόσταση</dd><dd>Για να ξέρουν όλοι τι να περιμένουν.</dd></div>
                <div><dt aria-hidden="true">🎟️</dt><dd>Θέσεις</dd><dd>Από 2 έως 200 άτομα, ή χωρίς όριο.</dd></div>
                <div><dt aria-hidden="true">👀</dt><dd>Ποιος τη βλέπει</dd><dd>Όλοι, μόνο οι buddies σου, μόνο όσοι προσκαλέσεις ή μόνο το club σου.</dd></div>
                <div><dt aria-hidden="true">✅</dt><dd>Έγκριση</dd><dd>Ο κόσμος μπαίνει αμέσως ή εγκρίνεις εσύ κάθε αίτημα.</dd></div>
            </dl>
        </figure>
    </div>
</section>

<section class="panel panel--mint" aria-labelledby="day-title">
    <div class="panel__inner split split--flip">
        <div>
            <h2 id="day-title">Τη μέρα της βόλτας, όλα κυλάνε μόνα τους.</h2>
            <ul class="check-list">
                <li><strong>Ιδιωτικό σημείο συνάντησης.</strong> Το ακριβές σημείο το βλέπουν μόνο όσοι έρχονται.</li>
                <li><strong>Υπενθύμιση</strong> σε όλους όσοι έρχονται, πριν από τη βόλτα.</li>
                <li><strong>Συνομιλία με την ομάδα</strong> για τις λεπτομέρειες. Κλείνει 48 ώρες μετά τη βόλτα.</li>
                <li><strong>Κοινό άλμπουμ.</strong> Μετά τη βόλτα, ο καθένας ανεβάζει τις φωτογραφίες του.</li>
            </ul>
        </div>
        <div class="phone-pair">
            <figure class="phone"><?= $screen('2_groupwalk', 'Μια ομαδική βόλτα: η ώρα, το σημείο συνάντησης, ο ρυθμός, η απόσταση και οι θέσεις που μένουν.') ?></figure>
            <figure class="phone"><?= $screen('3_discover', 'Ανακάλυψη: εδώ βρίσκει ο κόσμος της πόλης σου ομαδικές βόλτες και Walking Clubs.') ?></figure>
            <p class="sticker sticker--pink sticker--a" aria-hidden="true">🙋 Έρχομαι!</p>
        </div>
    </div>
</section>

<section class="panel panel--sea" aria-labelledby="clubs-title">
    <div class="panel__inner split">
        <div class="phone-pair">
            <figure class="phone"><?= $screen('6_club', 'Ένα Walking Club: η ροή του, τα μέλη του και οι βόλτες του.') ?></figure>
            <figure class="phone"><?= $screen('1_feed', 'Η ροή, όπου εμφανίζονται στα μέλη οι βόλτες και οι αναρτήσεις του club.') ?></figure>
        </div>
        <div>
            <h2 id="clubs-title">Φτιάξε ένα Walking Club.</h2>
            <p class="lede">Ένα Walking Club είναι μια κοινότητα με δική της ροή, δικά της μέλη και δικές της βόλτες.</p>
            <ul class="check-list">
                <li><strong>Ανοιχτό ή ιδιωτικό.</strong> Σε ένα ανοιχτό club μπαίνει όποιος θέλει. Σε ένα ιδιωτικό ο κόσμος κάνει αίτημα, και μόνο τα μέλη βλέπουν τις αναρτήσεις και τα μέλη.</li>
                <li><strong>Ρόλοι.</strong> Οι διαχειριστές τρέχουν το club και ορίζουν συντονιστές. Οι συντονιστές εγκρίνουν αιτήματα και αφαιρούν όσους δεν τηρούν τους κανόνες.</li>
                <li><strong>Βόλτες του club.</strong> Οργάνωσε βόλτες που βλέπουν μόνο τα μέλη σου.</li>
            </ul>
        </div>
    </div>
</section>

<section class="panel panel--blush" aria-label="Ασφάλεια, επιλεγμένες διαδρομές και προκλήσεις">
    <div class="panel__inner">
        <ul class="tiles tiles--two">
            <li class="tile"><span class="tile__icon" aria-hidden="true">🛡️</span><h3>Ασφάλεια για όλους</h3><p>Πριν από την πρώτη τους ομαδική βόλτα με αγνώστους, όλοι παίρνουν απλές συμβουλές ασφάλειας. Ο καθένας μπορεί να αναφέρει μια βόλτα, ένα club ή ένα μήνυμα, και η ομάδα ελέγχου εξετάζει κάθε αναφορά. Δες το <a href="<?= e(url('/safety')) ?>">Κέντρο Ασφάλειας</a>.</p></li>
            <li class="tile"><span class="tile__icon" aria-hidden="true">⭐</span><h3>Επιλεγμένες διαδρομές και προκλήσεις</h3><p>Η ομάδα του CITYROVA διαλέγει επιλεγμένες διαδρομές και τρέχει προκλήσεις στις πόλεις. Ξέρεις μια διαδρομή που πρέπει να περπατήσει η πόλη σου ή θέλεις να κάνουμε μαζί μια πρόκληση; Γράψε μας στο <a href="mailto:<?= e($support) ?>"><?= e($support) ?></a>.</p></li>
        </ul>
    </div>
</section>
