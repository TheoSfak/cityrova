// The introduction for new accounts: seven short steps over the real screens, with the part they talk about lit up.
// It starts by itself once, on the Feed of a new account without walks, and again from Settings. Afterwards a few
// screens show a one-time hint. ("Tour" and "coach" are taken: walking tours and the voice coach.)
// Shares app.js's helpers; only functions are used from it, so the import cycle is safe.

import { tr } from './i18n.js';
import { app, api, show, own, isCurrent, Recorder } from './app.js';
import { myProfile } from './social.js';

/** An older account knows the app, even with no walks: it is not shown the introduction by itself. */
const NEW_DAYS = 14;

// Where each step stands: the screen (also its tab, lit up unless the step has no target) and the part to light up.
const STEPS = [
    { view: 'home', title: tr('Καλώς ήρθες στο CITYROVA!'), text: tr('Περπάτα στην πόλη σου, βρες παρέα για βόλτα και κράτα τις διαδρομές σου. Δες σε λίγα βήματα πού είναι τι.') },
    { view: 'home', target: '.quick', title: tr('Η Ροή σου'), text: tr('Εδώ βλέπεις βόλτες και αναρτήσεις όσων ακολουθείς. Από τα κουμπιά γράφεις ανάρτηση, ρωτάς «Πάμε βόλτα;», στέλνεις μηνύματα και βρίσκεις ομαδικές βόλτες.') },
    { view: 'discover', target: '[data-go="walkers"]', title: tr('Ανακάλυψη'), text: tr('Βρες ανθρώπους να περπατήσετε μαζί, ομαδικές βόλτες, Walking Clubs και προκλήσεις.') },
    { view: 'record', target: '[data-act="start"]', title: tr('Βόλτα'), text: tr('Πάτα «Ξεκίνα βόλτα» και περπάτα. Η διαδρομή σου καταγράφεται μόνο όσο τρέχει μια βόλτα που ξεκίνησες εσύ.') },
    { view: 'map', target: '.segments', title: tr('Χάρτης'), text: tr('Δες πού έχεις περπατήσει, πού περπατά η πόλη, και έτοιμες διαδρομές για να ακολουθήσεις.') },
    { view: 'profile', target: '[data-go="safety"]', title: tr('Προφίλ και ασφάλεια'), text: tr('Οι διαδρομές σου μένουν ιδιωτικές μέχρι να τις δημοσιεύσεις. Στο Κέντρο Ασφάλειας κρύβεις με ζώνες απορρήτου το σπίτι ή τη δουλειά σου.') },
    { view: 'home', title: tr('Αυτά ήταν!'), text: '' },
];

const HINTS = {
    record: () => tr('Στην πρώτη βόλτα το κινητό θα ρωτήσει για την τοποθεσία, για να γραφτεί η διαδρομή, και για τις ειδοποιήσεις, για να βλέπεις ότι η βόλτα τρέχει.'),
    map: () => tr('«Εγώ» δείχνει πού έχεις περπατήσει, «Πόλη» πού περπατά ο κόσμος και «Επιλεγμένες» έτοιμες διαδρομές. Με το ✏️ σχεδιάζεις δική σου.'),
    club: () => tr('Ένα Walking Club είναι μια ομάδα που περπατά μαζί. Γίνε μέλος για να παίρνεις μέρος στις βόλτες και στις αναρτήσεις του.'),
    safety: () => tr('Ξεκίνα με μια ζώνη απορρήτου γύρω από το σπίτι σου: ό,τι περπατάς μέσα της δεν φαίνεται στις διαδρομές που βλέπουν οι άλλοι.'),
};

const tabs = document.getElementById('tabs');
let el = null;      // the overlay, while the introduction is open
let at = 0;
let moving = false; // the introduction itself is changing the screen
let city = false;   // the person already has a city
let queued = 0;
let settled = false;
let sizes = null, changes = null;

// ====================================================================== when it opens

/** On the Feed: opens the introduction if this account is due for it. Resolves to whether it is open. */
export async function introOnce() {
    if (el) return true;
    if (own('intro')) return false;
    try {
        const [me, walks, rec] = await Promise.all([myProfile(), api('/walk-sessions?limit=1'), Recorder?.status().catch(() => null)]);
        if (!me) return false;
        if (walks.data.length || !(Date.now() - new Date(me.created_at) < NEW_DAYS * 86400000)) {
            own('intro', 'no');
            return false;
        }
        if (el) return true;
        if (!isCurrent('home') || document.querySelector('.sheet') || (rec && rec.state !== 'idle')) return false;
        await startIntro();
        return true;
    } catch { return false; } // offline: the next time
}

export async function startIntro() {
    if (el) return;
    el = document.createElement('div');
    el.className = 'intro';
    el.innerHTML = `<svg class="intro__dim" aria-hidden="true"></svg>
        <div class="intro__box" role="dialog" aria-modal="true" aria-labelledby="intro-title" aria-describedby="intro-text" tabindex="-1"></div>`;
    document.body.append(el);
    // Nothing behind it can be tapped, reached with Tab or read out.
    app.inert = tabs.inert = true;
    changes = new MutationObserver(place);
    changes.observe(app, { childList: true, subtree: true });
    sizes = new ResizeObserver(place);
    sizes.observe(app);
    for (const [on, type] of LISTEN) on.addEventListener(type, place, true);
    document.addEventListener('keydown', onKey, true);
    go(0);
    const me = await myProfile();
    city = Boolean(me?.profile?.city_id || me?.profile?.city);
}

const LISTEN = [[window, 'resize'], [window, 'scroll'], [document, 'animationend'], [document, 'transitionend']];

function close() {
    if (!el) return;
    el.remove();
    el = null;
    app.inert = tabs.inert = false;
    changes.disconnect();
    sizes.disconnect();
    for (const [on, type] of LISTEN) on.removeEventListener(type, place, true);
    document.removeEventListener('keydown', onKey, true);
}

/** Finished or skipped: not shown by itself again. */
function end(toCity = false) {
    own('intro', 'seen');
    close();
    show('home');
    if (toCity) show('editProfile', 'city');
}

/** Called on every change of screen: a tapped notification, a link or a sign-out closes it, to come back another time. */
export function introLeft() {
    if (!moving) close();
}

/** Android's Back: the step before, or out from the first one. False when it is not open. */
export function introBack() {
    if (!el) return false;
    if (at) go(at - 1); else end();
    return true;
}

function onKey(e) {
    if (e.key !== 'Escape') return;
    e.stopPropagation();
    introBack();
}

// ====================================================================== a step

function go(i) {
    at = i;
    const s = STEPS[i];
    const last = i === STEPS.length - 1;
    if (!isCurrent(s.view)) {
        moving = true;
        try { show(s.view); } finally { moving = false; }
    }
    const text = last ? (city ? tr('Καλές βόλτες! Θα βρεις ξανά αυτή την ξενάγηση στις Ρυθμίσεις.') : tr('Διάλεξε την πόλη σου, για να δεις βόλτες και ανθρώπους κοντά σου.')) : s.text;
    const next = !last ? tr('Επόμενο') : city ? tr('Πάμε!') : tr('Διάλεξε την πόλη σου');
    const box = el.querySelector('.intro__box');
    box.innerHTML = `<p class="intro__count">${tr('{i} από {n}', { i: i + 1, n: STEPS.length })}</p>
        <h2 id="intro-title">${s.title /* esc-check: our own text, from STEPS */}</h2>
        <p id="intro-text">${text}</p>
        <div class="row"><button type="button" class="button button--route" data-next>${next}</button>
            ${last && city ? '' : `<button type="button" class="button button--quiet" data-skip>${last ? tr('Αργότερα') : tr('Παράλειψη')}</button>`}</div>`;
    box.querySelector('[data-next]').addEventListener('click', () => { if (!last) go(i + 1); else end(!city); });
    box.querySelector('[data-skip]')?.addEventListener('click', () => end());
    box.scrollTop = 0;
    box.focus({ preventScroll: true });
    place();
}

/** Lights up the step's part of the screen and puts the box beside it; again whenever the screen under it changes. */
function place(e) {
    if (e?.type !== 'scroll') settled = false;
    queued ||= requestAnimationFrame(() => { queued = 0; if (el) layout(); });
}

const GAP = 12;

function layout() {
    const s = STEPS[at];
    const w = window.innerWidth, h = window.innerHeight;
    const top = parseFloat(getComputedStyle(el).paddingTop) || 0;
    const bar = tabs.getBoundingClientRect();
    const node = s.target && app.querySelector(s.target);
    let r = node?.getBoundingClientRect();
    if (r && !r.width) r = null;
    const card = el.querySelector('.intro__box'), box = card.style;
    box.maxHeight = 'none';
    const need = card.offsetHeight + 2 * GAP + 6;
    const free = () => Math.max(r.top - top, bar.top - r.bottom);
    // Out of sight, or with no room beside it for the box: up near the top, or if the page does not scroll that
    // far, down by the tabs. Tried once each time the screen changes, so it never keeps scrolling back and forth.
    if (r && !settled && (r.top < top || r.bottom > bar.top - GAP || free() < need)) {
        settled = true;
        window.scrollBy(0, r.top - top - 20);
        r = node.getBoundingClientRect();
        if (free() < need) {
            window.scrollBy(0, r.bottom - bar.top + 2 * GAP);
            r = node.getBoundingClientRect();
        }
    }

    const holes = [];
    if (r) holes.push([r, 6, 20]);
    if (s.target) {
        // The Walk tab's round icon stands out above its button.
        const tab = tabs.querySelector(`[data-tab="${s.view}"]`), b = tab.getBoundingClientRect();
        const y = Math.min(b.top, tab.querySelector('.tab__icon').getBoundingClientRect().top - 4);
        holes.push([{ left: b.left, top: y, width: b.width, height: b.bottom - y }, 0, 16]);
    }
    const boxes = holes.map(([b, pad, round]) => ({ x: b.left - pad, y: b.top - pad, w: b.width + 2 * pad, h: b.height + 2 * pad, r: Math.min(round, b.height / 2 + pad) }));
    const cut = boxes.map((b) => `M${b.x + b.r} ${b.y}h${b.w - 2 * b.r}a${b.r} ${b.r} 0 0 1 ${b.r} ${b.r}v${b.h - 2 * b.r}a${b.r} ${b.r} 0 0 1 ${-b.r} ${b.r}h${2 * b.r - b.w}a${b.r} ${b.r} 0 0 1 ${-b.r} ${-b.r}v${2 * b.r - b.h}a${b.r} ${b.r} 0 0 1 ${b.r} ${-b.r}z`).join('');
    el.querySelector('.intro__dim').innerHTML = `<path class="intro__shade" fill-rule="evenodd" d="M0 0H${w}V${h}H0Z${cut}"/><path class="intro__ring" d="${cut}"/>`;

    // Beside the lit part, on its roomier side; without one, in the middle (or just above the tabs, to show the tab).
    box.top = box.bottom = 'auto';
    const above = r ? r.top - top : 0, below = r ? bar.top - r.bottom : 0;
    if (!s.target) {
        box.top = '50%';
        box.translate = '0 -50%';
        box.maxHeight = `${h - top - 2 * GAP}px`;
        return;
    }
    box.translate = 'none';
    if (Math.max(above, below) < Math.min(need, 220)) { // no room beside it (or not there yet): over it
        box.bottom = `${h - bar.top + GAP}px`;
        box.maxHeight = `${bar.top - top - 2 * GAP}px`;
    } else if (below >= above) {
        box.top = `${r.bottom + 6 + GAP}px`;
        box.maxHeight = `${below - 6 - 2 * GAP}px`;
    } else {
        box.bottom = `${h - r.top + 6 + GAP}px`;
        box.maxHeight = `${above - 6 - 2 * GAP}px`;
    }
}

// ====================================================================== hints

/** A screen's hint, for those who saw the introduction, until they close it. */
export function hint(key) {
    if (el || own('intro') !== 'seen' || own('hint.' + key) === '1') return '';
    return `<aside class="hint" data-hint="${key}"><p>💡 ${HINTS[key]()}</p>
        <button type="button" class="linkish" data-hint-close>${tr('Κατάλαβα')}</button></aside>`;
}

export const hintDone = (key) => own('hint.' + key, '1');

document.addEventListener('click', (e) => {
    const card = e.target.closest?.('[data-hint-close]')?.closest('[data-hint]');
    if (!card) return;
    hintDone(card.dataset.hint);
    card.remove();
});
