<?php
require __DIR__ . '/../../site/_home_media.php';
$support = config('app.support_email');
?>
<section class="panel panel--mint page-hero" aria-labelledby="page-title">
    <div class="panel__inner split">
        <div>
            <h1 id="page-title">Βοήθεια</h1>
            <p class="lede">Απαντήσεις στις πιο συχνές ερωτήσεις. Δεν βρίσκεις τη δική σου; Γράψε μας στο <a href="mailto:<?= e($support) ?>"><?= e($support) ?></a>.</p>
            <ul class="topic-chips" aria-label="Θέματα">
                <li><a href="#start"><span aria-hidden="true">🚀</span> Για να ξεκινήσεις</a></li>
                <li><a href="#walks"><span aria-hidden="true">🚶</span> Βόλτες</a></li>
                <li><a href="#tours"><span aria-hidden="true">🎧</span> Ξεναγήσεις</a></li>
                <li><a href="#routes"><span aria-hidden="true">✏️</span> Διαδρομές</a></li>
                <li><a href="#people"><span aria-hidden="true">🤝</span> Άνθρωποι</a></li>
                <li><a href="#achievements"><span aria-hidden="true">🏅</span> Επιτεύγματα</a></li>
                <li><a href="#account"><span aria-hidden="true">⚙️</span> Ο λογαριασμός σου</a></li>
            </ul>
        </div>
        <div class="page-hero__stage">
            <div class="collage collage--solo">
                <figure class="snap snap--arch"><?= $photo('15141438', 'Άνθρωποι περπατούν σε ένα πέτρινο μονοπάτι ανάμεσα σε ελιές μια ηλιόλουστη μέρα.', false, '(max-width: 900px) 92vw, 560px') ?></figure>
                <p class="sticker sticker--pink sticker--a" aria-hidden="true">💬 Ρώτα μας ό,τι θες</p>
            </div>
        </div>
    </div>
</section>

<section class="panel panel--plain qa-panel" aria-label="Ερωτήσεις">
    <div class="panel__inner">
        <section class="qa-group" id="start" aria-labelledby="start-title">
            <div class="qa-group__head">
                <span class="tile__icon" aria-hidden="true">🚀</span>
                <h2 id="start-title">Για να ξεκινήσεις</h2>
                <p>Κινητά, χώρες, πόλεις, γλώσσες και κόστος.</p>
            </div>
            <div class="faq">
            <details>
                <summary>Σε ποια κινητά δουλεύει;</summary>
                <p>Σε κινητά Android με Android 8.0 ή νεότερο, από το Google Play. Εφαρμογή για iPhone δεν υπάρχει ακόμα.</p>
            </details>
            <details>
                <summary>Σε ποιες χώρες είναι;</summary>
                <p>Σε όλη την Ευρώπη: στις 27 χώρες της ΕΕ, στην Ισλανδία, το Λιχτενστάιν και τη Νορβηγία, στην Ελβετία και στο Ηνωμένο Βασίλειο, με περισσότερες από 1.100 πόλεις. Δες τες όλες στη σελίδα <a href="<?= e(url('/explore')) ?>">Πόλεις</a>.</p>
            </details>
            <details>
                <summary>Η πόλη μου δεν είναι στη λίστα. Τι κάνω;</summary>
                <p>Διάλεξε προς το παρόν την πιο κοντινή πόλη και γράψε μας στο <a href="mailto:<?= e($support) ?>"><?= e($support) ?></a> με το όνομα της πόλης και τη χώρα σου. Προσθέτουμε πόλεις τακτικά.</p>
            </details>
            <details>
                <summary>Ποιος μπορεί να γραφτεί;</summary>
                <p>Μόνο ενήλικες, 18 ετών και άνω.</p>
            </details>
            <details>
                <summary>Σε ποιες γλώσσες είναι;</summary>
                <p>Στα ελληνικά και στα αγγλικά. Η εφαρμογή ξεκινά στη γλώσσα του κινητού σου και την αλλάζεις όποτε θέλεις.</p>
            </details>
            <details>
                <summary>Κοστίζει κάτι;</summary>
                <p>Όχι. Το CITYROVA είναι δωρεάν.</p>
            </details>
            </div>
        </section>
        <section class="qa-group" id="walks" aria-labelledby="walks-title">
            <div class="qa-group__head">
                <span class="tile__icon" aria-hidden="true">🚶</span>
                <h2 id="walks-title">Βόλτες</h2>
                <p>Καταγραφή, ποιος βλέπει τις βόλτες σου, ομαδικές βόλτες.</p>
            </div>
            <div class="faq">
            <details>
                <summary>Πώς καταγράφω μια βόλτα;</summary>
                <p>Πατάς «Βόλτα». Το GPS καταγράφει απόσταση, χρόνο, ρυθμό και διαδρομή μέχρι να σταματήσεις. Η τοποθεσία στο παρασκήνιο χρησιμοποιείται μόνο όσο καταγράφεις μια βόλτα που ξεκίνησες εσύ.</p>
            </details>
            <details>
                <summary>Ποιος βλέπει τις βόλτες μου;</summary>
                <p>Κανείς, μέχρι να πατήσεις «Δημοσίευση στη ροή». Ακόμα και τότε η αρχή και το τέλος της διαδρομής κόβονται, και τα κομμάτια μέσα στις ζώνες απορρήτου σου δεν φαίνονται ποτέ.</p>
            </details>
            <details>
                <summary>Ποιος βλέπει πού είμαι τώρα;</summary>
                <p>Κανείς, εκτός αν το ανοίξεις εσύ. Στον Χάρτη, το «Φίλοι στον χάρτη» → «Δείξε πού είμαι σε φίλους» δείχνει πού είσαι, στρογγυλεμένο, μόνο στους Walking Buddies που διαλέγεις και για όσο ορίσεις: 15 λεπτά, 1 ώρα, 3 ώρες ή μέχρι το βράδυ. Μέσα στις ζώνες απορρήτου σου δεν φαίνεσαι. Σταματάς την κοινοποίηση όποτε θέλεις. Η ζωντανή τοποθεσία σε μια βόλτα σταματά όταν τελειώσει η βόλτα.</p>
            </details>
            <details>
                <summary>Πώς μπαίνω σε μια ομαδική βόλτα;</summary>
                <p>Βρες τη στην Ανακάλυψη, άνοιξέ τη και πάτα «Συμμετέχω». Αν ο διοργανωτής εγκρίνει τα αιτήματα, μπαίνεις μόλις σε δεχτεί. Τότε βλέπεις το ακριβές σημείο συνάντησης και τη συνομιλία της βόλτας.</p>
            </details>
            </div>
        </section>
        <section class="qa-group" id="tours" aria-labelledby="tours-title">
            <div class="qa-group__head">
                <span class="tile__icon" aria-hidden="true">🎧</span>
                <h2 id="tours-title">Ξεναγήσεις</h2>
                <p>Βόλτες με στάσεις από πιστοποιημένους ξεναγούς.</p>
            </div>
            <div class="faq">
            <details>
                <summary>Τι είναι οι ξεναγήσεις;</summary>
                <p>Διαδρομές με στάσεις που ετοιμάζει ένας πιστοποιημένος ξεναγός. Κάθε στάση έχει μια ιστορία με κείμενο, φωτογραφίες ή ήχο. Τις βρίσκεις στην Ανακάλυψη, στην ενότητα «Ξεναγήσεις», και στο προφίλ κάθε ξεναγού.</p>
            </details>
            <details>
                <summary>Πώς περπατάω μια ξενάγηση;</summary>
                <p>Άνοιξέ τη και πάτα να ξεκινήσεις. Η εφαρμογή καταγράφει τη βόλτα σου, και κάθε στάση ανοίγει μόλις φτάσεις εκεί, σε απόσταση περίπου 30 μέτρων. Η επόμενη στάση φαίνεται πάντα στο πάνω μέρος της οθόνης.</p>
            </details>
            <details>
                <summary>Πώς γίνομαι ξεναγός;</summary>
                <p>Οι ξεναγοί πιστοποιούνται από την ομάδα του CITYROVA. Γράψε μας στο <a href="mailto:<?= e($support) ?>"><?= e($support) ?></a> με λίγα λόγια για σένα και την πόλη σου. Μόλις πιστοποιηθείς, το προφίλ σου δείχνει το σήμα «Πιστοποιημένος ξεναγός».</p>
            </details>
            <details>
                <summary>Πώς φτιάχνω μια ξενάγηση;</summary>
                <p>Ως ξεναγός, πάτα «＋ Νέα ξενάγηση» στο προφίλ σου και διάλεξε μια διαδρομή που έχεις σχεδιάσει. Πάτα πάνω στη διαδρομή για να προσθέσεις στάσεις και γράψε την ιστορία τους. Μέχρι να τη δημοσιεύσεις, μένει πρόχειρη και τη βλέπεις μόνο εσύ. Οι δημοσιευμένες ξεναγήσεις σου φαίνονται στο προφίλ σου και στη σελίδα σου στο cityrova.gr.</p>
            </details>
            </div>
        </section>
        <section class="qa-group" id="routes" aria-labelledby="routes-title">
            <div class="qa-group__head">
                <span class="tile__icon" aria-hidden="true">✏️</span>
                <h2 id="routes-title">Διαδρομές</h2>
                <p>Σχεδίασε, μοιράσου και περπάτησε διαδρομές.</p>
            </div>
            <div class="faq">
            <details>
                <summary>Πώς σχεδιάζω μια διαδρομή;</summary>
                <p>Στον Χάρτη, πάτα «Διαδρομές» και μετά «Σχεδίασε διαδρομή». Πάτα στον χάρτη τα σημεία από όπου θέλεις να περάσεις. Βλέπεις την απόσταση και πόση ώρα θα πάρει.</p>
            </details>
            <details>
                <summary>Τι κάνει το «Περπάτησέ την»;</summary>
                <p>Ξεκινά βόλτα πάνω στη διαδρομή, με τη γραμμή της στον χάρτη. Όταν την ολοκληρώσεις, ο χρόνος σου μπαίνει στην κατάταξη της διαδρομής. Μπορείς να αφαιρέσεις τον χρόνο σου από την κατάταξη όποτε θέλεις.</p>
            </details>
            <details>
                <summary>Πώς στέλνω πρόκληση σε φίλους;</summary>
                <p>Άνοιξε τη διαδρομή και πάτα «Πρόκληση». Οι φίλοι που διαλέγεις παίρνουν τη διαδρομή, και όποιος την περπατήσει μπαίνει στην κατάταξη.</p>
            </details>
            </div>
        </section>
        <section class="qa-group" id="people" aria-labelledby="people-title">
            <div class="qa-group__head">
                <span class="tile__icon" aria-hidden="true">🤝</span>
                <h2 id="people-title">Άνθρωποι</h2>
                <p>Buddies, μηνύματα, και τι κάνεις αν κάποιος σε ενοχλεί.</p>
            </div>
            <div class="faq">
            <details>
                <summary>Τι είναι οι Walking Buddies;</summary>
                <p>Όταν δύο άνθρωποι ακολουθούν ο ένας τον άλλον, γίνονται Walking Buddies. Οι buddies στέλνουν ο ένας στον άλλον προσκλήσεις για βόλτα και Live Cheers.</p>
            </details>
            <details>
                <summary>Ποιος μπορεί να μου στείλει μήνυμα;</summary>
                <p>Από προεπιλογή μόνο οι Walking Buddies σου. Μπορείς να το αλλάξεις σε «όσους ακολουθώ» ή «κανείς», και να κάνεις σίγαση σε μια συνομιλία.</p>
            </details>
            <details>
                <summary>Κάποιος με ενοχλεί. Τι κάνω;</summary>
                <p>Κάνε τον αποκλεισμό, και δεν μπορεί πια να δει το προφίλ, τις αναρτήσεις ή τις βόλτες σου ούτε να σου στείλει τίποτα. Πάτα «Αναφορά» στο προφίλ, την ανάρτηση ή το μήνυμα, και η ομάδα ελέγχου θα το εξετάσει. Σε κίνδυνο, κάλεσε το 112.</p>
            </details>
            </div>
        </section>
        <section class="qa-group" id="achievements" aria-labelledby="achievements-title">
            <div class="qa-group__head">
                <span class="tile__icon" aria-hidden="true">🏅</span>
                <h2 id="achievements-title">Επιτεύγματα και πόντοι</h2>
                <p>Σήματα, βαθμίδες και τι φαίνεται στο προφίλ σου.</p>
            </div>
            <div class="faq">
            <details>
                <summary>Πώς κερδίζω επιτεύγματα;</summary>
                <p>Περπατώντας: με βόλτες, ομαδικές βόλτες, διαδρομές, ξεναγήσεις και buddies. Πολλά έχουν βαθμίδες, Χάλκινο, Ασημένιο και Χρυσό. Κάποια είναι μυστικά και φαίνονται μόνο όταν τα ξεκλειδώσεις. Όλα είναι στο Προφίλ → «Επιτεύγματα και πόντοι».</p>
            </details>
            <details>
                <summary>Ποιος βλέπει τα επιτεύγματα και τους πόντους μου;</summary>
                <p>Τα επιτεύγματα τα βλέπουν όσοι μπορούν να δουν το προφίλ σου. Τους πόντους σου δεν τους βλέπει κανείς άλλος, εκτός από τους πόντους του μήνα αν μπεις στην κατάταξη της πόλης.</p>
            </details>
            <details>
                <summary>Τι είναι η κατάταξη της πόλης;</summary>
                <p>Η σελίδα κάθε πόλης στο cityrova.gr δείχνει τους 20 περπατητές με τα περισσότερα χιλιόμετρα του μήνα, και μια κατάταξη όλων των εποχών. Μπαίνεις μόνο αν το θες, από την εφαρμογή: Ανακάλυψη → 🏆 Κατάταξη. Εμφανίζεσαι με ψευδώνυμο που διαλέγεις, με τα χιλιόμετρα, τις βόλτες και τους πόντους του μήνα. Το όνομα, το προφίλ και οι διαδρομές σου δεν φαίνονται ποτέ. Η κατάταξη εμφανίζεται μόλις μπουν τουλάχιστον 5 περπατητές της πόλης. Οι τρεις πρώτοι κάθε μήνα παίρνουν το σήμα «Πρέσβης της πόλης». Βγαίνεις όποτε θέλεις, από το ίδιο σημείο.</p>
            </details>
            <details>
                <summary>Μπορώ να διαλέξω ποια φαίνονται πρώτα;</summary>
                <p>Ναι. Πάτα ένα επίτευγμα που έχεις ξεκλειδώσει και μετά «Καρφίτσωμα». Έως 3 καρφιτσωμένα φαίνονται πρώτα στο προφίλ σου.</p>
            </details>
            </div>
        </section>
        <section class="qa-group" id="account" aria-labelledby="account-title">
            <div class="qa-group__head">
                <span class="tile__icon" aria-hidden="true">⚙️</span>
                <h2 id="account-title">Ο λογαριασμός σου</h2>
                <p>Η πόλη σου, τα δεδομένα σου και η διαγραφή λογαριασμού.</p>
            </div>
            <div class="faq">
            <details>
                <summary>Πώς αλλάζω πόλη;</summary>
                <p>Στην εφαρμογή, άνοιξε το προφίλ σου, πάτα επεξεργασία και διάλεξε άλλη χώρα και πόλη.</p>
            </details>
            <details>
                <summary>Μπορώ να πάρω αντίγραφο των δεδομένων μου;</summary>
                <p>Ναι. Ζήτησέ το από το Κέντρο Ασφάλειας της εφαρμογής και παίρνεις ένα αρχείο με τα δεδομένα σου.</p>
            </details>
            <details>
                <summary>Πώς διαγράφω τον λογαριασμό μου;</summary>
                <p>Από το Κέντρο Ασφάλειας της εφαρμογής ή από τη σελίδα <a href="<?= e(url('/account-deletion')) ?>">Διαγραφή λογαριασμού</a>.</p>
            </details>
            </div>
        </section>
        <div class="mail-card">
            <p class="sticker sticker--pink mail-card__sticker" aria-hidden="true">🙋 Ρώτα μας</p>
            <span class="mail-card__icon" aria-hidden="true">✉️</span>
            <div>
                <h2>Δεν βρήκες απάντηση;</h2>
                <p>Γράψε μας στο <a href="mailto:<?= e($support) ?>"><?= e($support) ?></a> και πες μας τι έγινε. Απαντάμε στα ελληνικά και στα αγγλικά.</p>
            </div>
        </div>
    </div>
</section>
