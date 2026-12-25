// Leaving a screen, a sheet or the app: the question before the Back button closes the app, and the one before
// Back, "‹ Back" or a tab throws away what someone typed. A form that was sent leaves by itself and never asks.

import { tr } from './i18n.js';
import { app, esc, onLeave } from './app.js';
import { sheet } from './social.js';

/** The forms worth asking about. Chats, searches, comments and settings are not. */
const FORMS = 'form.stack-form, #register, #google-finish';

/** The fields someone changed by hand since the screen was drawn. */
const touched = new Set();
/** A screen's own check, for work that is not in form fields (the points of a drawn route). */
let own = null;

for (const type of ['input', 'change']) {
    document.addEventListener(type, (e) => {
        const el = e.target;
        // In a sheet only longer texts count: a tick or a short name is quick to give again.
        if (el.closest?.('.sheet') ? el.matches('textarea') : el.closest?.(FORMS)) touched.add(el);
    }, true);
}

function changed(el) {
    if (el.type === 'checkbox' || el.type === 'radio') return el.checked !== el.defaultChecked;
    if (el.type === 'file' || el.matches('select')) return true;
    return el.value !== el.defaultValue;
}

/** Whether something typed or chosen inside root (the screen, or a sheet) would be lost. */
export function unsaved(root) {
    for (const el of touched) if (!el.isConnected) touched.delete(el);
    return [...touched].some((el) => root.contains(el) && changed(el)) || (root === app && !!own?.());
}

/** Lets a screen say for itself whether leaving it loses something; until the screen is left. */
export function askBeforeLeaving(check) {
    own = check;
    onLeave(() => { own = null; });
}

/**
 * A yes or no question in a sheet, over any sheet already open. False when it is closed in any other way.
 * other: a second, heavier way to say yes; answers 'other'.
 */
export function confirmSheet({ title, text = '', yes, no = tr('Άκυρο'), danger = false, other = '' }) {
    return new Promise((resolve) => {
        const el = sheet(`<h2>${esc(title)}</h2>
            ${text ? `<p class="muted">${esc(text)}</p>` : ''}
            <div class="row"><button type="button" class="button ${danger ? 'button--danger' : 'button--route'}" data-yes>${esc(yes)}</button>
                ${other ? `<button type="button" class="button button--danger" data-other>${esc(other)}</button>` : ''}
                <button type="button" class="button button--quiet" data-close>${esc(no)}</button></div>`, { over: true });
        let answer = false;
        const remove = el.remove;
        el.remove = () => { remove(); resolve(answer); };
        el.querySelector('[data-yes]').addEventListener('click', () => { answer = true; el.remove(); });
        el.querySelector('[data-other]')?.addEventListener('click', () => { answer = 'other'; el.remove(); });
    });
}

/** Something the person must know before going on, over any sheet already open. Resolves once it is closed. */
export function tellSheet(title, text = '') {
    return new Promise((resolve) => {
        const el = sheet(`<h2>${esc(title)}</h2>
            ${text ? `<p class="muted">${esc(text)}</p>` : ''}
            <div class="row"><button type="button" class="button button--route" data-close>${tr('Εντάξει')}</button></div>`, { over: true });
        const remove = el.remove;
        el.remove = () => { remove(); resolve(); };
    });
}

/** Asks for one short text. Null when it is closed without saving. */
export function askText({ title, value = '', yes, max = 120 }) {
    return new Promise((resolve) => {
        const el = sheet(`<form novalidate><h2>${esc(title)}</h2>
            <input name="text" maxlength="${max}" value="${esc(value)}" aria-label="${esc(title)}" autocomplete="off">
            <div class="row"><button type="submit" class="button button--route">${esc(yes)}</button>
                <button type="button" class="button button--quiet" data-close>${tr('Άκυρο')}</button></div></form>`, { over: true });
        let answer = null;
        const remove = el.remove;
        el.remove = () => { remove(); resolve(answer); };
        el.querySelector('form').addEventListener('submit', (e) => {
            e.preventDefault();
            answer = e.target.text.value.trim() || null;
            el.remove();
        });
        el.querySelector('input').select();
    });
}

/** True when root can be left: nothing would be lost, or the person says to throw it away. */
export async function mayLeave(root) {
    if (!unsaved(root)) return true;
    const ok = await confirmSheet({
        title: tr('Να φύγεις χωρίς αποθήκευση;'), text: tr('Ό,τι έγραψες ή άλλαξες εδώ θα χαθεί.'),
        yes: tr('Φύγε'), no: tr('Συνέχισε να γράφεις'), danger: true,
    });
    if (ok) {
        touched.clear();
        if (root === app) own = null;
    }
    return ok;
}

/** Closes a sheet the way Back, Escape and a tap outside it do; its own Cancel button closes it at once. */
export async function closeSheet(el) {
    if (await mayLeave(el)) el.remove();
}

// "‹ Back", "Back to sign-in" and the tabs, before the screen's own handler sees the tap.
document.addEventListener('click', async (e) => {
    const to = e.target.closest?.('#app [data-back], #app [data-login], #tabs [data-tab]');
    if (!to || !unsaved(app)) return;
    e.preventDefault();
    e.stopPropagation();
    if (await mayLeave(app)) to.click();
}, true);
