<?php
/** @var string $playUrl */
/** @var string $qrSvg */
require __DIR__ . '/../_home_media.php';
$playIcon = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 2.8v18.4c0 .5.5.8.9.6l10.4-9.8L4.9 2.2c-.4-.2-.9.1-.9.6Z" fill="currentColor"/><path d="m15.3 12 3 2.8 2.9-1.6c.7-.4.7-1.4 0-1.8L18.3 9.8 15.3 12Z" fill="#F2C230"/></svg>';
?>
<section class="panel panel--lemon hero" aria-labelledby="hero-title">
    <?= $trail() ?>
    <div class="panel__inner split">
        <div class="hero__copy">
            <h1 class="hero__ask" id="hero-title">Πάμε μια βόλτα;</h1>
            <p class="sticker sticker--pink hero__answer" aria-hidden="true">Μέσα!</p>
            <p class="lede">
                Το CITYROVA είναι το κοινωνικό δίκτυο όσων περπατούν. Φώναξε την παρέα σου για μια βόλτα της
                τελευταίας στιγμής, μοιράσου τις διαδρομές και τις στιγμές σου και βρες ομαδικές βόλτες στη γειτονιά σου.
            </p>
            <div class="get-app">
                <a class="play-button" href="<?= e($playUrl) ?>">
                    <?= $playIcon ?>
                    <span><small>Διαθέσιμο στο</small> Google Play</span>
                </a>
                <?= \Cityrova\Core\View::partial('site/_open_web') ?>
                <figure class="get-app__qr">
                    <?= $qrSvg ?>
                    <figcaption>Σκάναρε με το κινητό σου για να το κατεβάσεις.</figcaption>
                </figure>
            </div>
            <p class="hero__note">Για κινητά Android, στα ελληνικά και στα αγγλικά. Μόνο για ενήλικες 18+.</p>
        </div>

        <div class="hero__stage">
            <div class="collage">
                <figure class="snap"><?= $photo('5560293', 'Τρεις φίλοι με χρωματιστά ρούχα κοιτάζουν τα κινητά τους μπροστά σε έναν τοίχο με γκράφιτι.', false, '(max-width: 900px) 92vw, 640px') ?></figure>
                <figure class="phone"><?= $screen('1_feed', 'Η ροή του CITYROVA: μια πρόσκληση «Πάμε μια βόλτα;» με τις απαντήσεις «Μέσα!» και «Ίσως», και το μπίνγκο της εβδομάδας.', false) ?></figure>
                <p class="sticker sticker--count" aria-hidden="true">3 φίλοι είπαν «Μέσα!»</p>
                <p class="sticker sticker--lemon sticker--live" aria-hidden="true"><span class="live-dot"></span>Η Ελένη περπατάει τώρα</p>
            </div>
        </div>
    </div>
</section>

<div class="vibes">
    <div class="vibes__inner">
        <p class="vibes__label">Κάθε στιγμή μιας βόλτας έχει το vibe της:</p>
        <ul class="vibes__list">
            <li>☕ Βόλτα για καφέ</li>
            <li>🌅 Ηλιοβασίλεμα</li>
            <li>🐕 Με τον σκύλο</li>
            <li>📷 Κυνήγι φωτογραφιών</li>
            <li>💬 Κουβέντα</li>
            <li>🌊 Αύρα της θάλασσας</li>
            <li>🌃 Φώτα της πόλης</li>
            <li>🌿 Φύση</li>
        </ul>
    </div>
</div>

<section class="panel panel--plain walkthrough" aria-labelledby="walk-title">
    <div class="panel__inner split">
        <div class="walkthrough__photo">
            <figure class="snap snap--arch"><?= $photo('5588358', 'Δύο φίλες γελάνε κοιτάζοντας μαζί ένα κίτρινο κινητό.') ?></figure>
            <p class="sticker sticker--mint" aria-hidden="true">👏 Μπράβο!</p>
        </div>
        <div>
            <h2 id="walk-title">Από το «πάμε;» μέχρι τη φωτογραφία της παρέας.</h2>
            <p class="lede">Δεν χρειάζεται να το κανονίσετε από μέρες. Έτσι γίνεται μια βόλτα με το CITYROVA:</p>
            <ol class="steps">
                <li>
                    <h3>Ρίχνεις την ιδέα</h3>
                    <p>Πατάς «Πάμε μια βόλτα;», γράφεις πού και πότε, και η πρόσκληση πάει στους Walking Buddies σου. Λήγει μόνη της, οπότε δεν μένει να κρέμεται.</p>
                </li>
                <li>
                    <h3>Η παρέα λέει «Μέσα!»</h3>
                    <p>Οι φίλοι σου απαντούν «Μέσα!» ή «Ίσως» και τα κανονίζετε σε μια σύντομη συνομιλία. Με ένα πάτημα: «Φέρε μου έναν καφέ!»</p>
                </li>
                <li>
                    <h3>Περπατάτε</h3>
                    <p>Πατάς «Βόλτα» και το GPS καταγράφει απόσταση, χρόνο και διαδρομή. Οι buddies σου βλέπουν ότι περπατάς, όχι πού, και σου στέλνουν Live Cheers: Μπράβο, Πάμε, Φωτιά ή Καρδιά.</p>
                </li>
                <li>
                    <h3>Κρατάτε τη στιγμή</h3>
                    <p>Βάζεις φωτογραφίες και σημειώσεις πάνω στη διαδρομή, κάνεις tag την παρέα σου και η βόλτα γίνεται ένα κοινό post με κοινό άλμπουμ.</p>
                </li>
            </ol>
            <p class="buddies-note">
                <strong>Walking Buddies:</strong> όταν ακολουθείτε ο ένας τον άλλον γίνεστε buddies. Τότε μπορείτε να
                στέλνετε ο ένας στον άλλον προσκλήσεις για βόλτα και Live Cheers. Και εσύ ορίζεις ποιος μπορεί να σου στείλει μήνυμα.
            </p>
        </div>
    </div>
</section>

<section class="panel panel--sea feature" aria-labelledby="groups-title">
    <?= $sideCurve('right') ?>
    <div class="panel__inner split">
        <div class="collage">
            <figure class="snap"><?= $photo('6147271', 'Τρεις φίλοι περπατούν σε ένα πεζοδρόμιο της πόλης, ο ένας κοιτάζει το κινητό του.') ?></figure>
            <figure class="phone phone--second"><?= $screen('6_club', 'Η σελίδα ενός Walking Club με τα μέλη του και τις επόμενες βόλτες.') ?></figure>
            <figure class="phone"><?= $screen('2_groupwalk', 'Μια ομαδική βόλτα στην εφαρμογή: ώρα, θέσεις, διάρκεια, απόσταση και το κουμπί «Συμμετέχω».') ?></figure>
            <p class="sticker sticker--lemon" aria-hidden="true">11 από 20 θέσεις</p>
        </div>
        <div>
            <h2 id="groups-title">Θέλεις περισσότερη παρέα; Υπάρχουν ομαδικές βόλτες.</h2>
            <p class="lede">Κάποιος οργανώνει, οι υπόλοιποι απλώς έρχονται. Είναι ο πιο εύκολος τρόπος να γνωρίσεις κόσμο στην πόλη σου.</p>
            <div class="feature__more">
                <div>
                    <h3>Ομαδικές βόλτες</h3>
                    <p>Κάθε ομαδική βόλτα έχει ώρα, σημείο συνάντησης, ρυθμό, απόσταση και συγκεκριμένες θέσεις. Πατάς «Συμμετέχω» και, μόλις εγκριθείς, μπαίνεις στη συνομιλία της βόλτας. Το ακριβές σημείο συνάντησης το βλέπουν μόνο όσοι έρχονται, και η συνομιλία κλείνει 48 ώρες μετά τη βόλτα.</p>
                </div>
                <div>
                    <h3>Walking Clubs</h3>
                    <p>Κοινότητες γειτονιάς και ενδιαφερόντων, με δικό τους feed και δικές τους βόλτες: οι πρωινοί της παραλίας, όσοι βγάζουν βόλτα τον σκύλο, όσοι κυνηγούν ηλιοβασιλέματα. Μπες σε ένα club ή φτιάξε το δικό σου, ανοιχτό ή ιδιωτικό.</p>
                </div>
            </div>
        </div>
    </div>
</section>

<section class="panel panel--plain feature" aria-labelledby="record-title">
    <?= $sideCurve('left') ?>
    <div class="panel__inner split split--flip">
        <div class="collage">
            <figure class="snap"><?= $photo('5896446', 'Δύο κορίτσια σταματούν στο πεζοδρόμιο για να δουν κάτι στο κινητό.') ?></figure>
            <figure class="phone"><?= $screen('5_walk', 'Μια βόλτα στην εφαρμογή: η διαδρομή, η απόσταση, ο χρόνος και ο ρυθμός.') ?></figure>
            <p class="sticker sticker--pink" aria-hidden="true">🏅 Πρώτη βόλτα!</p>
        </div>
        <div>
            <h2 id="record-title">Κάθε βόλτα μετράει. Και μένει δική σου.</h2>
            <p class="lede">
                Το GPS καταγράφει απόσταση, χρόνο, ρυθμό και τη διαδρομή πάνω στον χάρτη. Η βόλτα μένει ιδιωτική
                μέχρι να πατήσεις εσύ «Δημοσίευση στη ροή», και ακόμα και τότε η αρχή και το τέλος της κόβονται.
            </p>
            <div class="feature__more">
                <div>
                    <h3>Στιγμές</h3>
                    <p>Φωτογραφίες και σύντομες σημειώσεις στο σημείο της διαδρομής όπου τις τράβηξες, καθεμία με το vibe της.</p>
                </div>
                <div>
                    <h3>Story Card</h3>
                    <p>Μια εικόνα με τη διαδρομή, τις στιγμές και την παρέα σου, στο σωστό μέγεθος για τα stories σου.</p>
                </div>
                <div>
                    <h3>Φωνητικός προπονητής και χάρτης</h3>
                    <p>Σου λέει απόσταση, χρόνο και ρυθμό όσο περπατάς, και με την οθόνη κλειστή, ενώ ο χάρτης δείχνει τη γραμμή σου. Μετράει μόνο το περπάτημα.</p>
                </div>
                <div>
                    <h3>Πόντοι, επιτεύγματα, προκλήσεις</h3>
                    <p>Μαζεύεις πόντους για όσα περπατάς, μόνος ή με παρέα, ξεκλειδώνεις επιτεύγματα όπως η πρώτη σου ομαδική βόλτα και μπαίνεις σε προκλήσεις.</p>
                </div>
            </div>
        </div>
    </div>
</section>

<section class="panel panel--blush feature" aria-labelledby="discover-title">
    <?= $sideCurve('right') ?>
    <div class="panel__inner split">
        <div class="collage">
            <figure class="snap"><?= $photo('5225107', 'Ένα ζευγάρι σε ένα πάρκο δείχνει κάτι μακριά, με το κινητό στο χέρι.') ?></figure>
            <figure class="phone phone--second"><?= $screen('3_discover', 'Η οθόνη Ανακάλυψη: αναζήτηση ανθρώπων και οι επόμενες ομαδικές βόλτες.') ?></figure>
            <figure class="phone"><?= $screen('4_map', 'Ο χάρτης της πόλης με εξάγωνα που δείχνουν πού περπατάει ο κόσμος.') ?></figure>
            <p class="sticker sticker--mint" aria-hidden="true">📍 Πού πάμε σήμερα;</p>
        </div>
        <div>
            <h2 id="discover-title">Δες πού περπατάει η πόλη σου.</h2>
            <p class="lede">
                Ο χάρτης της πόλης δείχνει τις γειτονιές που γεμίζουν κόσμο, για να βρεις νέα μέρη για βόλτα.
                Δείχνει μόνο περιοχές όπου περπάτησαν τουλάχιστον 5 άτομα, με καθυστέρηση 24 ωρών, ποτέ τη διαδρομή κάποιου.
            </p>
            <div class="feature__more">
                <div>
                    <h3>Ανακάλυψη</h3>
                    <p>Οι επόμενες ομαδικές βόλτες, τα Walking Clubs της πόλης σου και επιλεγμένες διαδρομές σε ένα σημείο. Βρίσκεις και φίλους με το όνομα ή το @username τους.</p>
                </div>
                <div>
                    <h3>Παίξε με την πόλη σου</h3>
                    <p>Καθάρισε την ομίχλη από τους δρόμους που περπατάς, μάζεψε κάρτες για τα αξιοθέατα, παίξε το μπίνγκο της εβδομάδας και πιάστε έναν στόχο μαζί σε ένα squad.</p>
                </div>
                <div>
                    <h3>Ρίξε μια ματιά από εδώ</h3>
                    <p>Ο χάρτης και οι επιλεγμένες διαδρομές φαίνονται και χωρίς την εφαρμογή, στη σελίδα <a href="<?= e(url('/explore')) ?>">Πόλεις</a>.</p>
                </div>
            </div>
        </div>
    </div>
</section>

<section class="panel panel--ink privacy" aria-labelledby="privacy-title">
    <?= $sideCurve('left') ?>
    <div class="panel__inner split split--flip">
        <figure class="snap snap--round"><?= $photo('5560299', 'Δύο φίλοι κάθονται σε ένα παγκάκι στο πάρκο και κοιτάζουν τα κινητά τους.') ?></figure>
        <div>
            <h2 id="privacy-title">Η τοποθεσία σου μένει δική σου.</h2>
            <p class="lede">Μια εφαρμογή για βόλτες ξέρει πού περπατάς. Γι' αυτό το απόρρητο είναι ρυθμισμένο από την αρχή, χωρίς να χρειαστεί να ψάξεις ρυθμίσεις.</p>
            <ul class="privacy-points">
                <li><strong>Κανείς δεν βλέπει πού είσαι τώρα.</strong> Δεν υπάρχει δημόσιο live στίγμα. Μόνο σε μια βόλτα που το ανοίγεις εσύ, οι buddies που διαλέγεις βλέπουν πού βρίσκεσαι, και η κοινοποίηση σταματά μόλις τελειώσει η βόλτα.</li>
                <li><strong>Οι διαδρομές σου είναι ιδιωτικές</strong> μέχρι να πατήσεις εσύ «Δημοσίευση στη ροή».</li>
                <li><strong>Το σπίτι σου δεν φαίνεται.</strong> Η αρχή και το τέλος κάθε διαδρομής κόβονται αυτόματα, και μπορείς να ορίσεις ζώνες απορρήτου.</li>
                <li><strong>Ο χάρτης της πόλης είναι συλλογικός.</strong> Μόνο περιοχές με τουλάχιστον 5 άτομα, 24 ώρες μετά, χωρίς ατομικές διαδρομές.</li>
                <li><strong>Οι φωτογραφίες καθαρίζονται.</strong> Αφαιρούμε τα κρυφά δεδομένα τοποθεσίας από κάθε φωτογραφία που ανεβάζεις.</li>
                <li><strong>Εσύ αποφασίζεις ποιος σε βλέπει.</strong> Ιδιωτικό προφίλ, σίγαση, αποκλεισμός και αναφορά, όλα μέσα στην εφαρμογή.</li>
            </ul>
            <p class="privacy__more"><a href="<?= e(url('/safety')) ?>">Δες πώς σε προστατεύουμε στο Κέντρο Ασφάλειας</a></p>
        </div>
    </div>
</section>

<section class="panel panel--plain faq" aria-labelledby="faq-title">
    <div class="panel__inner faq__inner">
        <h2 id="faq-title">Πριν το κατεβάσεις</h2>
        <details>
            <summary>Σε ποια κινητά δουλεύει;</summary>
            <p>Σε κινητά Android 8.0 και νεότερα, από το Google Play. Από iPhone, tablet ή υπολογιστή μπαίνεις στον ίδιο λογαριασμό στο <a href="<?= e(url('/app')) ?>">cityrova.gr/app</a>, με όλα εκτός από την καταγραφή βόλτας.</p>
        </details>
        <details>
            <summary>Χρειάζεται να έχω ήδη παρέα;</summary>
            <p>Όχι. Μπορείς να καταγράφεις τις βόλτες σου μόνος, να μπεις σε μια ομαδική βόλτα ή σε ένα Walking Club και να γνωρίσεις κόσμο εκεί.</p>
        </details>
        <details>
            <summary>Ποιος βλέπει πού βρίσκομαι;</summary>
            <p>Κανείς, εκτός αν το ανοίξεις εσύ σε μια βόλτα, και τότε μόνο οι buddies που διαλέγεις, μέχρι να τελειώσει η βόλτα. Η τοποθεσία στο παρασκήνιο χρησιμοποιείται μόνο όσο καταγράφεις μια βόλτα που ξεκίνησες εσύ.</p>
        </details>
        <details>
            <summary>Ποιος μπορεί να γραφτεί;</summary>
            <p>Μόνο ενήλικες, 18 ετών και πάνω.</p>
        </details>
        <details>
            <summary>Σε ποιες χώρες είναι;</summary>
            <p>Σε όλη την Ευρώπη: στην ΕΕ, την Ισλανδία, το Λιχτενστάιν, τη Νορβηγία, την Ελβετία και το Ηνωμένο Βασίλειο, σε περισσότερες από 1.100 πόλεις. Διαλέγεις τη χώρα σου και μετά την πόλη σου.</p>
        </details>
        <details>
            <summary>Σε ποιες γλώσσες είναι;</summary>
            <p>Στα ελληνικά και στα αγγλικά. Η εφαρμογή ξεκινά στη γλώσσα του κινητού σου και την αλλάζεις όποτε θέλεις.</p>
        </details>
        <details>
            <summary>Πώς διαγράφω τον λογαριασμό μου;</summary>
            <p>Από το Κέντρο Ασφάλειας μέσα στην εφαρμογή ή από τη σελίδα <a href="<?= e(url('/account-deletion')) ?>">Διαγραφή λογαριασμού</a>. Από το Κέντρο Ασφάλειας κατεβάζεις και αντίγραφο των δεδομένων σου.</p>
        </details>
    </div>
</section>

<section class="panel panel--pink download" id="download" aria-labelledby="download-title">
    <?= $trail() ?>
    <div class="panel__inner">
        <div class="download__grid">
            <div>
                <h2 id="download-title">Η επόμενη βόλτα σου ψάχνει παρέα.</h2>
                <p class="lede">Κατέβασε το CITYROVA, κάνε follow τους φίλους σου και στείλε το πρώτο «Πάμε μια βόλτα;».</p>
                <a class="play-button" href="<?= e($playUrl) ?>">
                    <?= $playIcon ?>
                    <span><small>Διαθέσιμο στο</small> Google Play</span>
                </a>
                <?= \Cityrova\Core\View::partial('site/_open_web') ?>
            </div>
            <figure class="download__qr">
                <?= $qrSvg ?>
                <figcaption>Άνοιξε την κάμερα του κινητού σου και σκάναρε τον κωδικό.</figcaption>
            </figure>
        </div>
    </div>
</section>
