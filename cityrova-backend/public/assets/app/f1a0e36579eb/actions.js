// What a screen can do, laid out the same way everywhere: "‹ Back" with a round "⋯" across from it, one wide main
// button, and up to three equal tiles under it. Everything else is in the sheet that "⋯" opens, with whatever
// cannot be undone last and in red.
// Shares app.js's helpers; only functions are used from it at run time, so the import cycles are safe.

import { tr } from './i18n.js';
import { app, esc, ICON } from './app.js';
import { sheet } from './social.js';

/** The top of a screen: "‹ Back", and "⋯" when there is more to do (more: the list given to bindMore). */
export const topBar = (more = []) => `<div class="topbar"><button type="button" class="back" data-back>${tr('‹ Πίσω')}</button>
    ${more.some(Boolean) ? `<button type="button" class="round round--soft" data-top-more aria-label="${tr('Περισσότερα')}">${ICON.more}</button>` : ''}</div>`;

/** The screen's main action. data: the attribute its handler is bound by ("data-walk"). */
export const mainButton = (data, icon, label) => `<button type="button" class="button button--route main-act" ${data}>${ICON[icon] || ''}<span>${label}</span></button>`;

/** Up to three smaller actions, side by side: [data, icon, label, badge?]; empty places are left out. */
export function tiles(...list) {
    const on = list.filter(Boolean);
    if (!on.length) return '';
    return `<div class="act-tiles">${on.map(([data, icon, label, badge]) => `<button type="button" class="act-tile" ${data}>${ICON[icon] || ''}<span>${label}</span>${badge ? `<b class="badge">${badge}</b>` : ''}</button>`).join('')}</div>`;
}

/**
 * "⋯": opens the rest of the actions. items: { icon, label, run, danger }; run may answer with a promise, and
 * what goes wrong is told by fail (the screen's own error line when it is not given).
 */
export function bindMore(items, fail = (e) => { const out = app.querySelector('#err'); if (out) out.textContent = Object.values(e.fields || {})[0] || e.message; }) {
    const list = items.filter(Boolean);
    app.querySelector('[data-top-more]')?.addEventListener('click', () => {
        const el = sheet(`<h2>${tr('Περισσότερα')}</h2>
            <div class="more">${list.map((x, i) => `${x.danger && i && !list[i - 1].danger ? '<hr>' : ''}<button type="button" class="more__row${x.danger ? ' more__row--danger' : ''}" data-i="${i}">${ICON[x.icon] || ''}<span>${esc(x.label)}</span></button>`).join('')}</div>
            <div class="row"><button type="button" class="button button--quiet" data-close>${tr('Κλείσιμο')}</button></div>`);
        el.querySelectorAll('[data-i]').forEach((b) => b.addEventListener('click', async () => {
            el.remove();
            try { await list[Number(b.dataset.i)].run(); } catch (e) { fail(e); }
        }));
    });
}
