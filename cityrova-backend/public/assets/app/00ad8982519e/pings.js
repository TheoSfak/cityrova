// «Πάμε μια βόλτα;» (Phase 9 step 7): a short-lived invitation that only Walking Buddies see. The Feed shows the
// active ones; a ping's screen has the answers ("Μέσα!" or "Ίσως"), who answered (for its author only) and
// the short chat of the author and those who answered. A ping names an area, never an address or a point.
// A ping can also go to one buddy: only the two of them see it, and its chat is open to both at once.
// The chat asks for new messages every 2 seconds while it is on screen, and at once when the app comes back.
// Shares app.js's helpers; only functions are used from it at run time, so the import cycle is safe.

import { tr } from './i18n.js';
import { mouse } from './web.js';
import { app, api, esc, name, cityName, show, replace, goBack, isCurrent, onLeave, time, fieldErrors, loadCityOptions, backgrounded, BG_RECHECK_MS, ICON } from './app.js';
import { reportSheet, myId, buddies } from './social.js';
import { avatar } from './profile.js';
import { meetSection } from './whereabouts.js';
import { confirmSheet } from './leave.js';
import { checkAnswers, sayWaiting } from './answers.js';

const backButton = `<button class="back" data-back>${tr('‹ Πίσω')}</button>`;
const back = () => app.querySelector('[data-back]')?.addEventListener('click', () => goBack('home'));
const firstError = (x) => Object.values(x.fields || {})[0] || x.message;

export const ANSWER = { in: tr('Μέσα!'), maybe: tr('Ίσως') };
const MY_ANSWER = { in: tr('Είπες «Μέσα!»'), maybe: tr('Είπες «Ίσως»') };
const HOURS = { 60: tr('1 ώρα'), 120: tr('2 ώρες'), 180: tr('3 ώρες'), 240: tr('4 ώρες') };

/**
 * The ready invitations: the text goes as it is, the city is the person's own, it lasts an hour. Each has its photo,
 * its short name under the small picture, and the part that must stay in view: on a phone, and in the wide strip of a
 * computer. Where the words would cover what matters, the poster has another photo or part.
 */
const IDEAS = () => [
    ['🚶', tr('Βόλτα τώρα; Ποιος έρχεται;'), tr('Τώρα'), 'street', ['50% 35%', '50% 24%']],
    ['☕', tr('Καφές και βόλτα;'), tr('Καφές'), 'coffee', ['62% 30%', '62% 14%']],
    ['🌅', tr('Βόλτα στο ηλιοβασίλεμα;'), tr('Ηλιοβασίλεμα'), 'dusk', ['40% 62%', '40% 62%'], 'dusk', ['40% 100%', '40% 66%']],
    ['🐕', tr('Βγάζω τον σκύλο βόλτα, έρχεσαι;'), tr('Σκύλος'), 'dogs', ['45% 80%', '45% 80%'], 'dogs-tall', ['50% 54%', '50% 46%']],
    ['🌊', tr('Βόλτα δίπλα στη θάλασσα;'), tr('Θάλασσα'), 'sea', ['50% 12%', '50% 12%']],
    ['🍦', tr('Βόλτα για παγωτό;'), tr('Παγωτό'), 'icecream', ['50% 12%', '50% 14%']],
];
const QUICK_MINUTES = 60;

const isOpen = (p) => p.status === 'active' && new Date(p.expires_at) > new Date();

/** Where and until when: the area, the city and the time it ends (or that it ended). */
function facts(p) {
    const place = [p.area_label, p.city ? cityName(p.city) : null].filter(Boolean).map(esc).join(', ');
    const until = isOpen(p) ? `${tr('έως')} ${esc(time(p.expires_at))}`
        : p.status === 'cancelled' ? tr('Ακυρώθηκε') : tr('Έληξε');
    return [place ? '📍 ' + place : '', until].filter(Boolean).join(' · ');
}

/** "2 μέσα · 1 ίσως", or null when nobody answered yet. */
function counts(p) {
    const parts = [];
    if (p.counts.in) parts.push(`${p.counts.in} ${tr('μέσα')}`);
    if (p.counts.maybe) parts.push(`${p.counts.maybe} ${tr('ίσως')}`);
    return parts.length ? parts.join(' · ') : null;
}

/** The "Μέσα!" and "Ίσως" buttons; the chosen one is pressed, and pressing it again takes the answer back. */
const answerButtons = (p) => Object.entries(ANSWER).map(([k, t]) =>
    `<button type="button" class="button ${k === 'in' ? 'button--route' : 'button--quiet'}" data-answer="${k}" aria-pressed="${p.my_response === k}">${t}</button>`).join('')
    + (p.my_response === 'in' ? '' : `<button type="button" class="button button--quiet" data-answer="soon">${tr('⏱️ Σε 15′')}</button>`);

/** "soon" is a "Μέσα!" that also tells the chat when: one tap instead of an answer and a message. */
export async function answerPing(p, status) {
    if (status === 'soon') {
        const r = (await api(`/pings/${p.id}/response`, { method: 'PUT', body: { status: 'in' } })).data;
        checkAnswers();
        await api(`/pings/${p.id}/messages`, { method: 'POST', body: { body: '⏱️ ' + tr('Μέσα! Είμαι εκεί σε 15 λεπτά') } }).catch(() => {});
        return r;
    }
    const next = p.my_response === status ? 'none' : status;
    const answered = (await api(`/pings/${p.id}/response`, { method: 'PUT', body: { status: next } })).data;
    checkAnswers();
    return answered;
}

/** An invite to one person or to some, not to all buddies. */
const byName = (p) => !!p.invitee || p.invited_count != null;

/** Who a ping is from, as its card and screen say it: yours, an invite to you alone, or a buddy's to all. */
function who(p) {
    if (p.is_mine && p.invitees) return tr('Η πρόσκλησή σου σε {n} άτομα', { n: p.invited_count });
    if (p.is_mine) return p.invitee ? tr('Η πρόσκλησή σου στον/στην {name}', { name: esc(name(p.invitee)) }) : tr('Η πρόσκλησή σου');
    return byName(p) ? tr('{name} σε καλεί για βόλτα', { name: esc(name(p.author)) }) : esc(name(p.author));
}

function pingCard(p) {
    const n = counts(p);
    return `<article class="ping ${p.is_mine ? 'ping--mine' : ''} ${byName(p) ? 'ping--invite' : ''}" data-ping="${p.id}">
        <button type="button" class="ping__open" data-open>
            <span class="ping__who">${avatar(p.is_mine && p.invitee ? p.invitee : p.author, 'mini-avatar')}
                <strong>${who(p)}</strong></span>
            <span class="ping__msg">${esc(p.message)}</span>
            <span class="ping__facts">${facts(p)}${n && !p.invitee ? ' · ' + n : ''}</span>
        </button>
        <div class="row">
            ${p.is_mine
                ? `<button type="button" class="button button--quiet" data-open>💬 ${p.invitee ? tr('Συζήτηση') : tr('Συζήτηση και απαντήσεις')}</button>`
                : `${answerButtons(p)}${p.can_chat ? `<button type="button" class="button button--quiet" data-open>💬 ${tr('Συζήτηση')}</button>` : ''}`}
        </div>
        <p class="error small" role="alert" data-err></p>
    </article>`;
}

/** The Feed's pings: the person's own first, then their buddies'. The box stays empty (and hidden) without any. */

/**
 * Ready lines for the walk chat. The one who invited (or said "I'm coming") gets lines for the way there;
 * the one invited, often the walker already out, asks for something on the way.
 */
const QUICK_BRING = () => [
    ['☕', tr('Φέρε μου έναν καφέ!')],
    ['🥪', tr('Πάρε ένα σάντουιτς για μένα')],
    ['💧', tr('Φέρε ένα νερό')],
    ['🍦', tr('Ένα παγωτό θα ήταν τέλειο')],
    ['🐕', tr('Φέρε και τον σκύλο!')],
    ['🧥', tr('Πάρε μια ζακέτα, κάνει ψύχρα')],
];
const QUICK_WAY = () => [
    ['👍', tr('Εντάξει, έρχομαι!')],
    ['⏱️', tr('Είμαι εκεί σε 10 λεπτά')],
    ['📍', tr('Πού ακριβώς είσαι;')],
    ['✋', tr('Έφτασα!')],
];

function quickRow(p) {
    const lines = p.is_mine ? QUICK_WAY() : [...QUICK_BRING(), ...QUICK_WAY().slice(0, 1)];
    return `<div class="qlines" role="group" aria-label="${tr('Γρήγορα μηνύματα')}">
        ${lines.map(([icon, text]) => `<button type="button" class="qline" data-quick="${esc(icon + ' ' + text)}"><span aria-hidden="true">${icon}</span> ${esc(text)}</button>`).join('')}
    </div>`;
}

export async function loadPings(box, onList) {
    let list;
    try {
        list = (await api('/pings')).data;
    } catch { return; /* the rest of the Feed still loads */ }
    if (!box.isConnected) return;
    box.innerHTML = list.length ? `<h2 class="section-title">${tr('Πάμε μια βόλτα;')}</h2>${list.map(pingCard).join('')}` : '';
    onList?.(list);
    box.querySelectorAll('[data-ping]').forEach((card) => {
        const p = list.find((x) => x.id === Number(card.dataset.ping));
        card.querySelectorAll('[data-open]').forEach((b) => b.addEventListener('click', () => show('ping', p.id)));
        card.querySelectorAll('[data-answer]').forEach((b) => b.addEventListener('click', async () => {
            card.querySelectorAll('[data-answer]').forEach((x) => { x.disabled = true; });
            try {
                await answerPing(p, b.dataset.answer);
                loadPings(box, onList);
            } catch (x) {
                card.querySelector('[data-err]').textContent = firstError(x);
                card.querySelectorAll('[data-answer]').forEach((y) => { y.disabled = false; });
            }
        }));
    });
}

// ------------------------------------------------------------------ a new ping

/** More buddies than this get a search box, and no invitation names more than MAX_PEOPLE (PingService::MAX_INVITEES). */
const SEARCH_FROM = 12;
const MAX_PEOPLE = 20;
const plain = (s) => s.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/\u03c2/g, '\u03c3');

/**
 * A new ping, as a poster: the idea picked from the small photos fills the top, then who it is for (all Walking
 * Buddies, or the ones picked here), then Send. "Write your own" swaps the ideas for a form; one Send shows at a
 * time. One picked person makes it an invite to them alone. arg.to (a person, from their profile) starts with them
 * picked. Sending opens the ping, with its chat.
 */
export async function viewPingNew(arg = {}) {
    const to = arg?.to || null;
    const ideas = IDEAS();
    app.innerHTML = `<header class="poster">
            <img id="poster-photo" alt="">
            <button type="button" class="round" data-back aria-label="${tr('Πίσω')}">${ICON.back}</button>
            <h1 class="visually-hidden">${tr('Πάμε μια βόλτα;')}</h1>
            <p class="poster__text" id="poster-text" aria-hidden="true"></p>
        </header>
        <div class="poster__sheet">
        <fieldset class="ideas" id="ideas"><legend class="visually-hidden">${tr('Διάλεξε ιδέα')}</legend>
            ${ideas.map(([, text, short, photo, at], i) => `<label class="idea"><input type="radio" name="idea" value="${i}" aria-label="${esc(text)}" ${i ? '' : 'checked'}>
                <img src="img/${photo}.webp" alt="" style="--at: ${at[0]}; --wide: ${at[1]}"><span aria-hidden="true">${esc(short)}</span></label>`).join('')}
        </fieldset>
        <section class="towhom">
            <fieldset class="vibes"><legend>${tr('Σε ποιον;')}</legend>
                <label><input type="radio" name="towhom" value="all" ${to ? '' : 'checked'}><span>${tr('Όλοι οι Walking Buddies')}</span></label>
                <label><input type="radio" name="towhom" value="some" ${to ? 'checked' : ''}><span>${tr('Διάλεξε άτομα')}</span></label>
            </fieldset>
            <div id="some" ${to ? '' : 'hidden'}>
                <input type="search" id="who-find" placeholder="${tr('Αναζήτηση με όνομα')}" aria-label="${tr('Αναζήτηση με όνομα')}" autocomplete="off" hidden>
                <div class="who" id="who" role="group" aria-label="${tr('Διάλεξε άτομα')}"><p class="muted small">${tr('Φόρτωση…')}</p></div>
            </div>
            <p class="error" id="who-err" role="alert"></p>
            <p class="muted small" id="audience" aria-live="polite"></p>
        </section>
        <div id="active"></div>
        <section id="ready">
            <button type="button" class="button button--route wide" id="send-idea"></button>
            <p class="error" id="qerr" role="alert"></p>
        </section>
        <button type="button" class="link poster__own" id="own" aria-expanded="false" aria-controls="ping"></button>
        <form id="ping" class="stack-form" novalidate hidden>
            <label>${tr('Τι λες;')} <textarea name="message" rows="3" minlength="2" maxlength="200" required
                placeholder="${tr('π.χ. Βγαίνω για μισή ώρα στην παραλία στις 7. Έρχεται κανείς;')}"></textarea></label>
            <label>${tr('Περιοχή (προαιρετικά)')} <input name="area_label" maxlength="80" placeholder="${tr('π.χ. Λιμάνι, Κέντρο')}"></label>
            <p class="muted small">${tr('Γράψε μια περιοχή, όχι διεύθυνση. Το ακριβές σημείο το λέτε στη συζήτηση με όσους έρχονται.')}</p>
            <label>${tr('Πόλη')} <select name="city_id"><option value="">—</option></select></label>
            <fieldset class="vibes"><legend>${tr('Ισχύει για')}</legend>
                ${Object.entries(HOURS).map(([m, t]) => `<label><input type="radio" name="duration_minutes" value="${m}" ${m === '120' ? 'checked' : ''}><span>${t}</span></label>`).join('')}
            </fieldset>
            <p class="error" id="err" role="alert"></p>
            <button class="button button--route wide" type="submit">${tr('Στείλε την πρόσκληση')}</button>
        </form>
        </div>`;
    back();
    const form = app.querySelector('#ping');
    const err = app.querySelector('#err');
    const qerr = app.querySelector('#qerr');
    const find = app.querySelector('#who-find');
    const who = app.querySelector('#who');
    const picked = new Map(to ? [[Number(to.id), to]] : []);
    const some = () => app.querySelector('[name="towhom"]:checked').value === 'some';
    let people = null; // the person's buddies, once known
    let mine = []; // their open invitations
    let sending = false;
    let own = false; // writing their own words, instead of a ready idea
    const quick = app.querySelector('#send-idea');
    const ownButton = app.querySelector('#own');
    const photo = app.querySelector('#poster-photo');
    const idea = () => Number(app.querySelector('[name="idea"]:checked').value);
    /** The idea's text; "who is coming?" is not a question for one person. */
    const words = () => (idea() === 0 && some() && picked.size === 1 ? tr('Πάμε βόλτα τώρα;') : ideas[idea()][1]);
    const poster = () => {
        const [, , , small, smallAt, file = small, at = smallAt] = ideas[idea()];
        const src = `img/${file}.webp`;
        if (photo.getAttribute('src') !== src) {
            photo.src = src;
            photo.style.setProperty('--at', at[0]);
            photo.style.setProperty('--wide', at[1]);
            photo.classList.remove('is-new');
            void photo.offsetWidth; // so that the fade starts over
            photo.classList.add('is-new');
        }
        app.querySelector('#poster-text').textContent = own ? tr('Πάμε μια βόλτα;') : words();
        quick.textContent = !some() ? tr('Στείλε σε όλους') : picked.size > 1 ? tr('Στείλε σε {n} άτομα', { n: picked.size }) : tr('Στείλε την πρόσκληση');
        for (const id of ['ideas', 'ready']) app.querySelector('#' + id).hidden = own;
        form.hidden = !own;
        ownButton.textContent = own ? tr('Διάλεξε έτοιμη ιδέα') : tr('✎ Γράψε τη δική σου');
        ownButton.setAttribute('aria-expanded', String(own));
    };
    const whoErr = app.querySelector('#who-err');
    const wrong = (text) => { whoErr.textContent = text; };
    const clear = () => [err, qerr, whoErr].forEach((x) => { x.textContent = ''; });
    /** What the server would refuse now: an open invitation of the same kind. */
    const inTheWay = () => {
        if (!some()) return mine.find((p) => !p.invitee && !p.invitees);
        if (picked.size === 1) return mine.find((p) => p.invitee && picked.has(p.invitee.id));
        return picked.size ? mine.find((p) => p.invitees) : undefined;
    };
    // What the person is told depends on who it is for.
    const audience = () => {
        const names = [...picked.values()].map(name);
        const text = !some() && !own ? tr('Τη βλέπουν μόνο οι Walking Buddies σου. Ισχύει μία ώρα.')
            : !some() ? tr('Τη βλέπουν μόνο οι Walking Buddies σου, όσοι ακολουθείτε ο ένας τον άλλον. Λήγει μόνη της.')
            : names.length === 1 ? tr('Τη βλέπει μόνο {name}. Η συζήτησή σας ανοίγει αμέσως, χωρίς να περιμένετε απάντηση.', { name: names[0] })
                : names.length ? tr('Τη βλέπουν μόνο: {names}. Στη συζήτηση μπαίνει όποιος απαντήσει.', { names: names.join(', ') })
                    : people?.length === 0 ? '' : tr('Διάλεξε έναν ή περισσότερους. Κανείς άλλος δεν τη βλέπει.');
        app.querySelector('#audience').textContent = text;
        app.querySelector('#some').hidden = !some();
        const open = inTheWay();
        const box = app.querySelector('#active');
        box.innerHTML = open ? `<p class="notice">${tr('Έχεις ήδη ενεργή πρόσκληση. Για νέα, ακύρωσε πρώτα εκείνη.')}
            <button type="button" class="link" data-mine>${tr('Άνοιξέ την')}</button></p>` : '';
        box.querySelector('[data-mine]')?.addEventListener('click', () => show('ping', open.id));
        quick.disabled = sending || !!open;
        form.querySelector('[type=submit]').disabled = sending || !!open;
        poster();
    };
    const drawWho = () => {
        if (!people) return;
        if (!people.length) {
            who.innerHTML = `<p class="muted">${tr('Δεν έχεις ακόμη Walking Buddies να καλέσεις.')} <button type="button" class="link" data-find>${tr('Βρες φίλους')}</button></p>`;
            who.querySelector('[data-find]').addEventListener('click', () => show('buddies'));
            return;
        }
        find.hidden = people.length < SEARCH_FROM;
        const q = plain(find.value.trim());
        const list = people.filter((u) => picked.has(u.id) || plain(name(u) + ' ' + (u.username || '')).includes(q));
        who.innerHTML = list.map((u) => `<label class="who__one"><input type="checkbox" value="${Number(u.id)}" ${picked.has(u.id) ? 'checked' : ''}>
            <span>${avatar(u, 'mini-avatar')}${esc(name(u))}</span></label>`).join('');
    };
    who.addEventListener('change', (e) => {
        clear();
        const u = people.find((x) => x.id === Number(e.target.value));
        if (!e.target.checked) picked.delete(u.id);
        else if (picked.size < MAX_PEOPLE) picked.set(u.id, u);
        else {
            e.target.checked = false;
            wrong(tr('Έως {n} άτομα σε μια πρόσκληση.', { n: MAX_PEOPLE }));
        }
        audience();
    });
    find.addEventListener('input', drawWho);
    app.querySelectorAll('[name="towhom"]').forEach((r) => r.addEventListener('change', () => { clear(); audience(); }));
    audience();

    /** Sends it to whoever is chosen; the error, if any, goes to the part of the screen it was sent from. */
    const send = async (body, box) => {
        clear();
        if (some() && !picked.size) {
            wrong(tr('Διάλεξε τουλάχιστον ένα άτομο.'));
            audience();
            app.querySelector('.towhom').scrollIntoView({ block: 'center' });
            return;
        }
        sending = true;
        audience();
        try {
            const made = (await api('/pings', { method: 'POST', body: { ...body, ...(some() ? { invitee_user_ids: [...picked.keys()] } : {}) } })).data;
            checkAnswers();
            replace('ping', made.id);
        } catch (x) {
            sending = false;
            audience();
            fieldErrors(form, x.fields);
            if (x.fields?.invitee_user_ids) wrong(firstError(x));
            else box.textContent = firstError(x);
        }
    };
    const meP = myId().then((id) => (id ? api('/users/' + id).then((r) => r.data).catch(() => null) : null));
    app.querySelector('#ideas').addEventListener('change', () => { clear(); poster(); });
    quick.addEventListener('click', async () => {
        const message = ideas[idea()][0] + ' ' + words();
        quick.disabled = true;
        const me = await meP;
        if (sending || !isCurrent('pingNew')) return;
        send({ message, ...(me?.city?.id ? { city_id: Number(me.city.id) } : {}), duration_minutes: QUICK_MINUTES }, qerr);
    });
    ownButton.addEventListener('click', () => {
        own = !own;
        clear();
        audience();
        if (own) form.elements.message.focus();
    });
    form.addEventListener('input', () => { err.textContent = ''; });
    form.addEventListener('submit', (e) => {
        e.preventDefault();
        const message = form.elements.message.value.trim();
        if (message.length < 2) {
            err.textContent = tr('Γράψε λίγα λόγια για τη βόλτα.');
            form.elements.message.focus();
            return;
        }
        const area = form.elements.area_label.value.trim();
        const city = form.elements.city_id.value;
        send({
            message,
            ...(area ? { area_label: area } : {}),
            ...(city ? { city_id: Number(city) } : {}),
            duration_minutes: Number(form.elements.duration_minutes.value),
        }, err);
    });
    const [me, open, list] = await Promise.all([
        meP,
        api('/pings').then((r) => r.data.filter((p) => p.is_mine && isOpen(p))).catch(() => []),
        buddies().catch(() => []),
        loadCityOptions(form.elements.city_id),
    ]);
    if (!isCurrent('pingNew')) return;
    if (me?.city?.id) form.elements.city_id.value = String(me.city.id);
    mine = open;
    people = list.slice().sort((a, b) => name(a).localeCompare(name(b)));
    // Someone the screen was opened for stays on it even when they are not in the list: the server has the last word.
    if (to && !people.some((u) => u.id === Number(to.id))) people.unshift({ ...to, id: Number(to.id) });
    drawWho();
    audience();
}

// ------------------------------------------------------------------ a ping's screen and its chat

export async function viewPing(id) {
    app.innerHTML = `${backButton}<p class="muted" style="margin-top:1rem">${tr('Φόρτωση…')}</p>`;
    back();
    let p;
    try {
        p = (await api('/pings/' + id)).data;
    } catch (x) {
        if (isCurrent('ping')) app.insertAdjacentHTML('beforeend', `<p class="notice">${esc(x.message)}</p>`);
        return;
    }
    if (!isCurrent('ping')) return;
    app.innerHTML = `${backButton}
        <div id="head"></div>
        <div id="meet"></div>
        <h2 class="section-title">${tr('Συζήτηση')}</h2>
        <div id="chat"></div>
        <p class="error" id="err" role="alert"></p>`;
    back();
    const err = app.querySelector('#err');
    const state = { chatTimer: null, headTimer: null, chatShown: null, closeChat: null, meet: null };
    const answersCame = () => refreshHead();
    document.addEventListener('crv:answers', answersCame);
    onLeave(() => {
        clearTimeout(state.chatTimer);
        clearTimeout(state.headTimer);
        document.removeEventListener('crv:answers', answersCame);
    });

    const drawHead = () => {
        const n = counts(p);
        const head = app.querySelector('#head');
        const unseen = p.is_mine && isOpen(p) ? (p.responders || []).filter((r) => !r.seen) : [];
        const quiet = (p.invitees || []).filter((u) => !p.responders?.some((r) => r.user.id === u.id));
        head.innerHTML = `
            <button type="button" class="ping__author" data-user="${p.author.id}">${avatar(p.author, 'me__avatar')}
                <span><strong>${esc(name(p.author))}</strong><span class="muted small">${p.invitee
                    ? (p.is_mine ? tr('Πρόσκληση στον/στην {name}', { name: esc(name(p.invitee)) }) : tr('Σε καλεί για βόλτα'))
                    : p.invited_count == null ? tr('Πάμε μια βόλτα;')
                        : p.is_mine ? tr('Πρόσκληση σε {n} άτομα', { n: p.invited_count })
                            : p.invited_count > 2 ? tr('Σε καλεί για βόλτα, μαζί με άλλους {n}', { n: p.invited_count - 1 })
                                : p.invited_count === 2 ? tr('Σε καλεί για βόλτα, μαζί με άλλον έναν') : tr('Σε καλεί για βόλτα')}</span></span></button>
            <p class="ping__message">${esc(p.message)}</p>
            <p class="muted">${facts(p)}</p>
            ${p.is_mine ? `
                ${n || !quiet.length ? `<p class="muted small" style="margin-top:0.3rem">${n ?? tr('Δεν απάντησε κανείς ακόμη.')}</p>` : ''}
                ${p.responders?.length ? `<ul class="people" style="margin-top:0.6rem">${p.responders.map((r) => `
                    <li><button type="button" class="person" data-user="${r.user.id}">${avatar(r.user, 'mini-avatar')}<span>${esc(name(r.user))}</span></button>
                        <span class="tag ${r.status === 'in' ? 'tag--accepted' : 'tag--invited'}">${ANSWER[r.status]}</span></li>`).join('')}</ul>` : ''}
                ${quiet.length ? `<p class="muted small" style="margin-top:0.6rem">${isOpen(p) ? tr('Δεν απάντησαν ακόμη: {names}', { names: quiet.map((u) => esc(name(u))).join(', ') }) : tr('Δεν απάντησαν: {names}', { names: quiet.map((u) => esc(name(u))).join(', ') })}</p>` : ''}
                ${unseen.length ? `<div class="row" style="margin-top:0.6rem"><button type="button" class="button button--route button--small" data-wait>${unseen.length > 1 ? tr('Το είδα, σας περιμένω') : tr('Το είδα, σε περιμένω')}</button></div>` : ''}
                ${p.invitee ? '' : `<p class="muted small" style="margin-top:0.6rem">${tr('Μόνο εσύ βλέπεις ποιοι απάντησαν.')}</p>`}
                ${isOpen(p) ? `<div class="row" style="margin-top:1rem"><button type="button" class="button button--danger" data-cancel>${tr('Ακύρωση πρόσκλησης')}</button></div>` : ''}`
            : `
                ${n ? `<p class="muted small" style="margin-top:0.3rem">${n}</p>` : ''}
                ${isOpen(p) ? `<div class="row" style="margin-top:1rem">${answerButtons(p)}</div>
                    ${p.my_response_seen ? `<p style="margin-top:0.6rem">🙌 <strong>${tr('Είδε την απάντησή σου και σε περιμένει!')}</strong></p>` : ''}
                    ${p.my_response ? `<p class="muted small" style="margin-top:0.5rem">${MY_ANSWER[p.my_response]} ${mouse ? tr('Κάνε ξανά κλικ στην απάντησή σου για να την πάρεις πίσω.') : tr('Ξαναπάτα την απάντησή σου για να την πάρεις πίσω.')}</p>` : ''}`
                    : p.my_response ? `<p class="muted small" style="margin-top:0.5rem">${MY_ANSWER[p.my_response]}</p>` : ''}
                <button type="button" class="link" data-report style="margin-top:0.8rem">${tr('Αναφορά πρόσκλησης')}</button>`}`;
        head.querySelectorAll('[data-user]').forEach((b) => b.addEventListener('click', () => show('user', Number(b.dataset.user))));
        head.querySelector('[data-wait]')?.addEventListener('click', async (e) => {
            e.target.disabled = true;
            err.textContent = '';
            try {
                await sayWaiting(unseen.map((r) => ({ ping: p, user: r.user })));
                await refreshHead();
            } catch (x) { err.textContent = firstError(x); e.target.disabled = false; }
        });
        head.querySelector('[data-cancel]')?.addEventListener('click', async (e) => {
            if (!(await confirmSheet({ title: tr('Να ακυρωθεί η πρόσκληση;'), text: tr('Όσοι απάντησαν θα ειδοποιηθούν.'), yes: tr('Ακύρωση πρόσκλησης'), no: tr('Όχι'), danger: true }))) return;
            e.target.disabled = true;
            try {
                await api('/pings/' + id, { method: 'DELETE' });
                await refreshHead();
            } catch (x) { err.textContent = firstError(x); e.target.disabled = false; }
        });
        head.querySelectorAll('[data-answer]').forEach((b) => b.addEventListener('click', async () => {
            head.querySelectorAll('[data-answer]').forEach((x) => { x.disabled = true; });
            err.textContent = '';
            try {
                p = await answerPing(p, b.dataset.answer);
                drawHead();
                drawChat();
            } catch (x) {
                err.textContent = firstError(x);
                head.querySelectorAll('[data-answer]').forEach((y) => { y.disabled = false; });
            }
        }));
        head.querySelector('[data-report]')?.addEventListener('click', (e) => reportSheet('ping', id, {
            user: p.author,
            onSent: () => e.target.replaceWith(document.createTextNode(tr('Η αναφορά στάλθηκε.'))),
            onBlocked: () => show('home'),
        }));
    };

    const refreshHead = async () => {
        clearTimeout(state.headTimer);
        try {
            p = (await api('/pings/' + id)).data;
            if (!isCurrent('ping')) return;
            drawHead();
            drawChat();
        } catch (x) {
            if (!isCurrent('ping')) return;
            if (x.status === 404) { err.textContent = x.message; return; }
        }
        // New answers and the end of the ping show up while the screen is open.
        if (isOpen(p)) state.headTimer = setTimeout(refreshHead, 20000);
    };

    // The chat is for the author, the invitee and those who answered; it is redrawn only when that changes.
    const drawChat = () => {
        const can = p.can_chat ?? (p.is_mine || !!p.my_response);
        // The meet-up map is for the same people as the chat.
        if (can && !state.meet) state.meet = meetSection(app.querySelector('#meet'), id);
        if (can && state.chatShown) {
            if (!isOpen(p)) state.closeChat?.();
            return;
        }
        state.chatShown = can;
        clearTimeout(state.chatTimer);
        const box = app.querySelector('#chat');
        if (!can) {
            box.innerHTML = `<p class="notice">${isOpen(p) ? (mouse ? tr('Κάνε κλικ στο «Μέσα!» ή στο «Ίσως» για να μπεις στη συζήτηση.') : tr('Πάτα «Μέσα!» ή «Ίσως» για να μπεις στη συζήτηση.')) : tr('Η πρόσκληση έληξε.')}</p>`;
            return;
        }
        box.innerHTML = `
            <ol class="thread thread--group" id="thread" aria-live="polite"></ol>
            ${quickRow(p)}
            <form id="send" class="composer" novalidate>
                <textarea name="body" rows="1" maxlength="500" placeholder="${tr('Μήνυμα…')}" aria-label="${tr('Μήνυμα')}"></textarea>
                <button class="button button--route" type="submit">${tr('Αποστολή')}</button>
            </form>
            <p class="notice" id="closed" hidden>${tr('Η συζήτηση έκλεισε. Τα μηνύματα μένουν για να τα διαβάζεις μία μέρα ακόμη.')}</p>`;
        startChat(box);
    };

    const startChat = (box) => {
        const list = box.querySelector('#thread');
        const form = box.querySelector('#send');
        let lastId = null;
        const item = (m) => `<li class="msg ${m.is_mine ? 'msg--mine' : ''}" data-msg="${m.id}">
            ${m.is_mine ? '' : `<button type="button" class="msg__who" data-user="${m.sender.id}">${esc(name(m.sender))}</button>`}
            <div class="msg__bubble"><p>${esc(m.body)}</p></div>
            <span class="msg__meta">${esc(time(m.created_at))}
                ${m.is_mine ? `<button type="button" class="link" data-del-msg="${m.id}">${tr('Διαγραφή')}</button>`
                    : `<button type="button" class="link" data-report-msg="${m.id}">${tr('Αναφορά')}</button>`}</span>
        </li>`;
        const add = (rows) => {
            const fresh = rows.filter((m) => !list.querySelector(`[data-msg="${m.id}"]`));
            if (!fresh.length) return;
            list.querySelector('[data-empty]')?.remove();
            const tmp = document.createElement('ol');
            tmp.innerHTML = fresh.map(item).join('');
            tmp.querySelectorAll('[data-user]').forEach((b) => b.addEventListener('click', () => show('user', Number(b.dataset.user))));
            tmp.querySelectorAll('[data-del-msg]').forEach((b) => b.addEventListener('click', async () => {
                if (!(await confirmSheet({ title: tr('Να διαγραφεί το μήνυμα για όλους;'), yes: tr('Διαγραφή'), danger: true }))) return;
                b.disabled = true;
                err.textContent = '';
                try {
                    await api(`/pings/${id}/messages/${b.dataset.delMsg}`, { method: 'DELETE' });
                    remove([Number(b.dataset.delMsg)]);
                } catch (x) {
                    b.disabled = false;
                    err.textContent = firstError(x);
                }
            }));
            tmp.querySelectorAll('[data-report-msg]').forEach((b) => b.addEventListener('click', () => {
                const m = fresh.find((x) => x.id === Number(b.dataset.reportMsg));
                reportSheet('ping_message', b.dataset.reportMsg, {
                    user: m?.sender,
                    onSent: () => b.replaceWith(document.createTextNode(tr('Στάλθηκε'))),
                    onBlocked: () => show('home'),
                });
            }));
            const nearBottom = window.innerHeight + window.scrollY >= document.body.scrollHeight - 80;
            list.append(...tmp.children);
            if (nearBottom) window.scrollTo(0, document.body.scrollHeight);
        };
        // Messages their sender deleted leave every open screen.
        const remove = (ids) => {
            (ids || []).forEach((mid) => list.querySelector(`[data-msg="${Number(mid)}"]`)?.remove());
            if (!list.querySelector('[data-msg]') && !list.querySelector('[data-empty]')) {
                list.innerHTML = `<li class="muted small" data-empty>${tr('Κανένα μήνυμα ακόμη. Πείτε πού και πότε θα βρεθείτε.')}</li>`;
            }
        };
        const open = (yes) => {
            form.hidden = !yes;
            box.querySelector('#closed').hidden = yes;
            if (!yes) clearTimeout(state.chatTimer);
        };
        // The ping was cancelled or ran out: the chat stops taking messages, the last poll reads what is left.
        state.closeChat = () => { open(false); clearTimeout(state.chatTimer); poll(); };
        // Back in the app (or the phone unlocked): ask at once instead of waiting for the next turn.
        const awake = () => {
            if (document.visibilityState !== 'visible' || !list.isConnected || form.hidden) return;
            clearTimeout(state.chatTimer);
            poll();
        };
        document.addEventListener('visibilitychange', awake);
        onLeave(() => document.removeEventListener('visibilitychange', awake));
        const poll = async () => {
            if (backgrounded()) { state.chatTimer = setTimeout(poll, BG_RECHECK_MS); return; }
            try {
                const r = await api(`/pings/${id}/messages` + (lastId ? '?after_id=' + lastId : ''));
                if (!isCurrent('ping') || !list.isConnected) return;
                if (lastId === null && !r.data.length) {
                    list.innerHTML = `<li class="muted small" data-empty>${r.meta?.chat_open
                        ? tr('Κανένα μήνυμα ακόμη. Πείτε πού και πότε θα βρεθείτε.') : tr('Δεν γράφτηκε κανένα μήνυμα.')}</li>`;
                }
                add(r.data);
                if (r.meta?.deleted_ids?.length) remove(r.meta.deleted_ids);
                lastId = r.meta?.last_id ?? lastId ?? 0;
                open(!!r.meta?.chat_open);
                clearTimeout(state.chatTimer);
                if (r.meta?.chat_open) state.chatTimer = setTimeout(poll, r.meta.poll_after_ms || 5000);
            } catch (x) {
                if (!isCurrent('ping') || !list.isConnected) return;
                if (x.status === 403 || x.status === 404 || x.status === 409) { open(false); return; }
                clearTimeout(state.chatTimer);
                state.chatTimer = setTimeout(poll, 15000);
            }
        };
        const send = async (body, fromBox) => {
            const btn = form.querySelector('[type=submit]');
            btn.disabled = true;
            err.textContent = '';
            try {
                const m = (await api(`/pings/${id}/messages`, { method: 'POST', body: { body } })).data;
                if (fromBox) form.elements.body.value = '';
                add([m]);
                window.scrollTo(0, document.body.scrollHeight);
            } catch (x) {
                err.textContent = firstError(x);
                if (x.status === 409) open(false);
            } finally {
                btn.disabled = false;
            }
        };
        form.addEventListener('submit', (e) => {
            e.preventDefault();
            const body = form.elements.body.value.trim();
            if (body) send(body, true);
        });
        // One tap sends a ready line ("Bring me a coffee", "On my way").
        box.querySelectorAll('[data-quick]').forEach((b) => b.addEventListener('click', async () => {
            b.disabled = true;
            await send(b.dataset.quick, false);
            b.disabled = false;
        }));
        poll();
    };

    drawHead();
    drawChat();
    if (isOpen(p)) state.headTimer = setTimeout(refreshHead, 20000);
}
