// Coupons ("🎟️ Τα κουπόνια μου"): gifts from partner shops, found in treasure chests or won with an achievement.
// A coupon is shown at the shop's counter: its code and QR, with a running clock so the cashier sees it is live.
// Used once, at the shop; the shop never learns who the person is.
// Shares app.js's helpers; only functions are used from it at run time, so the import cycles are safe.

import { tr, intl } from './i18n.js';
import { app, api, esc, show, goBack, onLeave } from './app.js';

const backButton = `<button class="back" data-back>${tr('‹ Πίσω')}</button>`;
const CATEGORY = { cafe: '☕', food: '🍽️', bakery: '🥐', sweets: '🍰', bar: '🍹', shop: '🛍️', sport: '🏃', beauty: '💇', culture: '🎭', other: '🎁' };
const day = (iso) => new Date(iso).toLocaleDateString(intl, { day: 'numeric', month: 'long' });

function daysLeft(iso) {
    const d = Math.ceil((new Date(iso) - Date.now()) / 86400000);
    return d <= 1 ? tr('λήγει σήμερα') : tr('λήγει σε {n} ημέρες', { n: d });
}

function row(c) {
    const state = c.status === 'active' ? daysLeft(c.expires_at)
        : c.status === 'redeemed' ? tr('Χρησιμοποιήθηκε {d}', { d: day(c.redeemed_at) }) : tr('Έληξε {d}', { d: day(c.expires_at) });
    return `<button type="button" class="coupon-row ${c.status === 'active' ? '' : 'coupon-row--past'}" data-coupon="${esc(String(c.id))}">
        <span class="coupon-row__icon" aria-hidden="true">${CATEGORY[c.shop.category] || '🎁'}</span>
        <span class="coupon-row__text"><strong>${esc(c.title)}</strong><span class="small">${esc(c.shop.name)}</span><span class="muted small">${esc(state)}</span></span>
    </button>`;
}

export async function viewCoupons() {
    app.innerHTML = `${backButton}<h1>${tr('🎟️ Τα κουπόνια μου')}</h1>
        <p class="muted">${tr('Δώρα και εκπτώσεις από καταστήματα της πόλης σου. Τα βρίσκεις σε σεντούκια θησαυρού στις βόλτες σου και με κάποια επιτεύγματα.')}</p>
        <div id="coupon-list"><p class="muted">${tr('Φόρτωση…')}</p></div>`;
    app.querySelector('[data-back]').addEventListener('click', () => goBack('profile'));
    const box = app.querySelector('#coupon-list');
    let d;
    try {
        d = (await api('/coupons')).data;
    } catch (e) {
        box.innerHTML = `<p class="error">${esc(e.message)}</p>`;
        return;
    }
    const active = d.items.filter((c) => c.status === 'active');
    const past = d.items.filter((c) => c.status !== 'active');
    box.innerHTML = !d.items.length
        ? `<div class="empty"><p class="empty__icon" aria-hidden="true">🎁</p><p>${tr('Δεν έχεις κουπόνια ακόμα. Άνοιξε τα σεντούκια θησαυρού στις βόλτες σου: κάποια κρύβουν δώρα από καταστήματα της πόλης σου.')}</p></div>`
        : `${active.map(row).join('')}
           ${past.length ? `<h2 class="coupon-past">${tr('Παλιότερα')}</h2>${past.map(row).join('')}` : ''}`;
    box.querySelectorAll('[data-coupon]').forEach((b) => b.addEventListener('click', () => show('coupon', Number(b.dataset.coupon))));
}

export async function viewCoupon(id) {
    app.innerHTML = `${backButton}<div id="coupon"><p class="muted">${tr('Φόρτωση…')}</p></div>`;
    app.querySelector('[data-back]').addEventListener('click', () => goBack('coupons'));
    const box = app.querySelector('#coupon');
    let c;
    try {
        c = (await api('/coupons/' + encodeURIComponent(id))).data;
    } catch (e) {
        box.innerHTML = `<p class="error">${esc(e.message)}</p>`;
        return;
    }
    const live = c.status === 'active';
    box.innerHTML = `<article class="coupon ${live ? '' : 'coupon--past'}">
        <p class="coupon__shop"><span aria-hidden="true">${CATEGORY[c.shop.category] || '🎁'}</span> ${esc(c.shop.name)}</p>
        <h1 class="coupon__title">${esc(c.title)}</h1>
        ${c.details ? `<p class="coupon__details">${esc(c.details)}</p>` : ''}
        ${live ? `<div class="coupon__qr" data-qr></div>
            <p class="coupon__code">${esc(c.code.slice(0, 4))} ${esc(c.code.slice(4))}</p>
            <p class="coupon__clock" aria-live="off"><span class="coupon__dot" aria-hidden="true"></span><span data-clock></span></p>
            <p class="small">${tr('Δείξε αυτή την οθόνη στο ταμείο. Το κατάστημα σαρώνει το QR ή γράφει τον κωδικό, και το κουπόνι χρησιμοποιείται μία φορά.')}</p>
            <p class="muted small">${tr('Ισχύει έως {d}', { d: new Date(c.expires_at).toLocaleString(intl, { day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit' }) })}</p>`
        : `<p class="coupon__state">${c.status === 'redeemed' ? tr('✅ Χρησιμοποιήθηκε {d}', { d: day(c.redeemed_at) }) : tr('⌛ Έληξε {d}', { d: day(c.expires_at) })}</p>`}
        ${c.shop.address ? `<p class="muted small">📍 ${esc(c.shop.address)}</p>` : ''}
        <p class="muted small">${tr('Την προσφορά τη δίνει το κατάστημα, με τους όρους του. Το κατάστημα δεν βλέπει το όνομά σου ούτε τις βόλτες σου.')}</p>
    </article>`;
    if (live) {
        // The QR is drawn by the server (an SVG of black squares, no text from anyone): it goes in as it came.
        const qr = box.querySelector('[data-qr]');
        if (typeof c.qr_svg === 'string' && c.qr_svg.startsWith('<svg')) qr.innerHTML = c.qr_svg;
        const clockEl = box.querySelector('[data-clock]');
        const tickClock = () => { clockEl.textContent = new Date().toLocaleTimeString(intl, { hour: '2-digit', minute: '2-digit', second: '2-digit' }); };
        tickClock();
        const t = setInterval(tickClock, 1000);
        onLeave(() => clearInterval(t));
    }
}
