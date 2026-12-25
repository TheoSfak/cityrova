// Find walkers: people you don't follow yet who may make good Walking Buddies (GET /users/discover).
// Public profiles, and private ones whose owner turned on "I'm looking for Walking Buddies". The best matches come
// first (same pace, similar age, the same times of day, looking for company), 20 at a time with "More". Filters
// narrow a big city down: where, pace, age, when, and looking for buddies only. They are kept for the next visit.
// Shares app.js's helpers; only functions are used from it at run time, so the import cycle is safe.

import { tr } from './i18n.js';
import { app, api, esc, show, goBack, isCurrent } from './app.js';
import { resultRow, bindRows, PACE, TIMES } from './people.js';

const KEY = 'cityrova.walkers.filters';
const AGES = ['18-24', '25-34', '35-44', '45-54', '55-64', '65+'];
const SHORT_PACE = { relaxed: tr('Χαλαρά'), moderate: tr('Μέτρια'), brisk: tr('Γρήγορα') };

function loadFilters() {
    try {
        const f = JSON.parse(localStorage.getItem(KEY) || '{}');
        return {
            where: f.where === 'all' ? 'all' : 'mine',
            pace: (f.pace || []).filter((v) => v in PACE),
            age: (f.age || []).filter((v) => AGES.includes(v)),
            when: (f.when || []).filter((v) => v in TIMES),
            open: !!f.open,
        };
    } catch {
        return { where: 'mine', pace: [], age: [], when: [], open: false };
    }
}

/** How many of the filters inside "More filters" are set, for its label. */
const narrowed = (f) => f.pace.length + f.age.length + f.when.length + (f.open ? 1 : 0);

function query(f, cursor) {
    const q = new URLSearchParams({ city: f.where === 'all' ? 'all' : 'mine', limit: '20' });
    if (f.pace.length) q.set('pace', f.pace.join(','));
    if (f.age.length) q.set('age', f.age.join(','));
    if (f.when.length) q.set('when', f.when.join(','));
    if (f.open) q.set('open', '1');
    if (cursor) q.set('cursor', cursor);
    return '/users/discover?' + q;
}

const chip = (group, value, label, on) => `<button type="button" data-${group}="${esc(value)}" aria-pressed="${on}">${esc(label)}</button>`;

export function viewWalkers() {
    const f = loadFilters();
    app.innerHTML = `<button class="back" data-back>${tr('‹ Πίσω')}</button>
        <h1>${tr('Βρες περιπατητές')}</h1>
        <p class="muted" style="margin-top:0.4rem">${tr('Άνθρωποι που μπορεί να γίνετε Walking Buddies. Όσοι σου ταιριάζουν περισσότερο εμφανίζονται πρώτοι.')}</p>
        <div id="me-hint"></div>
        <div class="chips" role="group" aria-label="${tr('Πού')}">
            ${chip('where', 'mine', tr('Στην πόλη μου'), f.where === 'mine')}${chip('where', 'all', tr('Παντού'), f.where === 'all')}
        </div>
        <details class="walker-filters" ${narrowed(f) ? 'open' : ''}>
            <summary id="filters-label"></summary>
            <p class="filter-label">${tr('Ρυθμός')}</p>
            <div class="chips chips--wrap">${Object.keys(PACE).map((k) => chip('pace', k, SHORT_PACE[k], f.pace.includes(k))).join('')}</div>
            <p class="filter-label">${tr('Ηλικία')}</p>
            <div class="chips chips--wrap">${AGES.map((a) => chip('age', a, a, f.age.includes(a))).join('')}</div>
            <p class="muted small">${tr('Βρίσκει μόνο όσους δείχνουν την ηλικία τους στο προφίλ.')}</p>
            <p class="filter-label">${tr('Πότε περπατάνε')}</p>
            <div class="chips chips--wrap">${Object.entries(TIMES).map(([k, v]) => chip('when', k, v, f.when.includes(k))).join('')}</div>
            <div class="chips chips--wrap">${chip('open', '1', '👋 ' + tr('Μόνο όσοι ψάχνουν παρέα'), f.open)}</div>
            <button type="button" class="linkish small" data-clear>${tr('Καθαρισμός φίλτρων')}</button>
        </details>
        <p class="muted small" id="count" role="status"></p>
        <ul class="people people--list people--results" id="walkers"></ul>
        <div class="row" id="more-row" hidden><button type="button" class="button button--quiet wide" data-more>${tr('Περισσότερα')}</button></div>`;
    app.querySelector('[data-back]').addEventListener('click', () => goBack('discover'));

    const list = app.querySelector('#walkers');
    const count = app.querySelector('#count');
    const moreRow = app.querySelector('#more-row');
    const moreBtn = app.querySelector('[data-more]');
    let rows = [];
    let next = null;
    let asked = 0; // the newest request, so a slow answer for older filters never lands

    const label = () => {
        const n = narrowed(f);
        app.querySelector('#filters-label').textContent = n ? tr('Φίλτρα ({n})', { n }) : tr('Φίλτρα');
        app.querySelector('[data-clear]').hidden = !n;
    };

    const hint = (me) => {
        const box = app.querySelector('#me-hint');
        const told = me && (me.pace || me.times?.length);
        if (told && me.open_to_walk) { box.innerHTML = ''; return; }
        box.innerHTML = `<button type="button" class="notice notice--button" data-edit>${told
            ? '👋 ' + tr('Θέλεις να σε βρίσκουν κι άλλοι; Άνοιξε το «Ψάχνω Walking Buddies» στο προφίλ σου')
            : '🚶 ' + tr('Πες πώς περπατάς, για να βρίσκεις όσους σου ταιριάζουν')} ›</button>`;
        box.querySelector('[data-edit]').addEventListener('click', () => show('editProfile'));
    };

    const load = async (more = false) => {
        const mine = ++asked;
        if (!more) {
            next = null;
            list.innerHTML = `<li class="muted">${tr('Φόρτωση…')}</li>`;
            moreRow.hidden = true;
        }
        moreBtn.disabled = true;
        try {
            const r = await api(query(f, more ? next : null));
            if (mine !== asked || !isCurrent('walkers')) return;
            if (!more) {
                rows = [];
                list.innerHTML = '';
                hint(r.meta?.me);
                const n = r.meta?.total ?? 0;
                count.textContent = n === 1 ? tr('1 περιπατητής') : n ? tr('{n} περιπατητές', { n }) : '';
                if (!n) {
                    list.innerHTML = `<li class="muted">${f.where === 'mine' && r.meta?.city_id === null
                        ? tr('Διάλεξε την πόλη σου στο προφίλ, ή ψάξε «Παντού».')
                        : narrowed(f) ? tr('Κανείς με αυτά τα φίλτρα. Δοκίμασε λιγότερα.') : tr('Κανείς ακόμη εδώ. Στείλε το link πρόσκλησής σου σε έναν φίλο.')}</li>`;
                }
            }
            rows = rows.concat(r.data);
            const box = document.createElement('div');
            box.innerHTML = r.data.map(resultRow).join('');
            bindRows(box, r.data);
            list.append(...box.children);
            next = r.meta?.next_cursor || null;
            moreRow.hidden = !next;
        } catch (e) {
            if (mine !== asked || !isCurrent('walkers')) return;
            if (more) moreRow.insertAdjacentHTML('beforebegin', `<p class="error small">${esc(e.message)}</p>`);
            else list.innerHTML = `<li class="error">${esc(e.message)}</li>`;
        } finally {
            moreBtn.disabled = false;
        }
    };

    const changed = () => {
        localStorage.setItem(KEY, JSON.stringify(f));
        label();
        load();
    };
    const toggle = (arr, v) => { const i = arr.indexOf(v); if (i < 0) arr.push(v); else arr.splice(i, 1); };
    app.querySelectorAll('[data-where]').forEach((b) => b.addEventListener('click', () => {
        f.where = b.dataset.where;
        app.querySelectorAll('[data-where]').forEach((x) => x.setAttribute('aria-pressed', String(x === b)));
        changed();
    }));
    for (const group of ['pace', 'age', 'when']) {
        app.querySelectorAll(`[data-${group}]`).forEach((b) => b.addEventListener('click', () => {
            toggle(f[group], b.dataset[group]);
            b.setAttribute('aria-pressed', String(f[group].includes(b.dataset[group])));
            changed();
        }));
    }
    app.querySelector('[data-open]').addEventListener('click', (ev) => {
        f.open = !f.open;
        ev.currentTarget.setAttribute('aria-pressed', String(f.open));
        changed();
    });
    app.querySelector('[data-clear]').addEventListener('click', () => {
        f.pace = []; f.age = []; f.when = []; f.open = false;
        app.querySelectorAll('.walker-filters [aria-pressed]').forEach((b) => b.setAttribute('aria-pressed', 'false'));
        changed();
    });
    moreBtn.addEventListener('click', () => load(true));
    label();
    load();
}
