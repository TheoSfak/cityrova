// Points and achievements. Points are the person's own: nobody else ever sees them. Achievements show on the
// profile to others only when the person turns that on.
// Achievements 2.0: 33 badges in tiers (bronze, silver, gold, platinum) and groups, three secret ones, up to three
// pinned to the front of the profile, a celebration the first time the app sees a new one, and a story card
// (1080×1920) or a Feed post to share it.
// Shares app.js's helpers; only functions are used from it at run time, so the import cycle is safe.

import { tr } from './i18n.js';
import { app, api, esc, name, show, goBack, isCurrent, km, dateOnly, onLeave, Share, Files } from './app.js';
import { POST_VISIBILITY } from './posts.js';
import { myProfile, sheet } from './social.js';

/** code => [icon, name, what it takes]. The order and goals match the server's list. */
export const ACHIEVEMENTS = {
    first_walk: ['👟', tr('Πρώτη βόλτα'), tr('Κατέγραψε μια βόλτα.')],
    walks_10: ['🥾', tr('10 βόλτες'), tr('Κατέγραψε 10 βόλτες.')],
    walks_50: ['🗺️', tr('50 βόλτες'), tr('Κατέγραψε 50 βόλτες.')],
    walks_100: ['🏆', tr('100 βόλτες'), tr('Κατέγραψε 100 βόλτες.')],
    km_10: ['🛣️', tr('10 χιλιόμετρα'), tr('Περπάτησε συνολικά 10 χιλιόμετρα.')],
    km_50: ['🏞️', tr('50 χιλιόμετρα'), tr('Περπάτησε συνολικά 50 χιλιόμετρα.')],
    km_100: ['💯', tr('100 χιλιόμετρα'), tr('Περπάτησε συνολικά 100 χιλιόμετρα.')],
    km_500: ['🌍', tr('500 χιλιόμετρα'), tr('Περπάτησε συνολικά 500 χιλιόμετρα.')],
    long_10: ['🎒', tr('Μεγάλη βόλτα: 10 km'), tr('Περπάτησε 10 χιλιόμετρα σε μία βόλτα.')],
    half_marathon: ['🏅', tr('Μισός μαραθώνιος με τα πόδια'), tr('Περπάτησε 21,1 χιλιόμετρα σε μία βόλτα.')],
    streak_3: ['✨', tr('3 μέρες στη σειρά'), tr('Περπάτησε 3 μέρες στη σειρά.')],
    streak_7: ['🔥', tr('7 μέρες στη σειρά'), tr('Περπάτησε 7 μέρες στη σειρά.')],
    streak_30: ['☄️', tr('30 μέρες στη σειρά'), tr('Περπάτησε 30 μέρες στη σειρά.')],
    first_co_walk: ['👣', tr('Πρώτη βόλτα με παρέα'), tr('Περπάτησε με έναν Walking Buddy που επιβεβαίωσε ότι ήσασταν μαζί.')],
    co_walks_10: ['🤝', tr('10 βόλτες με παρέα'), tr('Περπάτησε 10 φορές με Walking Buddies που το επιβεβαίωσαν.')],
    buddies_5: ['🫶', tr('5 διαφορετικοί συνοδοιπόροι'), tr('Περπάτησε με 5 διαφορετικούς ανθρώπους.')],
    together_first: ['🚶‍♀️🚶', tr('Περπατήσατε μαζί'), tr('Οι διαδρομές σου και ενός Walking Buddy έμειναν κοντά για 10+ λεπτά, χωρίς να το κανονίσετε.')],
    together_10: ['🧑‍🤝‍🧑', tr('10 φορές μαζί'), tr('Βρεθήκατε να περπατάτε κοντά 10 φορές με Walking Buddies.')],
    cheers_given_10: ['🙌', tr('Εμψυχωτής: 10 cheers'), tr('Στείλε 10 cheers σε φίλους που περπατούν.')],
    cheers_got_25: ['🎉', tr('25 cheers για σένα'), tr('Μάζεψε 25 cheers στις βόλτες σου.')],
    first_group_walk: ['👥', tr('Πρώτη ομαδική βόλτα'), tr('Πήγαινε σε μια ομαδική βόλτα και κατέγραψέ τη.')],
    group_walks_10: ['👯', tr('10 ομαδικές βόλτες'), tr('Περπάτησε σε 10 ομαδικές βόλτες.')],
    first_hosted: ['📣', tr('Πρώτη διοργάνωση βόλτας'), tr('Οργάνωσε μια ομαδική βόλτα που περπάτησε κι άλλος μαζί σου.')],
    hosted_5: ['🎪', tr('5 βόλτες που οργάνωσες'), tr('Οργάνωσε 5 ομαδικές βόλτες που περπάτησαν κι άλλοι.')],
    first_challenge: ['🏁', tr('Πρώτη πρόκληση'), tr('Ολοκλήρωσε μια πρόκληση.')],
    challenges_5: ['🎯', tr('5 προκλήσεις'), tr('Ολοκλήρωσε 5 προκλήσεις.')],
    squad_first_week: ['👯', tr('Η παρέα τα κατάφερε'), tr('Πιάστε τον στόχο της εβδομάδας με την παρέα σου, με μία βόλτα τουλάχιστον δική σου.')],
    squad_streak_4: ['🫂', tr('4 εβδομάδες με την παρέα'), tr('Πιάστε τον στόχο της παρέας 4 εβδομάδες στη σειρά, περπατώντας κι εσύ κάθε εβδομάδα.')],
    squad_streak_12: ['🌟', tr('12 εβδομάδες με την παρέα'), tr('Πιάστε τον στόχο της παρέας 12 εβδομάδες στη σειρά, περπατώντας κι εσύ κάθε εβδομάδα.')],
    bingo_first_line: ['🎲', tr('Πρώτη γραμμή στο μπίνγκο'), tr('Κάνε μια γραμμή στο μπίνγκο της εβδομάδας.')],
    bingo_full: ['🧩', tr('Μπίνγκο!'), tr('Γέμισε ολόκληρη την κάρτα του μπίνγκο μιας εβδομάδας.')],
    bingo_full_4: ['🏵️', tr('4 γεμάτες κάρτες'), tr('Γέμισε την κάρτα του μπίνγκο 4 εβδομάδες.')],
    explore_5: ['🌫️', tr('Εξερευνητής της πόλης'), tr('Διώξε την ομίχλη από το 5% μιας πόλης.')],
    explore_15: ['🗺️', tr('Χαρτογράφος'), tr('Διώξε την ομίχλη από το 15% μιας πόλης.')],
    explore_30: ['🧭', tr('Ξέρει κάθε γωνιά'), tr('Διώξε την ομίχλη από το 30% μιας πόλης.')],
    turf_first: ['👑', tr('Πρώτο στέμμα'), tr('Κράτα μια γειτονιά ως το τέλος του μήνα.')],
    turf_5: ['🏰', tr('Πέντε στέμματα'), tr('Κράτα γειτονιές ως το τέλος του μήνα 5 φορές.')],
    cards_10: ['🃏', tr('Συλλέκτης'), tr('Ξεκλείδωσε 10 κάρτες τόπων.')],
    cards_50: ['📚', tr('Άλμπουμ της πόλης'), tr('Ξεκλείδωσε 50 κάρτες τόπων.')],
    cards_rare_5: ['★', tr('Σπάνια ευρήματα'), tr('Ξεκλείδωσε 5 σπάνιες κάρτες τόπων.')],
    cards_set: ['🧩', tr('Ολόκληρη γειτονιά'), tr('Ξεκλείδωσε όλες τις κάρτες μιας γειτονιάς (τουλάχιστον 3).')],
    first_plan: ['✏️', tr('Πρώτη διαδρομή στον χάρτη'), tr('Σχεδίασε μια διαδρομή στον χάρτη.')],
    first_route_done: ['🧭', tr('Ακολούθησες μια διαδρομή'), tr('Περπάτησε ολόκληρη μια διαδρομή με «Περπάτησέ την».')],
    routes_done_5: ['🛤️', tr('5 διαδρομές'), tr('Περπάτησε 5 διαφορετικές διαδρομές.')],
    route_first: ['👑', tr('Πρώτος στην κατάταξη'), tr('Γίνε ο πιο γρήγορος σε διαδρομή άλλου, με τουλάχιστον 3 στην κατάταξη.')],
    cities_3: ['🏙️', tr('3 πόλεις'), tr('Περπάτησε σε 3 διαφορετικές πόλεις.')],
    four_seasons: ['🍂', tr('Τέσσερις εποχές'), tr('Περπάτησε χειμώνα, άνοιξη, καλοκαίρι και φθινόπωρο.')],
    city_ambassador: ['🏆', tr('Πρέσβης της πόλης'), tr('Τελείωσε έναν μήνα στους τρεις πρώτους της κατάταξης μιας πόλης.')],
    first_tour: ['🎧', tr('Πρώτη ξενάγηση'), tr('Ολοκλήρωσε μια ξενάγηση: φτάσε σε όλες τις στάσεις της.')],
    tours_5: ['📜', tr('5 ξεναγήσεις'), tr('Ολοκλήρωσε 5 διαφορετικές ξεναγήσεις.')],
    quiz_10: ['🧠', tr('10 σωστές απαντήσεις'), tr('Απάντησε σωστά σε 10 ερωτήσεις στις στάσεις των ξεναγήσεων.')],
    tour_guide: ['🎙️', tr('Ξεναγός'), tr('Δημοσίευσε τη δική σου ξενάγηση (για πιστοποιημένους ξεναγούς).')],
    early_bird: ['🌅', tr('Πρωινός τύπος'), tr('Μια βόλτα τουλάχιστον 1 km που ξεκίνησε 5 με 7 το πρωί.')],
    night_owl: ['🦉', tr('Νυχτοπούλι'), tr('Μια βόλτα τουλάχιστον 1 km που ξεκίνησε 10 το βράδυ με 2 τα ξημερώματα.')],
    new_year: ['🎆', tr('Πρωτοχρονιάτικη βόλτα'), tr('Περπάτησε την 1η Ιανουαρίου.')],
};

export const TIERS = { bronze: tr('Χάλκινο'), silver: tr('Ασημένιο'), gold: tr('Χρυσό'), platinum: tr('Πλατινένιο') };
const GROUPS = {
    walking: tr('Βόλτες'), distance: tr('Απόσταση'), streaks: tr('Σερί'), company: tr('Παρέα'), groups: tr('Ομαδικές βόλτες'),
    challenges: tr('Προκλήσεις'), squads: tr('Παρέες'), bingo: tr('Μπίνγκο'), fog: tr('Ομίχλη και γειτονιές'), cards: tr('Κάρτες τόπων'), routes: tr('Διαδρομές'), explorer: tr('Εξερεύνηση'), tours: tr('Ξεναγήσεις'), secret: tr('Μυστικά'),
};
const TIER_COLOURS = { bronze: ['#C98A5B', '#8A5530'], silver: ['#C9D3DA', '#7D8B96'], gold: ['#F2C230', '#C98A12'], platinum: ['#9FE3E0', '#5A7BB7'] };
const MAX_PINS = 3;

export const LEVELS = {
    1: ['🌱', tr('Νέος Περιπατητής')],
    2: ['👟', tr('Περιπατητής Γειτονιάς')],
    3: ['🥾', tr('Εξερευνητής Πόλης')],
    4: ['🧭', tr('Γνώστης της Πόλης')],
    5: ['🗺️', tr('Οδηγός Παρέας')],
    6: ['🏛️', tr('Πρεσβευτής Περιοχής')],
    7: ['🌟', tr('Πρωτοπόρος Πόλης')],
    8: ['🏅', tr('Μάστερ Διαδρομών')],
    9: ['👑', tr('Θρύλος της Πόλης')],
    10: ['💎', tr('Κορυφαίος CITYROVA')],
};

export function levelBadge(level) {
    const n = Number(level) || 1;
    const [icon, title] = LEVELS[n] || LEVELS[1];
    return `<span class="xp-badge" title="${esc(title)}">${icon} ${tr('Επίπεδο {n}', { n })} · ${esc(title)}</span>`;
}

export function xpCard(xpLevel) {
    if (!xpLevel) return '';
    const n = Number(xpLevel.level) || 1;
    const [icon, title] = LEVELS[n] || LEVELS[1];
    const next = xpLevel.next_xp ? tr('Επόμενο επίπεδο στα {n} XP', { n: xpLevel.next_xp }) : tr('Ανώτατο επίπεδο!');
    return `<section class="xp-card" aria-label="${tr('Επίπεδο XP')}">
        <div class="xp-card__top"><strong>${icon} ${tr('Επίπεδο {n}', { n })} · ${esc(title)}</strong><span class="muted small">${xpLevel.xp ?? 0} XP</span></div>
        <div class="xp-bar" aria-hidden="true"><i style="width:${Number(xpLevel.pct || 0)}%"></i></div>
        <p class="muted small" style="margin:0.25rem 0 0">${esc(next)}</p>
    </section>`;
}

export function renderGateCard(title, gate) {
    if (!gate || gate.eligible) return '';
    const labelFor = (c) => {
        switch (c.key) {
            case 'email_verified': return tr('Επιβεβαιωμένο email');
            case 'city': return tr('Πόλη στο προφίλ');
            case 'valid_walks': return tr('{have}/{need} έγκυρες βόλτες', { have: c.have, need: c.need });
            case 'walks_or_buddy': return tr('{have}/{need} έγκυρες βόλτες (ή 1 με παρέα)', { have: c.have, need: c.need });
            case 'social_walk': return tr('1 βόλτα με Walking Buddy ή ομαδική');
            case 'social_or_host': return tr('1 βόλτα με παρέα ή διοργάνωση');
            case 'planned_routes': return tr('{have}/{need} σχεδιασμένη διαδρομή', { have: c.have, need: c.need });
            default: return c.key;
        }
    };
    return `<section class="gate-card" role="status">
        <strong>🔒 ${esc(title)}</strong>
        <ul class="gate-list">${(gate.checks || []).map((c) => `
            <li class="gate-item${c.met ? ' gate-item--met' : ''}">
                <span>${c.met ? '✓' : '○'}</span><span>${esc(labelFor(c))}</span>
            </li>`).join('')}</ul>
    </section>`;
}

/** A round badge in its tier's colours; a locked one is grey, a locked secret one a question mark. */
export function badge(code, tier, { locked = false, secret = false, size = '' } = {}) {
    const icon = locked && secret ? '❔' : ACHIEVEMENTS[code]?.[0] ?? '🏅';
    return `<span class="badge-disc badge-disc--${esc(tier || 'bronze')}${locked ? ' badge-disc--locked' : ''}${size ? ' badge-disc--' + size : ''}" aria-hidden="true">${icon}</span>`;
}

/** The name, or "???" for a secret one still locked. */
const titleOf = (a) => (a.secret && !a.unlocked_at ? tr('Μυστικό επίτευγμα') : ACHIEVEMENTS[a.code][1]);
const howOf = (a) => (a.secret && !a.unlocked_at ? tr('Συνέχισε να περπατάς για να το ανακαλύψεις.') : ACHIEVEMENTS[a.code][2]);

const REASONS = {
    walk_completed: tr('Βόλτα'),
    tour_completed: tr('Ξενάγηση'),
    tour_quiz: tr('Σωστή απάντηση σε ξενάγηση'),
    co_walk: tr('Βόλτα με παρέα'),
    group_walk: tr('Ομαδική βόλτα'),
    group_walk_host: tr('Οργάνωσες ομαδική βόλτα'),
    challenge_completed: tr('Ολοκληρωμένη πρόκληση'),
    squad_week: tr('Η παρέα έπιασε τον στόχο'),
    bingo_line: tr('Γραμμή στο μπίνγκο'),
    bingo_card: tr('Γεμάτη κάρτα μπίνγκο'),
    explore_new: tr('Νέοι δρόμοι χωρίς ομίχλη'),
    turf_month: tr('Γειτονιά δική σου ως το τέλος του μήνα'),
    place_card: tr('Νέα κάρτα τόπου'),
    place_card_rare: tr('Νέα σπάνια κάρτα τόπου'),
    walk_together: tr('Περπατήσατε μαζί'),
    mission: tr('Αποστολή της ημέρας'),
    chest: tr('Σεντούκι θησαυρού'),
};

const backButton = `<button class="back" data-back>${tr('‹ Πίσω')}</button>`;
const bar = (pct) => `<span class="progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="${pct}"><i style="width:${pct}%"></i></span>`;
const pointsText = (n) => (n === 1 ? tr('1 πόντος') : tr('{n} πόντοι', { n }));

/** "3 από 10", "4,20 από 10,00 km" or "2 από 7 μέρες". */
function amount(a) {
    if (a.metric === 'distance' || a.metric === 'longest') return tr('{done} από {goal} km', { done: km(a.progress), goal: km(a.goal) });
    if (a.metric === 'streak_days') return tr('{done} από {goal} μέρες', { done: a.progress, goal: a.goal });
    return tr('{done} από {goal}', { done: a.progress, goal: a.goal });
}

/** A profile's achievements: the pinned ones as a shelf of big badges, the rest as small chips. */
export function achievementBadges(list) {
    const known = list.filter((a) => ACHIEVEMENTS[a.code]);
    const pinned = known.filter((a) => a.pinned);
    const rest = known.filter((a) => !a.pinned);
    return `${pinned.length ? `<ul class="shelf">${pinned.map((a) => `<li>${badge(a.code, a.tier, { size: 'big' })}
            <strong>${esc(ACHIEVEMENTS[a.code][1])}</strong><span class="muted small">${esc(TIERS[a.tier] || '')}</span></li>`).join('')}</ul>` : ''}
        ${rest.length ? `<ul class="achips">${rest.map((a) => `<li class="achip--${esc(a.tier || 'bronze')}"><span aria-hidden="true">${ACHIEVEMENTS[a.code][0]}</span> ${esc(ACHIEVEMENTS[a.code][1])}</li>`).join('')}</ul>` : ''}`;
}

/** An Achievement post's badge (the feed card). */
export function achievementBlock(code) {
    const a = ACHIEVEMENTS[code];
    if (!a) return '';
    return `<div class="post__ach"><span class="post__ach-icon" aria-hidden="true">${a[0]}</span>
        <span><strong>${esc(a[1])}</strong><span class="muted small">${tr('Νέο επίτευγμα')}</span></span></div>`;
}

/** The Profile menu line: "12 από 33 · 120 πόντοι · Επόμενο: 50 χιλιόμετρα (76%)". */
export async function achievementSummary(el) {
    try {
        const [a, p] = await Promise.all([api('/achievements'), api('/points?limit=1')]);
        if (!el.isConnected) return;
        const items = a.data.items.filter((i) => ACHIEVEMENTS[i.code]);
        const done = items.filter((i) => i.unlocked_at).length;
        const next = nextUp(items);
        el.textContent = [tr('{done} από {all}', { done, all: items.length }), pointsText(p.data.total),
            next ? tr('Επόμενο: {name} ({pct}%)', { name: ACHIEVEMENTS[next.code][1], pct: Math.floor((next.progress / next.goal) * 100) }) : null].filter(Boolean).join(' · ');
    } catch { /* the line still opens the screen */ }
}

/** The locked, not secret one closest to done (by share of the goal). */
function nextUp(items) {
    return items.filter((i) => !i.unlocked_at && !i.secret && i.goal && i.progress > 0)
        .sort((x, y) => y.progress / y.goal - x.progress / x.goal)[0] || null;
}

export async function viewAchievements() {
    app.innerHTML = `${backButton}<h1>${tr('Επιτεύγματα και πόντοι')}</h1><p class="muted" style="margin-top:1rem">${tr('Φόρτωση…')}</p>`;
    app.querySelector('[data-back]').addEventListener('click', () => goBack('profile'));
    let list, points, me;
    try {
        [list, points, me] = await Promise.all([api('/achievements').then((r) => r.data), api('/points?limit=20'), myProfile(60000).catch(() => null)]);
    } catch (e) {
        if (!isCurrent('achievements')) return;
        app.innerHTML = `${backButton}<h1>${tr('Επιτεύγματα και πόντοι')}</h1><p class="error" style="margin-top:1rem">${esc(e.message)}</p>`;
        app.querySelector('[data-back]').addEventListener('click', () => goBack('profile'));
        return;
    }
    if (!isCurrent('achievements')) return;
    const items = list.items.filter((a) => ACHIEVEMENTS[a.code]);
    // A partner shop of the person's city gives a gift for some: shown until they are unlocked.
    items.forEach((a) => { a.gift = list.gifts?.[a.code] || null; });
    const done = items.filter((a) => a.unlocked_at).length;
    const pinned = items.filter((a) => a.pinned).sort((x, y) => x.pinned - y.pinned);
    const next = nextUp(items);
    const groups = Object.keys(GROUPS).map((g) => [g, items.filter((a) => a.group === g)]).filter(([, l]) => l.length);
    app.innerHTML = `${backButton}
        <h1>${tr('Επιτεύγματα και πόντοι')}</h1>
        ${xpCard(me?.profile?.xp_level)}
        <section class="trophy" aria-label="${tr('Επιτεύγματα')}">
            <p class="trophy__count"><strong>${done}</strong> ${tr('από {all} επιτεύγματα', { all: items.length })}</p>
            ${bar(Math.round((done / items.length) * 100))}
            ${next ? `<p class="small">${tr('Επόμενο')}: ${badge(next.code, next.tier, { size: 'tiny' })} <strong>${esc(ACHIEVEMENTS[next.code][1])}</strong> · ${esc(amount(next))}</p>` : ''}
            <h2 class="trophy__title">📌 ${tr('Στο προφίλ μου')}</h2>
            ${pinned.length ? `<ul class="shelf">${pinned.map((a) => `<li><button type="button" data-ach="${a.code}">${badge(a.code, a.tier, { size: 'big' })}
                <strong>${esc(ACHIEVEMENTS[a.code][1])}</strong></button></li>`).join('')}</ul>`
                : `<p class="muted small">${tr('Καρφίτσωσε έως 3 επιτεύγματα για να φαίνονται πρώτα στο προφίλ σου: πάτα ένα που έχεις ξεκλειδώσει.')}</p>`}
            <label class="switch" style="margin-top:0.6rem"><input type="checkbox" id="show-ach" ${list.show_on_profile ? 'checked' : ''}> <span>${tr('Να φαίνονται στο προφίλ μου')}</span></label>
            <p class="muted small">${tr('Τα βλέπουν όσοι μπορούν να δουν το προφίλ σου. Τους πόντους σου δεν τους βλέπει κανείς άλλος, εκτός από τους πόντους του μήνα αν μπεις στην κατάταξη της πόλης.')}</p>
            <p class="error" id="ach-err" role="alert"></p>
        </section>
        ${groups.map(([g, list]) => `<h2 class="section-title">${esc(GROUPS[g])} <span class="muted small">${list.filter((a) => a.unlocked_at).length}/${list.length}</span></h2>
            <ul class="badges">${list.map((a) => `<li><button type="button" class="badge-tile${a.unlocked_at ? '' : ' badge-tile--locked'}${a.new ? ' badge-tile--new' : ''}" data-ach="${a.code}">
                ${badge(a.code, a.tier, { locked: !a.unlocked_at, secret: a.secret })}
                <span class="badge-tile__name">${esc(titleOf(a))}</span>
                ${a.gift && !a.unlocked_at ? `<span class="badge-tile__gift" title="${esc(a.gift)}">🎁</span>` : ''}
                ${a.unlocked_at ? '' : a.goal ? bar(Math.round((a.progress / a.goal) * 100)) : ''}
            </button></li>`).join('')}</ul>`).join('')}
        <section class="points" aria-label="${tr('Οι πόντοι σου')}">
            <p class="points__total"><strong>${points.data.total}</strong> <span>${points.data.total === 1 ? tr('πόντος') : tr('πόντοι')}</span></p>
            <p class="muted small">${points.data.today ? tr('Σήμερα: +{n}', { n: points.data.today }) + ' · ' : ''}${tr('Τους πόντους σου τους βλέπεις μόνο εσύ.')}</p>
            <details class="points__how"><summary>${tr('Πώς κερδίζεις πόντους')}</summary>
                <ul>
                    <li>${tr('Βόλτα: 10, και 2 για κάθε χιλιόμετρο (έως 40 τη βόλτα, 80 τη μέρα).')}</li>
                    <li>${tr('Βόλτα με Walking Buddy που την επιβεβαίωσε: 10 στον καθένα (έως 20 τη μέρα).')}</li>
                    <li>${tr('Ομαδική βόλτα που περπάτησες και κατέγραψες: 20 (έως 40 τη μέρα).')}</li>
                    <li>${tr('Οργάνωσες ομαδική βόλτα και περπάτησε κι άλλος: 15 (έως 30 τη μέρα).')}</li>
                    <li>${tr('Ολοκληρωμένη πρόκληση: 25 (έως 50 τη μέρα).')}</li>
                    <li>${tr('Η παρέα σου έπιασε τον στόχο της εβδομάδας και περπάτησες κι εσύ: 15 (έως 30 τη μέρα).')}</li>
                    <li>${tr('Μπίνγκο της εβδομάδας: 10 για κάθε γραμμή, 50 για γεμάτη κάρτα.')}</li>
                    <li>${tr('Βόλτα που έδιωξε την ομίχλη από 25 νέα εξάγωνα: 5 (έως 20 τη μέρα).')}</li>
                    <li>${tr('Γειτονιά που κράτησες ως το τέλος του μήνα: 20 (έως 100).')}</li>
                    <li>${tr('Περπάτησες 10 λεπτά δίπλα σε Walking Buddy: 15 (έως 30 τη μέρα).')}</li>
                    <li>${tr('Αποστολή της ημέρας: 15.')}</li>
                    <li>${tr('Σεντούκι θησαυρού: 5 έως 15 (έως 40 τη μέρα).')}</li>
                    <li>${tr('Ξενάγηση ως την τελευταία στάση: 30 (έως 60 τη μέρα), κάθε σωστή απάντηση: 5 (έως 40).')}</li>
                    <li>${tr('Νέα κάρτα τόπου: 3 (έως 30 τη μέρα), σπάνια: 10 (έως 50).')}</li>
                </ul>
                <p class="muted small">${tr('Μετράνε μόνο οι βόλτες που πέρασαν τον έλεγχο της καταγραφής. Ό,τι κέρδισες δεν χάνεται, ούτε αν διαγράψεις μια βόλτα.')}</p>
            </details>
        </section>
        <h2 class="section-title">${tr('Ιστορικό πόντων')}</h2>
        <ul class="ledger" id="ledger"></ul>
        <div class="row" hidden><button class="button button--quiet" type="button" data-more>${tr('Περισσότερα')}</button></div>`;
    app.querySelector('[data-back]').addEventListener('click', () => goBack('profile'));
    const byCode = Object.fromEntries(items.map((a) => [a.code, a]));
    app.querySelectorAll('[data-ach]').forEach((b) => b.addEventListener('click', () => detailSheet(byCode[b.dataset.ach], items)));
    // Opening the list is seeing them: the celebration will not show these again.
    if (items.some((a) => a.new)) api('/achievements/seen', { method: 'POST', body: {} }).catch(() => {});

    const toggle = app.querySelector('#show-ach');
    toggle.addEventListener('change', async () => {
        toggle.disabled = true;
        app.querySelector('#ach-err').textContent = '';
        try {
            const r = await api('/profile/me/privacy', { method: 'PATCH', body: { show_achievements: toggle.checked } });
            toggle.checked = !!r.data.privacy?.show_achievements;
        } catch (e) {
            toggle.checked = !toggle.checked;
            app.querySelector('#ach-err').textContent = e.message;
        } finally {
            toggle.disabled = false;
        }
    });

    const box = app.querySelector('#ledger');
    const moreBtn = app.querySelector('[data-more]');
    const addRows = (rows) => {
        box.insertAdjacentHTML('beforeend', rows.map((r) => {
            const target = { walk_session: 'walk', walk_event: 'event', challenge: 'challenge', squad: 'squad', bingo: 'bingo', neighbourhood: 'fog', place: 'places', tour: 'tour' }[r.source_type] || null;
            return `<li><button type="button" ${target && (r.source_id || target === 'bingo' || target === 'fog') ? `data-open="${target}:${r.source_id || ''}"` : 'disabled'}>
                <span>${esc(REASONS[r.reason] || tr('Πόντοι'))}<span class="muted small"> · ${esc(dateOnly(r.created_at))}</span></span>
                <span class="ledger__pts">${r.points > 0 ? '+' + r.points : `<span class="muted small">${tr('+0, όριο ημέρας')}</span>`}</span>
            </button></li>`;
        }).join(''));
        box.querySelectorAll('[data-open]:not([data-bound])').forEach((b) => {
            b.dataset.bound = '1';
            b.addEventListener('click', () => {
                const [view, id] = b.dataset.open.split(':');
                show(view, id ? Number(id) : undefined);
            });
        });
    };
    let cursor = points.meta?.next_cursor ?? null;
    if (!points.data.items.length) box.outerHTML = `<p class="muted">${tr('Ακόμη τίποτα. Κατέγραψε μια βόλτα για τους πρώτους σου πόντους.')}</p>`;
    else addRows(points.data.items);
    moreBtn.parentElement.hidden = !cursor;
    moreBtn.addEventListener('click', async () => {
        moreBtn.disabled = true;
        try {
            const r = await api('/points?limit=20&cursor=' + encodeURIComponent(cursor));
            if (!isCurrent('achievements')) return;
            addRows(r.data.items);
            cursor = r.meta?.next_cursor ?? null;
            moreBtn.parentElement.hidden = !cursor;
        } catch (e) {
            app.querySelector('#ach-err').textContent = e.message;
        } finally {
            moreBtn.disabled = false;
        }
    });
}

/** Share an achievement as a post: a few words (optional) and who sees it. */
function shareSheet(code) {
    const [icon, title] = ACHIEVEMENTS[code];
    document.querySelector('.sheet')?.remove();
    const el = document.createElement('div');
    el.className = 'sheet';
    el.innerHTML = `<div class="sheet__body" role="dialog" aria-label="${tr('Κοινοποίηση επιτεύγματος')}">
        <h2>${tr('Κοινοποίηση επιτεύγματος')}</h2>
        <p><span aria-hidden="true">${icon}</span> <strong>${esc(title)}</strong></p>
        <form id="share-ach">
            <label>${tr('Λίγα λόγια (προαιρετικά)')} <textarea name="text" rows="3" maxlength="2000"></textarea></label>
            <label>${tr('Ποιος τη βλέπει')} <select name="visibility">${Object.entries(POST_VISIBILITY).map(([v, t]) => `<option value="${v}">${t}</option>`).join('')}</select></label>
            <p class="error" role="alert"></p>
            <div class="row"><button class="button button--route" type="submit">${tr('Δημοσίευση')}</button>
                <button class="button button--quiet" type="button" data-close>${tr('Άκυρο')}</button></div>
        </form></div>`;
    document.body.append(el);
    el.addEventListener('click', (e) => { if (e.target === el || e.target.closest('[data-close]')) el.remove(); });
    onLeave(() => el.remove());
    const form = el.querySelector('form');
    api('/profile/me').then((r) => { if (form.isConnected) form.visibility.value = r.data.privacy?.default_post_visibility || 'followers'; }).catch(() => {});
    form.text.addEventListener('input', () => { form.querySelector('.error').textContent = ''; });
    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const btn = form.querySelector('[type=submit]');
        btn.disabled = true;
        try {
            const r = await api('/achievements/' + code + '/post', { method: 'POST', body: { text: form.text.value.trim() || null, visibility: form.visibility.value } });
            el.remove();
            show('post', r.data.id);
        } catch (err) {
            form.querySelector('.error').textContent = err.message;
            btn.disabled = false;
        }
    });
}

/** One achievement: the big badge, what it takes, and (unlocked) pin, story card and post. */
function detailSheet(a, items) {
    const open = !!a.unlocked_at;
    const pins = items.filter((i) => i.pinned).sort((x, y) => x.pinned - y.pinned).map((i) => i.code);
    const el = sheet(`<div class="ach-detail">
            ${badge(a.code, a.tier, { locked: !open, secret: a.secret, size: 'huge' })}
            <p class="ach-detail__tier">${esc(TIERS[a.tier] || '')}${a.secret ? ' · ' + tr('Μυστικό') : ''}</p>
            <h2>${esc(titleOf(a))}</h2>
            <p class="muted">${esc(howOf(a))}</p>
            ${a.gift && !open ? `<p class="ach-gift">${tr('🎁 Δώρο από {shop} μόλις το κερδίσεις', { shop: esc(a.gift) })}</p>` : ''}
            ${open ? `<p class="small">✓ ${esc(dateOnly(a.unlocked_at))}</p>` : a.goal ? `${bar(Math.round((a.progress / a.goal) * 100))}<p class="small">${esc(amount(a))}</p>` : ''}
        </div>
        <p class="error" role="alert"></p>
        ${open ? `<div class="ach-actions">
            <button class="button button--route" data-story>📸 ${tr('Story')}</button>
            ${a.post_id ? `<button class="button button--quiet" data-post>${tr('Δες την ανάρτηση')}</button>`
                : `<button class="button button--quiet" data-share>📝 ${tr('Στη ροή')}</button>`}
            <button class="button button--quiet" data-pin>${a.pinned ? tr('Ξεκαρφίτσωμα') : '📌 ' + tr('Καρφίτσωμα')}</button>
        </div>` : ''}
        <div class="row"><button class="button button--quiet" data-close>${tr('Κλείσιμο')}</button></div>`);
    const out = el.querySelector('.error');
    el.querySelector('[data-story]')?.addEventListener('click', (e) => storyCard(a.code, a.tier, a.unlocked_at, e.target, out));
    el.querySelector('[data-post]')?.addEventListener('click', () => { el.remove(); show('post', a.post_id); });
    el.querySelector('[data-share]')?.addEventListener('click', () => shareSheet(a.code));
    el.querySelector('[data-pin]')?.addEventListener('click', async (e) => {
        const codes = a.pinned ? pins.filter((c) => c !== a.code) : [...pins, a.code];
        if (codes.length > MAX_PINS) { out.textContent = tr('Έως 3 καρφιτσωμένα. Ξεκαρφίτσωσε πρώτα ένα άλλο.'); return; }
        e.target.disabled = true;
        try {
            await api('/achievements/pins', { method: 'PUT', body: { codes } });
            el.remove();
            show('achievements');
        } catch (x) {
            out.textContent = Object.values(x.fields || {})[0] || x.message;
            e.target.disabled = false;
        }
    });
}

/**
 * New achievements the app has not celebrated yet: a sheet with confetti, then they count as seen.
 * Called on the Feed and when a walk's result comes in; does nothing while another sheet is open.
 */
let celebrating = false;
export async function celebrate() {
    if (celebrating || document.querySelector('.sheet')) return;
    celebrating = true;
    try {
        // The highest tier first: that one gets the big badge and the share buttons.
        const rank = Object.keys(TIERS);
        const fresh = (await api('/achievements/new')).data.filter((a) => ACHIEVEMENTS[a.code])
            .sort((x, y) => rank.indexOf(y.tier) - rank.indexOf(x.tier));
        if (!fresh.length || document.querySelector('.sheet')) return;
        api('/achievements/seen', { method: 'POST', body: { codes: fresh.map((a) => a.code) } }).catch(() => {});
        navigator.vibrate?.([40, 60, 40, 60, 120]);
        const one = fresh[0];
        const el = sheet(`<div class="celebrate">
                <div class="confetti" aria-hidden="true">${Array.from({ length: 28 }, (_, i) => `<i style="--i:${i}"></i>`).join('')}</div>
                <p class="celebrate__kicker">${fresh.length === 1 ? tr('Νέο επίτευγμα!') : tr('{n} νέα επιτεύγματα!', { n: fresh.length })}</p>
                ${badge(one.code, one.tier, { size: 'huge' })}
                <h2>${esc(ACHIEVEMENTS[one.code][1])}</h2>
                <p class="muted">${esc(ACHIEVEMENTS[one.code][2])}</p>
                ${fresh.length > 1 ? `<ul class="celebrate__more">${fresh.slice(1).map((a) => `<li>${badge(a.code, a.tier, { size: 'tiny' })} ${esc(ACHIEVEMENTS[a.code][1])}</li>`).join('')}</ul>` : ''}
            </div>
            <p class="error" role="alert"></p>
            <div class="ach-actions">
                <button class="button button--route" data-story>📸 ${tr('Story')}</button>
                <button class="button button--quiet" data-share>📝 ${tr('Στη ροή')}</button>
                <button class="button button--quiet" data-all>${tr('Όλα τα επιτεύγματα')}</button>
            </div>
            <div class="row"><button class="button button--quiet" data-close>${tr('Αργότερα')}</button></div>`);
        el.querySelector('[data-story]').addEventListener('click', (e) => storyCard(one.code, one.tier, one.unlocked_at, e.target, el.querySelector('.error')));
        el.querySelector('[data-share]').addEventListener('click', () => shareSheet(one.code));
        el.querySelector('[data-all]').addEventListener('click', () => { el.remove(); show('achievements'); });
    } catch { /* offline: next time */ } finally {
        celebrating = false;
    }
}

const TIER_KICKER = { bronze: '🥉', silver: '🥈', gold: '🥇', platinum: '💎' };

/** A 1080×1920 card for stories: the badge in its tier's colours, its name, the person and the day. Shared as a PNG. */
async function storyCard(code, tier, unlockedAt, button, out) {
    const [icon, title, how] = ACHIEVEMENTS[code];
    const [light, dark] = TIER_COLOURS[tier] || TIER_COLOURS.bronze;
    button.disabled = true;
    try {
        const me = await myProfile();
        const c = document.createElement('canvas');
        c.width = 1080; c.height = 1920;
        const ctx = c.getContext('2d');
        const font = (size, weight = 700) => `${weight} ${size}px "Segoe UI", Roboto, "Noto Sans", sans-serif`;
        const bg = ctx.createLinearGradient(0, 0, 1080, 1920);
        bg.addColorStop(0, '#14324A'); bg.addColorStop(0.6, '#1E4A66'); bg.addColorStop(1, '#C2306F');
        ctx.fillStyle = bg; ctx.fillRect(0, 0, 1080, 1920);
        // Confetti.
        const colours = ['#F47A5E', '#F2C230', '#6FD0C4', '#E0457E', '#FFFFFF'];
        for (let i = 0; i < 90; i++) {
            const x = (i * 263) % 1080, y = (i * 577) % 1150 + 80, w = 10 + (i % 4) * 5;
            ctx.save(); ctx.translate(x, y); ctx.rotate((i * 37) % 180 * Math.PI / 180);
            ctx.globalAlpha = 0.55; ctx.fillStyle = colours[i % colours.length]; ctx.fillRect(-w / 2, -4, w, 8); ctx.restore();
        }
        ctx.globalAlpha = 1;
        ctx.textAlign = 'center';
        ctx.fillStyle = '#FFFFFF';
        ctx.font = font(44, 800);
        ctx.letterSpacing = '10px';
        ctx.fillText('CITYROVA', 540, 160);
        ctx.letterSpacing = '0px';
        ctx.fillStyle = '#F2C230';
        ctx.font = font(52, 800);
        ctx.fillText(tr('Νέο επίτευγμα!'), 540, 420);
        // The badge: a ring in the tier's colours, the icon inside.
        const ring = ctx.createLinearGradient(290, 520, 790, 1020);
        ring.addColorStop(0, light); ring.addColorStop(1, dark);
        ctx.beginPath(); ctx.arc(540, 770, 260, 0, Math.PI * 2); ctx.fillStyle = ring; ctx.fill();
        ctx.beginPath(); ctx.arc(540, 770, 215, 0, Math.PI * 2); ctx.fillStyle = '#FFFFFF'; ctx.fill();
        ctx.font = font(230, 400);
        ctx.textBaseline = 'middle';
        ctx.fillText(icon, 540, 785);
        ctx.textBaseline = 'alphabetic';
        ctx.fillStyle = '#FFFFFF';
        ctx.font = font(30, 800);
        ctx.fillText(`${TIER_KICKER[tier] || ''} ${(TIERS[tier] || '').toUpperCase()}`, 540, 1100);
        ctx.font = font(84, 800);
        wrap(ctx, title, 540, 1220, 940, 96, 2);
        ctx.fillStyle = '#DCE5E0';
        ctx.font = font(40, 500);
        wrap(ctx, how, 540, 1420, 900, 54, 3);
        ctx.fillStyle = '#FFFFFF';
        ctx.font = font(44, 700);
        ctx.fillText([me?.profile ? name(me.profile) : null, unlockedAt ? dateOnly(unlockedAt) : null].filter(Boolean).join(' · '), 540, 1700);
        ctx.fillStyle = '#B8C7CF';
        ctx.font = font(34, 600);
        ctx.fillText('cityrova.gr', 540, 1850);

        const data = c.toDataURL('image/png');
        if (!Share || !Files) {
            const w = window.open();
            if (w) w.document.write(`<img src="${data}" style="max-width:100%">`);
            return;
        }
        const file = await Files.writeFile({ path: 'cityrova-achievement-' + code + '.png', data: data.split(',')[1], directory: 'CACHE' });
        await Share.share({ title: 'CITYROVA', files: [file.uri], dialogTitle: tr('Μοιράσου το επίτευγμα') }).catch((e) => {
            if (!/cancel/i.test(e.message || '')) throw e;
        });
    } catch (e) {
        out.textContent = e.message;
    } finally {
        button.disabled = false;
    }
}

/** Centred text over at most `lines` lines, the last one cut with "…". */
function wrap(ctx, text, x, y, width, lineHeight, lines) {
    const words = String(text).split(/\s+/);
    const out = [];
    let line = '';
    for (const w of words) {
        const test = line ? line + ' ' + w : w;
        if (ctx.measureText(test).width > width && line) { out.push(line); line = w; } else line = test;
    }
    if (line) out.push(line);
    const shown = out.slice(0, lines);
    if (out.length > lines) shown[lines - 1] = shown[lines - 1].replace(/\s*\S*$/, '') + '…';
    shown.forEach((l, i) => ctx.fillText(l, x, y + i * lineHeight));
}
