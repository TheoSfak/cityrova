// The app's language. Greek is the source: every text is written in Greek and passed through
// tr(); in English, tr() returns its entry in i18n-en.js (scripts/i18n-check.mjs proves every
// text has one). The device language decides unless the person picked one in Settings.

import { EN } from './i18n-en.js';
import { web } from './web.js';

const KEY = 'crv.lang';
const SUPPORTED = ['el', 'en'];

/** '' (follow the device), 'el' or 'en': what Settings shows. */
export function languageChoice() {
    const saved = localStorage.getItem(KEY);
    return SUPPORTED.includes(saved) ? saved : '';
}

function deviceLanguage() {
    for (const tag of navigator.languages?.length ? navigator.languages : [navigator.language || 'el']) {
        const l = String(tag).slice(0, 2).toLowerCase();
        if (SUPPORTED.includes(l)) return l;
    }
    return 'en'; // a visitor whose phone speaks neither gets English
}

// In the browser, the language someone picked on the website comes before the browser's own.
export const locale = languageChoice() || (SUPPORTED.includes(web?.lang) ? web.lang : '') || deviceLanguage();
/** For toLocaleString and friends. */
export const intl = locale === 'en' ? 'en-GB' : 'el-GR';

/** The text in the app's language; {name} placeholders are filled from params. */
export function tr(text, params) {
    let out = locale === 'en' ? (EN[text] ?? text) : text;
    if (params) out = out.replace(/\{(\w+)\}/g, (m, k) => (k in params ? String(params[k]) : m));
    return out;
}

/** Settings: '' follows the device again. The screens are rebuilt in the new language. */
export function setLanguage(choice) {
    if (SUPPORTED.includes(choice)) localStorage.setItem(KEY, choice);
    else localStorage.removeItem(KEY);
    location.reload();
}
