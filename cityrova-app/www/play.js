// Play on the Walk screen: the mission of the day ("🎲 Δώσε μου αποστολή") and the race against your past self
// ("👻 Αγώνας με τον παλιό σου εαυτό").
//  - The mission is drawn and checked by the server (/missions/today); this module holds the missions' texts.
//  - The race: the person picks one of their earlier walks; its distance and time go to the voice coach (coach.js),
//    which says during the walk how far ahead or behind that walk's average pace they are. The screen shows the
//    same, and the result says who won. The choice stays on the phone and lasts one walk.
// Shares app.js's helpers; only functions are used from it at run time, so the import cycles are safe.

import { tr } from './i18n.js';
import { app, api, esc, km, clock, when } from './app.js';
import { sheet } from './social.js';

// ------------------------------------------------------------------ the mission of the day

export const MISSIONS = {
    km2: ['🚶', () => tr('Περπάτα τουλάχιστον 2 χιλιόμετρα σε μία βόλτα.')],
    min30: ['⏱️', () => tr('Περπάτα τουλάχιστον 30 λεπτά σε μία βόλτα.')],
    streets: ['🗺️', () => tr('Περπάτα δρόμους που δεν έχεις περπατήσει ποτέ: καθάρισε 25 κομμάτια ομίχλης.')],
    place: ['🃏', () => tr('Ξεκλείδωσε μια νέα κάρτα τόπου.')],
    moment: ['📸', () => tr('Κράτα μια Στιγμή της βόλτας: μια φωτογραφία από τον δρόμο σου.')],
    loop: ['🔁', () => tr('Κάνε κύκλο: τελείωσε εκεί που ξεκίνησες, με τουλάχιστον 800 μέτρα.')],
    far: ['🧭', () => tr('Φτάσε 1 χιλιόμετρο μακριά από εκεί που ξεκίνησες, σε ευθεία γραμμή.')],
};

/** The slot on the Walk screen; mission(box) fills it. */
export const missionSlot = () => '<div id="mission" class="mission-slot"></div>';

let missionCache = null;
let missionAt = 0;

/**
 * Draws the mission card: ask for one, today's (with one re-draw), or done. The Walk screen redraws with every
 * GPS update, so the server is asked at most every minute unless `fresh`.
 */
export async function mission(box, fresh = false) {
    if (!box) return;
    if (missionCache) draw(box, missionCache);
    if (!fresh && Date.now() - missionAt < 60000) return;
    missionAt = Date.now();
    try {
        missionCache = (await api('/missions/today')).data;
    } catch { return; /* offline: the card waits */ }
    // The screen may have been redrawn meanwhile: fill the box that is there now.
    const now = box.isConnected ? box : app.querySelector('#mission');
    if (now) draw(now, missionCache);
}

function draw(box, d) {
    const m = d.mission;
    const pts = esc(String(d.points));
    if (!m) {
        box.innerHTML = `<button type="button" class="mission mission--ask" data-mission-draw>
            <span class="mission__icon" aria-hidden="true">🎲</span>
            <span><strong>${tr('Δώσε μου αποστολή')}</strong><span class="muted small">${tr('Μια μικρή πρόκληση για τη σημερινή βόλτα · +{n} πόντοι', { n: pts })}</span></span></button>`;
    } else {
        const [icon, text] = MISSIONS[m.code] || ['🎯', () => ''];
        box.innerHTML = `<div class="mission ${m.done ? 'mission--done' : ''}">
            <span class="mission__icon" aria-hidden="true">${m.done ? '✅' : icon}</span>
            <span><strong>${m.done ? tr('Αποστολή εξετελέσθη! +{n} πόντοι', { n: pts }) : tr('Αποστολή της ημέρας · +{n} πόντοι', { n: pts })}</strong>
                <span class="small">${esc(text())}</span>
                ${m.done ? `<span class="muted small">${tr('Αύριο έχει νέα.')}</span>` : ''}</span>
            ${!m.done && m.rerolls_left > 0 ? `<button type="button" class="button button--quiet mission__again" data-mission-again>${tr('🎲 Άλλη')}</button>` : ''}
        </div><p class="error small" role="alert" data-mission-err></p>`;
    }
    const run = async (path, b) => {
        b.disabled = true;
        try {
            missionCache = (await api(path, { method: 'POST' })).data;
            const now = box.isConnected ? box : app.querySelector('#mission');
            if (now) draw(now, missionCache);
        } catch (x) {
            b.disabled = false;
            const e = box.querySelector('[data-mission-err]');
            if (e) e.textContent = x.message;
        }
    };
    box.querySelector('[data-mission-draw]')?.addEventListener('click', (e) => run('/missions/today', e.currentTarget));
    box.querySelector('[data-mission-again]')?.addEventListener('click', (e) => run('/missions/today/reroll', e.currentTarget));
}

// ------------------------------------------------------------------ the race against your past self

const GHOST = 'crv.ghost';

/** The walk being raced: {id, m, ms, at}, or null. */
export function ghost() {
    try {
        const g = JSON.parse(localStorage.getItem(GHOST) || 'null');
        return g && g.m > 0 && g.ms > 0 ? g : null;
    } catch { return null; }
}

export function setGhost(g) {
    if (g) localStorage.setItem(GHOST, JSON.stringify(g));
    else localStorage.removeItem(GHOST);
}

/** For the coach: the earlier walk's distance and time. */
export const ghostConfig = () => {
    const g = ghost();
    return g ? { m: g.m, ms: g.ms } : null;
};

/** The Walk screen's line before a walk: race someone, or who is being raced. */
export function ghostButton() {
    const g = ghost();
    return `<button type="button" class="coach-line" data-ghost>
        <span aria-hidden="true">👻</span>
        <span><strong>${tr('Αγώνας με τον παλιό σου εαυτό')}</strong>
            <span class="muted small">${g ? tr('{km} km σε {time}, {date}', { km: km(g.m), time: clock(g.ms), date: esc(when(g.at)) }) : tr('Διάλεξε μια παλιά σου βόλτα και προσπάθησε να τη νικήσεις')}</span></span>
        <span aria-hidden="true">›</span></button>`;
}

/** Seconds ahead (positive) or behind of the earlier walk's average pace, at this distance; null too early. */
export function ghostGap(s) {
    const g = ghost();
    if (!g || !(s.distanceMeters >= 100)) return null;
    return Math.round((s.distanceMeters / g.m * g.ms - s.elapsedMs) / 1000);
}

const mmss = (sec) => `${Math.floor(sec / 60)}:${String(sec % 60).padStart(2, '0')}`;

/** During a walk: "👻 0:40 ahead", or, once past the earlier walk's distance, who won. */
export function ghostLive(s) {
    const g = ghost();
    if (!g) return '';
    if (s.distanceMeters >= g.m) {
        const won = s.elapsedMs <= g.ms;
        return `<p class="ghost ${won ? 'ghost--ahead' : 'ghost--behind'}" role="status">${won
            ? tr('👻 Νίκησες τον παλιό σου εαυτό! Έφτασες τα {km} km πιο γρήγορα.', { km: km(g.m) })
            : tr('👻 Ο παλιός σου εαυτός ήταν πιο γρήγορος αυτή τη φορά. Την επόμενη!')}</p>`;
    }
    const gap = ghostGap(s);
    if (gap === null) return `<p class="ghost" role="status">${tr('👻 Ο αγώνας ξεκινά: {km} km να τον φτάσεις.', { km: km(g.m) })}</p>`;
    if (Math.abs(gap) < 5) return `<p class="ghost" role="status">${tr('👻 Πας ακριβώς όσο ο παλιός σου εαυτός')}</p>`;
    return `<p class="ghost ${gap > 0 ? 'ghost--ahead' : 'ghost--behind'}" role="status">${gap > 0
        ? tr('👻 {t} μπροστά από τον παλιό σου εαυτό', { t: mmss(gap) })
        : tr('👻 {t} πίσω από τον παλιό σου εαυτό', { t: mmss(-gap) })}</p>`;
}

/** The result of a finished walk against the earlier one: by average pace when shorter, by time when as long. */
export function ghostResult(w, g) {
    if (!g || !w.distance_meters || !w.active_duration_seconds) return '';
    const mine = w.active_duration_seconds / w.distance_meters;
    const theirs = g.ms / 1000 / g.m;
    const won = mine <= theirs;
    return `<p class="small ghost ${won ? 'ghost--ahead' : 'ghost--behind'}">${won
        ? tr('👻 Νίκησες τον παλιό σου εαυτό: πιο γρήγορος ρυθμός από τη βόλτα της {date}.', { date: esc(when(g.at)) })
        : tr('👻 Η βόλτα της {date} είχε πιο γρήγορο ρυθμό. Ξαναπροσπάθησε!', { date: esc(when(g.at)) })}</p>`;
}

/** Picks an earlier walk to race (validated, at least 500 m), or turns the race off. `done` redraws. */
export async function ghostSheet(done) {
    const el = sheet(`<h2>👻 ${tr('Αγώνας με τον παλιό σου εαυτό')}</h2>
        <p class="muted small">${tr('Διάλεξε μια παλιά σου βόλτα. Όσο περπατάς, βλέπεις, και ακούς με τον φωνητικό προπονητή, πόσο μπροστά ή πίσω είσαι από τον ρυθμό της. Ισχύει για την επόμενη βόλτα.')}</p>
        <div data-list><p class="muted">${tr('Φόρτωση…')}</p></div>
        <div class="row">${ghost() ? `<button class="button button--quiet" data-off>${tr('Χωρίς αγώνα')}</button>` : ''}
            <button class="button button--route" data-close>${tr('Έτοιμο')}</button></div>`);
    const close = () => { el.remove(); done?.(); };
    el.querySelector('[data-close]').addEventListener('click', close);
    el.querySelector('[data-off]')?.addEventListener('click', () => { setGhost(null); close(); });
    let walks = [];
    try {
        walks = (await api('/walk-sessions?limit=50')).data
            .filter((w) => w.status === 'completed' && w.validation_status === 'valid' && w.distance_meters >= 500 && w.active_duration_seconds > 0)
            .slice(0, 15);
    } catch (x) {
        el.querySelector('[data-list]').innerHTML = `<p class="error">${esc(x.message)}</p>`;
        return;
    }
    const chosen = ghost()?.id;
    el.querySelector('[data-list]').innerHTML = walks.length ? `<ul class="walks">${walks.map((w) => `<li>
        <a href="#" data-pick="${w.id}" aria-current="${w.id === chosen}"><strong>${km(w.distance_meters)} km</strong>
            <span class="muted">${clock(w.active_duration_seconds * 1000)}</span>
            <span class="when">${esc(w.route?.title || '')}${w.route?.title ? ' · ' : ''}${esc(when(w.started_at))}</span></a></li>`).join('')}</ul>`
        : `<p class="notice">${tr('Χρειάζεσαι πρώτα μια ολοκληρωμένη βόλτα από 500 μέτρα και πάνω.')}</p>`;
    el.querySelectorAll('[data-pick]').forEach((a) => a.addEventListener('click', (e) => {
        e.preventDefault();
        const w = walks.find((x) => x.id === Number(a.dataset.pick));
        setGhost({ id: w.id, m: w.distance_meters, ms: w.active_duration_seconds * 1000, at: w.started_at });
        close();
    }));
}

/** The record screen redraws often; the mission box keeps its card between draws. */
export function mountPlay(onChange) {
    mission(app.querySelector('#mission'));
    app.querySelector('[data-ghost]')?.addEventListener('click', () => ghostSheet(onChange));
}
