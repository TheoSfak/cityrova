// The voice coach ("Φωνητικός προπονητής"): spoken updates during a walk, by the native recorder so it keeps
// talking with the screen off. This module keeps the settings on the phone, hands the recorder every phrase
// in the app's language and the city's locked place cards, and draws the settings sheet. Nothing about the
// coach goes to the server: the cards list is the album the app already reads.
// Shares app.js's helpers; only functions are used from it at run time, so the import cycles are safe.

import { tr, locale } from './i18n.js';
import { api, esc, Recorder } from './app.js';
import { sheet } from './social.js';
import { kindOf } from './places.js';
import { ghostConfig } from './play.js';

const KEY = 'crv.coach';
const EVERY = {
    km: () => tr('κάθε χιλιόμετρο'),
    half: () => tr('κάθε μισό χιλιόμετρο'),
    '5min': () => tr('κάθε 5 λεπτά'),
    '10min': () => tr('κάθε 10 λεπτά'),
};

export function coachSettings() {
    let saved = {};
    try {
        saved = JSON.parse(localStorage.getItem(KEY) || '{}') || {};
    } catch { /* a damaged entry starts over */ }
    return { enabled: false, every: 'km', cards: true, ...saved };
}

function save(s) {
    localStorage.setItem(KEY, JSON.stringify({ enabled: !!s.enabled, every: EVERY[s.every] ? s.every : 'km', cards: !!s.cards }));
}

/** Every line the coach may say, in the app's language; the recorder fills in the {numbers}. */
function phrases() {
    return {
        km_one: tr('1 χιλιόμετρο'),
        km_many: tr('{n} χιλιόμετρα'),
        min_one: tr('1 λεπτό'),
        min_many: tr('{n} λεπτά'),
        split: tr('{dist}, {time}. {pace}'),
        pace: tr('Ρυθμός {pm} λεπτά και {ps} δευτερόλεπτα ανά χιλιόμετρο.'),
        paused: tr('Παύση βόλτας.'),
        resumed: tr('Συνεχίζουμε τη βόλτα.'),
        finished: tr('Τέλος βόλτας. {dist} σε {time}. Μπράβο!'),
        card: tr('Σε περίπου {m} μέτρα, μια κλειδωμένη κάρτα: {kind}.'),
        card_rare: tr('Σε περίπου {m} μέτρα, μια σπάνια κλειδωμένη κάρτα: {kind}!'),
        sec_many: tr('{n} δευτερόλεπτα'),
        ghost_ahead: tr('Είσαι {t} μπροστά από τον παλιό σου εαυτό.'),
        ghost_behind: tr('Είσαι {t} πίσω από τον παλιό σου εαυτό.'),
        ghost_even: tr('Πας ακριβώς όσο ο παλιός σου εαυτός.'),
        ghost_won: tr('Νίκησες τον παλιό σου εαυτό! Μπράβο!'),
        ghost_lost: tr('Ο παλιός σου εαυτός ήταν πιο γρήγορος αυτή τη φορά. Την επόμενη!'),
    };
}

let cards = { at: 0, list: [] };

/** The city's locked place cards as [lat, lng, kind, rare], read at most every 10 minutes. */
export async function lockedCards() {
    if (Date.now() - cards.at < 600000) return cards.list;
    try {
        const d = (await api('/places')).data;
        cards = { at: Date.now(), list: (d.cards || []).filter((c) => !c.unlocked).slice(0, 300).map((c) => [c.lat, c.lng, kindOf(c.kind)[1], c.rare ? 1 : 0]) };
    } catch {
        cards.at = Date.now();
    }
    return cards.list;
}

/** Hands the recorder the settings, phrases and (when wanted) the locked cards. Call before a walk starts. */
export async function syncCoach(fresh = false) {
    if (!Recorder) return;
    const s = coachSettings();
    if (fresh) cards.at = 0;
    const config = {
        enabled: s.enabled, every: s.every, cards: s.cards, lang: locale, decimal: locale === 'en' ? '.' : ',',
        phrases: phrases(),
        places: s.enabled && s.cards ? await lockedCards() : [],
        ghost: ghostConfig(),
    };
    await Recorder.setCoach({ config: JSON.stringify(config) }).catch(() => {});
}

/** The recorder screen's line: what the coach does now, opening its settings. */
export function coachButton() {
    const s = coachSettings();
    return `<button type="button" class="coach-line" data-coach>
        <span aria-hidden="true">${s.enabled ? '🔊' : '🔇'}</span>
        <span><strong>${tr('Φωνητικός προπονητής')}</strong>
            <span class="muted small">${s.enabled ? EVERY[s.every]() + (s.cards ? ' · ' + tr('κάρτες τόπων') : '') : tr('κλειστός')}</span></span>
        <span aria-hidden="true">›</span></button>`;
}

/** The settings sheet; `done` redraws the screen it came from. */
export function coachSheet(done) {
    const s = coachSettings();
    const el = sheet(`<h2>🔊 ${tr('Φωνητικός προπονητής')}</h2>
        <p class="muted small">${tr('Σου λέει πώς πας όσο περπατάς, και με την οθόνη κλειστή, χαμηλώνοντας λίγο τη μουσική σου. Μιλάει το ίδιο το κινητό σου: τίποτα δεν στέλνεται πουθενά.')}</p>
        <label class="switch"><input type="checkbox" name="enabled" ${s.enabled ? 'checked' : ''}> <span>${tr('Ενεργός')}</span></label>
        <fieldset class="coach-every"><legend class="label-like">${tr('Πόσο συχνά')}</legend>
            ${Object.entries(EVERY).map(([k, label]) => `<label class="switch"><input type="radio" name="every" value="${k}" ${s.every === k ? 'checked' : ''}> <span>${esc(label())}</span></label>`).join('')}
        </fieldset>
        <label class="switch"><input type="checkbox" name="cards" ${s.cards ? 'checked' : ''}> <span>${tr('Πες μου όταν πλησιάζω μια κλειδωμένη κάρτα τόπου')}</span></label>
        <div class="row"><button class="button button--quiet" data-try>▶ ${tr('Δοκιμή')}</button>
            <button class="button button--route" data-close>${tr('Έτοιμο')}</button></div>`);
    const read = () => ({
        enabled: el.querySelector('[name=enabled]').checked,
        every: el.querySelector('[name=every]:checked')?.value || 'km',
        cards: el.querySelector('[name=cards]').checked,
    });
    el.addEventListener('change', async () => {
        save(read());
        await syncCoach(true);
    });
    el.querySelector('[data-try]').addEventListener('click', () => {
        const p = phrases();
        const text = p.split.replace('{dist}', p.km_many.replace('{n}', '2')).replace('{time}', p.min_many.replace('{n}', '23'))
            .replace('{pace}', p.pace.replace('{pm}', '11').replace('{ps}', '30'));
        Recorder?.coachSay({ text, lang: locale }).catch(() => {});
    });
    // Closing (the button or a tap outside) redraws the recorder screen with the new line.
    new MutationObserver((_, obs) => {
        if (!el.isConnected) {
            obs.disconnect();
            done?.();
        }
    }).observe(document.body, { childList: true });
}
