// Answers to walk invitations while the app is open. Someone who said "Μέσα!" or "Ίσως" shows as a card on top of
// whatever is on screen, with "I saw it, I am waiting for you", and that reaches the other person's open app too.
// Asks the server only while an answer may still come, and never while the app is in the background
// (PingService::pulse says when to ask next). A card stays until it is answered or closed: nothing is said by itself.
// Shares app.js's helpers; only functions are used from it at run time, so the import cycle is safe.

import { tr } from './i18n.js';
import { api, esc, name, show, store, ICON, isCurrent, isShowing, backgrounded } from './app.js';
import { avatar } from './profile.js';
import { listNames } from './postparts.js';
import { loadNoteBadge } from './notifications.js';
import { ANSWER } from './pings.js';

const DONE = 'crv.answersDone'; // the cards closed and the news shown on this device, newest last
const DONE_MAX = 60;
const OFFLINE_MS = 30000;
const COVERED_MS = 3000;
const SENT_MS = 1200;
const NEWS_MS = 7000;

let timer = null;
let covered = null;
let run = 0;
let waiting = true; // until the server says otherwise
let last = null;
let card = null; // { el, key, items, busy }

const done = () => { try { return JSON.parse(localStorage.getItem(DONE)) || []; } catch { return []; } };
const remember = (keys) => localStorage.setItem(DONE, JSON.stringify([...new Set([...done(), ...keys])].slice(-DONE_MAX)));
const answerKey = (a) => [a.ping.id, a.user.id, a.status, a.answered_at].join(':');
const newsKey = (s) => ['seen', s.ping.id, s.seen_at].join(':');

/** Asks for news now, and again for as long as someone may still answer. Called whenever that can have changed. */
export async function checkAnswers() {
    clearTimeout(timer);
    const mine = ++run;
    if (!store.tokens || backgrounded()) return; // coming back asks again
    let next;
    try {
        const r = (await api('/pings/pulse')).data;
        if (mine !== run || !store.tokens) return;
        next = r.poll_after_ms;
        waiting = !!next;
        last = r;
        draw();
    } catch (e) {
        if (mine !== run || !store.tokens) return;
        next = waiting && (!e.status || e.status === 429 || e.status >= 500) ? OFFLINE_MS : null;
    }
    if (next) timer = setTimeout(checkAnswers, next);
}
document.addEventListener('visibilitychange', () => {
    if (backgrounded()) clearTimeout(timer);
    else checkAnswers();
});

/** Signed out: nothing of this person stays on screen. */
export function stopAnswers() {
    run++;
    clearTimeout(timer);
    clearTimeout(covered);
    last = null;
    waiting = true;
    close();
}

/** Tells everyone in these answers that they are expected. */
export async function sayWaiting(items) {
    const byPing = new Map();
    for (const { ping, user } of items) byPing.set(ping.id, [...(byPing.get(ping.id) || []), user.id]);
    for (const [id, ids] of byPing) await api(`/pings/${id}/seen`, { method: 'POST', body: { user_ids: ids } });
    if (isCurrent('home')) loadNoteBadge();
    checkAnswers();
}

function close() {
    card?.el.remove();
    card = null;
}

/** The open ping's own screen shows who answered: it redraws with the card. */
const tellScreen = () => document.dispatchEvent(new Event('crv:answers'));

function draw() {
    clearTimeout(covered);
    if (!last || card?.busy) return;
    const old = new Set(done());
    const open = last.answers.filter((a) => !old.has(answerKey(a)));
    const news = last.seen.filter((s) => !old.has(newsKey(s)));
    // Those who come first, together; those who may come after them.
    const items = ['in', 'maybe'].map((k) => open.filter((a) => a.status === k)).find((l) => l.length) || [];
    if (!items.length) close();
    if (!items.length && !news.length) return;
    // Never over a question, a chest or the introduction: it comes as soon as they close.
    if (document.querySelector('.sheet, .chest-takeover, .intro')) {
        covered = setTimeout(draw, COVERED_MS);
        return;
    }
    if (news.length) showNews(news);
    const key = items.map(answerKey).join();
    if (items.length && card?.key !== key) showCard(items, key);
}

function showCard(items, key) {
    const fresh = !card;
    close();
    const many = items.length > 1;
    const pings = [...new Set(items.map((a) => a.ping.id))];
    const names = listNames(items.slice(0, 2).map((a) => esc(many ? name(a.user).split(' ')[0] : name(a.user))), Math.max(0, items.length - 2));
    const el = document.createElement('section');
    el.className = 'answer' + (fresh ? ' answer--in' : '');
    el.setAttribute('aria-label', tr('Απάντηση στην πρόσκλησή σου'));
    el.innerHTML = `
        <div class="answer__top">
            <span class="answer__faces">${items.slice(0, 3).map((a) => avatar(a.user, 'mini-avatar')).join('')}</span>
            <div class="answer__text" role="status"><strong>${names}: ${ANSWER[items[0].status]}</strong>
                <span>${pings.length > 1 ? tr('Για τις προσκλήσεις σου για βόλτα') : esc(items[0].ping.message)}</span></div>
            <button type="button" class="answer__x" data-x aria-label="${tr('Κλείσιμο')}">✕</button>
        </div>
        <div class="answer__row">
            <button type="button" class="button button--route" data-wait>${many ? tr('Το είδα, σας περιμένω') : tr('Το είδα, σε περιμένω')}</button>
            ${pings.length > 1 ? '' : `<button type="button" class="button answer__chat" data-chat aria-label="${tr('Συζήτηση')}">${ICON.chat}</button>`}
        </div>
        <p class="error small" role="alert" data-err></p>`;
    card = { el, key, items, busy: false };
    const mine = card;
    const leave = () => {
        remember(items.map(answerKey));
        if (card === mine) close();
        draw();
    };
    el.querySelector('[data-x]').addEventListener('click', leave);
    el.querySelector('[data-chat]')?.addEventListener('click', () => {
        leave();
        if (!isShowing('ping', pings[0])) show('ping', pings[0]);
    });
    const wait = el.querySelector('[data-wait]');
    wait.addEventListener('click', async () => {
        mine.busy = true;
        wait.disabled = true;
        el.querySelector('[data-err]').textContent = '';
        try {
            await sayWaiting(items);
        } catch (x) {
            mine.busy = false;
            wait.disabled = false;
            if (x.status === 409 || x.status === 404) { leave(); return; } // the invitation ended meanwhile
            el.querySelector('[data-err]').textContent = x.message;
            return;
        }
        wait.textContent = tr('Στάλθηκε ✓');
        tellScreen();
        setTimeout(() => { mine.busy = false; leave(); }, SENT_MS);
    });
    document.body.append(el);
    if (fresh) navigator.vibrate?.(60);
    tellScreen();
}

/** "They saw it and are waiting for you": for a moment, with nothing to answer. A tap opens the invitation. */
function showNews(news) {
    remember(news.map(newsKey));
    const latest = news[news.length - 1];
    document.querySelector('.toast')?.remove();
    const el = document.createElement('button');
    el.type = 'button';
    el.className = 'toast';
    el.setAttribute('role', 'status');
    el.innerHTML = `<span class="toast__icon" aria-hidden="true">🙌</span><span>${tr('{name}: Το είδα, σε περιμένω!', { name: `<strong>${esc(name(latest.user))}</strong>` })}</span>`;
    const gone = setTimeout(() => el.remove(), NEWS_MS);
    el.addEventListener('click', () => {
        clearTimeout(gone);
        el.remove();
        show('ping', latest.ping.id);
    });
    document.body.append(el);
    navigator.vibrate?.(60);
    tellScreen();
}
