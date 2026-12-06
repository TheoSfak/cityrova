<?php
/** @var string $playUrl */
/** @var string $qrSvg */
?>
<section class="hero">
    <div class="hero__copy">
        <h1 class="hero__title">Η πόλη σου, με&nbsp;τα&nbsp;πόδια και&nbsp;με&nbsp;παρέα.</h1>
        <p class="hero__lede">
            Το CITYROVA είναι το κοινωνικό δίκτυο όσων περπατούν. Μοιράσου τις βόλτες και τις στιγμές σου,
            φώναξε τους φίλους σου για μια βόλτα της τελευταίας στιγμής και βρες ομαδικές βόλτες στη γειτονιά σου.
        </p>
        <div class="get-app">
            <a class="play-button" href="<?= e($playUrl) ?>">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 2.8v18.4c0 .5.5.8.9.6l10.4-9.8L4.9 2.2c-.4-.2-.9.1-.9.6Z" fill="#fff"/><path d="m15.3 12 3 2.8 2.9-1.6c.7-.4.7-1.4 0-1.8L18.3 9.8 15.3 12Z" fill="#F2C230"/></svg>
                <span><small>Διαθέσιμο στο</small> Google Play</span>
            </a>
            <figure class="get-app__qr">
                <?= $qrSvg ?>
                <figcaption>Σκάναρε με το κινητό σου για να το κατεβάσεις.</figcaption>
            </figure>
        </div>
        <p class="hero__note">Για Android. Μόνο για ενήλικες 18+.</p>
    </div>

    <div class="hero__map" aria-hidden="true">
        <svg class="city" viewBox="0 0 520 600" role="presentation">
            <rect width="520" height="600" rx="32" class="city__land"/>
            <path class="city__sea" d="M0 32a32 32 0 0 1 32-32h456a32 32 0 0 1 32 32v86c-90 16-140-12-220 8-80 20-150-14-220 6-30 8-60 6-80 0Z"/>
            <path class="city__park" d="M330 390c30-18 90-12 104 22 12 30-14 62-52 64-44 2-82-50-52-86Z"/>
            <g class="city__streets">
                <path d="M10 190c130-14 300 16 500-10"/>
                <path d="M0 360c160-20 330 20 520-10"/>
                <path d="M0 505c150-20 360 20 520-35"/>
                <path d="M70 600 122 150"/>
                <path d="M250 600c-6-180 22-300-20-460"/>
                <path d="M440 600 392 150"/>
            </g>
            <g class="city__lanes">
                <path d="M0 270c110-10 200 6 300-4s160-14 220-6"/>
                <path d="M170 600c10-120 40-200 20-450"/>
                <path d="M330 600c0-140 20-280 0-440"/>
                <path d="M0 435c120-6 210 12 300 0"/>
                <path d="M300 560c60-10 140 0 220-20"/>
                <path d="M120 230 30 600"/>
            </g>
            <path class="route route--masked" d="M95 548c8-34 28-62 55-86"/>
            <path class="route route--live" pathLength="1" d="M150 462c25-18 40-42 46-67 8-35 40-59 54-89 16-36 12-74 50-94 40-20 100-12 130-34"/>
            <path class="route route--masked" d="M430 178c14-10 22-20 28-32"/>
            <text class="city__hint" x="40" y="586">η αρχή και το τέλος κρύβονται αυτόματα</text>
            <g class="moment" transform="translate(206 372)">
                <circle r="16"/>
                <path d="M-6-3h10v6a4 4 0 0 1-4 4h-2a4 4 0 0 1-4-4Zm10 1h2a2.5 2.5 0 0 1 0 5h-2" class="moment__icon"/>
            </g>
            <g class="moment moment--late" transform="translate(318 206)">
                <circle r="16"/>
                <path d="M-8 4h16M-5 4a5 5 0 0 1 10 0M0-8v3M-7-5l2 2M7-5l-2 2" class="moment__icon"/>
            </g>
            <g class="vibe" transform="translate(230 340)"><rect width="104" height="28" rx="14"/><text x="52" y="19">Coffee Walk</text></g>
            <g class="vibe vibe--late" transform="translate(342 222)"><rect width="76" height="28" rx="14"/><text x="38" y="19">Sunset</text></g>
        </svg>

        <div class="map-card map-card--ping">
            <span class="avatar avatar--sea">Γ</span>
            <div>
                <p class="map-card__title">Πάμε μια βόλτα;</p>
                <p>Βγαίνω για 30' στην παραλία στις 19:00. Έρχεται κανείς;</p>
                <p class="map-card__actions"><span class="chip chip--solid">Μέσα!</span><span class="map-card__meta">Λήγει σε 2 ώρες</span></p>
            </div>
        </div>
        <div class="map-card map-card--crew">
            <span class="avatar-stack"><span class="avatar">Μ</span><span class="avatar avatar--sea">Ν</span><span class="avatar avatar--lemon">Γ</span></span>
            <p>Η Μαρία, ο Νίκος και ο Γιάννης περπάτησαν <strong>4,8&nbsp;km</strong> μαζί.</p>
        </div>
    </div>
</section>

<section class="feed-section" aria-labelledby="feed-title">
    <div class="feed-section__intro">
        <h2 id="feed-title">Η γειτονιά σου, σε μία ροή.</h2>
        <p>
            Η εφαρμογή ανοίγει στο feed, όχι σε έναν άδειο χάρτη. Εκεί βλέπεις ποιος περπατάει, ποιος ψάχνει παρέα
            και ποιες βόλτες ετοιμάζονται απόψε.
        </p>
        <p class="feed-section__buddy">
            Όταν ακολουθείτε ο ένας τον άλλον γίνεστε <strong>Walking Buddies</strong>. Τότε μπορείτε να στέλνετε
            προσκλήσεις για βόλτα και να επευφημείτε ο ένας τον άλλον.
        </p>
    </div>

    <ol class="feed" aria-label="Παράδειγμα feed">
        <li class="feed-entry"><div class="feed-item feed-item--cheer">
            <div class="feed-item__row">
                <span class="pulse" aria-hidden="true"></span>
                <p><strong>Η Ελένη περπατάει τώρα</strong> (2,3&nbsp;km)</p>
                <span class="chip">Μπράβο!</span>
            </div>
            </div>
            <p class="feed-note">Live Cheers: οι buddies σου βλέπουν ότι περπατάς, ποτέ πού βρίσκεσαι.</p>
        </li>

        <li class="feed-entry"><div class="feed-item feed-item--cowalk">
            <header class="feed-item__head">
                <span class="avatar-stack"><span class="avatar">Μ</span><span class="avatar avatar--sea">Ν</span><span class="avatar avatar--lemon">Γ</span></span>
                <p><strong>Μαρία, Νίκος, Γιάννης</strong><span>Κυριακή απόγευμα</span></p>
            </header>
            <svg class="mini-route" viewBox="0 0 400 150" aria-hidden="true">
                <rect width="400" height="150" rx="16" class="mini-route__bg"/>
                <path d="M0 40c90-10 200 14 400-6M0 110c120-12 260 10 400-8M120 0l-20 150M290 0l10 150" class="mini-route__street"/>
                <path d="M40 120c40-10 60-50 110-55s70 30 120 10 50-50 90-58" class="mini-route__line"/>
                <circle cx="150" cy="65" r="9" class="mini-route__pin"/>
                <circle cx="300" cy="62" r="9" class="mini-route__pin"/>
            </svg>
            <p class="feed-item__stats"><span><strong>4,8</strong> km</span><span><strong>1:12</strong> ώρα</span><span class="chip chip--quiet">Deep Talk</span></p>
            </div>
            <p class="feed-note">Co-Walking: κάνε tag την παρέα σου και η βόλτα γίνεται ένα κοινό post με κοινό άλμπουμ.</p>
        </li>

        <li class="feed-entry"><div class="feed-item feed-item--event">
            <p class="feed-item__club">Βραδινές Βόλτες Παραλίας</p>
            <h3>Βραδινή βόλτα στο Ενετικό λιμάνι</h3>
            <dl class="event-facts">
                <div><dt>Πότε</dt><dd>Πέμπτη, 19:30</dd></div>
                <div><dt>Συνάντηση</dt><dd>Πλατεία Λιονταριών</dd></div>
                <div><dt>Ρυθμός</dt><dd>Χαλαρός, 5&nbsp;km</dd></div>
            </dl>
            <p class="feed-item__row"><span class="seats" aria-hidden="true"><span></span></span><span>12 από 20 θέσεις</span><span class="chip chip--solid">Συμμετοχή</span></p>
            </div>
            <p class="feed-note">Ομαδικές βόλτες: μόλις εγκριθείς μπαίνεις στη συνομιλία της βόλτας, που κλείνει 48 ώρες μετά.</p>
        </li>

        <li class="feed-entry"><div class="feed-item feed-item--club">
            <div class="feed-item__row">
                <span class="club-badge" aria-hidden="true">DW</span>
                <p><strong>Dog Walkers Ηρακλείου</strong><span>Πρωινές βόλτες με τα σκυλιά μας, κάθε Σάββατο.</span></p>
            </div>
            </div>
            <p class="feed-note">Walking Clubs: κοινότητες γειτονιάς και ενδιαφερόντων με δικό τους feed.</p>
        </li>
    </ol>
</section>

<section class="privacy-section" aria-labelledby="privacy-title">
    <h2 id="privacy-title">Η τοποθεσία σου μένει δική σου.</h2>
    <ul class="privacy-list">
        <li><strong>Κανείς δεν βλέπει πού είσαι τώρα, εκτός αν το επιλέξεις.</strong> Δεν υπάρχει δημόσιο live στίγμα. Μόνο σε μια βόλτα που το ανοίγεις εσύ, οι buddies που διαλέγεις βλέπουν πού βρίσκεσαι, ποτέ μέσα στις ζώνες απορρήτου σου, και η κοινοποίηση σταματά μόλις τελειώσει η βόλτα.</li>
        <li><strong>Οι διαδρομές σου είναι ιδιωτικές</strong> μέχρι να πατήσεις εσύ «Δημοσίευση».</li>
        <li><strong>Το σπίτι σου δεν φαίνεται.</strong> Η αρχή και το τέλος κάθε διαδρομής κόβονται αυτόματα, και μπορείς να ορίσεις ζώνες απορρήτου.</li>
        <li><strong>Ο χάρτης της πόλης είναι συλλογικός.</strong> Δείχνει περιοχές όπου περπάτησαν τουλάχιστον 5 άτομα, με καθυστέρηση 24 ωρών και χωρίς ατομικές διαδρομές.</li>
        <li><strong>Οι φωτογραφίες καθαρίζονται.</strong> Αφαιρούμε τα κρυφά δεδομένα τοποθεσίας (EXIF) από κάθε φωτογραφία που ανεβάζεις.</li>
    </ul>
    <p class="privacy-section__more"><a href="<?= e(url('/safety')) ?>">Δες πώς σε προστατεύουμε στο Κέντρο Ασφάλειας</a></p>
</section>

<section class="download" id="download" aria-labelledby="download-title">
    <div class="download__copy">
        <h2 id="download-title">Η επόμενη βόλτα σου έχει ήδη παρέα.</h2>
        <p>Κατέβασε το CITYROVA, σύνδεσε τον λογαριασμό Google σου με ένα πάτημα και δες ποιος περπατάει απόψε στην πόλη σου.</p>
        <a class="play-button play-button--light" href="<?= e($playUrl) ?>">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 2.8v18.4c0 .5.5.8.9.6l10.4-9.8L4.9 2.2c-.4-.2-.9.1-.9.6Z" fill="currentColor"/><path d="m15.3 12 3 2.8 2.9-1.6c.7-.4.7-1.4 0-1.8L18.3 9.8 15.3 12Z" fill="#F2C230"/></svg>
            <span><small>Διαθέσιμο στο</small> Google Play</span>
        </a>
    </div>
    <figure class="download__qr">
        <?= $qrSvg ?>
        <figcaption>Άνοιξε την κάμερα του κινητού σου και σκάναρε τον κωδικό.</figcaption>
    </figure>
</section>
