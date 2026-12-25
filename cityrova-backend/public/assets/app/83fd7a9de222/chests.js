// Treasure chests ("🎁 Σεντούκια θησαυρού"): three a day, drawn by the server around where the first walk of the
// day starts, on landmarks the person has not walked by yet. A partner shop the walk passes by gets one more at
// its door, holding its coupon: the server places it when it is asked with a position near the shop.
//  - During a walk the phone's own line (Recorder.track, read on the phone) tells how far the nearest chest is,
//    and within reach it asks "you found a chest, tap to open": the tap opens it (the server checks the walk and the
//    distance again) behind a 5-second full-screen opening with gold coins, then shows what was inside.
//  - The walk map shows the chests (mountChestPins); the Walk screen shows the nearest one and, before a walk,
//    the day's count and the way to the coupons.
// Shares app.js's helpers; only functions are used from it at run time, so the import cycles are safe.

import { tr, intl } from './i18n.js';
import { mouse } from './web.js';
import { app, api, esc, show, onLeave, isCurrent, Recorder } from './app.js';
import { sheet } from './social.js';

const TICK_MS = 5000;
const REACH_M = 35;       // a little inside the server's 40 m
const RETRY_MS = 30000;   // after a refused open, wait before trying the same chest again
const ASK_M = 100;        // during a walk, ask again for chests every this many metres (shops along the way)

let day = null;           // the server's answer: { drawn, chests: [...] }
let dayAt = 0;
let walk = null;          // { clientId, after, last: [lat, lng], timer }
let left = null;          // the same, of the walk whose screen was left last
let map = null;           // the walk map, while it is shown
let pins = {};
let couponsActive = null;

const metres = (a, b) => {
    const r = 6371000, rad = Math.PI / 180;
    const dLat = (b[0] - a[0]) * rad, dLng = (b[1] - a[1]) * rad;
    const h = Math.sin(dLat / 2) ** 2 + Math.cos(a[0] * rad) * Math.cos(b[0] * rad) * Math.sin(dLng / 2) ** 2;
    return 2 * r * Math.asin(Math.sqrt(h));
};
const distance = (m) => (m >= 1000 ? (m / 1000).toLocaleString(intl, { maximumFractionDigits: 1 }) + ' ' + tr('χλμ.') : Math.round(m / 10) * 10 + ' ' + tr('μ.'));

/** The slot on the Walk screen. */
export const chestSlot = () => '<div id="chests" class="chest-slot"></div>';

/** After each redraw of the Walk screen. active: a walk is running. */
export function mountChests(active, clientSessionId) {
    if (active && Recorder) start(clientSessionId);
    if (!active) stop();
    fill();
    if (!active) refresh();
}

async function refresh() {
    if (Date.now() - dayAt < 60000 && day) return;
    dayAt = Date.now();
    try {
        const [d, c] = await Promise.all([api('/chests/today'), api('/coupons')]);
        day = d.data;
        couponsActive = c.data.active;
    } catch { return; }
    fill();
}

function opened() {
    return (day?.chests || []).filter((c) => c.opened).length;
}

function fill() {
    const box = app.querySelector('#chests');
    if (!box) return;
    const coupons = couponsActive ? `<button type="button" class="chest-line__coupons" data-coupons>🎟️ ${tr('Τα κουπόνια μου')} (${couponsActive})</button>` : '';
    if (!walk) {
        const line = !day ? '' : day.drawn
            ? tr('Σεντούκια σήμερα: {n} από {all} ανοιχτά', { n: opened(), all: day.chests.length })
            : tr('3 σεντούκια θησαυρού θα εμφανιστούν γύρω σου μόλις ξεκινήσεις βόλτα, κι ένα σε κάθε κατάστημα-συνεργάτη που περνάς');
        box.innerHTML = line || coupons ? `<p class="chest-line"><span aria-hidden="true">🎁</span><span>${esc(line)}</span>${coupons}</p>` : '';
    } else {
        const left = (day?.chests || []).filter((c) => !c.opened);
        let text = tr('Ψάχνω τα σεντούκια της ημέρας…');
        if (day?.drawn && !left.length) text = tr('Άνοιξες όλα τα σεντούκια της ημέρας! Αύριο έχει νέα.');
        else if (left.length && walk.last) {
            const near = left.map((c) => [metres(walk.last, [c.lat, c.lng]), c]).sort((a, b) => a[0] - b[0])[0];
            text = near[1].shop
                ? tr('Το πιο κοντινό σεντούκι: {d} · στο {shop}', { d: distance(near[0]), shop: near[1].shop })
                : tr('Το πιο κοντινό σεντούκι: {d}', { d: distance(near[0]) });
        }
        box.innerHTML = `<p class="chest-line chest-line--walk"><span aria-hidden="true">🎁</span><span>${esc(text)}</span>
            ${day?.drawn ? `<span class="chest-line__count">${opened()}/${day.chests.length}</span>` : ''}</p>`;
    }
    box.querySelector('[data-coupons]')?.addEventListener('click', () => show('coupons'));
}

function start(clientId) {
    if (walk && walk.clientId === clientId) return;
    stop();
    // Back on the Walk tab during the same walk: it goes on from where it was, with the chests put off still put off.
    walk = left?.clientId === clientId ? { ...left, timer: null, asking: false, opening: false } : { clientId, after: 0, last: null, timer: null, tried: {}, askedAt: null };
    const w = walk;
    onLeave(() => { if (walk === w) stop(); });
    tick(w);
}

function stop() {
    if (walk) {
        clearTimeout(walk.timer);
        left = walk;
    }
    walk = null;
}

async function tick(w) {
    if (walk !== w) return;
    if (!document.hidden) {
        try {
            const r = await Recorder.track({ after: w.after });
            for (const [id, , lat, lng] of r.points || []) {
                w.after = Math.max(w.after, id);
                w.last = [lat, lng];
            }
            // The day's chests are drawn at the first fix; then, every ASK_M walked, the server is asked again
            // with where the walk is, so a partner shop it passes by gets its chest.
            if (w.last && (!day?.drawn || !w.askedAt || metres(w.askedAt, w.last) >= ASK_M)) {
                w.askedAt = w.last;
                // In the body, not in the address, which server logs may keep.
                day = (await api('/chests/today', { method: 'POST', body: { lat: Number(w.last[0].toFixed(6)), lng: Number(w.last[1].toFixed(6)) } })).data;
                drawPins();
            }
            if (w.last && day?.drawn) await reach(w);
            if (walk === w && isCurrent('record')) fill();
        } catch { /* the next tick tries again */ }
    }
    if (walk === w) w.timer = setTimeout(() => tick(w), TICK_MS);
}

async function reach(w) {
    // One question at a time: while the "you found a chest" card (or the opening) is up, nothing else.
    if (w.asking) return;
    const c = day.chests.find((x) => !x.opened && metres(w.last, [x.lat, x.lng]) <= REACH_M && Date.now() - (w.tried[x.id] || 0) > RETRY_MS);
    if (!c) return;
    w.tried[c.id] = Date.now();
    w.asking = true;
    navigator.vibrate?.([80, 60, 80]);
    const el = sheet(`<div class="chest-found">
        <span class="chest-found__icon" aria-hidden="true">${c.gift ? '🎁' : '🧰'}</span>
        <h2>${c.gift && c.shop ? tr('Βρήκες ένα σεντούκι προσφοράς για το {shop}!', { shop: esc(/[«"“]/.test(c.shop) ? c.shop : tr('«{shop}»', { shop: c.shop })) }) : tr('Βρήκες ένα σεντούκι θησαυρού!')}</h2>
        <p class="muted">${mouse ? tr('Κάνε κλικ για να το ανοίξεις.') : tr('Πάτα για να το ανοίξεις.')}</p>
        <div class="row"><button class="button button--route" data-open-chest>${tr('Άνοιξέ το!')}</button>
            <button class="button button--quiet" data-close>${tr('Αργότερα')}</button></div></div>`);
    // Closed without opening: it asks again in a while, if still near.
    new MutationObserver((_, o) => { if (!el.isConnected) { o.disconnect(); if (!w.opening) w.asking = false; } }).observe(document.body, { childList: true });
    el.querySelector('[data-open-chest]').addEventListener('click', async () => {
        w.opening = true;
        el.remove();
        const done = takeover(c);
        let r = null;
        let err = null;
        try {
            r = (await api(`/chests/${c.id}/open`, { method: 'POST', body: { lat: w.last[0], lng: w.last[1] } })).data;
            day = { ...day, chests: r.chests, drawn: r.drawn };
            if (r.coupon) couponsActive = (couponsActive || 0) + 1;
            drawPins();
        } catch (e) { err = e; }
        await done;
        w.opening = false;
        w.asking = false;
        if (r) found(c, r);
        else sheet(`<p class="error">${esc(err?.message || '')}</p><div class="row"><button class="button button--quiet" data-close>${tr('Κλείσιμο')}</button></div>`);
        if (isCurrent('record')) fill();
    });
}

/**
 * The opening: the whole screen for 5 seconds, a chest whose lid flies open and gold coins that burst out of
 * it for 3 seconds. Resolves when it is over. Shorter, without coins, for those who ask for less motion.
 */
function takeover(c) {
    const calm = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
    const el = document.createElement('div');
    el.className = 'chest-takeover' + (c.gift ? ' chest-takeover--gift' : '');
    el.setAttribute('role', 'status');
    el.setAttribute('aria-label', tr('Το σεντούκι ανοίγει…'));
    el.innerHTML = `<div class="chest-takeover__glow"></div>
        <div class="chest-takeover__coins"></div>
        <svg class="chest-takeover__chest" viewBox="0 0 200 170" aria-hidden="true">
            <g class="chest-takeover__lid">
                <path d="M22 70 Q22 22 100 22 Q178 22 178 70 Z" fill="#9A5B2C" stroke="#5E3416" stroke-width="5"/>
                <path d="M60 26 L60 70 M140 26 L140 70" stroke="#F2C230" stroke-width="10"/>
                <path d="M22 70 Q22 22 100 22 Q178 22 178 70 Z" fill="none" stroke="#F2C230" stroke-width="4" opacity=".6"/>
            </g>
            <rect x="22" y="70" width="156" height="86" rx="8" fill="#B06B34" stroke="#5E3416" stroke-width="5"/>
            <path d="M60 70 L60 156 M140 70 L140 156" stroke="#F2C230" stroke-width="10"/>
            <rect x="86" y="74" width="28" height="34" rx="5" fill="#F2C230" stroke="#8A6A10" stroke-width="3"/>
            <circle cx="100" cy="88" r="5" fill="#5E3416"/>
        </svg>
        <p class="chest-takeover__label">${c.gift && c.shop ? esc(c.shop) : tr('Σεντούκι θησαυρού')}</p>
        <button type="button" class="chest-takeover__skip">${tr('Παράλειψη')}</button>`;
    document.body.append(el);
    el.querySelector('.chest-takeover__skip').focus({ preventScroll: true });
    if (!calm) {
        const box = el.querySelector('.chest-takeover__coins');
        // Coins from 1.7 s to 4.7 s after the tap (the chest flies in, shakes, opens at 1.6 s): a burst out of the open chest, falling back down.
        for (let i = 0; i < 46; i++) {
            const coin = document.createElement('span');
            coin.className = 'coin';
            const angle = (-90 + (Math.random() - 0.5) * 140) * Math.PI / 180;
            const power = 160 + Math.random() * 260;
            coin.style.setProperty('--dx', `${Math.cos(angle) * power}px`);
            coin.style.setProperty('--dy', `${Math.sin(angle) * power}px`);
            coin.style.setProperty('--fall', `${280 + Math.random() * 260}px`);
            coin.style.setProperty('--spin', `${(Math.random() < 0.5 ? -1 : 1) * (360 + Math.random() * 720)}deg`);
            coin.style.animationDelay = `${1.7 + Math.random() * 1.6}s`;
            box.append(coin);
        }
        setTimeout(() => navigator.vibrate?.([30, 40, 30, 40, 30, 40, 60]), 1600);
    }
    // The reward is already decided server-side the moment the tap that opens the chest lands (the caller
    // fires that request alongside this animation, not after it) - this is pure flourish, so a tap anywhere,
    // Enter/Space/Escape on the skip button, or just waiting it out all end it the same way.
    return new Promise((resolve) => {
        let settled = false;
        const finish = () => {
            if (settled) return;
            settled = true;
            document.removeEventListener('keydown', onKey);
            el.classList.add('chest-takeover--out');
            setTimeout(() => { el.remove(); resolve(); }, 300);
        };
        const onKey = (e) => { if (e.key === 'Escape') finish(); };
        el.addEventListener('click', finish);
        document.addEventListener('keydown', onKey);
        setTimeout(finish, calm ? 1500 : 5000);
    });
}

/** The chest's sheet: what was inside. */
function found(c, r) {
    const cp = r.coupon;
    const el = sheet(`<div class="chest-open">
        <span class="chest-open__icon" aria-hidden="true">${cp ? '🎁' : '🧰'}</span>
        <h2>${cp ? tr('Βρήκες δώρο!') : tr('Βρήκες ένα σεντούκι!')}</h2>
        ${cp ? `<p class="chest-open__shop">${esc(cp.shop.name)}</p><p class="chest-open__title">${esc(cp.title)}</p>
            <p class="muted small">${tr('Ισχύει έως {d}. Δείξ\' το στο ταμείο του καταστήματος.', { d: new Date(cp.expires_at).toLocaleDateString(intl, { day: 'numeric', month: 'long' }) })}</p>`
        : c.place ? `<p class="muted">${esc(c.place)}</p>` : ''}
        ${r.points ? `<p class="chest-open__points">+${esc(String(r.points))} ${tr('πόντοι')}</p>` : ''}
        ${c.gift && !cp ? `<p class="muted small">${tr('Τα κουπόνια αυτού του καταστήματος τελείωσαν ή έφτασες το όριό του για τώρα, οπότε πήρες πόντους.')}</p>` : ''}
        <div class="row">
            ${cp ? `<button class="button" data-see="${esc(String(cp.id))}">${tr('Δες το κουπόνι')}</button>` : ''}
            <button class="button button--quiet" data-close>${tr('Συνέχισε τη βόλτα')}</button>
        </div></div>`);
    el.querySelector('[data-see]')?.addEventListener('click', (e) => { el.remove(); show('coupon', Number(e.currentTarget.dataset.see)); });
}

// ------------------------------------------------------------------ on the walk map

/** The walk map calls this once it has a map; chests drawn later appear on it too. */
export function mountChestPins(m) {
    map = m;
    pins = {};
    drawPins();
}

export function unmountChestPins() {
    map = null;
    pins = {};
}

function drawPins() {
    const L = window.L;
    if (!map || !L || !day?.chests) return;
    for (const c of day.chests) {
        const html = `<span class="chest-pin ${c.opened ? 'chest-pin--open' : ''} ${c.gift ? 'chest-pin--gift' : ''}" title="${esc(c.shop || c.place || '')}">${c.opened ? '✓' : c.gift ? '🎁' : '🧰'}</span>`;
        const icon = L.divIcon({ className: '', html, iconSize: [34, 34], iconAnchor: [17, 17] });
        if (pins[c.id]) pins[c.id].setIcon(icon);
        else pins[c.id] = L.marker([c.lat, c.lng], { icon, keyboard: false, interactive: false }).addTo(map);
    }
}
