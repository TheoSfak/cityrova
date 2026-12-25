// Place cards ("Κάρτες τόπων"): the city's landmarks, unlocked by walking within about 100 m of them, collected
// in a private album by neighbourhood. Rare cards have a Wikipedia article, whose summary is their story.
// Shares app.js's helpers; only functions are used from it at run time, so the import cycles are safe.

import { tr, intl } from './i18n.js';
import { app, api, esc, show, goBack, isCurrent, cityName } from './app.js';
import { sheet } from './social.js';
import { showOnFog } from './fog.js';

export const KINDS = {
    fortress: ['🏰', tr('Κάστρο και τείχη')],
    ruins: ['🏺', tr('Αρχαία και ερείπια')],
    museum: ['🏛️', tr('Μουσείο')],
    lighthouse: ['🗼', tr('Φάρος')],
    viewpoint: ['🔭', tr('Θέα')],
    monument: ['🗿', tr('Μνημείο')],
    square: ['🏙️', tr('Πλατεία')],
    fountain: ['⛲', tr('Κρήνη')],
    worship: ['⛪', tr('Ναός')],
    park: ['🌳', tr('Πάρκο')],
    gallery: ['🖼️', tr('Γκαλερί')],
    attraction: ['⭐', tr('Αξιοθέατο')],
    historic: ['📜', tr('Ιστορικό σημείο')],
    artwork: ['🎨', tr('Έργο τέχνης')],
};
export const kindOf = (k) => KINDS[k] || ['📍', tr('Αξιοθέατο')];

const backButton = `<button class="back" data-back>${tr('‹ Πίσω')}</button>`;
const bar = (pct) => `<span class="progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="${Math.round(pct)}"><i style="width:${Math.min(100, pct)}%"></i></span>`;
const day = (iso) => new Date(iso).toLocaleDateString(intl, { day: 'numeric', month: 'long', year: 'numeric' });

/** One card in the album's grid. */
function tile(c) {
    const [icon, kind] = kindOf(c.kind);
    return `<button type="button" class="pcard ${c.unlocked ? '' : 'pcard--locked'} ${c.rare ? 'pcard--rare' : ''}" data-card="${esc(String(c.id))}">
        ${c.rare ? `<span class="pcard__star" aria-label="${tr('Σπάνια')}">★</span>` : ''}
        <span class="pcard__icon" aria-hidden="true">${c.unlocked ? icon : '?'}</span>
        <strong class="pcard__name">${c.unlocked ? esc(c.name) : tr('Κλειδωμένη')}</strong>
        <span class="pcard__kind small">${c.unlocked ? kind : `${icon} ${kind}`}</span>
    </button>`;
}

/** A card's sheet: the story of an unlocked one, or where to walk for a locked one. */
export async function cardSheet(id, slug) {
    let c;
    try {
        c = (await api('/places/' + encodeURIComponent(id))).data;
    } catch (e) {
        sheet(`<p class="error">${esc(e.message)}</p><div class="row"><button class="button button--quiet" data-close>${tr('Κλείσιμο')}</button></div>`);
        return;
    }
    const [icon, kind] = kindOf(c.kind);
    const where = c.area_name ? ' · ' + esc(c.area_name) : '';
    const el = c.unlocked
        ? sheet(`<div class="pcard-big ${c.rare ? 'pcard-big--rare' : ''}">
                <span class="pcard-big__icon" aria-hidden="true">${icon}</span>
                ${c.rare ? `<span class="pcard-big__rare">★ ${tr('Σπάνια κάρτα')}</span>` : ''}
                <h2>${esc(c.name)}</h2>
                <p class="muted small">${kind}${where}</p>
            </div>
            ${c.story ? `<p class="pcard-story">${esc(c.story)}</p>
                ${c.source ? `<p class="small"><a href="${esc(c.source)}" target="_blank" rel="noopener">${tr('Από τη Βικιπαίδεια')} ↗</a></p>` : ''}` : ''}
            <p class="muted small">${tr('Ξεκλειδώθηκε στις {date}.', { date: esc(day(c.unlocked_at)) })}</p>
            <div class="stack-buttons"><button class="button button--route" data-write>✍️ ${tr('Γράψε για αυτό το μέρος')}</button>
                <button class="button button--quiet" data-posts>💬 ${tr('Τι έγραψαν για εδώ')}</button></div>
            <div class="row"><button class="button button--quiet" data-fogmap>🌫️ ${tr('Στον χάρτη')}</button>
                ${c.walk_id ? `<button class="button button--quiet" data-walk>🚶 ${tr('Η βόλτα')}</button>` : ''}
                <button class="button button--quiet" data-close>${tr('Κλείσιμο')}</button></div>`)
        : sheet(`<div class="pcard-big pcard-big--locked">
                <span class="pcard-big__icon" aria-hidden="true">?</span>
                ${c.rare ? `<span class="pcard-big__rare">★ ${tr('Σπάνια κάρτα')}</span>` : ''}
                <h2>${tr('Κλειδωμένη κάρτα')}</h2>
                <p class="muted small">${icon} ${kind}${where}</p>
            </div>
            <p>${tr('Περπάτησε σε απόσταση περίπου 100 μέτρων από αυτό το μέρος για να ξεκλειδώσεις την κάρτα του.')}</p>
            <div class="row"><button class="button button--route" data-fogmap>🌫️ ${tr('Δείξε μου πού')}</button>
                <button class="button button--quiet" data-close>${tr('Κλείσιμο')}</button></div>`);
    el.querySelector('[data-fogmap]').addEventListener('click', () => { el.remove(); showOnFog(c, slug || c.city); });
    el.querySelector('[data-walk]')?.addEventListener('click', () => { el.remove(); show('walk', String(c.walk_id)); });
    const place = { id: Number(c.id), name: c.name, kind: c.kind };
    el.querySelector('[data-write]')?.addEventListener('click', () => { el.remove(); show('compose', { place }); });
    el.querySelector('[data-posts]')?.addEventListener('click', () => { el.remove(); show('place', place); });
}

/** The album. `arg` is a city's slug, or a card's id to open it straight away (from a notification). */
export async function viewPlaces(arg) {
    const openId = /^\d+$/.test(String(arg || '')) ? String(arg) : null;
    const slug = openId ? null : arg || null;
    app.innerHTML = `${backButton}<h1>${tr('Κάρτες τόπων')}</h1><div id="pl-body"><p class="muted">${tr('Φόρτωση…')}</p></div>`;
    app.querySelector('[data-back]').addEventListener('click', () => goBack('profile'));
    let d;
    try {
        d = (await api('/places' + (slug ? '?city=' + encodeURIComponent(slug) : ''))).data;
    } catch (e) {
        if (isCurrent('places')) app.querySelector('#pl-body').innerHTML = `<p class="error">${esc(e.message)}</p>`;
        return;
    }
    if (!isCurrent('places')) return;
    const body = app.querySelector('#pl-body');
    if (!d.city) {
        body.innerHTML = `<p class="notice">${tr('Διάλεξε την πόλη σου στο προφίλ ή κατέγραψε μια βόλτα, και οι κάρτες της θα εμφανιστούν εδώ.')}</p>`;
        return;
    }
    const citySlug = d.city.slug;
    let filter = 'all';
    const render = () => {
        const shown = d.cards.filter((c) => filter === 'all' || (filter === 'mine' ? c.unlocked : c.rare));
        const groups = d.areas.map((a) => ({ ...a, cards: shown.filter((c) => c.area === a.id) })).filter((a) => a.cards.length)
            .sort((a, b) => b.unlocked - a.unlocked || b.total - a.total);
        body.querySelector('#pl-groups').innerHTML = groups.length ? groups.map((a) => `
            <div class="section-head"><h2 class="section-title">${esc(a.name || '')}</h2>
                <span class="muted small">${a.unlocked === a.total ? '✅ ' : ''}${a.unlocked}/${a.total}</span></div>
            <div class="pcards">${a.cards.map(tile).join('')}</div>`).join('')
            : `<p class="muted">${filter === 'mine' ? tr('Δεν έχεις ξεκλειδώσει κάρτες εδώ ακόμη.') : tr('Καμία κάρτα εδώ.')}</p>`;
        body.querySelectorAll('[data-filter]').forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.filter === filter)));
    };
    body.innerHTML = `
        <div class="fog-hero">
            <p class="fog-hero__pct"><strong>${d.unlocked}</strong> / ${d.total} ${tr('κάρτες στο {city}', { city: esc(cityName(d.city)) })}</p>
            ${bar(d.total ? (d.unlocked * 100) / d.total : 0)}
            <p class="muted small">★ ${tr('{n} από {total} σπάνιες', { n: d.rare.unlocked, total: d.rare.total })}</p>
        </div>
        ${d.ready ? '' : `<p class="notice">${tr('Τα αξιοθέατα της πόλης έρχονται σε λίγα λεπτά. Οι βόλτες που έκανες ήδη θα ξεκλειδώσουν τις κάρτες τους μόλις φτάσουν.')}</p>`}
        ${d.ready && !d.total ? `<p class="notice">${tr('Δεν βρήκαμε αξιοθέατα σε αυτή την πόλη στο OpenStreetMap.')}</p>` : ''}
        <p class="muted small">${tr('Περπάτησε σε απόσταση περίπου 100 μέτρων από ένα αξιοθέατο για να ξεκλειδώσεις την κάρτα του. Οι σπάνιες έχουν και την ιστορία τους.')}</p>
        <div class="chip-row" style="margin:0.6rem 0;justify-content:flex-start">
            <button type="button" class="chip-button" data-filter="all">${tr('Όλες')}</button>
            <button type="button" class="chip-button" data-filter="mine">${tr('Ξεκλειδωμένες')}</button>
            <button type="button" class="chip-button" data-filter="rare">★ ${tr('Σπάνιες')}</button>
            <button type="button" class="chip-button" data-fog>🌫️ ${tr('Στον χάρτη')}</button>
        </div>
        <div id="pl-groups"></div>
        <p class="muted small" style="margin-top:1rem">${tr('Το άλμπουμ σου είναι ιδιωτικό: μόνο εσύ βλέπεις ποιες κάρτες έχεις. Στο προφίλ σου φαίνονται μόνο τα επιτεύγματα. Τα αξιοθέατα έρχονται από το OpenStreetMap και οι ιστορίες από τη Βικιπαίδεια.')}</p>`;
    body.querySelectorAll('[data-filter]').forEach((b) => b.addEventListener('click', () => { filter = b.dataset.filter; render(); }));
    body.querySelector('[data-fog]').addEventListener('click', () => show('fog', citySlug));
    body.querySelector('#pl-groups').addEventListener('click', (e) => {
        const b = e.target.closest('[data-card]');
        if (b) cardSheet(b.dataset.card, citySlug);
    });
    render();
    if (openId) cardSheet(openId, citySlug);
}
