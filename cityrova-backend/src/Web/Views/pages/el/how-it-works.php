<?php require __DIR__ . '/../../site/_home_media.php'; ?>
<section class="panel panel--lemon page-hero" aria-labelledby="page-title">
    <div class="panel__inner split">
        <div>
            <h1 id="page-title">Πώς δουλεύει το CITYROVA</h1>
            <p class="lede">Το CITYROVA είναι το κοινωνικό δίκτυο για όσους περπατούν. Καλείς την παρέα σου για βόλτα, την καταγράφεις, κρατάς τις στιγμές της και βρίσκεις ομαδικές βόλτες και clubs στην πόλη σου, οπουδήποτε στην Ευρώπη.</p>
            <ul class="page-hero__stickers" aria-label="Με λίγα λόγια">
                <li class="sticker">🌍 1.100+ πόλεις</li>
                <li class="sticker sticker--pink">🔒 Ιδιωτικό από την αρχή</li>
                <li class="sticker sticker--mint">💸 Δωρεάν</li>
            </ul>
        </div>
        <div class="page-hero__stage">
            <div class="collage">
                <figure class="snap"><?= $photo('5560606', 'Πέντε φίλοι με χρωματιστά ρούχα περπατούν μαζί σε έναν δρόμο της πόλης.', false, '(max-width: 900px) 92vw, 600px') ?></figure>
                <figure class="phone"><?= $screen('1_feed', 'Η ροή του CITYROVA: μια πρόσκληση «Πάμε μια βόλτα;» από μια φίλη και το μπίνγκο της εβδομάδας.', false) ?></figure>
                <p class="sticker sticker--lemon sticker--a" aria-hidden="true">🚶 7 στάσεις, μία βόλτα</p>
            </div>
        </div>
    </div>
</section>

<section class="panel panel--mint" aria-labelledby="route-title">
    <div class="panel__inner">
        <div class="section-head section-head--center">
            <h2 id="route-title">Ακολούθησε τη διαδρομή.</h2>
            <p class="lede">Κάθε στάση είναι κάτι που κάνεις στην εφαρμογή, από την εγγραφή μέχρι το πρώτο σου επίτευγμα.</p>
        </div>
        <p class="route-start"><span class="sticker sticker--lemon">📍 Ξεκίνα εδώ</span></p>
        <ol class="route-steps">
            <li class="route-step">
                <span class="route-step__pin" aria-hidden="true"></span>
                <div class="route-step__card">
                    <h3>Διάλεξε χώρα και πόλη</h3>
                    <p>Όταν γράφεσαι, διαλέγεις τη χώρα σου και μετά την πόλη σου. Το CITYROVA λειτουργεί στις χώρες της ΕΕ και του ΕΟΧ, στην Ελβετία και στο Ηνωμένο Βασίλειο, σε περισσότερες από 1.100 πόλεις.</p>
                    <p>Η πόλη σου ορίζει τι βλέπεις πρώτα: ομαδικές βόλτες, clubs, τον χάρτη της πόλης και επιλεγμένες διαδρομές. Την αλλάζεις όποτε θέλεις από το προφίλ σου.</p>
                </div>
                <div class="route-step__media">
                    <figure class="phone"><?= $screen('3_discover', 'Ανακάλυψη: αναζήτηση ανθρώπων και οι επόμενες ομαδικές βόλτες της πόλης σου.') ?></figure>
                    <p class="sticker sticker--lemon" aria-hidden="true">🏙️ Πρώτα η πόλη σου</p>
                </div>
            </li>
            <li class="route-step">
                <span class="route-step__pin" aria-hidden="true"></span>
                <div class="route-step__card">
                    <h3>Βρες τους Walking Buddies σου</h3>
                    <p>Ψάξε φίλους με το όνομα ή το @username τους και ακολούθησέ τους. Όταν ακολουθείτε ο ένας τον άλλον, γίνεστε Walking Buddies.</p>
                    <p>Οι buddies στέλνουν ο ένας στον άλλον προσκλήσεις για βόλτα και Live Cheers, και εσύ ορίζεις ποιος μπορεί να σου στείλει μήνυμα.</p>
                </div>
                <div class="route-step__media route-step__media--wide">
                    <figure class="snap"><?= $photo('6147393', 'Τρεις φίλοι με καφέδες στο χέρι κουβεντιάζουν καθώς περπατούν σε ένα πάρκο.') ?></figure>
                    <p class="sticker sticker--pink" aria-hidden="true">🤝 Buddies!</p>
                </div>
            </li>
            <li class="route-step">
                <span class="route-step__pin" aria-hidden="true"></span>
                <div class="route-step__card">
                    <h3>Ρώτα «Πάμε μια βόλτα;»</h3>
                    <p>Γράφεις πού και πότε, και η πρόσκληση πάει στους buddies σου. Απαντούν «Μέσα!» ή «Ίσως» και τα κανονίζετε σε μια σύντομη συνομιλία.</p>
                    <p>Αν ένας φίλος σου περπατάει ήδη, πατάς «Έρχομαι κι εγώ» και του γράφεις. Εκείνος σου ζητά με ένα πάτημα «Φέρε μου έναν καφέ!».</p>
                    <p>Η πρόσκληση λήγει μόνη της, οπότε δεν μένει να κρέμεται.</p>
                </div>
                <div class="route-step__media">
                    <figure class="phone"><?= $screen('8_ping', 'Νέα πρόσκληση «Πάμε μια βόλτα;»: έτοιμες ιδέες με ένα πάτημα, ή γράφεις τη δική σου.') ?></figure>
                    <p class="sticker sticker--pink" aria-hidden="true">«Μέσα!»</p>
                </div>
            </li>
            <li class="route-step">
                <span class="route-step__pin" aria-hidden="true"></span>
                <div class="route-step__card">
                    <h3>Περπάτα και κατέγραψε</h3>
                    <p>Πατάς «Βόλτα» και το GPS καταγράφει απόσταση, χρόνο, ρυθμό και διαδρομή. Οι buddies σου βλέπουν ότι περπατάς, όχι πού είσαι, και σου στέλνουν Live Cheers.</p>
                    <p>Αν θέλεις κάποιος να σε «συνοδεύσει» ως το σπίτι σε μια βραδινή βόλτα, μπορείς να μοιραστείς τη ζωντανή τοποθεσία σου μόνο για εκείνη τη βόλτα, με τους buddies που διαλέγεις.</p>
                    <p>Όσο περπατάς, ο χάρτης της βόλτας δείχνει τη γραμμή σου και τις κάρτες γύρω σου, και ο φωνητικός προπονητής σου λέει πώς πας, και με την οθόνη κλειστή. Μετράει μόνο το περπάτημα: κομμάτια με όχημα ή ποδήλατο κόβονται.</p>
                </div>
                <div class="route-step__media">
                    <figure class="phone"><?= $screen('5_walk', 'Μια καταγεγραμμένη βόλτα: η διαδρομή, η απόσταση, ο χρόνος και ο ρυθμός. Τις γκρι άκρες τις βλέπεις μόνο εσύ.') ?></figure>
                    <p class="sticker sticker--mint" aria-hidden="true">👏 Live Cheers</p>
                </div>
            </li>
            <li class="route-step">
                <span class="route-step__pin" aria-hidden="true"></span>
                <div class="route-step__card">
                    <h3>Κράτα τη στιγμή</h3>
                    <p>Πρόσθεσε φωτογραφίες και σύντομες σημειώσεις πάνω στη διαδρομή, σημείωσε όσους περπάτησαν μαζί σου, και η βόλτα γίνεται μία κοινή ανάρτηση με κοινό άλμπουμ.</p>
                    <p>Η βόλτα μένει ιδιωτική μέχρι να πατήσεις «Δημοσίευση στη ροή», και ακόμα και τότε η αρχή και το τέλος της διαδρομής κόβονται. Η Story Card βάζει τη διαδρομή, τις στιγμές και την παρέα σου σε μία εικόνα για τις ιστορίες σου.</p>
                </div>
                <div class="route-step__media route-step__media--wide">
                    <figure class="snap"><?= $photo('1072841', 'Τέσσερις φίλοι περπατούν χέρι χέρι στην ακτή το ηλιοβασίλεμα.') ?></figure>
                    <p class="sticker sticker--lemon" aria-hidden="true">📸 Κοινό άλμπουμ</p>
                </div>
            </li>
            <li class="route-step">
                <span class="route-step__pin" aria-hidden="true"></span>
                <div class="route-step__card">
                    <h3>Γνώρισε περισσότερο κόσμο</h3>
                    <ul class="mini-list">
                        <li><span aria-hidden="true">👟</span><p><strong>Ομαδικές βόλτες.</strong> Κάποιος οργανώνει, οι υπόλοιποι απλώς έρχονται. Κάθε ομαδική βόλτα έχει ώρα, σημείο συνάντησης, ρυθμό, απόσταση και συγκεκριμένες θέσεις.</p></li>
                        <li><span aria-hidden="true">🏘️</span><p><strong>Walking Clubs.</strong> Κοινότητες γειτονιάς και ενδιαφερόντων με δική τους ροή και δικές τους βόλτες. Γίνε μέλος σε ένα ή <a href="<?= e(url('/organisers')) ?>">φτιάξε το δικό σου</a>.</p></li>
                        <li><span aria-hidden="true">🗺️</span><p><strong>Ο χάρτης της πόλης.</strong> Δείχνει ποιες γειτονιές γεμίζουν με κόσμο που περπατά. Μόνο περιοχές όπου περπάτησαν τουλάχιστον 5 άτομα, με 24 ώρες καθυστέρηση, και ποτέ η διαδρομή κάποιου.</p></li>
                        <li><span aria-hidden="true">⭐</span><p><strong>Επιλεγμένες διαδρομές.</strong> Διαδρομές που διάλεξε η ομάδα του CITYROVA, ανοιχτές σε όλους στη σελίδα <a href="<?= e(url('/explore')) ?>">Πόλεις</a>.</p></li>
                    </ul>
                </div>
                <div class="route-step__media">
                    <figure class="phone"><?= $screen('2_groupwalk', 'Μια ομαδική βόλτα: η ώρα, το σημείο συνάντησης, ο ρυθμός, η απόσταση και οι θέσεις που μένουν.') ?></figure>
                    <p class="sticker sticker--pink" aria-hidden="true">11 από 20 έρχονται</p>
                </div>
            </li>
            <li class="route-step">
                <span class="route-step__pin" aria-hidden="true"></span>
                <div class="route-step__card">
                    <h3>Παίξε με την πόλη σου</h3>
                    <ul class="mini-list">
                        <li><span aria-hidden="true">🌫️</span><p><strong>Η ομίχλη.</strong> Η πόλη σου ξεκινά σκεπασμένη και κάθε βόλτα καθαρίζει τους δρόμους που περπάτησες. Κάνε μια γειτονιά δική σου για τον μήνα. Ο χάρτης αυτός είναι ιδιωτικός.</p></li>
                        <li><span aria-hidden="true">🃏</span><p><strong>Κάρτες τόπων.</strong> Κάθε αξιοθέατο της πόλης είναι μια κάρτα: περπάτα κοντά του και μπαίνει στο άλμπουμ σου. Οι σπάνιες έχουν και την ιστορία τους.</p></li>
                        <li><span aria-hidden="true">🎯</span><p><strong>Το μπίνγκο της εβδομάδας.</strong> Κάθε Δευτέρα μια νέα κάρτα 3×3 με μικρές αποστολές, ίδια για όλους.</p></li>
                        <li><span aria-hidden="true">🛡️</span><p><strong>Squads.</strong> Μια μικρή παρέα με κοινό εβδομαδιαίο στόχο σε χιλιόμετρα, που τον πιάνετε μαζί.</p></li>
                    </ul>
                </div>
                <div class="route-step__media">
                    <figure class="phone"><?= $screen('4_map', 'Ο χάρτης της πόλης στην εφαρμογή.') ?></figure>
                    <p class="sticker sticker--lemon" aria-hidden="true">★ Σπάνια κάρτα!</p>
                </div>
            </li>
            <li class="route-step">
                <span class="route-step__pin" aria-hidden="true"></span>
                <div class="route-step__card">
                    <h3>Πόντοι, επιτεύγματα και προκλήσεις</h3>
                    <p>Κερδίζεις πόντους για το περπάτημα που κάνεις, μόνος ή με παρέα. Ξεκλειδώνεις επιτεύγματα, όπως η πρώτη σου ομαδική βόλτα, και παίρνεις μέρος σε προκλήσεις στην πόλη σου.</p>
                </div>
                <div class="route-step__media">
                    <figure class="phone"><?= $screen('7_points', 'Επιτεύγματα και πόντοι: οι πόντοι σου και τα επιτεύγματα που έχεις ξεκλειδώσει.') ?></figure>
                    <p class="sticker sticker--lemon" aria-hidden="true">🏅 Ξεκλειδώθηκε!</p>
                </div>
            </li>
        </ol>
        <p class="route-finish"><span class="sticker sticker--pink">🏁 Αυτό ήταν. Τα λέμε στον δρόμο!</span></p>
    </div>
</section>

<section class="panel panel--ink" aria-labelledby="privacy-title">
    <div class="panel__inner split">
        <div>
            <h2 id="privacy-title">Πρώτα η ιδιωτικότητά σου.</h2>
            <p class="lede">Μια εφαρμογή περπατήματος ξέρει πού περπατάς. Γι’ αυτό φτιάξαμε το CITYROVA ώστε αυτό να μένει σε σένα.</p>
            <ul class="check-list">
                <li><strong>Το προφίλ σου είναι ιδιωτικό από την αρχή.</strong> Εσύ εγκρίνεις ποιος σε ακολουθεί.</li>
                <li><strong>Κανείς δεν βλέπει πού είσαι.</strong> Οι buddies σου βλέπουν ότι περπατάς, όχι πού.</li>
                <li><strong>Οι διαδρομές σου είναι δικές σου</strong> μέχρι να αποφασίσεις να τις μοιραστείς, και η αρχή και το τέλος κόβονται πάντα.</li>
            </ul>
            <p class="privacy-cta"><a class="sticker sticker--lemon" href="<?= e(url('/safety')) ?>">🛡️ Δες πώς στο Κέντρο Ασφάλειας</a></p>
        </div>
        <div class="phone-pair">
            <p class="sticker sticker--pink sticker--a" aria-hidden="true">🔒 Εσύ αποφασίζεις</p>
            <figure class="phone"><?= $screen('10_safety', 'Το Κέντρο Ασφάλειας: ζώνες απορρήτου, άτομα σε σίγαση και μπλοκαρισμένα, τα δεδομένα σου και η διαγραφή λογαριασμού.') ?></figure>
            <figure class="phone"><?= $screen('4_map', 'Ο χάρτης της πόλης: γειτονιές χρωματισμένες ανάλογα με το πόσοι περπατούν εκεί, ποτέ η διαδρομή κάποιου.') ?></figure>
        </div>
    </div>
</section>
