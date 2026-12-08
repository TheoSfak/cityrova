<?php
require __DIR__ . '/../../site/_home_media.php';
$support = config('app.support_email');
?>
<section class="panel panel--ink page-hero" aria-labelledby="page-title">
    <div class="panel__inner split">
        <div>
            <h1 id="page-title">Κέντρο Ασφάλειας</h1>
            <p class="lede">Περπατάμε μαζί, αλλά με ασφάλεια. Εδώ θα βρεις τα εργαλεία που σε προστατεύουν μέσα στο CITYROVA και μερικές απλές συμβουλές για όταν συναντάς νέους ανθρώπους.</p>
            <div class="sos">
                <strong>112</strong>
                <p>Σε κίνδυνο, κάλεσε το 112, τον αριθμό έκτακτης ανάγκης σε όλη την Ευρώπη.</p>
            </div>
        </div>
        <div class="phone-pair">
            <figure class="phone"><?= $screen('10_safety', 'Το Κέντρο Ασφάλειας στην εφαρμογή: μια ζώνη απορρήτου γύρω από το σπίτι, άτομα σε σίγαση και μπλοκαρισμένα.', false) ?></figure>
            <figure class="phone"><?= $screen('5_walk', 'Μια καταγεγραμμένη βόλτα: τις γκρι άκρες της διαδρομής τις βλέπεις μόνο εσύ, το ροζ κομμάτι μπορεί να κοινοποιηθεί.', false) ?></figure>
            <p class="sticker sticker--lemon sticker--a" aria-hidden="true">🏠 Ζώνες απορρήτου</p>
            <p class="sticker sticker--pink sticker--b" aria-hidden="true">✂️ Κομμένες άκρες</p>
        </div>
    </div>
</section>

<section class="panel panel--mint" aria-labelledby="location-title">
    <div class="panel__inner">
        <div class="section-head">
            <h2 id="location-title">Η τοποθεσία σου μένει δική σου.</h2>
        </div>
        <ul class="tiles tiles--two">
            <li class="tile"><span class="tile__icon" aria-hidden="true">🏠</span><h3>Ζώνες απορρήτου</h3><p>Όρισε το σπίτι, τη δουλειά ή όποιο άλλο σημείο θέλεις. Τα τμήματα διαδρομής μέσα σε αυτές τις ζώνες δεν εμφανίζονται ποτέ σε άλλους.</p></li>
            <li class="tile"><span class="tile__icon" aria-hidden="true">✂️</span><h3>Κρυφή αρχή και τέλος</h3><p>Σε κάθε κοινοποιημένη διαδρομή, η αρχή και το τέλος κόβονται αυτόματα.</p></li>
            <li class="tile"><span class="tile__icon" aria-hidden="true">📍</span><h3>Κανένα live στίγμα, εκτός αν το θέλεις</h3><p>Οι buddies σου βλέπουν μόνο ότι περπατάς. Αν θέλεις να σε «συνοδεύει» κάποιος, π.χ. σε βραδινή βόλτα, άνοιξε την κοινοποίηση ζωντανής τοποθεσίας σε αυτή τη βόλτα και διάλεξε ποιοι buddies σε βλέπουν. Σταματά με ένα πάτημα και κλείνει μόνη της στο τέλος της βόλτας. Μέσα στις ζώνες απορρήτου σου δεν φαίνεσαι.</p></li>
            <li class="tile"><span class="tile__icon" aria-hidden="true">🧼</span><h3>Καθαρές φωτογραφίες</h3><p>Αφαιρούμε τις συντεταγμένες GPS και τα υπόλοιπα μεταδεδομένα από κάθε φωτογραφία.</p></li>
        </ul>
    </div>
</section>

<section class="panel panel--blush" aria-labelledby="people-title">
    <div class="panel__inner">
        <div class="section-head">
            <h2 id="people-title">Ποιος σε βλέπει και ποιος σου μιλά.</h2>
            <p class="sticker sticker--lemon section-head__sticker" aria-hidden="true">🔒 Ιδιωτικό από την αρχή</p>
        </div>
        <ul class="tiles">
            <li class="tile"><span class="tile__icon" aria-hidden="true">🙈</span><h3>Ιδιωτικό προφίλ</h3><p>Το προφίλ σου είναι ιδιωτικό από προεπιλογή. Εγκρίνεις εσύ ποιος σε ακολουθεί.</p></li>
            <li class="tile"><span class="tile__icon" aria-hidden="true">⛔</span><h3>Αποκλεισμός</h3><p>Όταν αποκλείεις κάποιον, δεν βλέπει το προφίλ, τα posts και τις βόλτες σου και δεν μπορεί να σου στείλει μηνύματα ή προσκλήσεις. Ο αποκλεισμός υπερισχύει κάθε άλλης σχέσης.</p></li>
            <li class="tile"><span class="tile__icon" aria-hidden="true">💬</span><h3>Ποιος σου στέλνει μηνύματα</h3><p>Από προεπιλογή μόνο οι Walking Buddies σου. Μπορείς να το αλλάξεις σε «άτομα που ακολουθώ» ή «κανείς», και να σιγάσεις μια συνομιλία.</p></li>
            <li class="tile"><span class="tile__icon" aria-hidden="true">🔕</span><h3>Σίγαση</h3><p>Κρύψε κάποιον από το feed σου χωρίς να το μάθει.</p></li>
            <li class="tile"><span class="tile__icon" aria-hidden="true">🚩</span><h3>Αναφορά</h3><p>Στην εφαρμογή, ανέφερε προφίλ, ανάρτηση, club, ομαδική βόλτα, διαδρομή, πρόκληση ή μήνυμα με το κουμπί «Αναφορά» (στις αναρτήσεις, από το μενού «⋯»). Η ομάδα συντονισμού ελέγχει κάθε αναφορά.</p></li>
        </ul>
    </div>
</section>

<section class="panel panel--lemon" aria-labelledby="meet-title">
    <div class="panel__inner split">
        <div class="collage collage--solo">
            <figure class="snap"><?= $photo('1615815', 'Κόσμος διασχίζει μια πολυσύχναστη, πολύχρωμη πλατεία της πόλης μέρα μεσημέρι.') ?></figure>
            <p class="sticker sticker--pink sticker--a" aria-hidden="true">👋 Χάρηκα!</p>
        </div>
        <div>
            <h2 id="meet-title">Όταν συναντάς νέους ανθρώπους.</h2>
            <p class="lede">Πριν από την πρώτη σου ομαδική βόλτα με αγνώστους, η εφαρμογή θα σου θυμίσει τα παρακάτω.</p>
            <ul class="check-list">
                <li>Συναντηθείτε σε δημόσιο, πολυσύχναστο σημείο. Το σημείο συνάντησης μιας ομαδικής βόλτας δεν μπορεί να είναι κατοικία.</li>
                <li>Πες σε κάποιον δικό σου άνθρωπο πού θα είσαι και πότε θα γυρίσεις.</li>
                <li>Μη μοιράζεσαι τη διεύθυνσή σου, το τηλέφωνό σου ή οικονομικά στοιχεία.</li>
                <li>Εμπιστέψου το ένστικτό σου. Μπορείς να αποχωρήσεις από μια βόλτα οποιαδήποτε στιγμή.</li>
                <li>Σε κίνδυνο, κάλεσε το <strong>112</strong>.</li>
            </ul>
        </div>
    </div>
</section>

<section class="panel panel--mint" aria-labelledby="data-title">
    <div class="panel__inner">
        <div class="section-head">
            <h2 id="data-title">Τα δεδομένα σου.</h2>
        </div>
        <ul class="tiles tiles--two">
            <li class="tile"><span class="tile__icon" aria-hidden="true">📦</span><h3>Εξαγωγή δεδομένων</h3><p>Ζήτησε αντίγραφο των δεδομένων σου από την εφαρμογή.</p></li>
            <li class="tile"><span class="tile__icon" aria-hidden="true">🗑️</span><h3>Διαγραφή λογαριασμού</h3><p>Από την εφαρμογή ή από τη σελίδα <a href="<?= e(url('/account-deletion')) ?>">Διαγραφή λογαριασμού</a>.</p></li>
        </ul>
        <div class="mail-card mail-card--after">
            <p class="sticker sticker--pink mail-card__sticker" aria-hidden="true">🛟 Είμαστε εδώ</p>
            <span class="mail-card__icon" aria-hidden="true">✉️</span>
            <div>
                <h2>Επικοινωνία</h2>
                <p>Για επείγοντα θέματα ασφάλειας γράψε μας στο <a href="mailto:<?= e($support) ?>"><?= e($support) ?></a>.</p>
            </div>
        </div>
    </div>
</section>
