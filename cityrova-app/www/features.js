// «Τι μπορώ να κάνω εδώ»: everything the app does, in groups, with a search that does not mind accents or word
// endings. Each row opens the screen (or the sheet) itself. A new screen gets a row here.
// Shares app.js's helpers; only functions are used from it at run time, so the import cycles are safe.

import { tr } from './i18n.js';
import { app, api, esc, show, goBack, isReturning, openMap, ICON } from './app.js';
import { rankingSheet } from './leaderboard.js';
import { coachSheet } from './coach.js';
import { ghostSheet } from './play.js';
import { startIntro } from './walkthrough.js';
import { tellSheet } from './leave.js';

// [icon, name, what it is for, where it goes (a screen's name, or what to run), other words people may search for]
const GROUPS = () => [
    [tr('Περπάτημα'), [
        ['👣', tr('Ξεκίνα βόλτα'), tr('Καταγράφει διαδρομή, χιλιόμετρα και χρόνο'), 'record', tr('καταγραφή gps')],
        ['🥾', tr('Οι βόλτες μου'), tr('Όλες οι βόλτες, και κάρτα για story από καθεμία'), 'walks', tr('ιστορικό δημοσίευση στιγμές')],
        ['📅', tr('Ο μήνας μου'), tr('Μέρες, χιλιόμετρα και σύνοψη'), 'month', tr('στατιστικά ημερολόγιο')],
        ['🛡️', tr('Να με βλέπουν δικοί μου όσο περπατάω'), tr('Στη Βόλτα, η «Ασφάλεια»'), 'record', tr('live τοποθεσία')],
        ['👏', 'Cheers', tr('Οι Walking Buddies σου στέλνουν μπράβο όσο περπατάς'), 'record', tr('μπράβο')],
        ['🔊', tr('Φωνητικός προπονητής'), tr('Σου λέει χιλιόμετρα και ρυθμό'), () => coachSheet(), tr('φωνή ήχος')],
        ['👻', tr('Αγώνας με τον παλιό σου εαυτό'), tr('Νίκησε μια παλιά σου βόλτα'), () => ghostSheet(), tr('κόντρα ρυθμός')],
    ]],
    [tr('Παρέα'), [
        ['👋', tr('Πάμε βόλτα;'), tr('Ρώτα τους Walking Buddies σου ποιος έρχεται'), 'pingNew', tr('πρόσκληση φίλοι')],
        ['🤝', 'Walking Buddies', tr('Πρόσθεσε φίλους με ένα link'), 'buddies', tr('πρόσκληση φίλοι')],
        ['🔎', tr('Βρες περιπατητές'), tr('Άνθρωποι με παρόμοιο ρυθμό, στην πόλη σου'), 'walkers', tr('γνωριμίες άτομα')],
        ['🗓️', tr('Ομαδικές βόλτες'), tr('Βόλτες για να πας'), 'events', tr('εκδηλώσεις')],
        ['➕', tr('Νέα ομαδική βόλτα'), tr('Διάλεξε μέρα, ώρα και σημείο συνάντησης'), () => show('eventEdit', {}), tr('οργάνωση')],
        ['🏛️', 'Walking Clubs', tr('Σταθερή παρέα για κάθε εβδομάδα'), 'clubs', tr('ομάδα σύλλογος')],
        ['🌊', tr('Παρέες'), tr('Δύο έως πέντε φίλοι με κοινό στόχο κάθε εβδομάδα'), 'squads', tr('ομάδα')],
        ['💬', tr('Μηνύματα'), tr('Οι συνομιλίες σου'), 'messages', 'chat'],
        ['📍', tr('Δείξε πού είμαι'), tr('Σε φίλους, για όση ώρα θέλεις, και χωρίς βόλτα'), 'friends', tr('live τοποθεσία χάρτης')],
    ]],
    [tr('Διαδρομές και χάρτης'), [
        ['✏️', tr('Σχεδίασε διαδρομή'), tr('Βάλε σημεία στον χάρτη, δες χιλιόμετρα και ώρα'), 'planner', tr('σχεδιασμός')],
        ['🧭', tr('Οι διαδρομές μου'), tr('Όσες σχεδίασες: μοιράσου ή βάλε πρόκληση'), 'plans', tr('σχεδιασμός κατάταξη')],
        ['⭐', tr('Έτοιμες διαδρομές'), tr('Επιλεγμένες από την ομάδα και τους περιπατητές'), () => openMap('curated'), tr('προτάσεις')],
        ['🎧', tr('Ξεναγήσεις'), tr('Διαδρομές με στάσεις από πιστοποιημένους ξεναγούς'), 'tours', tr('ιστορία αξιοθέατα')],
        ['🗺️', tr('Πού έχω περπατήσει'), tr('Ο δικός σου χάρτης'), () => openMap('me'), 'heatmap'],
        ['🏙️', tr('Πού περπατά η πόλη'), tr('Ανώνυμος χάρτης όλων'), () => openMap('city'), 'heatmap'],
        ['🌫️', tr('Εξερεύνηση πόλης'), tr('Διώξε την ομίχλη από τις γειτονιές'), 'fog', tr('χάρτης γειτονιά')],
    ]],
    [tr('Ροή'), [
        ['📸', tr('Νέα ανάρτηση'), tr('Γράψε στην πόλη σου ή σε όσους σε ακολουθούν'), 'compose', tr('φωτογραφία δημοσίευση ψηφοφορία')],
        ['🎨', tr('Το θέμα της εβδομάδας'), tr('Ανέβασε κι εσύ μια φωτογραφία'), async () => show('theme', (await api('/themes/current')).data.week), tr('φωτογραφία')],
        ['🔖', tr('Αποθηκευμένα'), tr('Αναρτήσεις που κράτησες'), 'saved', ''],
        ['🔔', tr('Ειδοποιήσεις'), tr('Ό,τι έγινε όσο έλειπες'), 'notifications', ''],
    ]],
    [tr('Παιχνίδι'), [
        ['🎲', tr('Αποστολή της ημέρας'), tr('Στη Βόλτα, στο «Κάν’ το παιχνίδι»'), 'record', tr('στόχος')],
        ['🎁', tr('Σεντούκια θησαυρού'), tr('Τρία την ημέρα, γύρω σου, όσο περπατάς'), 'record', tr('δώρα')],
        ['🎟️', tr('Κουπόνια'), tr('Προσφορές από καταστήματα της πόλης'), 'coupons', tr('δώρα έκπτωση')],
        ['🔢', tr('Μπίνγκο'), tr('Εννιά μικροί στόχοι'), 'bingo', tr('εβδομάδα')],
        ['🃏', tr('Κάρτες τόπων'), tr('Ξεκλειδώνουν όταν περνάς από αξιοθέατα'), 'places', tr('συλλογή')],
        ['🏁', tr('Προκλήσεις'), tr('Με όλους, με φίλους ή με το club σου'), 'challenges', tr('στόχος')],
        ['🏆', tr('Επιτεύγματα και πόντοι'), tr('Επίπεδο, XP και σήματα'), 'achievements', tr('βαθμοί')],
        ['📊', tr('Κατάταξη της πόλης'), tr('Μπαίνεις μόνο αν το θέλεις'), () => rankingSheet(), 'leaderboard'],
        ['⚔️', tr('Η μάχη των πόλεων'), tr('Ποια πόλη περπατά περισσότερο'), 'cities', tr('κατάταξη')],
    ]],
    [tr('Λογαριασμός και απόρρητο'), [
        ['🙂', tr('Επεξεργασία προφίλ'), tr('Φωτογραφία, όνομα, πόλη και πώς περπατάς'), 'editProfile', 'bio username'],
        ['🏠', tr('Ζώνες απορρήτου'), tr('Κρύψε το σπίτι ή τη δουλειά σου από τις διαδρομές'), 'safety', tr('ασφάλεια')],
        ['🚫', tr('Σίγαση και αποκλεισμοί'), tr('Στο Κέντρο Ασφάλειας'), 'safety', tr('μπλοκ')],
        ['✉️', tr('Ποιος μου γράφει και ποιος με βλέπει'), tr('Μηνύματα, αναρτήσεις και cheers'), 'settings', tr('απόρρητο')],
        ['🔕', tr('Λιγότερες ειδοποιήσεις'), tr('Διάλεξε ποιες θέλεις'), 'settings', 'push'],
        ['🔑', tr('Κωδικός και γλώσσα'), tr('Στις Ρυθμίσεις'), 'settings', 'password language english'],
        ['📦', tr('Τα δεδομένα μου'), tr('Αντίγραφο, ή διαγραφή λογαριασμού'), 'safety', 'export gdpr'],
        ['🎙️', tr('Γίνε πιστοποιημένος ξεναγός'), tr('Για να φτιάχνεις ξεναγήσεις'), 'guideApply', ''],
        ['💡', tr('Δες ξανά την ξενάγηση της εφαρμογής'), tr('Έξι βήματα πάνω στις οθόνες'), () => startIntro(), tr('βοήθεια')],
    ]],
];

const plain = (s) => s.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/\u03c2/g, '\u03c3');
let typed = ''; // kept for coming Back from a row

export function viewFeatures() {
    if (!isReturning()) typed = '';
    const groups = GROUPS();
    const row = ([icon, label, sub], g, i) => `<button type="button" data-f="${g}.${i}"><span class="menu__main"><i class="menu__ico" aria-hidden="true">${icon}</i>
        <span>${esc(label)}<span class="menu__sub muted small">${esc(sub)}</span></span></span><span aria-hidden="true">›</span></button>`;
    app.innerHTML = `<button class="back" data-back>${tr('‹ Πίσω')}</button>
        <h1>${tr('Τι μπορώ να κάνω εδώ')}</h1>
        <label class="find">${ICON.search}<span class="visually-hidden">${tr('Ψάξε μια λειτουργία')}</span>
            <input type="search" id="feature-q" value="${esc(typed)}" placeholder="${tr('Ψάξε, π.χ. κουπόνια')}" autocomplete="off" autocapitalize="none" spellcheck="false"></label>
        ${groups.map(([title, rows], g) => `<section data-group><h2 class="section-title">${esc(title)}</h2>
            <nav class="menu menu--tight" aria-label="${esc(title)}">${rows.map((r, i) => row(r, g, i)).join('')}</nav></section>`).join('')}
        <p class="notice" id="none" role="status" hidden>${tr('Δεν βρέθηκε κάτι τέτοιο. Δοκίμασε με μια άλλη λέξη.')}</p>`;
    app.querySelector('[data-back]').addEventListener('click', () => goBack('profile'));
    const words = groups.map(([title, rows]) => rows.map((r) => plain([title, r[1], r[2], r[4]].join(' '))));
    const at = (b) => b.dataset.f.split('.').map(Number);
    app.querySelectorAll('[data-f]').forEach((b) => b.addEventListener('click', () => {
        const [g, i] = at(b), go = groups[g][1][i][3];
        if (typeof go === 'string') return show(go);
        Promise.resolve(go()).catch((e) => tellSheet(e.message)); // a sheet that could not load
    }));
    const input = app.querySelector('#feature-q');
    const filter = () => {
        typed = input.value;
        const asked = plain(typed).split(/\s+/).filter(Boolean);
        let any = false;
        app.querySelectorAll('[data-group]').forEach((section) => {
            let here = false;
            section.querySelectorAll('[data-f]').forEach((b) => {
                const [g, i] = at(b);
                // The end of a long word may differ ("διαδρομή", "διαδρομές"): its last letters are not asked for.
                b.hidden = !asked.every((w) => words[g][i].includes(w.length > 5 ? w.slice(0, -2) : w));
                here ||= !b.hidden;
            });
            section.hidden = !here;
            any ||= here;
        });
        app.querySelector('#none').hidden = any;
    };
    input.addEventListener('input', filter);
    if (typed) filter();
}
