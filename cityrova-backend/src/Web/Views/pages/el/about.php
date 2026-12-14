<?php
require __DIR__ . '/../../site/_home_media.php';
$support = config('app.support_email');
?>
<section class="panel panel--pink page-hero" aria-labelledby="page-title">
    <div class="panel__inner split">
        <div>
            <h1 id="page-title">Σχετικά με το CITYROVA</h1>
            <p class="lede">Πιστεύουμε ότι μια βόλτα είναι καλύτερη με παρέα. Το CITYROVA κάνει εύκολο να πεις «πάμε;» και να βρεις ανθρώπους που περπατούν στην πόλη σου.</p>
        </div>
        <div class="about-mark">
            <div class="about-mark__tile"><?= brand_mark('light', 'about-mark__svg') ?></div>
            <p class="sticker sticker--lemon about-mark__word about-mark__word--1" aria-hidden="true">🚶 Περπάτα.</p>
            <p class="sticker about-mark__word about-mark__word--2" aria-hidden="true">🔎 Ανακάλυψε.</p>
            <p class="sticker sticker--mint about-mark__word about-mark__word--3" aria-hidden="true">🤝 Συνδέσου.</p>
            <p class="about-mark__caption">Το λογότυπό μας: δύο μονοπάτια από δύο σπίτια που συναντιούνται και γίνονται μία βόλτα.</p>
        </div>
    </div>
</section>

<section class="panel panel--sky" aria-labelledby="why-title">
    <div class="panel__inner split">
        <div class="collage collage--solo">
            <figure class="snap"><?= $photo('28134946', 'Τέσσερις φίλοι περπατούν δίπλα στη θάλασσα με το χρυσό φως του δειλινού, κάτω από έναν ψηλό βράχο.') ?></figure>
            <figure class="snap snap--round snap--mini"><?= $photo('8972326', 'Ένα ηλικιωμένο ζευγάρι περπατά αγκαζέ και κουβεντιάζει σε ένα πεζοδρόμιο της πόλης.', true, '240px') ?></figure>
            <p class="sticker sticker--pink sticker--a" aria-hidden="true">Πάμε;</p>
        </div>
        <div>
            <h2 id="why-title">Γιατί το φτιάξαμε.</h2>
            <p class="lede">Το περπάτημα είναι ο πιο απλός τρόπος να βγεις, να καθαρίσει το μυαλό σου και να δεις την πόλη σου.</p>
            <p>Οι εφαρμογές γυμναστικής μετρούν βήματα και χιλιόμετρα. Εμείς θέλαμε μια εφαρμογή για τους ανθρώπους με τους οποίους περπατάς: μια βόλτα της τελευταίας στιγμής με φίλους, μια ομαδική βόλτα με γείτονες, ένα club που περπατά κάθε πρωί δίπλα στη θάλασσα.</p>
        </div>
    </div>
</section>

<section class="panel panel--lemon" aria-labelledby="care-title">
    <div class="panel__inner">
        <div class="section-head">
            <h2 id="care-title">Τι μας νοιάζει.</h2>
        </div>
        <ul class="tiles tiles--two">
            <li class="tile"><span class="tile__icon" aria-hidden="true">🔒</span><h3>Ιδιωτικότητα από την αρχή</h3><p>Μια εφαρμογή περπατήματος ξέρει πού περπατάς, γι’ αυτό η τοποθεσία σου μένει δική σου. Το προφίλ σου είναι ιδιωτικό από προεπιλογή, οι διαδρομές σου είναι ιδιωτικές μέχρι να τις μοιραστείς, και κανείς δεν βλέπει πού είσαι τώρα.</p></li>
            <li class="tile"><span class="tile__icon" aria-hidden="true">🧑‍🤝‍🧑</span><h3>Αληθινοί άνθρωποι, αληθινά μέρη</h3><p>Το CITYROVA είναι για ενήλικες που θέλουν να περπατήσουν μαζί, όχι να σκρολάρουν μόνοι.</p></li>
            <li class="tile"><span class="tile__icon" aria-hidden="true">🙅</span><h3>Τα δεδομένα σου δεν πωλούνται</h3><p>Δεν πουλάμε προσωπικά δεδομένα και δεν τα χρησιμοποιούμε για στοχευμένη διαφήμιση.</p></li>
            <li class="tile"><span class="tile__icon" aria-hidden="true">🌍</span><h3>Όλη η Ευρώπη</h3><p>Περισσότερες από 1.100 πόλεις στην ΕΕ, τον ΕΟΧ, την Ελβετία και το Ηνωμένο Βασίλειο, στα ελληνικά και στα αγγλικά.</p></li>
        </ul>
    </div>
</section>

<section class="panel panel--mint" id="contact" aria-labelledby="contact-title">
    <div class="panel__inner">
        <div class="mail-card">
            <p class="sticker sticker--pink mail-card__sticker" aria-hidden="true">👋 Πες ένα γεια</p>
            <span class="mail-card__icon" aria-hidden="true">✉️</span>
            <div>
                <h2 id="contact-title">Επικοινωνία</h2>
                <p>Για ερωτήσεις, ιδέες, συνεργασίες, τον Τύπο ή για να προσθέσουμε την πόλη σου, γράψε μας στο <a href="mailto:<?= e($support) ?>"><?= e($support) ?></a>. Για επείγοντα θέματα ασφάλειας, χρησιμοποίησε την ίδια διεύθυνση και δες το <a href="<?= e(url('/safety')) ?>">Κέντρο Ασφάλειας</a>.</p>
                <p class="mail-card__legal">Υπεύθυνος λειτουργίας: <?= e(config('app.legal_entity')) ?>. Διάβασε την <a href="<?= e(url('/privacy')) ?>">Πολιτική Απορρήτου</a> και τους <a href="<?= e(url('/terms')) ?>">Όρους Χρήσης</a>.</p>
            </div>
        </div>
    </div>
</section>
