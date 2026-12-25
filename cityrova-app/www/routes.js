// Διαδρομές (Stage C): routes drawn on the map before they are walked.
//  - The planner: tap points on the map; the line between them follows streets and footpaths when the
//    server has routing on (else straight lines), with km, walking time and climbs. Drag a point to move it,
//    tap it to remove it.
//  - A route's page: its map and numbers, "Walk it", sharing its link, challenging Walking Buddies, and the
//    leaderboard of everyone who walked it.
//  - "Walk it": the recorder shows the route on a small map; the walk is tied to the route, and once it is
//    processed a walk that covered the route gets its time on the leaderboard.
// Shares app.js's helpers; only functions are used from it at run time, so the import cycle is safe.

import { tr } from './i18n.js';
import { web, mouse } from './web.js';
import {
    app, api, esc, name, show, replace, goBack, leaveTo, copyText, isCurrent, onLeave, km, dateOnly, leafletMap, decode, clock, drawLine, Share, walkOnPhone,
} from './app.js';
import { buddies, sheet, myProfile } from './social.js';
import { avatar } from './profile.js';
import { askBeforeLeaving, askText, confirmSheet } from './leave.js';
import { leaveTour } from './tours.js';
import { topBar, mainButton, tiles, bindMore } from './actions.js';

const FOLLOW = 'crv.follow';
let flash = ''; // a line to show once on the route's page after it is redrawn

const duration = (sec) => {
    const m = Math.max(1, Math.round(sec / 60));
    return m >= 60 ? `${Math.floor(m / 60)} ${tr('ώ.')} ${m % 60 ? (m % 60) + ' ' + tr('λεπ.') : ''}`.trim() : `${m} ${tr('λεπ.')}`;
};
/** "3,20 km · ~42 λεπ. · ↑ 35 m" */
export const routeFacts = (r) => [`${km(r.distance_meters)} km`, '~' + duration(r.estimated_seconds), r.ascent_meters ? `↑ ${r.ascent_meters} m` : null]
    .filter(Boolean).join(' · ');

/** The route's line on a Leaflet map, a start dot and a finish flag; returns its bounds. */
export function drawPlan(map, polyline, { casing = true } = {}) {
    const L = window.L;
    // A ready route may come in pieces, with the hidden parts left out.
    const parts = [polyline].flat().map(decode).filter((p) => p.length > 1);
    const line = parts.flat();
    const group = L.featureGroup().addTo(map);
    if (line.length < 2) return { group, bounds: L.latLngBounds([]), line };
    if (casing) L.polyline(parts, { className: 'plan-line__casing', interactive: false }).addTo(group);
    L.polyline(parts, { className: 'plan-line', interactive: false }).addTo(group);
    L.circleMarker(line[0], { radius: 7, className: 'plan-line__start', interactive: false }).addTo(group);
    L.marker(line[line.length - 1], {
        icon: L.divIcon({ className: 'plan-flag', html: '🏁', iconSize: [24, 24], iconAnchor: [5, 22] }), interactive: false, keyboard: false,
    }).addTo(group);
    return { group, bounds: group.getBounds(), line };
}

// ====================================================================== list

export async function viewPlans() {
    app.innerHTML = `
        <button class="back" data-back>${tr('‹ Πίσω')}</button>
        <div class="title-row"><h1>${tr('Διαδρομές')}</h1>
            <button type="button" class="chip-button" data-new>＋ ${tr('Νέα')}</button></div>
        <p class="muted small">${tr('Σχεδίασε μια διαδρομή στον χάρτη, δες πόση ώρα θα πάρει, μοιράσου τη και περπάτησέ τη.')}</p>
        <section id="mine"><p class="muted">${tr('Φόρτωση…')}</p></section>
        <section id="walked"></section>`;
    app.querySelector('[data-back]').addEventListener('click', () => goBack('map'));
    app.querySelector('[data-new]').addEventListener('click', () => show('planner'));
    let mine, walked;
    try {
        [mine, walked] = await Promise.all([api('/planned-routes?limit=100').then((r) => r.data), api('/planned-routes/walked').then((r) => r.data).catch(() => [])]);
    } catch (e) {
        if (isCurrent('plans')) app.querySelector('#mine').innerHTML = `<p class="error">${esc(e.message)}</p>`;
        return;
    }
    if (!isCurrent('plans')) return;
    app.querySelector('#mine').innerHTML = mine.length
        ? `<ul class="plans">${mine.map(planRow).join('')}</ul>`
        : `<div class="empty-plan"><p>${tr('Δεν έχεις σχεδιάσει ακόμη διαδρομή.')}</p>
            <button class="button button--route" data-new2>✏️ ${tr('Σχεδίασε την πρώτη')}</button></div>`;
    app.querySelector('#walked').innerHTML = walked.length
        ? `<h2 class="section-title">${tr('Διαδρομές άλλων που περπάτησες')}</h2><ul class="plans">${walked.map(planRow).join('')}</ul>` : '';
    app.querySelector('[data-new2]')?.addEventListener('click', () => show('planner'));
    app.querySelectorAll('[data-plan]').forEach((b) => b.addEventListener('click', () => show('plan', Number(b.dataset.plan))));
    app.querySelectorAll('canvas[data-line]').forEach((c) => drawLine(c, [decode(c.dataset.line)]));
}

function planRow(r) {
    return `<li><button type="button" class="plan-row" data-plan="${r.id}">
        <canvas width="160" height="120" data-line="${esc(r.polyline)}" aria-hidden="true"></canvas>
        <span class="plan-row__text">
            <strong>${esc(r.title)}</strong>
            <span class="muted small">${esc(routeFacts(r))}</span>
            <span class="muted small">${r.mine ? (r.shared ? '🔗 ' + tr('Κοινή με link') : '🔒 ' + tr('Μόνο εσύ')) : tr('από') + ' ' + esc(name(r.author))}${r.best ? ' · 🏁 ' + clock(r.best.seconds * 1000) : ''}</span>
        </span></button></li>`;
}

// ====================================================================== the planner

export async function viewPlanner(editId) {
    app.innerHTML = `
        <button class="back" data-back>${tr('‹ Πίσω')}</button>
        <h1>${editId ? tr('Αλλαγή διαδρομής') : tr('Σχεδίασε διαδρομή')}</h1>
        <p class="muted small" id="hint">${mouse ? tr('Κάνε κλικ στον χάρτη για να βάλεις σημεία. Σύρε ένα σημείο για να το μετακινήσεις, κάνε κλικ πάνω του για να το σβήσεις.')
            : tr('Πάτα στον χάρτη για να βάλεις σημεία. Σύρε ένα σημείο για να το μετακινήσεις, πάτα το για να το σβήσεις.')}</p>
        <div class="lmap-wrap"><div id="lmap" class="lmap lmap--planner"></div>
            <p class="planner__stats" id="stats" aria-live="polite"></p></div>
        <div class="planner__tools">
            <button type="button" class="button button--quiet button--small" data-undo disabled>↶ ${tr('Αναίρεση')}</button>
            <button type="button" class="button button--quiet button--small" data-loop disabled>⟲ ${tr('Κύκλος')}</button>
            <button type="button" class="button button--quiet button--small" data-clear disabled>✕ ${tr('Καθαρισμός')}</button>
        </div>
        <label class="switch" style="margin-bottom:0.8rem"><input type="checkbox" data-streets checked><span>${tr('Η γραμμή ακολουθεί δρόμους και μονοπάτια')}</span></label>
        <p class="notice small" id="note" hidden></p>
        <p class="error" id="err" role="alert"></p>
        <button class="button button--route wide" data-save disabled>${tr('Αποθήκευση')}</button>`;
    app.querySelector('[data-back]').addEventListener('click', () => goBack('plans'));
    const L = window.L;
    const stats = app.querySelector('#stats'), note = app.querySelector('#note'), err = app.querySelector('#err');
    const saveBtn = app.querySelector('[data-save]'), streets = app.querySelector('[data-streets]');
    let editing = null;
    if (editId) {
        try {
            editing = (await api('/planned-routes/' + editId)).data;
        } catch (e) {
            err.textContent = e.message;
            return;
        }
        if (!isCurrent('planner')) return;
        streets.checked = editing.follows_streets || !editing.waypoints;
    }
    const map = await leafletMap(app.querySelector('#lmap'));
    if (!isCurrent('planner')) return;
    const pts = [];
    const markers = [];
    const before = []; // the points as they were before each change, for Undo
    let result = null, seq = 0, timer = null, layer = null;

    const draw = () => {
        layer?.remove();
        layer = result ? drawPlan(map, result.polyline).group : null;
        markers.forEach((m) => m.setZIndexOffset(1000));
    };
    const tools = () => {
        app.querySelector('[data-undo]').disabled = !before.length;
        app.querySelector('[data-clear]').disabled = !pts.length;
        app.querySelector('[data-loop]').disabled = pts.length < 2;
        saveBtn.disabled = !result || pts.length < 2;
    };
    const showStats = () => {
        stats.textContent = result ? routeFacts(result) : pts.length === 1 ? tr('Βάλε κι άλλο σημείο') : '';
        stats.hidden = !stats.textContent;
    };
    const NOTES = {
        no_routing: tr('Οι γραμμές είναι ευθείες: η σχεδίαση πάνω στους δρόμους δεν είναι ακόμη ενεργή.'),
        unavailable: tr('Η υπηρεσία των δρόμων δεν απαντά αυτή τη στιγμή, γι’ αυτό τα σημεία ενώθηκαν με ευθείες.'),
        busy: tr('Πολλές διαδρομές σχεδιάστηκαν σήμερα, γι’ αυτό τα σημεία ενώθηκαν με ευθείες. Δοκίμασε πάλι αύριο.'),
    };
    const plan = () => {
        clearTimeout(timer);
        err.textContent = '';
        if (pts.length < 2) {
            result = null;
            draw(); showStats(); tools();
            return;
        }
        tools();
        saveBtn.disabled = true; // until the line is the one of these points
        stats.textContent = tr('Υπολογισμός…');
        stats.hidden = false;
        timer = setTimeout(async () => {
            const mine = ++seq;
            try {
                const r = (await api('/routes/plan', { method: 'POST', body: { points: pts, follow_streets: streets.checked } })).data;
                if (mine !== seq || !isCurrent('planner')) return;
                result = r;
                note.textContent = NOTES[r.notice] || '';
                note.hidden = !note.textContent;
            } catch (e) {
                if (mine !== seq || !isCurrent('planner')) return;
                result = null;
                err.textContent = Object.values(e.fields || {})[0] || e.message;
            }
            draw(); showStats(); tools();
        }, 350);
    };
    const icon = (i) => L.divIcon({ className: 'plan-pt', html: `<span>${i + 1}</span>`, iconSize: [26, 26] });
    const keep = () => { before.push(pts.map((p) => [...p])); };
    const renumber = () => markers.forEach((m, i) => m.setIcon(icon(i)));
    const addPoint = (latlng, at = pts.length) => {
        const p = [Math.round(latlng.lat * 1e5) / 1e5, Math.round(latlng.lng * 1e5) / 1e5];
        pts.splice(at, 0, p);
        const m = L.marker(p, { icon: icon(at), draggable: true, keyboard: false, zIndexOffset: 1000 }).addTo(map);
        m.on('dragend', () => {
            const ll = m.getLatLng();
            keep();
            pts[markers.indexOf(m)] = [Math.round(ll.lat * 1e5) / 1e5, Math.round(ll.lng * 1e5) / 1e5];
            plan();
        });
        m.on('click', () => {
            const i = markers.indexOf(m);
            keep();
            markers.splice(i, 1);
            pts.splice(i, 1);
            m.remove();
            renumber();
            plan();
        });
        markers.splice(at, 0, m);
        renumber();
    };
    map.on('click', (e) => {
        if (pts.length >= 30) { err.textContent = tr('Έως 30 σημεία σε μια διαδρομή.'); return; }
        keep();
        addPoint(e.latlng);
        plan();
    });
    app.querySelector('[data-undo]').addEventListener('click', () => {
        const back = before.pop();
        if (!back) return;
        markers.splice(0).forEach((m) => m.remove());
        pts.length = 0;
        back.forEach((p) => addPoint({ lat: p[0], lng: p[1] }));
        plan();
    });
    app.querySelector('[data-clear]').addEventListener('click', () => {
        keep();
        markers.splice(0).forEach((m) => m.remove());
        pts.length = 0;
        note.hidden = true;
        plan();
    });
    app.querySelector('[data-loop]').addEventListener('click', () => {
        if (pts.length < 2 || pts.length >= 30) return;
        keep();
        addPoint({ lat: pts[0][0], lng: pts[0][1] });
        plan();
    });
    streets.addEventListener('change', plan);

    if (editing?.waypoints) {
        editing.waypoints.forEach((p) => addPoint({ lat: p[0], lng: p[1] }));
        result = { ...editing, notice: null };
        draw(); showStats(); tools();
        map.fitBounds(layer ? layer.getBounds() : L.latLngBounds(editing.waypoints), { padding: [40, 40], maxZoom: 17 });
    } else {
        map.setView(map.home, 14);
        // Start where the person is: the first fix centres the map, until they tap a point.
        let centred = false;
        map.on('locatefix', (e) => {
            if (centred || pts.length) return;
            centred = true;
            map.setView([e.fix.lat, e.fix.lng], 16);
        });
        showStats(); tools();
    }

    const drawn = JSON.stringify(pts);
    askBeforeLeaving(() => pts.length > 1 && JSON.stringify(pts) !== drawn);

    saveBtn.addEventListener('click', async () => {
        if (!result || pts.length < 2) return;
        const body = {
            waypoints: pts, polyline: result.polyline, follows_streets: result.follows_streets,
            ascent_meters: result.ascent_meters, descent_meters: result.descent_meters,
        };
        if (editing) {
            if (editing.leaderboard?.length && !(await confirmSheet({
                title: tr('Να αποθηκευτεί η αλλαγή;'), text: tr('Η διαδρομή άλλαξε, οπότε οι χρόνοι που έχει θα σβηστούν.'), yes: tr('Συνέχεια'), danger: true,
            }))) return;
            saveBtn.disabled = true;
            api('/planned-routes/' + editing.id, { method: 'PATCH', body })
                .then(() => replace('plan', editing.id))
                .catch((e) => { err.textContent = Object.values(e.fields || {})[0] || e.message; saveBtn.disabled = false; });
            return;
        }
        titleSheet(body);
    });
}

/** Naming a new route (and whether its link opens for others) before it is saved. */
function titleSheet(body) {
    const el = sheet(`<h2>${tr('Αποθήκευση διαδρομής')}</h2>
        <label>${tr('Όνομα')}<input type="text" name="title" maxlength="120" placeholder="${tr('π.χ. Γύρος από το λιμάνι')}" required></label>
        <label class="check"><input type="checkbox" name="shared"><span>${tr('Όποιος έχει το link τη βλέπει (θα μπορείς να το αλλάξεις)')}</span></label>
        <p class="error" role="alert"></p>
        <div class="row"><button class="button button--route" data-ok>${tr('Αποθήκευση')}</button>
            <button class="button button--quiet" data-close>${tr('Άκυρο')}</button></div>`);
    const input = el.querySelector('[name=title]'), out = el.querySelector('.error');
    setTimeout(() => input.focus(), 50);
    el.querySelector('[data-ok]').addEventListener('click', async (e) => {
        const title = input.value.trim();
        if (!title) { out.textContent = tr('Δώσε ένα όνομα στη διαδρομή.'); return; }
        e.target.disabled = true;
        try {
            const r = (await api('/planned-routes', { method: 'POST', body: { ...body, title, shared: el.querySelector('[name=shared]').checked } })).data;
            el.remove();
            replace('plan', r.id);
        } catch (err) {
            out.textContent = Object.values(err.fields || {})[0] || err.message;
            e.target.disabled = false;
        }
    });
}

// ====================================================================== a route's page

export async function viewPlan(id) {
    app.innerHTML = `<button class="back" data-back>${tr('‹ Πίσω')}</button><p class="muted" style="margin-top:1rem">${tr('Φόρτωση…')}</p>`;
    app.querySelector('[data-back]').addEventListener('click', () => goBack('plans'));
    let r;
    try {
        r = (await api('/planned-routes/' + id)).data;
    } catch (e) {
        if (isCurrent('plan')) app.innerHTML = `<button class="back" data-back>${tr('‹ Πίσω')}</button><p class="notice" style="margin-top:1rem">${esc(e.status === 404 ? tr('Η διαδρομή δεν βρέθηκε ή δεν είναι πια κοινή.') : e.message)}</p>`;
        app.querySelector('[data-back]')?.addEventListener('click', () => goBack('plans'));
        return;
    }
    if (!isCurrent('plan')) return;
    const board = r.leaderboard;
    const more = r.mine ? [
        { icon: 'pen', label: tr('Μετονομασία'), run: rename },
        { icon: 'trash', label: tr('Διαγραφή'), danger: true, run: remove },
    ] : [];
    app.innerHTML = `${topBar(more)}
        <h1>${esc(r.title)}</h1>
        <p class="muted">${r.mine ? (r.shared ? '🔗 ' + tr('Κοινή με link') : '🔒 ' + tr('Μόνο εσύ τη βλέπεις')) : tr('Τη σχεδίασε') + ' ' + esc(name(r.author))}</p>
        <div class="lmap-wrap"><div id="lmap" class="lmap lmap--small"></div></div>
        <div class="stats">
            <div><strong>${km(r.distance_meters)}</strong><span>km</span></div>
            <div><strong>~${esc(duration(r.estimated_seconds))}</strong><span>${tr('με τα πόδια')}</span></div>
            <div><strong>${r.ascent_meters !== null ? '↑ ' + r.ascent_meters + ' m' : '—'}</strong><span>${tr('ανηφόρα')}</span></div>
        </div>
        ${r.follows_streets ? '' : `<p class="muted small">${tr('Σχεδιάστηκε με ευθείες γραμμές: ακολούθησε τους δρόμους ανάμεσα στα σημεία.')}</p>`}
        ${mainButton('data-walk', 'play', tr('Περπάτησέ την'))}
        ${tiles(['data-share', 'share', tr('Μοιράσου')], ['data-challenge', 'trophy', tr('Πρόκληση')], r.mine && ['data-edit', 'pen', tr('Επεξεργασία διαδρομής')])}
        ${r.tour ? `<button type="button" class="tour-link" data-open-tour="${r.tour.id}">🎧 <span><strong>${r.mine && r.tour.status !== 'published' ? tr('Η ξενάγησή σου (πρόχειρη)') : tr('Ξενάγηση με στάσεις')}</strong>
            <small class="muted">${r.mine ? tr('Δες ή άλλαξε τις στάσεις') : tr('Οι ιστορίες κάθε στάσης ανοίγουν όταν φτάνεις')}</small></span><span aria-hidden="true">›</span></button>` : ''}
        <div data-make-tour></div>
        <p class="notice notice--good" id="done" hidden></p>
        <p class="error" id="err" role="alert"></p>
        <section class="block"><h2>🏁 ${tr('Κατάταξη')}</h2>
            ${board.length ? `<ol class="board board--plan">${board.map((e, i) => `<li class="${r.my_best && e.attempt_id === r.my_best.id ? 'board--me' : ''}">
                <span class="board__rank">${i < 3 ? ['🥇', '🥈', '🥉'][i] : i + 1}</span>${avatar(e.user, 'mini-avatar')}
                <span class="board__name">${esc(name(e.user))}<small class="muted">${esc(dateOnly(e.walked_at))}</small></span>
                <strong class="board__time">${clock(e.seconds * 1000)}</strong></li>`).join('')}</ol>`
                : `<p class="muted small">${web ? tr('Κανείς δεν την έχει περπατήσει ακόμη. Περπάτησέ την με την εφαρμογή στο κινητό: όταν την ολοκληρώσεις, ο χρόνος σου μπαίνει εδώ.')
                    : tr('Κανείς δεν την έχει περπατήσει ακόμη. Πάτα «Περπάτησέ την»: όταν την ολοκληρώσεις, ο χρόνος σου μπαίνει εδώ.')}</p>`}
            ${r.my_best ? `<p class="muted small">${tr('Ο καλύτερός σου χρόνος')}: <strong>${clock(r.my_best.seconds * 1000)}</strong>
                · <button type="button" class="linkish" data-unrank>${tr('Αφαίρεσέ τον από την κατάταξη')}</button></p>` : ''}
            <p class="muted small">${tr('Ο χρόνος μετρά από τη στιγμή που φεύγεις από την αρχή μέχρι να φτάσεις στο τέλος, αν περπάτησες όλη τη διαδρομή. Μετρά και ανάποδα.')}</p>
        </section>
        ${r.mine ? `<section class="block"><h2>${tr('Ποιος τη βλέπει')}</h2>
            <label class="switch"><input type="checkbox" data-shared ${r.shared ? 'checked' : ''}><span>${tr('Όποιος έχει το link τη βλέπει, στην εφαρμογή και στο web')}</span></label></section>` : ''}`;
    app.querySelector('[data-back]').addEventListener('click', () => goBack('plans'));
    const err = app.querySelector('#err'), done = app.querySelector('#done');
    const say = (text) => { done.textContent = text; done.hidden = !text; };
    if (flash) { say(flash); flash = ''; }

    leafletMap(app.querySelector('#lmap')).then((map) => {
        if (!isCurrent('plan')) return;
        const { bounds } = drawPlan(map, r.polyline);
        if (bounds.isValid()) map.fitBounds(bounds, { padding: [30, 30], maxZoom: 17 });
    }).catch(() => {});

    app.querySelector('[data-walk]').addEventListener('click', () => {
        if (web) return walkOnPhone();
        leaveTour();
        setFollow(r);
        show('record');
    });
    app.querySelector('[data-open-tour]')?.addEventListener('click', () => show('tour', r.tour.id));
    // A guide's own route can become a walking tour.
    if (r.mine && !r.tour) {
        myProfile().then((me) => {
            const slot = isCurrent('plan') && me?.profile?.guide && app.querySelector('[data-make-tour]');
            if (!slot) return;
            slot.innerHTML = `<button type="button" class="tour-link" data-new-tour>🎧 <span><strong>${tr('Κάν’ την ξενάγηση')}</strong>
                <small class="muted">${tr('Πρόσθεσε στάσεις με ιστορίες, φωτογραφίες και ερωτήσεις')}</small></span><span aria-hidden="true">›</span></button>`;
            slot.querySelector('[data-new-tour]').addEventListener('click', () => show('tourEdit', { routeId: r.id }));
        });
    }
    /** The author's route becomes shared (after asking); others' routes are shared already. */
    const ensureShared = async (question) => {
        if (r.shared) return true;
        if (!(await confirmSheet({ title: tr('Να γίνει κοινή η διαδρομή;'), text: question, yes: tr('Συνέχεια') }))) return false;
        r = (await api('/planned-routes/' + r.id, { method: 'PATCH', body: { shared: true } })).data;
        const box = app.querySelector('[data-shared]');
        if (box) box.checked = true;
        return true;
    };
    app.querySelector('[data-share]').addEventListener('click', async () => {
        err.textContent = '';
        try {
            if (!(await ensureShared(tr('Για να τη μοιραστείς, θα τη βλέπει όποιος έχει το link.')))) return;
            const text = [r.title, routeFacts(r)].join(' · ');
            if (Share) await Share.share({ title: r.title, text, url: r.web_url, dialogTitle: tr('Μοιράσου τη διαδρομή') });
            else if (navigator.share) await navigator.share({ title: r.title, text, url: r.web_url });
            else say(await copyText(r.web_url));
        } catch (e) {
            if (!/cancel/i.test(e?.message || '')) err.textContent = e.message;
        }
    });
    app.querySelector('[data-challenge]').addEventListener('click', () => challengeSheet(r, (n, route) => {
        const text = n === 1 ? tr('Η πρόκληση στάλθηκε.') : tr('Η πρόκληση στάλθηκε σε {n} φίλους.', { n });
        if (route.shared) return say(text);
        flash = text; // it became shared: redraw the page with its link and setting
        show('plan', route.id);
    }));
    app.querySelector('[data-unrank]')?.addEventListener('click', async () => {
        if (!(await confirmSheet({ title: tr('Να αφαιρεθεί ο καλύτερός σου χρόνος από την κατάταξη;'), yes: tr('Αφαίρεση'), danger: true }))) return;
        try {
            await api('/planned-route-attempts/' + r.my_best.id, { method: 'DELETE' });
            show('plan', r.id);
        } catch (e) { err.textContent = e.message; }
    });
    app.querySelector('[data-shared]')?.addEventListener('change', async (e) => {
        try {
            r = (await api('/planned-routes/' + r.id, { method: 'PATCH', body: { shared: e.target.checked } })).data;
        } catch (x) {
            e.target.checked = !e.target.checked;
            err.textContent = x.message;
        }
    });
    app.querySelector('[data-edit]')?.addEventListener('click', () => show('planner', r.id));
    bindMore(more);
    async function rename() {
        const title = await askText({ title: tr('Νέο όνομα'), value: r.title, yes: tr('Αποθήκευση') });
        if (!title || title === r.title) return;
        await api('/planned-routes/' + r.id, { method: 'PATCH', body: { title } });
        show('plan', r.id);
    }
    async function remove() {
        if (!(await confirmSheet({ title: tr('Να διαγραφεί η διαδρομή;'), text: tr('Θα σβηστούν και οι χρόνοι της.'), yes: tr('Διαγραφή'), danger: true }))) return;
        await api('/planned-routes/' + r.id, { method: 'DELETE' });
        if (followed()?.id === r.id) setFollow(null);
        leaveTo('plans', undefined, ['plan', 'planner']);
    }

    async function challengeSheet(route, onSent) {
        const el = sheet(`<h2>🏁 ${tr('Πρόκληση')}</h2>
            <p class="muted small">${route.my_best
                ? tr('Οι φίλοι που διαλέγεις παίρνουν τη διαδρομή και τον χρόνο σου ({time}). Μπορούν να τον περάσουν;', { time: clock(route.my_best.seconds * 1000) })
                : tr('Οι φίλοι που διαλέγεις παίρνουν τη διαδρομή. Όποιος την περπατήσει μπαίνει στην κατάταξη.')}
                ${route.shared ? '' : ' ' + tr('Η διαδρομή γίνεται κοινή με link.')}</p>
            <div id="who"><p class="muted small">${tr('Φόρτωση…')}</p></div>
            <p class="error" role="alert"></p>
            <div class="row"><button class="button button--route" data-send disabled>${tr('Στείλε')}</button>
                <button class="button button--quiet" data-close>${tr('Άκυρο')}</button></div>`);
        const out = el.querySelector('.error');
        let people;
        try { people = await buddies(); } catch (e) { out.textContent = e.message; return; }
        el.querySelector('#who').innerHTML = people.length
            ? `<div class="picker">${people.map((u) => `<label class="check"><input type="checkbox" name="u" value="${u.id}"><span>${esc(name(u))}</span></label>`).join('')}</div>`
            : `<p class="notice">${tr('Προκλήσεις στέλνεις σε Walking Buddies (ακολουθείτε ο ένας τον άλλον).')}</p>`;
        el.querySelector('[data-send]').disabled = !people.length;
        el.querySelector('[data-send]').addEventListener('click', async (e) => {
            const ids = [...el.querySelectorAll('input[name=u]:checked')].map((i) => Number(i.value));
            if (!ids.length) { out.textContent = tr('Διάλεξε τουλάχιστον έναν φίλο.'); return; }
            if (ids.length > 10) { out.textContent = tr('Έως 10 φίλους τη φορά.'); return; }
            e.target.disabled = true;
            try {
                const res = (await api('/planned-routes/' + route.id + '/challenge', { method: 'POST', body: { user_ids: ids } })).data;
                el.remove();
                onSent(res.sent, route);
            } catch (x) {
                out.textContent = Object.values(x.fields || {})[0] || x.message;
                e.target.disabled = false;
            }
        });
    }
}

// ====================================================================== "Walk it" in the recorder

/**
 * The route the next (or current) walk follows: {id, title, polyline, distance_meters, local, attached}.
 * local: a ready route, shown on the phone's map only; the server ties walks to drawn routes, not to these.
 */
export function followed() {
    try { return JSON.parse(localStorage.getItem(FOLLOW) || 'null'); } catch { return null; }
}

export function setFollow(route) {
    if (!route) localStorage.removeItem(FOLLOW);
    else localStorage.setItem(FOLLOW, JSON.stringify({ id: route.id, title: route.title, polyline: route.polyline, distance_meters: route.distance_meters, local: !!route.local, attached: null }));
    // The screen's own clean-up removes the old map when it is left; here it is only forgotten.
    followMap = null;
}

/**
 * On every recorder update: once the walk has its server id, tie it to the route (retried on the next
 * update when offline). A walk that ends forgets the route.
 */
let attaching = false;
export async function followTick(s) {
    const f = followed();
    if (!f) return;
    const active = s.state === 'recording' || s.state === 'paused';
    if (!active) {
        // The walk that followed it is over (finished or cancelled): the next one starts without a route.
        if (f.started) setFollow(null);
        return;
    }
    if (!f.started) localStorage.setItem(FOLLOW, JSON.stringify({ ...f, started: true }));
    if (f.local || !s.serverId || f.attached === s.serverId || attaching) return;
    attaching = true;
    try {
        await api('/walk-sessions/' + s.serverId + '/planned-route', { method: 'PUT', body: { route_id: f.id } });
        const now = followed();
        if (now?.id === f.id) localStorage.setItem(FOLLOW, JSON.stringify({ ...now, attached: s.serverId }));
    } catch (e) {
        if (e.status === 404) setFollow(null); // the route is gone or no longer shared
    } finally {
        attaching = false;
    }
}

/** The recorder's banner: before the walk, which route it will follow; during it, the map and what is left. */
export function followBanner(active) {
    const f = followed();
    if (!f) return '';
    return `<div class="follow ${active ? 'follow--on' : ''}">
        <p class="follow__line"><span aria-hidden="true">🧭</span>
            <span>${active ? tr('Ακολουθείς') : tr('Θα ακολουθήσεις')} <strong>${esc(f.title)}</strong> · ${km(f.distance_meters)} km
            <small data-left></small></span>
            ${active ? '' : `<button type="button" class="linkish" data-unfollow aria-label="${tr('Χωρίς διαδρομή')}">✕</button>`}</p>
        ${active ? '<div data-follow-slot></div>' : ''}
    </div>`;
}

let followMap = null;

/** Puts the route's small map in the recorder (kept across its redraws) and binds the banner. */
export function bindFollow(root, onChange) {
    root.querySelector('[data-unfollow]')?.addEventListener('click', () => { setFollow(null); onChange(); });
    const slot = root.querySelector('[data-follow-slot]');
    const f = followed();
    if (!slot || !f) return;
    if (followMap && followMap.id === f.id && followMap.box) {
        slot.replaceWith(followMap.box);
        followMap.map?.invalidateSize(); // still being made when the page is drawn again at once
        left(root);
        return;
    }
    const box = document.createElement('div');
    box.className = 'lmap-wrap follow__map';
    box.innerHTML = '<div class="lmap lmap--follow"></div>';
    slot.replaceWith(box);
    const mine = { id: f.id, box, map: null, line: [], fix: null };
    followMap = mine;
    leafletMap(box.firstElementChild).then((map) => {
        if (followMap !== mine) { map.remove(); return; }
        mine.map = map;
        const { bounds, line } = drawPlan(map, f.polyline);
        mine.line = line;
        if (bounds.isValid()) map.fitBounds(bounds, { padding: [24, 24], maxZoom: 17 });
        map.on('locatefix', (e) => { mine.fix = e.fix; left(document); });
        onLeave(() => { if (followMap === mine) followMap = null; });
    }).catch(() => {});
}

/** "about 1,2 km left": from the point of the line nearest to the phone to its end. */
function left(root) {
    const el = root.querySelector('[data-left]');
    const m = followMap;
    if (!el || !m?.fix || m.line.length < 2) return;
    const d = (a, b) => {
        const k = 111195.08, c = Math.cos((a[0] * Math.PI) / 180);
        return Math.hypot((a[0] - b[0]) * k, (a[1] - b[1]) * k * c);
    };
    const at = [m.fix.lat, m.fix.lng];
    let best = 0, bestD = Infinity;
    m.line.forEach((p, i) => { const x = d(p, at); if (x < bestD) { bestD = x; best = i; } });
    let rest = 0;
    for (let i = best + 1; i < m.line.length; i++) rest += d(m.line[i - 1], m.line[i]);
    el.textContent = ' · ' + (bestD > 150 ? tr('είσαι μακριά από τη διαδρομή') : rest < 30 ? tr('στο τέρμα') : tr('απομένουν ~{km} km', { km: km(rest) }));
}

/** On the walk's own screen: the route it followed and the time it got. */
export function walkRouteResult(w) {
    const p = w.planned_route;
    if (!p) return '';
    const a = p.attempt;
    return `<section class="block follow-result">
        <h2>🧭 ${esc(p.title)}</h2>
        <p>${a
            ? tr('Ολοκλήρωσες τη διαδρομή σε <strong>{time}</strong>', { time: clock(a.seconds * 1000) }) + (a.rank ? ' · ' + (a.rank === 1 ? '🥇 ' + tr('1η θέση!') : tr('{n}η θέση στην κατάταξη', { n: a.rank })) : '')
            : w.status === 'completed' ? tr('Η βόλτα δεν κάλυψε όλη τη διαδρομή, οπότε δεν μπήκε χρόνος.') : tr('Ο χρόνος σου θα φανεί μόλις επεξεργαστεί η βόλτα.')}</p>
        <button class="button button--quiet" data-open-plan="${p.id}">${tr('Δες την κατάταξη')}</button></section>`;
}
