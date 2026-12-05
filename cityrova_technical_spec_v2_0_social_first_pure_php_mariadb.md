# CITYROVA — Πλήρης Τεχνική Προδιαγραφή Προϊόντος (v2.0)

**Έκδοση εγγράφου:** 2.0 (Social-First, Pure PHP, Unified MariaDB & Website-to-Play-Store Funnel)  
**Ημερομηνία:** 5 Δεκεμβρίου 2026  
**Κατάσταση:** Product & Technical Blueprint για υλοποίηση από Builder AI / coding agent  
**Προϊόν:** CITYROVA  
**Tagline:** WALK. DISCOVER. CONNECT.  
**Κύρια ταυτότητα:** Social Network πρώτα και κύρια, με επίκεντρο το περπάτημα, την εξερεύνηση πόλεων και τις πραγματικές κοινωνικές συνδέσεις.

---

## 0. Οδηγίες προς το Builder AI

Το παρόν αρχείο είναι το **μοναδικό source of truth** για την αρχιτεκτονική, τις λειτουργίες, τη βάση δεδομένων (MariaDB), το Public Website (Pure PHP), το Android App (Capacitor + Native Kotlin), τα δικαιώματα πρόσβασης και τα κριτήρια αποδοχής του CITYROVA.

### 0.1 Τρόπος εργασίας

1. Πριν γράψεις ή τροποποιήσεις κώδικα, επιθεώρησε το υπάρχον repository, τη δομή φακέλων, τις εκδόσεις PHP/MariaDB/Capacitor και τις ήδη υλοποιημένες λειτουργίες.
2. Μην αντικαταστήσεις υπάρχοντα λειτουργικό κώδικα χωρίς να τεκμηριώσεις γιατί απαιτείται.
3. Διατήρησε συμβατότητα και κάνε incremental αλλαγές ακολουθώντας αυστηρά τις φάσεις του Roadmap (Ενότητα 17).
4. Πριν από κάθε φάση, παρουσίασε σύντομο implementation plan, αρχεία που θα δημιουργηθούν/αλλάξουν, SQL migrations και tests.
5. Μετά από κάθε φάση, εκτέλεσε tests, έλεγξε logs και ενημέρωσε το `IMPLEMENTATION_STATUS.md`.
6. Μην ισχυρίζεσαι ότι μια λειτουργία ολοκληρώθηκε αν δεν έχει υλοποιηθεί και δοκιμαστεί πραγματικά.
7. Μην προσθέτεις ψεύτικα δεδομένα σε production. Demo/seed data επιτρέπονται μόνο σε development περιβάλλον και πρέπει να επισημαίνονται.
8. Μην αποθηκεύεις API keys, passwords, private keys ή tokens στο source code. Χρησιμοποίησε `.env` και ασφαλές configuration εκτός `public/`.
9. Μην αφήνεις endpoints χωρίς authentication/authorization εκτός από όσα ορίζονται ρητά ως public.
10. Σε περίπτωση αμφιβολίας, προτίμησε την ασφαλέστερη συμπεριφορά και την ιδιωτικότητα του χρήστη.

### 0.2 Προτεραιότητα απαιτήσεων

- **MUST:** Απαραίτητο για την αντίστοιχη φάση. Δεν θεωρείται ολοκληρωμένη χωρίς αυτό.
- **SHOULD:** Ισχυρά προτεινόμενο. Μπορεί να μεταφερθεί σε επόμενη φάση μόνο με τεκμηρίωση.
- **COULD:** Προαιρετικό/μελλοντικό.
- **OUT OF SCOPE:** Δεν υλοποιείται στην τρέχουσα φάση.

### 0.3 Μη διαπραγματεύσιμες αρχές

- **Social-First No. 1 Προτεραιότητα:** Το CITYROVA είναι πρώτα κοινωνικό δίκτυο και κοινότητα, όχι απλό fitness tracker. Η εφαρμογή ανοίγει στο **FEED** και όχι σε άδειο χάρτη.
- **Ενιαία Αρχιτεκτονική Δεδομένων:** Το Public Website (Pure PHP), το REST API (`/api/v1`) και το Admin Panel μοιράζονται **μία (1) κεντρική βάση MariaDB**. Το Android App δεν συνδέεται ποτέ απευθείας στη MariaDB (μόνο μέσω HTTPS `/api/v1`).
- **Privacy by Default:** Καμία ακριβής live τοποθεσία δεν είναι δημόσια. Καμία διαδρομή δεν δημοσιεύεται χωρίς ρητή ενέργεια του χρήστη. Το προσωπικό heatmap είναι ιδιωτικό από προεπιλογή.
- **Ασφαλές City Heatmap:** Το δημόσιο City Heatmap είναι συγκεντρωτικό και δεν αναπαριστά διαδρομές συγκεκριμένων χρηστών.
- **Υπεύθυνο GPS Tracking:** Η καταγραφή GPS συνεχίζεται στο παρασκήνιο μόνο κατά τη διάρκεια βόλτας που ξεκίνησε ρητά ο χρήστης και με ορατή Android Foreground Notification.
- **Ηλικιακό Όριο:** Η εφαρμογή απευθύνεται αρχικά σε ενήλικους χρήστες 18+.

---

# 1. Όραμα, Δύο Μέρη & Ταυτότητα Προϊόντος

## 1.1 Τι είναι το CITYROVA

Το CITYROVA είναι ένα κοινωνικό δίκτυο που συνδέει το περπάτημα με την πραγματική κοινωνική ζωή της πόλης. Οι χρήστες μοιράζονται βόλτες με φωτογραφίες και στιγμές (Walk Moments), περπατούν μαζί με την παρέα τους (Co-Walking), στέλνουν αυθόρμητες προσκλήσεις («Πάμε μια βόλτα;»), συμμετέχουν σε τοπικά Walking Clubs και ομαδικές βόλτες, και χτίζουν τον προσωπικό και συλλογικό χάρτη της πόλης τους.

## 1.2 Τα 2 Μέρη του Οικοσυστήματος

1. **Μέρος Α — Public Website (Pure PHP 8.3+ SSR):**
   - Λειτουργεί ως κεντρική πύλη προσέλκυσης (Landing Page) που οδηγεί τους χρήστες στο **Google Play** (με QR code για desktop, Smart App Banner για Android και Deferred Deep Linking).
   - Προσφέρει δημόσιες, SEO-friendly προεπισκοπήσεις (Rich Open Graph previews) για διαδρομές, ομαδικές βόλτες, clubs και προφίλ που μοιράζονται σε WhatsApp, Viber, Messenger και Instagram.
   - Φιλοξενεί read-only City Explorer (Curated Routes + City Heatmap) και τις υποχρεωτικές σελίδες Google Play Compliance (Privacy Policy, Terms, Safety Center, Web Account Deletion).
2. **Μέρος Β — Android Mobile App (Capacitor + Native Kotlin):**
   - Η πλήρης διαδραστική social & walking εμπειρία.
   - Χρησιμοποιεί Capacitor (TypeScript/JS UI), Native Kotlin Foreground Service για αξιόπιστο GPS tracking, τοπική SQLite αποκλειστικά ως offline GPS buffer και Firebase Cloud Messaging (FCM).

## 1.3 Οι Τρεις Πυλώνες (με σειρά προτεραιότητας)

1. **SOCIAL (Νο. 1):** Feed, Co-Walking, Walk Moments, Spontaneous Pings, Walking Clubs, Group Walks με Event Chat, Live Cheers και Shareable Story Cards.
2. **DISCOVER & EXPLORE:** Curated Community Routes, City Heatmap, Personal Heatmap, Ομαδικές Βόλτες και Άνθρωποι της πόλης.
3. **WALK:** Αξιόπιστη offline-first καταγραφή GPS με privacy masking.

## 1.4 Κοινό και Αρχική Αγορά

- Αρχική αγορά: Ελλάδα (Ελληνικά default, English-ready localization).
- Κοινό: 18+ ετών.
- Πρώτη mobile πλατφόρμα: Android (Google Play). Μελλοντικά: iOS.

---

# 2. Στόχοι MVP & Κλειδωμένες Αποφάσεις

## 2.1 Στόχοι πρώτης έκδοσης (MVP)

- Άμεση εγγραφή/είσοδος με **1-tap Google Sign-In (MUST)** και email/password.
- Πλούσιο Social Feed ως αρχική οθόνη (posts, φωτογραφίες, Walk Moments, Co-Walking posts, group walk announcements).
- Απλοποιημένο Social Graph (**Follow** + **Mutual Follow = Walking Buddy**).
- Αυθόρμητες προσκλήσεις **«Πάμε μια βόλτα;»** (2-hour pings σε buddies) και **Live Cheers**.
- Δημιουργία και συμμετοχή σε **Group Walks** με ενσωματωμένο **MVP Event Group Chat** (κλείνει 48 ώρες μετά τη βόλτα) και **After-Party Photo Album**.
- **Walking Clubs** (ομάδες γειτονιάς/ενδιαφερόντων).
- Καταγραφή βόλτας με Native Kotlin Foreground GPS (και με κλειστή οθόνη / offline SQLite buffer).
- Προσωπικό Heatmap + ασφαλές City Heatmap + **Curated Community Routes** (λύση cold-start).
- Public Website σε Pure PHP με Android App Links & Deferred Deep Linking προς Google Play.
- Πλήρες Safety Center (Block, Report, Privacy Zones, EXIF stripping, Web Account Deletion).

## 2.2 Κλειδωμένες Τεχνικές & Προϊοντικές Αποφάσεις

| Παράμετρος | Κλειδωμένη Απόφαση v2.0 |
|---|---|
| Product identity | **Social-First (Νο. 1 προτεραιότητα)** |
| Backend & Website | **Modular Pure PHP 8.3+** (χωρίς βαρύ framework, Composer μόνο για PSR-4 & minimal libs) |
| Database | **1 Ενιαία MariaDB (10.11 LTS / 11.4 LTS)** για Site, API & Admin |
| Android Client | **Capacitor (TS/JS) + Native Kotlin GPS Service + SQLite (offline buffer) + FCM** |
| Social Graph | **Follow + Mutual Follow (Walking Buddy)** |
| Event Chat (MVP) | **MUST** (Pure PHP + MariaDB + FCM Push + Smart Polling 4–6s) |
| Google Sign-In | **MUST** στο MVP |
| Route Storage | Raw points (partitioned) + **Google Encoded Polyline** + Bounding Box |
| Heatmap Engine | **H3 Cell ID (`BIGINT UNSIGNED`)** υπολογισμένο σε PHP CLI Worker |
| Cold-Start Map | **Curated Community Routes** layer από την 1η ημέρα |
| Public Live GPS | **Απαγορεύεται** (μόνο Live Cheers χωρίς συντεταγμένες) |

---

# 3. Πληροφοριακή Αρχιτεκτονική & Πλοήγηση

## 3.1 Κύρια Πλοήγηση Android App (Social-First Bottom Navigation)

Η εφαρμογή ανοίγει απευθείας στο **FEED** ώστε ο χρήστης να βλέπει άμεσα κοινωνική δραστηριότητα:

1. **FEED (Home)** — Κοινωνική ροή (Buddies / Following / Clubs / Public), ενεργά "Πάμε μια βόλτα;" pings, Live Cheers banners.
2. **DISCOVER** — Ομαδικές Βόλτες (Walks), Walking Clubs, Curated Routes, Άνθρωποι.
3. **WALK (Κεντρικό Action)** — Έναρξη καταγραφής, Co-Walking tag, Walk Moments capture.
4. **MAP** — Προσωπικός χάρτης/heatmap, City Heatmap, Curated Routes overlay.
5. **PROFILE** — Προφίλ, Buddies/Followers, Clubs, Συλλογή διαδρομών, Achievements, Safety Center.

## 3.2 Public Website (Pure PHP SSR) — Σελίδες & Funnel

- `/` — Landing Page (Tagline, demo previews, **Get it on Google Play** button, Desktop QR Code, Smart App Banner).
- `/explore/{citySlug}` — Read-only City Explorer (Curated Routes + City Heatmap με Leaflet/MapLibre) για SEO.
- `/r/{routeSlug}` — Δημόσια προεπισκόπηση διαδρομής (Open Graph card, χάρτης, φωτογραφίες, CTA για Google Play).
- `/walks/{eventSlug}` — Δημόσια προεπισκόπηση Group Walk (CTA "Συμμετοχή στην εφαρμογή" με Deferred Deep Link).
- `/clubs/{clubSlug}` — Δημόσια σελίδα Walking Club.
- `/@{username}` — Δημόσιο προφίλ χρήστη (μόνο αν `profile_visibility = 'public'`).
- `/privacy`, `/terms`, `/safety`, `/account-deletion` — Υποχρεωτικές σελίδες Google Play Compliance.
- `/.well-known/assetlinks.json` — Επαλήθευση Android App Links.
- `/admin/*` — Web Admin & Moderation Panel (Pure PHP με CSRF & RBAC).

---

# 4. Λειτουργικές Προδιαγραφές ανά Module

## 4.1 Authentication & Λογαριασμοί

### MUST
- **1-tap Google Sign-In** (Capacitor native plugin -> αποστολή `id_token` στο `POST /api/v1/auth/google` -> server-side verification -> έκδοση JWT + refresh token).
- Εγγραφή/Login με email & password (`PASSWORD_ARGON2ID`).
- Email verification & ασφαλές password reset.
- Logout τρέχουσας συσκευής & Logout όλων των συσκευών.
- Αποδοχή Όρων Χρήσης & Πολιτικής Απορρήτου με καταγραφή έκδοσης (`privacy_consents`).
- Δήλωση ηλικίας 18+ (η `date_of_birth` παραμένει αυστηρά ιδιωτική).
- Rate limiting & προστασία από account enumeration.

## 4.2 User Profile & Απλοποιημένο Social Graph

### Social Graph (Follow & Walking Buddy)
- **Follow:** Μονόδρομη σχέση (σε private profiles απαιτεί έγκριση follow request).
- **Walking Buddy (Mutual Follow):** Όταν δύο χρήστες ακολουθούν ο ένας τον άλλον, ξεκλειδώνουν αυτόματα:
  - Πρόσβαση σε `buddies`-only διαδρομές και Group Walks.
  - Λήψη/αποστολή αυθόρμητων «Πάμε μια βόλτα;» pings.
  - Αποστολή Live Cheers και βασικών Direct Messages.
- **Block:** Υπερισχύει κάθε σχέσης. Αποκλείει προβολή προφίλ, posts, events, pings και μηνυμάτων.

## 4.3 Social-First Core Features (Νο. 1 Προτεραιότητα)

### A. Co-Walking / «Tag Your Crew»
- Κατά ή αμέσως μετά τη βόλτα, ο χρήστης μπορεί να κάνει tag 1–10 buddies που περπάτησαν μαζί του (ή να γίνει αυτόματη πρόταση αν συμμετείχαν στο ίδιο Group Walk).
- Μετά την αποδοχή του tag, δημιουργείται **ένα ενιαίο κοινωνικό post** στο Feed (*«Ο Νίκος, η Μαρία και ο Γιάννης περπάτησαν 4.8 km»*) με **κοινόχρηστο photo album**.

### B. Walk Moments (Geo-Stories πάνω στη διαδρομή)
- Κατά τη διάρκεια της βόλτας (ή στο summary), ο χρήστης προσθέτει φωτογραφίες/σύντομα notes με **Vibe Tags** (π.χ. *Coffee Walk, Sunset, Dog Walk, Photo Hunt, Deep Talk, Sea Breeze*).
- Οι φωτογραφίες εμφανίζονται ως διαδραστικά pins πάνω στη shareable διαδρομή (αφού αφαιρεθούν τα EXIF GPS metadata και εφαρμοστεί privacy masking).

### C. «Πάμε μια βόλτα;» (Spontaneous Walk Pings)
- Εφήμερο status (TTL 2 ώρες) ορατό **μόνο σε Walking Buddies**: π.χ. *«Βγαίνω για 30' παραλία στις 19:00 — έρχεται κανείς;»* (με επιλογή περιοχής/πόλης, όχι ακριβούς διεύθυνσης).
- Οι buddies πατούν **«Μέσα!»** με ένα tap και ανοίγει προσωρινό mini-chat συνεννόησης.

### D. Walking Clubs (Ομάδες Γειτονιάς & Ενδιαφερόντων)
- Θεματικές/τοπικές κοινότητες (π.χ. *Dog Walkers Ηρακλείου*, *Βραδινές Βόλτες Παραλίας*, *Photo Walkers*).
- Διαθέτουν δικό τους Feed, λίστα μελών, διαχειριστές και επαναλαμβανόμενες ομαδικές βόλτες.

### E. Live Cheers / Kudos (Χωρίς έκθεση τοποθεσίας)
- Αν ο χρήστης ενεργοποιήσει το *«Ειδοποίησε τους buddies ότι περπατάω»*, εμφανίζεται στο Feed τους ένα banner: *«Ο Γιώργος περπατάει τώρα (2.3 km)»* **χωρίς κανένα live GPS pin**.
- Οι buddies πατούν **«Cheer / Μπράβο»** και ο χρήστης λαμβάνει διακριτική ειδοποίηση/δόνηση.

### F. Shareable 9:16 Story Cards (Viral Loop)
- Ελαφρύς HTML5 Canvas generator μέσα στο Capacitor App που παράγει κάθετες κάρτες (9:16) με το περίγραμμα της διαδρομής, απόσταση, vibe tag, φωτογραφία και watermark `CITYROVA`.
- Άμεσο sharing σε Instagram Stories, TikTok, WhatsApp και Viber μέσω `@capacitor/share` μαζί με το public link (`cityrova.gr/r/{slug}`).

## 4.4 Social Feed & Posts

- **Τύποι posts:** Route Post, Co-Walking Post, Photo/Moment Post, Walk Invitation Post, Club Announcement, Achievement Post.
- **Ενέργειες:** Reactions (Like/Kudos/Fire/Heart), Comments, Save, Share internally & externally (Web URL + Story Card), Report, Edit/Delete own post.
- **Pagination:** Αυστηρά cursor-based pagination. Server-side authorization filtering (respect blocks, private profiles, visibility).

## 4.5 Walk Together / Group Walk Events + MVP Event Chat

- **Visibility:** `public`, `buddies`, `private` (invite-only), `club` (μέλη συγκεκριμένου Walking Club).
- **Ροή:** Δημιουργία event -> Meeting point (δημόσιο σημείο/place, ποτέ κατοικία) -> Join / Join Request & Approval -> Υπενθύμιση (FCM) -> Έναρξη -> Ολοκλήρωση.
- **MVP Event Group Chat (MUST):**
  - Αυτόματο group chat για τους εγκεκριμένους συμμετέχοντες κάθε Group Walk.
  - Υλοποιείται με Pure PHP + MariaDB + FCM Push + **Smart Polling** (κάθε 4–6 δευτερόλεπτα μόνο όσο η οθόνη του chat είναι ανοιχτή).
  - Κλείνει αυτόματα (read-only) **48 ώρες** μετά την ολοκλήρωση της βόλτας.
- **After-Party Album & Trust Signals:**
  - Μετά τη λήξη, οι συμμετέχοντες ανεβάζουν φωτογραφίες στο κοινό άλμπουμ του event και μπορούν να δώσουν «Thank the Organizer» badge.

## 4.6 Personal Map, City Heatmap & Curated Routes

- **Personal Heatmap:** Ιδιωτικό από προεπιλογή. Προβολή διαδρομών και H3 cells με φίλτρα ημέρας/εβδομάδας/μήνα/έτους.
- **City Heatmap:** Ξεχωριστό privacy-preserving derived dataset (`k >= 5` διακριτοί χρήστες ανά H3 cell, καθυστέρηση δημοσίευσης >= 24h, χωρίς drill-down σε ατομικές διαδρομές).
- **Curated Community Routes (Λύση Cold-Start — MUST):** Επιλεγμένες, όμορφες δημόσιες διαδρομές ανά πόλη (από admins ή verified contributors) με φωτογραφίες, διάρκεια και περιγραφή, ώστε το Map και το Discover να είναι ζωντανά από την 1η ημέρα.

## 4.7 GPS Tracking Engine (Capacitor + Native Kotlin)

- **States:** `READY -> RECORDING -> PAUSED -> RECORDING -> FINISHING -> PROCESSING -> COMPLETED` (συν `CANCELLED`, `INTERRUPTED`, `SYNC_PENDING`).
- **Native Kotlin Foreground Service:** Υποχρεωτικό για συνεχή καταγραφή με κλειστή οθόνη και ορατή system notification. Όχι βασισμένο σε WebView `navigator.geolocation`.
- **Offline-First SQLite Queue:** Κάθε GPS point αποθηκεύεται πρώτα τοπικά στη SQLite του κινητού και στέλνεται σε batches (`/points:batch`) με `client_point_id` για idempotency όταν υπάρχει σύνδεση.
- **Server-Side Processing (PHP CLI Worker):**
  - Μόλις γίνει `FINISH`, το API επιστρέφει άμεσα `PROCESSING` και βάζει job στην ουρά.
  - Ο PHP Worker εκτελεί: GPS noise/jump filtering, υπολογισμό απόστασης/ρυθμού, privacy masking (αποκοπή αρχής/τέλους & `user_privacy_zones`), παραγωγή **Google Encoded Polyline** + Bounding Box, και ενημέρωση H3 heatmap cells.

## 4.8 Notifications, Points & Safety Center

- **Notifications:** In-app + FCM Push (χωρίς ευαίσθητες πληροφορίες τοποθεσίας στο lock screen) με deep links.
- **Points Ledger:** Αμετάβλητο `points_ledger` με idempotency key και daily caps (υποστηρικτικό gamification).
- **Safety Center (MUST):** Block, Mute, Report (user/post/comment/route/event/message), Privacy Zones (σπίτι/εργασία), Safety Notice πριν από συνάντηση με αγνώστους, Data Export, Account Deletion (in-app & web).

---

# 5. Τεχνική Αρχιτεκτονική (Pure PHP 8.3+ & MariaDB)

## 5.1 Δομή Backend (Modular Pure PHP 8.3+)

```text
/cityrova-backend
├── public/
│   ├── index.php                  # Front Controller (Public Site + /api/v1 + /admin)
│   ├── assets/                    # CSS/JS/Images για το Public Site & Admin
│   └── .well-known/
│       └── assetlinks.json        # Android App Links verification
├── src/
│   ├── Core/                      # Router, Database (PDO), Auth (JWT/Session), Validator, RateLimiter, Csrf
│   ├── Modules/                   # Domain Services (Auth, User, Social, Feed, Walk, Route, Heatmap, Event, Club, Chat, Safety, Media)
│   ├── Api/V1/                    # JSON Controllers για το Capacitor Android App
│   ├── Web/                       # Pure PHP SSR Controllers & Views (Public Site + Admin Panel)
│   └── Workers/                   # PHP CLI Background Workers (GPS, Privacy Masking, H3, Media EXIF, FCM)
├── migrations/                    # Αριθμημένα SQL αρχεία για MariaDB
├── config/                        # Environment-driven configs
└── storage/                       # Logs & temp files (αυστηρά εκτός public/)
```

## 5.2 Πώς συνδέονται Website, Android App & MariaDB

```text
[Pure PHP Public Website] ──┐
                            ├──▶ [Pure PHP Domain Services] ──▶ [1 Κεντρική MariaDB]
[Android App (Capacitor)] ──┘         (HTTPS /api/v1)
       │
       ▼
[Τοπική SQLite στο κινητό]
(μόνο προσωρινό offline GPS buffer)
```

- **Κανόνας:** Το Android App επικοινωνεί **αποκλειστικά** μέσω HTTPS JSON με το `/api/v1`. Ποτέ απευθείας σύνδεση στη θύρα 3306 της MariaDB.
- **Κοινή Επιχειρησιακή Λογική:** Τόσο το Public Website όσο και το `/api/v1` καλούν τα ίδια PHP `Modules/*Service` classes.

## 5.3 Deep Linking & Google Play Funnel

1. **Android App Links:** Το `/.well-known/assetlinks.json` επιτρέπει στο Android να ανοίγει links (`https://cityrova.gr/walks/{slug}`, `/r/{slug}`, `/clubs/{slug}`) απευθείας μέσα στο Capacitor App μέσω `@capacitor/app` (`appUrlOpen`).
2. **Deferred Deep Linking:** Όταν επισκέπτης χωρίς το app πατάει CTA στο Pure PHP site, το link προς Google Play περνάει παράμετρο `referrer=target_type:target_id` (Play Install Referrer API). Κατά το πρώτο άνοιγμα του app, γίνεται αυτόματη πλοήγηση στο σχετικό περιεχόμενο.

## 5.4 Αυστηροί Κανόνες Pure PHP 8.3+

1. **Μηδενικά raw SQL strings:** 100% PDO με `PDO::ATTR_EMULATE_PREPARES => false` και prepared statements.
2. **Καμία βαριά εργασία σε HTTP request:** GPS processing, H3 aggregation, privacy masking, image resizing/EXIF stripping και bulk FCM notifications εκτελούνται ασύγχρονα από **PHP CLI Workers** (Cron/Supervisor) διαβάζοντας τον πίνακα `jobs` της MariaDB.
3. **Media Security:** Έλεγχος πραγματικού MIME type με `finfo`, size limits, τυχαία storage keys και **υποχρεωτικό re-encode με PHP Imagick/GD** για πλήρη αφαίρεση EXIF/GPS metadata.
4. **Auth & Web Security:** `password_hash(..., PASSWORD_ARGON2ID)`, short-lived JWT access tokens + hashed refresh tokens με rotation, CSRF tokens σε όλες τις Pure PHP φόρμες (Web/Admin), strict CORS.

---

# 6. Data Model — Ενιαία Βάση MariaDB (10.11 / 11.4 LTS)

Χρήση `InnoDB`, `utf8mb4_unicode_ci` και UTC timestamps (`DATETIME` ή `TIMESTAMP`) παντού.

## 6.1 Στρατηγική Βελτιστοποίησης MariaDB για GPS & Heatmaps

- **`walking_points`:** Στήλες `latitude DOUBLE`, `longitude DOUBLE`, composite index `(session_id, sequence_number)` και **μηνιαίο partitioning** (π.χ. `PARTITION BY RANGE (TO_DAYS(recorded_at))`) για γρήγορα queries και εύκολο retention cleanup.
- **`walking_routes`:** Αποθήκευση της shareable γεωμετρίας ως **Google Encoded Polyline** (`MEDIUMTEXT`) μαζί με 4 indexed στήλες bounding box (`min_lat`, `max_lat`, `min_lng`, `max_lng` — `DOUBLE`). Τα map-bounds queries γίνονται με απλά numeric `BETWEEN` indexes.
- **Heatmaps (`user_heatmap_visits`, `city_heatmap_aggregates`):** Αποθήκευση H3 cell ID ως `BIGINT UNSIGNED` με composite B-Tree indexes (`city_id, period_type, cell_id`). Δεν χρησιμοποιούνται βαριά planar spatial indexes της MariaDB.

## 6.2 Core & Social Tables

- `users` (`id`, `email`, `password_hash`, `google_sub`, `email_verified_at`, `status`, `created_at`, `updated_at`, `deleted_at`)
- `user_profiles` (`user_id`, `username`, `display_name`, `bio`, `date_of_birth`, `age_visibility`, `city_id`, `avatar_media_id`, `cover_media_id`, `profile_visibility`)
- `user_privacy_settings` (`user_id`, `default_route_visibility`, `default_post_visibility`, `allow_walk_pings`, `allow_live_cheers`, `allow_messages_from`)
- `user_follows` (`follower_user_id`, `followed_user_id`, `status` [accepted/pending], `created_at`) — *Mutual accepted follows = Walking Buddies*
- `user_blocks` (`blocker_user_id`, `blocked_user_id`, `created_at`)
- `cities` (`id`, `slug`, `name`, `country_code`, `timezone`, `is_active`)

## 6.3 Walking, Routes & Heatmap Tables

- `walking_sessions` (`id`, `user_id`, `client_session_id`, `status`, `started_at`, `finished_at`, `active_duration_seconds`, `distance_meters`, `average_pace_sec_per_km`, `live_cheers_enabled`, `visibility`, `validation_status`)
- `walking_session_segments` (`id`, `session_id`, `segment_number`, `started_at`, `finished_at`)
- `walking_points` (`id`, `session_id`, `segment_id`, `sequence_number`, `client_point_id`, `latitude`, `longitude`, `recorded_at`, `horizontal_accuracy_m`, `speed_mps`, `is_accepted`, `filter_reason`) — *Monthly Partitioned*
- `walking_routes` (`id`, `session_id`, `user_id`, `slug`, `title`, `description`, `polyline_private`, `polyline_shareable`, `min_lat`, `max_lat`, `min_lng`, `max_lng`, `distance_meters`, `duration_seconds`, `city_id`, `is_curated`, `visibility`, `moderation_status`, `published_at`)
- `user_privacy_zones` (`id`, `user_id`, `zone_type`, `center_lat`, `center_lng`, `radius_meters`, `is_active`)
- `user_heatmap_visits` (`id`, `user_id`, `h3_cell_id BIGINT UNSIGNED`, `session_id`, `visit_date`, `visit_count`)
- `city_heatmap_aggregates` (`id`, `city_id`, `h3_cell_id BIGINT UNSIGNED`, `period_type`, `period_start`, `distinct_user_count`, `session_count`, `activity_score`, `is_publishable`, `published_at`)

## 6.4 Νέοι Social-First Tables (v2.0)

- `posts` (`id`, `user_id`, `club_id`, `post_type`, `text_content`, `route_id`, `walk_event_id`, `visibility`, `moderation_status`, `created_at`, `deleted_at`)
- `post_media` (`id`, `post_id`, `media_id`, `sort_order`)
- `post_reactions` (`id`, `post_id`, `user_id`, `reaction_type`, `created_at`)
- `comments` (`id`, `post_id`, `user_id`, `parent_comment_id`, `body`, `moderation_status`, `created_at`, `deleted_at`)
- `walk_session_companions` (`id`, `session_id`, `companion_user_id`, `status` [invited/accepted/declined], `created_at`) — *Co-Walking / Tag Your Crew*
- `walk_moments` (`id`, `session_id`, `route_id`, `user_id`, `media_id`, `vibe_tag`, `caption`, `approx_lat`, `approx_lng`, `created_at`) — *Geo-Stories*
- `walk_pings` (`id`, `user_id`, `city_id`, `area_label`, `message`, `starts_at`, `expires_at`, `status`, `created_at`) — *«Πάμε μια βόλτα;»*
- `walk_ping_responses` (`ping_id`, `user_id`, `status` [in/maybe], `created_at`)
- `walk_cheers` (`id`, `session_id`, `sender_user_id`, `cheer_type`, `created_at`) — *Live Cheers*
- `walking_clubs` (`id`, `slug`, `name`, `description`, `city_id`, `creator_user_id`, `avatar_media_id`, `visibility`, `created_at`)
- `walking_club_members` (`club_id`, `user_id`, `role` [admin/moderator/member], `status`, `joined_at`)

## 6.5 Group Walks & MVP Event Chat Tables

- `walk_events` (`id`, `slug`, `organizer_user_id`, `club_id`, `title`, `description`, `city_id`, `visibility`, `status`, `meeting_point_label`, `meeting_lat`, `meeting_lng`, `starts_at`, `expected_duration_minutes`, `expected_distance_meters`, `pace`, `max_participants`, `requires_approval`, `route_id`, `chat_closes_at`, `created_at`)
- `walk_event_participants` (`id`, `event_id`, `user_id`, `status`, `thanked_organizer`, `requested_at`, `decided_at`)
- `walk_event_messages` (`id`, `event_id`, `sender_user_id`, `body`, `media_id`, `created_at`, `deleted_at`) — *MVP Event Chat*

## 6.6 Media, Notifications, Points, Safety & Workers Tables

- `media_files` (`id`, `owner_user_id`, `storage_key`, `mime_type`, `file_size_bytes`, `width`, `height`, `exif_stripped`, `visibility`, `created_at`, `deleted_at`)
- `notifications` (`id`, `user_id`, `event_type`, `payload_json`, `read_at`, `created_at`)
- `notification_devices` (`id`, `user_id`, `platform`, `push_token`, `last_seen_at`)
- `points_ledger` (`id`, `user_id`, `source_type`, `source_id`, `points_delta`, `reason_code`, `idempotency_key`, `created_at`)
- `user_reports`, `moderation_actions`, `privacy_consents`, `audit_logs`
- `jobs` (`id`, `queue`, `payload_json`, `attempts`, `available_at`, `reserved_at`, `failed_at`, `created_at`) — *Pure PHP Background Worker Queue*

---

# 7. REST API Design (`/api/v1`)

- JSON UTF-8, ISO 8601 UTC timestamps, Bearer JWT + Refresh Token Rotation, Cursor Pagination, Idempotency Keys, Consistent Error Envelope (`success`, `error.code`, `error.message`, `error.request_id`).

### Βασικές Ομάδες Endpoints
- **Auth:** `/auth/google`, `/auth/register`, `/auth/login`, `/auth/refresh`, `/auth/logout`, `/auth/logout-all`, `/auth/forgot-password`, `/auth/reset-password`
- **Profile & Social:** `/profile/me`, `/users/{id}/profile`, `/users/search`, `/users/{id}/follow`, `/users/{id}/buddies`, `/users/{id}/block`
- **Feed & Posts:** `/feed/home` (buddies + following + clubs), `/feed/public`, `/posts`, `/posts/{id}/reactions`, `/posts/{id}/comments`
- **Social-First Modules:**
  - `/walk-pings` (create/list active buddy pings), `/walk-pings/{id}/respond`
  - `/walk-sessions/{id}/companions` (tag/accept co-walkers)
  - `/walk-sessions/{id}/moments` (add Geo-Story moment)
  - `/walk-sessions/{id}/cheers` (send Live Cheer)
  - `/clubs`, `/clubs/{id}/join`, `/clubs/{id}/feed`
- **Walking & Routes:** `/walk-sessions`, `/walk-sessions/{id}/points:batch`, `/walk-sessions/{id}/pause`, `/resume`, `/finish`, `/routes/{id}/publish`, `/routes/discover`, `/routes/curated`
- **Heatmaps:** `/heatmap/personal`, `/heatmap/city`
- **Group Walks & Event Chat:** `/walk-events`, `/walk-events/{id}/join-requests`, `/walk-events/{id}/messages` (GET with `after_id` for smart polling / POST), `/walk-events/{id}/album`
- **Notifications & Safety:** `/notifications`, `/devices/push-token`, `/reports`, `/safety/privacy-zones`, `/account/export-request`, `/account/deletion-request`

---

# 8. Non-Functional, Security & GDPR Requirements

- **Επιδόσεις:** Simple API endpoints P95 < 500ms, Feed initial load < 2s, PHP CLI Workers για όλες τις ασύγχρονες εργασίες.
- **Μπαταρία & GPS:** Adaptive sampling, batch uploads, άμεσο stop GPS με το `FINISH`/`CANCEL`, κανένα background polling εκτός ενεργής βόλτας.
- **Ασφάλεια:** HTTPS παντού, Argon2id, prepared statements (PDO), strict server-side authorization (IDOR/BOLA protection), EXIF stripping, rate limiting, audit logging.
- **GDPR & Google Play:** Data minimization, Privacy by default, In-App & Web Account Deletion (`/account-deletion`) με καθαρισμό/ανωνυμοποίηση προσωπικών δεδομένων και επανυπολογισμό derived heatmaps.

---

# 9. MVP Acceptance Criteria (v2.0)

| ID | Test | Expected Result |
|---|---|---|
| CR-001 | Google Sign-In & Email Auth | Δημιουργείται/συνδέεται λογαριασμός με JWT & refresh token |
| CR-002 | Social-First Home | Το app ανοίγει στο FEED με authorized content |
| CR-003 | Follow & Buddy | Mutual follow ξεκλειδώνει Buddy features; Block υπερισχύει όλων |
| CR-004 | Co-Walking & Moments | Tagging buddies παράγει ενιαίο post; Walk Moments εμφανίζονται χωρίς EXIF |
| CR-005 | Spontaneous Ping & Cheers | 2-hour ping ορατό μόνο σε buddies; Live Cheers χωρίς live GPS |
| CR-006 | Walking Clubs | Δημιουργία/συμμετοχή σε club με δικό του feed |
| CR-007 | Group Walk & Event Chat | Join/Approval, Event Chat με smart polling, αυτόματο κλείσιμο στις 48h |
| CR-008 | Native Kotlin GPS & Offline | Συνεχής καταγραφή με κλειστή οθόνη, SQLite queue, idempotent sync |
| CR-009 | PHP Worker & Privacy Mask | Ασύγχρονο filtering, αποκοπή αρχής/τέλους & privacy zones, Encoded Polyline |
| CR-010 | Heatmaps & Curated Routes | Personal H3 heatmap, City heatmap (k>=5, 24h delay), Curated Routes active |
| CR-011 | Shareable 9:16 Story Card | Παραγωγή κάρτας & sharing με public web URL |
| CR-012 | Public Site -> Play Funnel | Open Graph previews, Android App Links, Deferred Deep Linking |
| CR-013 | Compliance & Moderation | Reports queue με audit log, Web Account Deletion λειτουργικό |

---

# 10. Development Roadmap (Phased Execution)

- **Phase 0 — Audit & Setup:** Repository structure, Pure PHP 8.3+ bootstrap, MariaDB migrations runner, `.env`, PHP CLI Worker setup.
- **Phase 1 — Foundation & Auth:** `users`, `user_profiles`, Google Sign-In, Email Auth, JWT/Refresh rotation, Admin RBAC, Pure PHP Landing Page & Compliance pages.
- **Phase 2 — Social Core (Νο. 1 Προτεραιότητα):** Follow/Buddies, Feed (Home), Posts/Media (με EXIF stripping), Comments/Reactions, Block/Report, Walking Clubs, Spontaneous Walk Pings.
- **Phase 3 — Group Walks & MVP Event Chat:** Walk Events, Join/Approval, MVP Event Chat (FCM + Smart Polling), After-Party Album.
- **Phase 4 — GPS Engine (Capacitor + Native Kotlin):** Native Kotlin Foreground Service, SQLite offline buffer, Batch Sync API, PHP CLI Worker (filtering, Encoded Polyline, privacy masking).
- **Phase 5 — Co-Walking, Walk Moments, Live Cheers & Story Cards:** Σύνδεση GPS sessions με το Social Core + 9:16 Canvas Story Cards generator.
- **Phase 6 — Heatmaps & Curated Routes:** Personal H3 Heatmap, City Heatmap pipeline (`k>=5`, 24h delay), Curated Community Routes, Public Web City Explorer.
- **Phase 7 — Deep Linking, Hardening & Google Play Release:** `assetlinks.json`, Play Install Referrer, Security/IDOR audit, GPS device matrix tests, Google Play submission.
- **Phase 8 — Post-MVP Scale:** Direct Messaging expansion, Live Walk opt-in sharing, iOS app, English localization, Advanced Challenges.

---

# 11. Builder AI Execution Rules

1. Πριν από κάθε task, δήλωσε τη Φάση και τα `CR-xxx` requirements που υλοποιείς.
2. Δημιούργησε πρώτα τα MariaDB SQL migrations και μετά τα Pure PHP Services / Controllers / Capacitor UI.
3. Ποτέ mock responses ως τελική υλοποίηση, ποτέ hardcoded credentials, ποτέ raw SQL concatenation.
4. Έλεγξε ότι κανένα private route, raw GPS point ή `user_privacy_zone` δεν εκτίθεται σε public API, website HTML ή logs.
5. Ενημέρωσε το `IMPLEMENTATION_STATUS.md` στο τέλος κάθε φάσης.

**End of specification — CITYROVA v2.0**