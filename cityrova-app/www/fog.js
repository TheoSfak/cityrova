// Fog of war and neighbourhood turf ("Εξερεύνηση"): the person's city under a fog that lifts wherever they
// have walked, how much of the city they explored, and its neighbourhoods with who holds each one this month.
// The fog is private: only the person sees where they walked. Holders show only by their ranking pseudonym.
// Shares app.js's helpers; only functions are used from it at run time, so the import cycle is safe.

import { tr, intl } from './i18n.js';
import { app, api, esc, show, goBack, isCurrent, leafletMap, cityName } from './app.js';
import { sheet } from './social.js';
import { rankingSheet } from './leaderboard.js';
import { cardSheet, kindOf } from './places.js';

/** A place card to zoom to when the fog map opens next (from a card's "Show me where"). */
let focus = null;
export function showOnFog(card, slug) {
    focus = { lat: card.lat, lng: card.lng };
    show('fog', slug || undefined);
}

const backButton = `<button class="back" data-back>${tr('‹ Πίσω')}</button>`;
const bar = (pct) => `<span class="progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="${Math.round(pct)}"><i style="width:${Math.min(100, pct)}%"></i></span>`;
const pctText = (n) => Number(n || 0).toLocaleString(intl, { maximumFractionDigits: 1 }) + '%';
/** The whole world: the fog's outer ring, with the walked cells cut out of it. */
const WORLD = [[85, -180], [85, 180], [-85, 180], [-85, -180]];

/** One neighbourhood's holder line, as text with the score to beat. */
function holderLine(d, turf) {
    const h = d.holder;
    if (h?.is_me) return `👑 ${tr('Δική σου αυτόν τον μήνα')} · ${h.score}`;
    if (h) {
        const who = h.name ? `«${esc(h.name)}»` : tr('Κάποιος');
        return `👑 ${who} · ${h.score}${turf.opted_in ? ` <span class="muted">· ${tr('εσύ {n}', { n: d.my_score })}</span>` : ''}`;
    }
    return `🏳️ ${tr('Ελεύθερη')}${turf.opted_in ? ` <span class="muted">· ${d.my_score ? tr('εσύ {n} από {min}', { n: d.my_score, min: turf.min_score }) : tr('πάρ\' την με {min}', { min: turf.min_score })}</span>` : ''}`;
}

const MONTHS = [tr('Ιανουάριος'), tr('Φεβρουάριος'), tr('Μάρτιος'), tr('Απρίλιος'), tr('Μάιος'), tr('Ιούνιος'),
    tr('Ιούλιος'), tr('Αύγουστος'), tr('Σεπτέμβριος'), tr('Οκτώβριος'), tr('Νοέμβριος'), tr('Δεκέμβριος')];

const kind = (d) => (d.holder?.is_me ? 'mine' : d.holder ? 'taken' : 'free');

/** The Feed's line: how much of the city is explored and how many neighbourhoods are yours. */
export function fogMini(b) {
    return `<button type="button" class="fog-mini" data-fog>
        <span class="fog-mini__icon" aria-hidden="true">🌫️</span>
        <span class="fog-mini__text"><strong>${tr('Εξερεύνηση')} · ${esc(b.city.name)}</strong>
            <span class="small">${tr('{pct} χωρίς ομίχλη', { pct: pctText(b.pct) })}${b.held ? ' · 👑 ' + b.held : ''}${b.month_new_cells ? ' · ' + tr('+{n} νέα εξάγωνα τον μήνα', { n: b.month_new_cells }) : ''}</span></span>
        <span aria-hidden="true">›</span>
    </button>`;
}

/** A neighbourhood's sheet: how much you explored there and who holds it. */
function districtSheet(d, turf, onRank) {
    const el = sheet(`<h2>${esc(d.name)}</h2>
        <p class="muted small">${tr('{pct} της γειτονιάς χωρίς ομίχλη ({n} από 343 εξάγωνα).', { pct: pctText(d.pct), n: d.explored_cells })}</p>
        ${bar(d.pct)}
        <p style="margin-top:0.8rem">${holderLine(d, turf)}</p>
        <p class="muted small">${turf.opted_in
            ? tr('Όποιος περπατήσει περισσότερο εδώ μέσα στον μήνα την κρατάει: κάθε εξάγωνο μετράει μία φορά σε κάθε βόλτα, με τουλάχιστον {min}. Στο τέλος του μήνα παίρνει 20 πόντους.', { min: turf.min_score })
            : tr('Μπες στην κατάταξη της πόλης με ψευδώνυμο για να διεκδικήσεις γειτονιές.')}</p>
        <div class="row">${turf.opted_in ? '' : `<button class="button button--route" data-rank>${tr('Μπες στην κατάταξη')}</button>`}
            <button class="button button--quiet" data-close>${tr('Κλείσιμο')}</button></div>`);
    el.querySelector('[data-rank]')?.addEventListener('click', () => { el.remove(); onRank(); });
}

export async function viewFog(slug) {
    app.innerHTML = `${backButton}<h1>${tr('Εξερεύνηση')}</h1>
        <div id="fog-head"><p class="muted">${tr('Φόρτωση…')}</p></div>
        <div class="lmap-wrap"><div id="lmap" class="lmap lmap--fog"></div></div>
        <div id="fog-body"></div>`;
    app.querySelector('[data-back]').addEventListener('click', () => goBack('map'));
    let d;
    try {
        d = (await api('/explore' + (slug ? '?city=' + encodeURIComponent(slug) : ''))).data;
    } catch (e) {
        if (isCurrent('fog')) app.querySelector('#fog-head').innerHTML = `<p class="error">${esc(e.message)}</p>`;
        return;
    }
    if (!isCurrent('fog')) return;
    if (!d.city) {
        app.querySelector('#fog-head').innerHTML = `<p class="notice">${tr('Διάλεξε την πόλη σου στο προφίλ ή κατέγραψε μια βόλτα, και η ομίχλη της θα εμφανιστεί εδώ.')}</p>`;
        app.querySelector('.lmap-wrap').hidden = true;
        return;
    }
    const city = cityName(d.city);
    app.querySelector('#fog-head').innerHTML = `
        <div class="fog-hero">
            <p class="fog-hero__pct"><strong>${pctText(d.explored.pct)}</strong> ${tr('του {city} χωρίς ομίχλη', { city: esc(city) })}</p>
            ${bar(d.explored.pct * 4)}
            <p class="muted small">${tr('{n} εξάγωνα περίπου 70 μέτρων', { n: d.explored.cells.toLocaleString(intl) })}${d.month_new_cells ? ' · ' + tr('+{n} νέα αυτόν τον μήνα', { n: d.month_new_cells }) : ''}${d.turf.held ? ' · 👑 ' + (d.turf.held === 1 ? tr('1 γειτονιά δική σου') : tr('{n} γειτονιές δικές σου', { n: d.turf.held })) : ''}</p>
        </div>
        ${d.places?.length ? `<button type="button" class="fog-mini" data-places style="margin-top:0.7rem">
            <span class="fog-mini__icon" aria-hidden="true">🃏</span>
            <span class="fog-mini__text"><strong>${tr('Κάρτες τόπων')}</strong>
                <span class="small">${tr('{n} από {total} ξεκλειδωμένες · τα ❔ στον χάρτη περιμένουν', { n: d.places.filter((p) => p.unlocked).length, total: d.places.length })}</span></span>
            <span aria-hidden="true">›</span></button>` : ''}`;
    app.querySelector('[data-places]')?.addEventListener('click', () => show('places', d.city.slug));

    const map = await leafletMap(app.querySelector('#lmap'));
    if (!isCurrent('fog')) return;
    const L = window.L;
    // The fog: one shape over the world with the walked cells cut out, drawn above the map's labels.
    L.polygon([WORLD, ...d.cells], { className: 'fog', interactive: false, smoothFactor: 0 }).addTo(map);
    const bounds = L.latLngBounds([]);
    for (const n of d.districts) {
        const poly = L.polygon(n.boundary, { className: 'turf turf--' + kind(n) }).addTo(map);
        poly.on('click', () => districtSheet(n, d.turf, () => rankingSheet(() => show('fog', slug))));
        bounds.extend(poly.getBounds());
        L.marker([n.center.lat, n.center.lng], {
            interactive: false,
            icon: L.divIcon({ className: 'turf-label', html: `<span class="turf-label__in turf-label--${kind(n)}">${n.holder ? '👑 ' : ''}${esc(n.name)}</span>`, iconSize: null }),
        }).addTo(map);
    }
    // Place cards: unlocked ones by their sign, locked ones as a question mark to walk to.
    for (const p of d.places || []) {
        L.marker([p.lat, p.lng], {
            icon: L.divIcon({
                className: 'pin-wrap',
                html: `<span class="ppin ${p.unlocked ? 'ppin--open' : ''} ${p.rare ? 'ppin--rare' : ''}">${p.unlocked ? kindOf(p.kind)[0] : '?'}</span>`,
                iconSize: [30, 30], iconAnchor: [15, 15],
            }),
            title: p.unlocked ? p.name : kindOf(p.kind)[1],
        }).on('click', () => cardSheet(p.id, d.city.slug)).addTo(map);
    }
    if (focus) {
        map.setView([focus.lat, focus.lng], 17);
        focus = null;
    } else if (bounds.isValid()) map.fitBounds(bounds, { padding: [12, 12] });
    else map.setView([d.city.center.lat, d.city.center.lng], 13);

    const body = app.querySelector('#fog-body');
    // Yours first, then the most explored.
    const sorted = [...d.districts].sort((a, b) => (kind(b) === 'mine') - (kind(a) === 'mine') || b.pct - a.pct);
    body.innerHTML = `
        ${d.cells.length ? '' : `<p class="notice" style="margin-top:1rem">${tr('Η πόλη είναι ακόμη σκεπασμένη. Κάθε βόλτα διώχνει την ομίχλη από τους δρόμους που περπατάς.')}</p>`}
        <div class="section-head"><h2 class="section-title">${tr('Γειτονιές')}</h2><span class="muted small">${esc(monthName(d.month))}</span></div>
        ${d.turf.opted_in ? '' : `<button type="button" class="notice notice--button" data-rank>👑 ${tr('Διεκδίκησε γειτονιές: όποιος περπατήσει περισσότερο σε μια γειτονιά μέσα στον μήνα την κρατάει. Παίζεις με το ψευδώνυμο της κατάταξης.')}</button>`}
        <ul class="turf-list">${sorted.map((n) => `
            <li><button type="button" data-area="${esc(n.id)}" class="turf-row turf-row--${kind(n)}">
                <span class="turf-row__name"><strong>${esc(n.name)}</strong><span class="muted small">${tr('{pct} χωρίς ομίχλη', { pct: pctText(n.pct) })}</span></span>
                <span class="turf-row__holder small">${holderLine(n, d.turf)}</span>
            </button></li>`).join('')}</ul>
        ${d.truncated ? `<p class="muted small">${tr('Ο χάρτης δείχνει τα πιο πρόσφατα εξάγωνα που περπάτησες.')}</p>` : ''}
        <p class="muted small" style="margin-top:1rem">${tr('Η ομίχλη σου είναι ιδιωτική: μόνο εσύ βλέπεις πού περπάτησες. Στις γειτονιές μετράει μόνο η διαδρομή χωρίς τις ζώνες ιδιωτικότητας, και οι άλλοι βλέπουν μόνο το ψευδώνυμό σου και πόσο περπάτησες εκεί.')}</p>`;
    const join = () => rankingSheet(() => show('fog', slug));
    body.querySelector('[data-rank]')?.addEventListener('click', join);
    body.querySelectorAll('[data-area]').forEach((b) => b.addEventListener('click', () => {
        const n = d.districts.find((x) => x.id === b.dataset.area);
        map.fitBounds(L.latLngBounds(n.boundary), { padding: [16, 16] });
        app.querySelector('.lmap-wrap').scrollIntoView({ behavior: 'smooth', block: 'center' });
        districtSheet(n, d.turf, join);
    }));
}

/** "Δεκέμβριος 2026" for "2026-12", in the app's language. */
function monthName(ym) {
    const [y, m] = String(ym || '').split('-').map(Number);
    if (!y || !m) return '';
    return `${MONTHS[m - 1]} ${y}`;
}
