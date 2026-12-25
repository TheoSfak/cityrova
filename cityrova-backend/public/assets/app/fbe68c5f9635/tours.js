// Walking tours: a guide's drawn route with stops whose stories open only when you get there.
//  - The list (Discover → Walking tours, or a city's), a tour's page (map, stops, rating, leaderboard)
//    and "Start the tour": the recorder follows the route and shows the next stop.
//  - During the walk, within 30 m of a stop the phone buzzes and the stop opens: its story, photo and
//    question. Every stop reached completes the tour (points, an achievement, a rating).
//  - Guides (verified by the team) write tours on their own drawn routes: stops on the map, stories,
//    photos and questions, the order, and publishing.
// Shares app.js's helpers; only functions are used from it at run time, so the import cycle is safe.

import { tr } from './i18n.js';
import { web, mouse } from './web.js';
import { app, api, esc, name, show, replace, goBack, leaveTo, copyText, isCurrent, km, dateOnly, leafletMap, clock, mediaUrl, Share, walkOnPhone } from './app.js';
import { sheet, reportSheet, myProfile } from './social.js';
import { avatar, mediaReady } from './profile.js';
import { drawPlan, setFollow, followed } from './routes.js';
import { topBar, mainButton, tiles, bindMore } from './actions.js';
import { confirmSheet } from './leave.js';
import { celebrate, renderGateCard } from './points.js';

const FROM_ROUTE = mouse ? tr('Μια ξενάγηση ξεκινά από μια διαδρομή που σχεδίασες: κάνε κλικ στο «Νέα ξενάγηση».')
    : tr('Μια ξενάγηση ξεκινά από μια διαδρομή που σχεδίασες: πάτα «Νέα ξενάγηση».');

const TOUR = 'crv.tour';
/** The app opens a stop this close (the server accepts a little more, for GPS drift). */
const REACH_M = 30;
const back = `<button class="back" data-back>${tr('‹ Πίσω')}</button>`;

const minutes = (sec) => {
    const m = Math.max(1, Math.round(sec / 60));
    return m >= 60 ? `${Math.floor(m / 60)} ${tr('ώ.')} ${m % 60 ? (m % 60) + ' ' + tr('λεπ.') : ''}`.trim() : `${m} ${tr('λεπ.')}`;
};
const metres = (a, b) => {
    const k = 111195.08, c = Math.cos((a[0] * Math.PI) / 180);
    return Math.hypot((a[0] - b[0]) * k, (a[1] - b[1]) * k * c);
};
const stars = (n) => '★'.repeat(Math.round(n)) + '☆'.repeat(5 - Math.round(n));
const ratingText = (r) => (r.average ? `★ ${String(r.average).replace('.', ',')} (${r.count})` : null);
const guideChip = (u) => (u?.guide ? `<span class="guide-chip">🎧 ${tr('Ξεναγός')}</span>` : '');

/** "1,8 km · ~40 λεπ. · 6 στάσεις · ★ 4,7 (12)" */
export function tourFacts(t) {
    return [t.route ? `${km(t.route.distance_meters)} km` : null, t.route ? '~' + minutes(t.route.estimated_seconds) : null,
        tr('{n} στάσεις', { n: t.stop_count }), ratingText(t.rating)].filter(Boolean).join(' · ');
}

export function tourCard(t, { author = true } = {}) {
    const done = t.progress.completed_at;
    return `<li><button type="button" class="tour-card" data-tour="${t.id}">
        ${t.cover?.thumb_url ? `<img src="${esc(mediaUrl(t.cover.thumb_url))}" alt="" loading="lazy">` : '<span class="tour-card__ph" aria-hidden="true">🎧</span>'}
        <span class="tour-card__body"><strong>${esc(t.title)}</strong>
            <span class="muted small">${esc(tourFacts(t))}</span>
            <span class="small">${author ? `${esc(name(t.author))} ${guideChip(t.author)}` : ''}
                ${done ? ' · ✓ ' + tr('Ολοκληρώθηκε') : t.progress.reached ? ' · ' + tr('{n} από {all} στάσεις', { n: t.progress.reached, all: t.stop_count }) : ''}
                ${t.mine && t.status !== 'published' ? ' · ' + tr('Πρόχειρη') : ''}${t.removed ? ' · ' + tr('Αφαιρέθηκε') : ''}</span>
        </span></button></li>`;
}

export function bindTourCards(root) {
    root.querySelectorAll('[data-tour]').forEach((b) => b.addEventListener('click', () => show('tour', Number(b.dataset.tour))));
}

/** Discover: the city's tours (a few), or nothing when there are none. */
export async function loadTours(box, section) {
    try {
        const list = (await api('/tours')).data;
        if (!box.isConnected) return;
        if (!list.length) { section.hidden = true; return; }
        section.hidden = false;
        box.innerHTML = `<ul class="tour-cards">${list.slice(0, 4).map(tourCard).join('')}</ul>`;
        bindTourCards(box);
    } catch { section.hidden = true; }
}

/**
 * A guide's tours on a profile: others see the published ones (nothing when there are none);
 * the guide sees their own with drafts, and can start a new one.
 */
export function profileTours(section, userId, { mine = false } = {}) {
    api(mine ? '/tours/mine' : '/tours?user=' + userId).then((r) => {
        if (!section.isConnected || (!r.data.length && !mine)) return;
        section.hidden = false;
        section.innerHTML = `<h2 class="section-title">🎧 ${mine ? tr('Οι ξεναγήσεις μου') : tr('Ξεναγήσεις')}</h2>
            ${r.data.length ? `<ul class="tour-cards">${r.data.map((t) => tourCard(t, { author: false })).join('')}</ul>`
                : `<p class="muted small">${FROM_ROUTE}</p>`}
            ${mine ? `<div class="row"><button class="button button--quiet" type="button" data-new-tour>＋ ${tr('Νέα ξενάγηση')}</button></div>` : ''}`;
        bindTourCards(section);
        section.querySelector('[data-new-tour]')?.addEventListener('click', pickRoute);
    }).catch(() => {});
}

// ====================================================================== the list

export async function viewTours() {
    app.innerHTML = `${back}<h1>🎧 ${tr('Ξεναγήσεις')}</h1>
        <p class="muted">${tr('Διαδρομές με στάσεις από πιστοποιημένους ξεναγούς. Η ιστορία κάθε στάσης ανοίγει μόλις φτάσεις εκεί.')}</p>
        <div id="tours"><p class="muted">${tr('Φόρτωση…')}</p></div>
        <section id="mine" hidden><div class="section-head"><h2 class="section-title">${tr('Οι ξεναγήσεις μου')}</h2></div>
            <div id="mine-list"></div>
            <div class="row"><button class="button button--route" data-new>＋ ${tr('Νέα ξενάγηση')}</button></div></section>`;
    app.querySelector('[data-back]').addEventListener('click', () => goBack('discover'));
    const [list, me] = await Promise.all([api('/tours').then((r) => r.data).catch((e) => e), myProfile(60000)]);
    if (!isCurrent('tours')) return;
    const box = app.querySelector('#tours');
    if (list instanceof Error) box.innerHTML = `<p class="error">${esc(list.message)}</p>`;
    else {
        box.innerHTML = list.length ? `<ul class="tour-cards">${list.map(tourCard).join('')}</ul>`
            : `<p class="notice">${tr('Δεν υπάρχει ακόμη ξενάγηση στην πόλη σου. Έρχονται σύντομα!')}</p>`;
        bindTourCards(box);
    }
    if (!me?.profile?.guide) return;
    app.querySelector('#mine').hidden = false;
    api('/tours/mine').then((r) => {
        if (!isCurrent('tours')) return;
        const el = app.querySelector('#mine-list');
        el.innerHTML = r.data.length ? `<ul class="tour-cards">${r.data.map(tourCard).join('')}</ul>`
            : `<p class="muted small">${FROM_ROUTE}</p>`;
        bindTourCards(el);
    }).catch(() => {});
    app.querySelector('[data-new]').addEventListener('click', pickRoute);
}

/** A new tour starts from one of the guide's drawn routes that is not a tour yet. */
async function pickRoute() {
    const el = sheet(`<h2>🎧 ${tr('Νέα ξενάγηση')}</h2>
        <p class="muted small">${tr('Διάλεξε μια διαδρομή που σχεδίασες. Μετά προσθέτεις τις στάσεις πάνω της.')}</p>
        <div id="pick"><p class="muted small">${tr('Φόρτωση…')}</p></div>
        <div class="row"><button class="button button--quiet" data-draw>✏️ ${tr('Σχεδίασε νέα διαδρομή')}</button>
            <button class="button button--quiet" data-close>${tr('Άκυρο')}</button></div>`);
    el.querySelector('[data-draw]').addEventListener('click', () => { el.remove(); show('planner'); });
    try {
        const routes = (await api('/planned-routes?limit=100')).data.filter((r) => r.mine && !r.tour);
        el.querySelector('#pick').innerHTML = routes.length
            ? `<ul class="menu">${routes.map((r) => `<li><button type="button" data-route="${r.id}"><span class="menu__main"><span>${esc(r.title)}
                <small class="muted">${km(r.distance_meters)} km</small></span></span><span aria-hidden="true">›</span></button></li>`).join('')}</ul>`
            : `<p class="notice">${tr('Δεν έχεις διαδρομή χωρίς ξενάγηση. Σχεδίασε πρώτα μία.')}</p>`;
        el.querySelectorAll('[data-route]').forEach((b) => b.addEventListener('click', () => { el.remove(); show('tourEdit', { routeId: Number(b.dataset.route) }); }));
    } catch (e) { el.querySelector('#pick').innerHTML = `<p class="error">${esc(e.message)}</p>`; }
}

// ====================================================================== a tour's page

export async function viewTour(id) {
    app.innerHTML = `${back}<p class="muted" style="margin-top:1rem">${tr('Φόρτωση…')}</p>`;
    app.querySelector('[data-back]').addEventListener('click', () => goBack('tours'));
    let t;
    try {
        t = (await api('/tours/' + id)).data;
    } catch (e) {
        if (isCurrent('tour')) app.innerHTML = `${back}<p class="notice" style="margin-top:1rem">${esc(e.status === 404 ? tr('Η ξενάγηση δεν βρέθηκε ή δεν είναι πια διαθέσιμη.') : e.message)}</p>`;
        app.querySelector('[data-back]')?.addEventListener('click', () => goBack('tours'));
        return;
    }
    if (!isCurrent('tour')) return;
    const p = t.progress;
    const walking = activeTour()?.id === t.id;
    const more = t.mine ? [] : [{ icon: 'flag', label: tr('Αναφορά ξενάγησης'), run: () => { reportSheet('tour', t.id); } }];
    app.innerHTML = `${topBar(more)}
        ${t.cover?.url ? `<img class="tour-cover" src="${esc(mediaUrl(t.cover.url))}" alt="">` : ''}
        <p class="tour-kicker">🎧 ${tr('Ξενάγηση')}${t.city ? ' · ' + esc(t.city.name) : ''}</p>
        <h1>${esc(t.title)}</h1>
        <button type="button" class="tour-author" data-user="${t.author.id}">${avatar(t.author, 'mini-avatar')}<span>${esc(name(t.author))}</span>${guideChip(t.author)}</button>
        ${t.mine ? `<p class="notice ${t.status === 'published' && !t.removed ? 'notice--good' : ''}">${t.removed ? tr('Η ομάδα CITYROVA αφαίρεσε αυτή την ξενάγηση μετά από αναφορά.')
            : t.status === 'published' ? tr('Δημοσιευμένη: τη βλέπουν όλοι στην πόλη της.') : tr('Πρόχειρη: μόνο εσύ τη βλέπεις.')}</p>` : ''}
        <div class="stats">
            <div><strong>${t.route ? km(t.route.distance_meters) : '—'}</strong><span>km</span></div>
            <div><strong>~${t.route ? esc(minutes(t.route.estimated_seconds)) : '—'}</strong><span>${tr('με τα πόδια')}</span></div>
            <div><strong>${t.stop_count}</strong><span>${tr('στάσεις')}</span></div>
        </div>
        <p class="muted small">${[ratingText(t.rating), t.walkers ? tr('Την ολοκλήρωσαν {n}', { n: t.walkers }) : null].filter(Boolean).map(esc).join(' · ')}</p>
        ${p.reached ? `<p class="small"><strong>${p.completed_at ? '✓ ' + tr('Ολοκλήρωσες την ξενάγηση') : tr('{n} από {all} στάσεις', { n: p.reached, all: t.stop_count })}</strong></p>
            <span class="progress"><i style="width:${Math.round((p.reached / Math.max(1, t.stop_count)) * 100)}%"></i></span>` : ''}
        ${t.intro ? `<p class="tour-intro">${esc(t.intro)}</p>` : ''}
        <div class="lmap-wrap"><div id="lmap" class="lmap lmap--small"></div></div>
        ${t.mine ? mainButton('data-edit', 'pen', tr('Επεξεργασία ξενάγησης'))
            : t.route ? mainButton('data-start', 'play', walking || (p.reached && !p.completed_at) ? tr('Συνέχισε την ξενάγηση') : tr('Ξεκίνα την ξενάγηση')) : ''}
        ${tiles(t.web_url && ['data-share', 'share', tr('Μοιράσου')], t.mine && t.web_url && t.status === 'published' && ['data-qr', 'qr', tr('QR στάσεων')])}
        <p class="error" id="err" role="alert"></p>
        <section class="block"><h2>📍 ${tr('Στάσεις')}</h2>
            <ol class="tour-stops">${t.stops.map((s) => `<li class="${s.unlocked ? 'is-open' : ''}">
                <button type="button" data-stop="${s.id}" ${s.unlocked ? '' : 'aria-disabled="true"'}>
                    <span class="tour-stops__n">${s.position}</span>
                    <span class="tour-stops__title">${esc(s.title)}${s.has_quiz ? ' <small aria-label="' + tr('Με ερώτηση') + '">❓</small>' : ''}</span>
                    <span aria-hidden="true">${s.unlocked ? '›' : '🔒'}</span></button></li>`).join('')}</ol>
            ${t.mine ? '' : `<p class="muted small">${tr('Κάθε στάση ανοίγει όταν φτάσεις εκεί, ενώ καταγράφεις τη βόλτα.')}</p>`}
        </section>
        ${p.completed_at && !t.mine ? `<section class="block"><h2>${tr('Πώς σου φάνηκε;')}</h2><div class="rate" data-rate>${rateButtons(p.rating)}</div></section>` : ''}
        ${t.leaderboard.length ? `<section class="block"><h2>🏁 ${tr('Κατάταξη')}</h2>
            <ol class="board board--plan">${t.leaderboard.map((e, i) => `<li><span class="board__rank">${i < 3 ? ['🥇', '🥈', '🥉'][i] : i + 1}</span>${avatar(e.user, 'mini-avatar')}
                <span class="board__name">${esc(name(e.user))}<small class="muted">${esc(dateOnly(e.walked_at))}</small></span>
                <strong class="board__time">${clock(e.seconds * 1000)}</strong></li>`).join('')}</ol></section>` : ''}`;
    app.querySelector('[data-back]').addEventListener('click', () => goBack('tours'));
    const err = app.querySelector('#err');
    app.querySelector('[data-user]').addEventListener('click', () => show('user', t.author.id));

    leafletMap(app.querySelector('#lmap')).then((map) => {
        if (!isCurrent('tour') || !t.route) return;
        const { bounds } = drawPlan(map, t.route.polyline);
        stopMarkers(map, t.stops);
        if (bounds.isValid()) map.fitBounds(bounds, { padding: [30, 30], maxZoom: 17 });
    }).catch(() => {});

    app.querySelector('[data-start]')?.addEventListener('click', () => {
        if (web) return walkOnPhone();
        startTour(t);
        show('record');
    });
    app.querySelector('[data-edit]')?.addEventListener('click', () => show('tourEdit', { id: t.id }));
    // A printable page on the website: a QR code for the start and one per stop, each opening the tour's page.
    app.querySelector('[data-qr]')?.addEventListener('click', () => window.open(t.web_url + '/qr', '_blank'));
    bindMore(more);
    app.querySelector('[data-share]')?.addEventListener('click', async () => {
        const text = [t.title, tourFacts(t)].join(' · ');
        try {
            if (Share) await Share.share({ title: t.title, text, url: t.web_url, dialogTitle: tr('Μοιράσου την ξενάγηση') });
            else if (navigator.share) await navigator.share({ title: t.title, text, url: t.web_url });
            else err.textContent = await copyText(t.web_url);
        } catch (e) { if (!/cancel/i.test(e?.message || '')) err.textContent = e.message; }
    });
    app.querySelectorAll('[data-stop]').forEach((b) => b.addEventListener('click', () => {
        const s = t.stops.find((x) => x.id === Number(b.dataset.stop));
        if (s?.unlocked) stopSheet(t, s);
    }));
    bindRate(app.querySelector('[data-rate]'), t.id);
}

function rateButtons(current) {
    return [1, 2, 3, 4, 5].map((n) => `<button type="button" data-stars="${n}" aria-label="${n}/5" class="${current && n <= current ? 'on' : ''}">★</button>`).join('');
}

function bindRate(box, tourId) {
    box?.querySelectorAll('[data-stars]').forEach((b) => b.addEventListener('click', async () => {
        const n = Number(b.dataset.stars);
        try {
            await api(`/tours/${tourId}/rating`, { method: 'PUT', body: { stars: n } });
            box.innerHTML = rateButtons(n) + `<span class="muted small"> ${tr('Ευχαριστούμε!')}</span>`;
            bindRate(box, tourId);
        } catch (e) { box.insertAdjacentHTML('beforeend', `<p class="error">${esc(e.message)}</p>`); }
    }));
}

/** Numbered markers: an open stop in colour, a locked one grey with a padlock. Returns them by stop id. */
function stopMarkers(map, stops, { draggable = false } = {}) {
    const L = window.L;
    const out = {};
    for (const s of stops) {
        out[s.id] = L.marker([s.lat, s.lng], {
            icon: L.divIcon({ className: 'tour-pin' + (s.unlocked ? ' tour-pin--open' : ''), html: `<span>${s.unlocked ? s.position : '🔒'}</span>`, iconSize: [30, 30] }),
            draggable, keyboard: false, title: s.title,
        }).addTo(map);
    }
    return out;
}

// ====================================================================== a stop

/** A stop that is open: its story, photo and question; `opened` after reaching it on the walk. */
function stopSheet(t, s, { opened = false, completed = false, points = 0 } = {}) {
    const total = t.stop_count ?? t.stops.length;
    const el = sheet(`<div class="stop">
            ${opened ? `<p class="stop__kicker">📍 ${tr('Έφτασες!')}</p>` : ''}
            <p class="muted small">${tr('Στάση {n} από {all}', { n: s.position, all: total })} · ${esc(t.title)}</p>
            <h2>${esc(s.title)}</h2>
            ${s.photo?.url ? `<img class="stop__photo" src="${esc(mediaUrl(s.photo.url))}" alt="">` : ''}
            <p class="stop__story">${esc(s.story || '')}</p>
            ${s.quiz ? `<div class="quiz" data-quiz><p><strong>❓ ${esc(s.quiz.question)}</strong></p>${quizButtons(s.quiz)}</div>` : ''}
            ${completed ? `<div class="stop__done"><p class="celebrate__kicker">🎉 ${tr('Ολοκλήρωσες την ξενάγηση!')}</p>
                ${points ? `<p>+${points} ${tr('πόντοι')}</p>` : ''}<p class="muted small">${tr('Πώς σου φάνηκε;')}</p><div class="rate" data-rate>${rateButtons(null)}</div></div>` : ''}
        </div>
        <p class="error" role="alert"></p>
        <div class="row"><button class="button button--quiet" data-close>${completed || !opened ? tr('Κλείσιμο') : tr('Συνέχεια')}</button></div>`);
    if (completed) {
        // The tour's badge (and any other) once this sheet is closed.
        el.querySelector('[data-close]').addEventListener('click', () => setTimeout(celebrate, 400));
    }
    bindRate(el.querySelector('[data-rate]'), t.id);
    const quiz = el.querySelector('[data-quiz]');
    quiz?.querySelectorAll('[data-choice]').forEach((b) => b.addEventListener('click', async () => {
        if (t.mine) return;
        quiz.querySelectorAll('button').forEach((x) => { x.disabled = true; });
        try {
            const r = (await api(`/tours/${t.id}/stops/${s.id}/answer`, { method: 'POST', body: { choice: Number(b.dataset.choice) } })).data;
            s.quiz = { ...s.quiz, choice: Number(b.dataset.choice), answer: r.answer };
            quiz.innerHTML = `<p><strong>❓ ${esc(s.quiz.question)}</strong></p>${quizButtons(s.quiz)}
                <p class="${r.correct ? 'quiz__right' : 'quiz__wrong'}">${r.correct ? '✓ ' + tr('Σωστά!') + (r.points ? ` +${r.points} ${tr('πόντοι')}` : '') : tr('Όχι ακριβώς. Η σωστή απάντηση είναι σημειωμένη.')}</p>`;
            navigator.vibrate?.(r.correct ? [40, 40, 40] : 120);
        } catch (e) {
            el.querySelector('.error').textContent = e.message;
            quiz.querySelectorAll('button').forEach((x) => { x.disabled = false; });
        }
    }));
}

function quizButtons(q) {
    const answered = q.choice !== null && q.choice !== undefined;
    return `<div class="quiz__options">${q.options.map((o, i) => {
        const cls = q.answer === i ? 'quiz__opt--right' : answered && q.choice === i ? 'quiz__opt--wrong' : '';
        return `<button type="button" class="quiz__opt ${cls}" data-choice="${i}" ${answered || q.answer !== null && q.answer !== undefined ? 'disabled' : ''}>${esc(o)}</button>`;
    }).join('')}</div>`;
}

// ====================================================================== on the walk

/** The tour the current (or next) walk follows: {id, title, stop_count, stops:[{id,position,lat,lng,title,unlocked}], started}. */
export function activeTour() {
    try { return JSON.parse(localStorage.getItem(TOUR) || 'null'); } catch { return null; }
}

function saveTour(t) {
    if (!t) localStorage.removeItem(TOUR);
    else localStorage.setItem(TOUR, JSON.stringify(t));
}

/** Another route was chosen to be walked: the tour is over. */
export const leaveTour = () => saveTour(null);

/** Follows the tour's route and keeps its stops on the phone for the walk. */
export function startTour(t) {
    setFollow({ id: t.route.id, title: t.title, polyline: t.route.polyline, distance_meters: t.route.distance_meters });
    saveTour({
        id: t.id, title: t.title, stop_count: t.stop_count, started: false, mine: t.mine,
        stops: t.stops.map((s) => ({ id: s.id, position: s.position, lat: s.lat, lng: s.lng, title: s.title, unlocked: s.unlocked })),
    });
}

let checking = false;
let lastCheck = 0;
const tried = {}; // stop id → when the server last said "not there yet"

/**
 * On every recorder update while a tour is on: the phone's last fix (from the recorder, every few
 * seconds) against the locked stops; within reach, the stop opens on the server and here.
 * `fix()` resolves to {lat, lng} or null. A walk that ends forgets the tour.
 */
export async function tourTick(s, fix) {
    const t = activeTour();
    if (!t) return;
    const active = s.state === 'recording' || s.state === 'paused';
    if (!active) {
        if (t.started) saveTour(null);
        return;
    }
    if (!t.started) saveTour({ ...t, started: true });
    if (checking || !s.serverId || Date.now() - lastCheck < 4000) return;
    checking = true;
    lastCheck = Date.now();
    try {
        const at = await fix();
        if (!at) return;
        here = [at.lat, at.lng];
        const near = t.stops.filter((x) => !x.unlocked).map((x) => ({ x, d: metres(here, [x.lat, x.lng]) })).sort((a, b) => a.d - b.d)[0];
        refreshBanner();
        if (!near || near.d > REACH_M || Date.now() - (tried[near.x.id] || 0) < 20000) return;
        try {
            const r = (await api(`/tours/${t.id}/stops/${near.x.id}/unlock`, { method: 'POST', body: { lat: at.lat, lng: at.lng, session_id: s.serverId } })).data;
            const now = activeTour();
            if (now?.id === t.id) saveTour({ ...now, stops: now.stops.map((x) => (x.id === near.x.id ? { ...x, unlocked: true } : x)) });
            navigator.vibrate?.([80, 60, 80, 60, 200]);
            refreshBanner();
            stopSheet({ id: t.id, title: t.title, stop_count: t.stop_count, mine: t.mine }, r.stop, { opened: true, completed: r.completed, points: r.points });
        } catch (e) {
            if (e.status === 404) saveTour(null);
            else tried[near.x.id] = Date.now();
        }
    } catch { /* no fix yet */ } finally {
        checking = false;
    }
}

let here = null;

/** The recorder's tour line: before the walk, which tour; during it, how many stops and the next one. */
export function tourBanner(active) {
    const t = activeTour();
    if (!t) return '';
    return `<div class="tour-banner ${active ? 'tour-banner--on' : ''}" data-tour-banner${active ? ' data-now' : ''}>${bannerInner(t, active)}</div>`;
}

function bannerInner(t, active) {
    const done = t.stops.filter((x) => x.unlocked).length;
    const next = t.stops.filter((x) => !x.unlocked).map((x) => ({ x, d: here ? metres(here, [x.lat, x.lng]) : null }))
        .sort((a, b) => (a.d ?? a.x.position) - (b.d ?? b.x.position))[0];
    return `<p><span aria-hidden="true">🎧</span> <span><strong>${esc(t.title)}</strong> · ${tr('{n} από {all} στάσεις', { n: done, all: t.stop_count })}
        ${next ? `<br><small>${tr('Επόμενη στάση')}: <strong>${esc(next.x.title)}</strong>${next.d !== null ? ` · ${next.d < 1000 ? Math.round(next.d) + ' m' : km(next.d) + ' km'}` : ''}</small>`
            : `<br><small>✓ ${tr('Όλες οι στάσεις!')}</small>`}</span>
        ${active ? '' : `<button type="button" class="linkish" data-untour aria-label="${tr('Χωρίς ξενάγηση')}">✕</button>`}</p>`;
}

function refreshBanner() {
    const el = document.querySelector('[data-tour-banner]');
    const t = activeTour();
    if (el && t) el.innerHTML = bannerInner(t, el.classList.contains('tour-banner--on'));
}

export function bindTour(root, onChange) {
    root.querySelector('[data-untour]')?.addEventListener('click', () => {
        const t = activeTour();
        saveTour(null);
        // The route was followed for the tour: it goes with it.
        if (t && followed()?.title === t.title) setFollow(null);
        onChange();
    });
}

// ====================================================================== writing a tour (guides)

/** arg: {id} to edit a tour, {routeId} to start one on a drawn route. */
export async function viewTourEdit(arg = {}) {
    if (!arg.id) return newTour(arg.routeId);
    app.innerHTML = `${back}<p class="muted" style="margin-top:1rem">${tr('Φόρτωση…')}</p>`;
    app.querySelector('[data-back]').addEventListener('click', () => goBack('tours'));
    let t;
    try { t = (await api('/tours/' + arg.id)).data; } catch (e) {
        if (isCurrent('tourEdit')) app.innerHTML = `${back}<p class="error">${esc(e.message)}</p>`;
        app.querySelector('[data-back]')?.addEventListener('click', () => goBack('tours'));
        return;
    }
    if (!isCurrent('tourEdit')) return;
    const enough = t.stops.length >= 3;
    app.innerHTML = `${back}<h1>✏️ ${tr('Η ξενάγηση')}</h1>
        <form class="stack-form" id="tour-form" novalidate>
            <label>${tr('Τίτλος')} <input name="title" maxlength="120" value="${esc(t.title)}" required></label>
            <label>${tr('Εισαγωγή')} <textarea name="intro" maxlength="2000" rows="4" placeholder="${tr('Τι θα δει και θα μάθει όποιος την περπατήσει;')}">${esc(t.intro || '')}</textarea></label>
            <label class="photo-pick"><input type="file" name="cover" accept="image/*"><span>📷 ${t.cover ? tr('Άλλαξε τη φωτογραφία εξωφύλλου') : tr('Φωτογραφία εξωφύλλου (προαιρετικά)')}</span></label>
            ${t.cover?.thumb_url ? `<img class="tour-cover tour-cover--small" src="${esc(mediaUrl(t.cover.thumb_url))}" alt="">` : ''}
            <div class="row"><button class="button" type="submit">${tr('Αποθήκευση')}</button></div>
        </form>
        <section class="block"><h2>📍 ${tr('Στάσεις')} <span class="muted small">${t.stops.length}/12</span></h2>
            <p class="muted small">${mouse ? tr('Κάνε κλικ πάνω στη διαδρομή στον χάρτη για νέα στάση. Σύρε μια στάση για να τη μετακινήσεις.')
                : tr('Πάτα πάνω στη διαδρομή στον χάρτη για νέα στάση. Σύρε μια στάση για να τη μετακινήσεις.')}</p>
            <div class="lmap-wrap"><div id="lmap" class="lmap"></div></div>
            <ol class="tour-stops tour-stops--edit">${t.stops.map((s, i) => `<li>
                <span class="tour-stops__n">${s.position}</span>
                <span class="tour-stops__title">${esc(s.title)}${s.has_quiz ? ' ❓' : ''}${s.photo ? ' 📷' : ''}</span>
                <span class="tour-stops__tools">
                    <button type="button" data-up="${i}" ${i === 0 ? 'disabled' : ''} aria-label="${tr('Πάνω')}">↑</button>
                    <button type="button" data-down="${i}" ${i === t.stops.length - 1 ? 'disabled' : ''} aria-label="${tr('Κάτω')}">↓</button>
                    <button type="button" data-edit-stop="${s.id}" aria-label="${tr('Επεξεργασία στάσης')}">✏️</button>
                    <button type="button" data-del-stop="${s.id}" aria-label="${tr('Διαγραφή')}">🗑</button>
                </span></li>`).join('')}</ol>
        </section>
        <section class="block"><h2>${tr('Ποιος τη βλέπει')}</h2>
            <label class="switch"><input type="checkbox" data-publish ${t.status === 'published' ? 'checked' : ''} ${enough || t.status === 'published' ? '' : 'disabled'}>
                <span>${tr('Δημοσιευμένη: τη βλέπουν όλοι στην πόλη της, και η διαδρομή γίνεται κοινή με link')}</span></label>
            ${enough ? '' : `<p class="muted small">${tr('Χρειάζονται τουλάχιστον 3 στάσεις για να δημοσιευτεί.')}</p>`}
            <div class="row"><button class="button button--quiet" data-view>${tr('Δες τη σελίδα της')}</button>
                <button class="button button--danger" data-delete>${tr('Διαγραφή ξενάγησης')}</button></div>
        </section>
        <p class="error" id="err" role="alert"></p>`;
    app.querySelector('[data-back]').addEventListener('click', () => goBack('tour', t.id));
    const err = app.querySelector('#err');
    const fail = (e) => { err.textContent = Object.values(e.fields || {})[0] || e.message; };
    const reload = (fresh) => { t = fresh; replace('tourEdit', { id: t.id }); };

    const form = app.querySelector('#tour-form');
    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const btn = form.querySelector('[type=submit]');
        btn.disabled = true;
        err.textContent = '';
        try {
            const body = { title: form.title.value.trim(), intro: form.intro.value.trim() || null };
            const file = form.cover.files[0];
            if (file) {
                btn.textContent = tr('Ανέβασμα φωτογραφίας…');
                body.cover_media_id = await uploadOne(file);
            }
            reload((await api('/tours/' + t.id, { method: 'PATCH', body })).data);
        } catch (x) { fail(x); btn.disabled = false; btn.textContent = tr('Αποθήκευση'); }
    });

    leafletMap(app.querySelector('#lmap')).then((map) => {
        if (!isCurrent('tourEdit') || !t.route) return;
        const { bounds } = drawPlan(map, t.route.polyline);
        const markers = stopMarkers(map, t.stops.map((s) => ({ ...s, unlocked: true })), { draggable: true });
        if (bounds.isValid()) map.fitBounds(bounds, { padding: [30, 30], maxZoom: 17 });
        for (const s of t.stops) {
            markers[s.id].on('dragend', async (e) => {
                const at = e.target.getLatLng();
                try { reload((await api(`/tours/${t.id}/stops/${s.id}`, { method: 'PATCH', body: { lat: at.lat, lng: at.lng } })).data); } catch (x) { fail(x); e.target.setLatLng([s.lat, s.lng]); }
            });
        }
        map.on('click', (e) => {
            if (t.stops.length >= 12) { err.textContent = tr('Μια ξενάγηση έχει έως 12 στάσεις.'); return; }
            stopForm(t, null, e.latlng, reload);
        });
    }).catch(() => {});

    const ids = t.stops.map((s) => s.id);
    const move = async (i, j) => {
        [ids[i], ids[j]] = [ids[j], ids[i]];
        try { reload((await api(`/tours/${t.id}/stops/order`, { method: 'PUT', body: { ids } })).data); } catch (x) { fail(x); }
    };
    app.querySelectorAll('[data-up]').forEach((b) => b.addEventListener('click', () => move(Number(b.dataset.up), Number(b.dataset.up) - 1)));
    app.querySelectorAll('[data-down]').forEach((b) => b.addEventListener('click', () => move(Number(b.dataset.down), Number(b.dataset.down) + 1)));
    app.querySelectorAll('[data-edit-stop]').forEach((b) => b.addEventListener('click', () => {
        const s = t.stops.find((x) => x.id === Number(b.dataset.editStop));
        stopForm(t, s, null, reload);
    }));
    app.querySelectorAll('[data-del-stop]').forEach((b) => b.addEventListener('click', async () => {
        if (!(await confirmSheet({ title: tr('Να διαγραφεί η στάση;'), yes: tr('Διαγραφή'), danger: true }))) return;
        try { reload((await api(`/tours/${t.id}/stops/${b.dataset.delStop}`, { method: 'DELETE' })).data); } catch (x) { fail(x); }
    }));
    app.querySelector('[data-publish]').addEventListener('change', async (e) => {
        try { reload((await api('/tours/' + t.id, { method: 'PATCH', body: { published: e.target.checked } })).data); } catch (x) { e.target.checked = !e.target.checked; fail(x); }
    });
    app.querySelector('[data-view]').addEventListener('click', () => show('tour', t.id));
    app.querySelector('[data-delete]').addEventListener('click', async () => {
        if (!(await confirmSheet({ title: tr('Να διαγραφεί η ξενάγηση;'), text: tr('Η διαδρομή μένει.'), yes: tr('Διαγραφή'), danger: true }))) return;
        try { await api('/tours/' + t.id, { method: 'DELETE' }); leaveTo('tours', undefined, ['tour', 'tourEdit']); } catch (x) { fail(x); }
    });
}

async function newTour(routeId) {
    app.innerHTML = `${back}<h1>🎧 ${tr('Νέα ξενάγηση')}</h1><p class="muted" style="margin-top:1rem">${tr('Φόρτωση…')}</p>`;
    app.querySelector('[data-back]').addEventListener('click', () => goBack('tours'));
    let route;
    try { route = (await api('/planned-routes/' + routeId)).data; } catch (e) {
        if (isCurrent('tourEdit')) app.innerHTML = `${back}<p class="error">${esc(e.message)}</p>`;
        app.querySelector('[data-back]')?.addEventListener('click', () => goBack('tours'));
        return;
    }
    if (!isCurrent('tourEdit')) return;
    app.innerHTML = `${back}<h1>🎧 ${tr('Νέα ξενάγηση')}</h1>
        <p class="muted">${tr('Στη διαδρομή «{title}» · {km} km', { title: esc(route.title), km: km(route.distance_meters) })}</p>
        <form class="stack-form" id="tour-form" novalidate>
            <label>${tr('Τίτλος')} <input name="title" maxlength="120" value="${esc(route.title)}" required></label>
            <label>${tr('Εισαγωγή')} <textarea name="intro" maxlength="2000" rows="4" placeholder="${tr('Τι θα δει και θα μάθει όποιος την περπατήσει;')}"></textarea></label>
            <p class="error" id="err" role="alert"></p>
            <div class="row"><button class="button button--route" type="submit">${tr('Συνέχεια: οι στάσεις')}</button></div>
        </form>`;
    app.querySelector('[data-back]').addEventListener('click', () => goBack('tours'));
    const form = app.querySelector('#tour-form');
    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        try {
            const t = (await api('/tours', { method: 'POST', body: { route_id: route.id, title: form.title.value.trim(), intro: form.intro.value.trim() || null } })).data;
            replace('tourEdit', { id: t.id });
        } catch (x) { app.querySelector('#err').textContent = Object.values(x.fields || {})[0] || x.message; }
    });
}

/** Adds (at a tapped place) or edits a stop: title, story, photo and an optional question. */
function stopForm(t, s, at, done) {
    const q = s?.quiz;
    const el = sheet(`<h2>${s ? tr('Στάση {n}', { n: s.position }) : tr('Νέα στάση')}</h2>
        <form class="stack-form" data-stop-form novalidate>
            <label>${tr('Τίτλος')} <input name="title" maxlength="120" value="${esc(s?.title || '')}" placeholder="${tr('π.χ. Κρήνη Μοροζίνι')}" required></label>
            <label>${tr('Η ιστορία')} <textarea name="story" maxlength="3000" rows="6" required placeholder="${tr('Τι θα διαβάσει όποιος φτάσει εδώ;')}">${esc(s?.story || '')}</textarea></label>
            <label class="photo-pick"><input type="file" name="photo" accept="image/*"><span>📷 ${s?.photo ? tr('Άλλαξε τη φωτογραφία') : tr('Φωτογραφία (προαιρετικά)')}</span></label>
            <label class="switch"><input type="checkbox" name="has_quiz" ${q ? 'checked' : ''}><span>❓ ${tr('Ερώτηση για πόντους')}</span></label>
            <fieldset data-quiz-fields ${q ? '' : 'hidden'}>
                <label>${tr('Ερώτηση')} <input name="question" maxlength="200" value="${esc(q?.question || '')}"></label>
                ${[0, 1, 2, 3].map((i) => `<label class="quiz-edit"><input type="radio" name="answer" value="${i}" ${q && q.answer === i ? 'checked' : !q && i === 0 ? 'checked' : ''} aria-label="${tr('Σωστή')}">
                    <input name="opt${i}" maxlength="80" value="${esc(q?.options[i] || '')}" placeholder="${i < 2 ? tr('Απάντηση {n}', { n: i + 1 }) : tr('Απάντηση {n} (προαιρετικά)', { n: i + 1 })}"></label>`).join('')}
                <p class="muted small">${tr('Σημείωσε τη σωστή απάντηση.')}</p>
            </fieldset>
            <p class="error" role="alert"></p>
            <div class="row"><button class="button button--route" type="submit">${tr('Αποθήκευση')}</button>
                <button class="button button--quiet" type="button" data-close>${tr('Άκυρο')}</button></div>
        </form>`);
    const form = el.querySelector('[data-stop-form]');
    form.has_quiz.addEventListener('change', () => { el.querySelector('[data-quiz-fields]').hidden = !form.has_quiz.checked; });
    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const out = el.querySelector('.error');
        const btn = form.querySelector('[type=submit]');
        out.textContent = '';
        const body = { title: form.title.value.trim(), story: form.story.value.trim() };
        if (at) Object.assign(body, { lat: at.lat, lng: at.lng });
        if (form.has_quiz.checked) {
            const opts = [0, 1, 2, 3].map((i) => ({ i, v: form['opt' + i].value.trim() })).filter((o) => o.v);
            const chosen = Number(form.answer.value);
            const answer = opts.findIndex((o) => o.i === chosen);
            if (answer < 0) { out.textContent = tr('Η σωστή απάντηση πρέπει να έχει κείμενο.'); return; }
            body.quiz = { question: form.question.value.trim(), options: opts.map((o) => o.v), answer };
        } else if (q) body.quiz = null;
        btn.disabled = true;
        try {
            const file = form.photo.files[0];
            if (file) {
                btn.textContent = tr('Ανέβασμα φωτογραφίας…');
                body.media_id = await uploadOne(file);
            }
            const r = s ? await api(`/tours/${t.id}/stops/${s.id}`, { method: 'PATCH', body }) : await api(`/tours/${t.id}/stops`, { method: 'POST', body });
            el.remove();
            done(r.data);
        } catch (x) {
            out.textContent = Object.values(x.fields || {})[0] || x.message;
            btn.disabled = false;
            btn.textContent = tr('Αποθήκευση');
        }
    });
}

async function uploadOne(file) {
    const up = new FormData();
    up.append('purpose', 'tour');
    up.append('file', file);
    const id = (await api('/media', { method: 'POST', body: up })).data.id;
    await mediaReady(id);
    return id;
}

/** Verified guide self-application screen on Profile. */
export async function viewGuideApply() {
    app.innerHTML = `${back}<h1>🎙️ ${tr('Γίνε πιστοποιημένος ξεναγός')}</h1><p class="muted" style="margin-top:1rem">${tr('Φόρτωση…')}</p>`;
    app.querySelector('[data-back]')?.addEventListener('click', () => goBack('profile'));
    let elig;
    try {
        elig = (await api('/profile/me/eligibility')).data;
    } catch (e) {
        if (isCurrent('guideApply')) app.innerHTML = `${back}<h1>🎙️ ${tr('Γίνε πιστοποιημένος ξεναγός')}</h1><p class="error">${esc(e.message)}</p>`;
        app.querySelector('[data-back]')?.addEventListener('click', () => goBack('profile'));
        return;
    }
    if (!isCurrent('guideApply')) return;
    const g = elig.guide;
    const statusHtml = g.is_guide ? `<p class="notice">${tr('Είσαι ήδη πιστοποιημένος ξεναγός! Μπορείς να φτιάχνεις ξεναγήσεις από τις διαδρομές σου.')}</p>`
        : g.application?.status === 'pending' ? `<p class="notice">${tr('Η αίτησή σου εξετάζεται από την ομάδα μας. Θα ενημερωθείς μόλις εγκριθεί.')}</p>`
        : g.application?.status === 'declined' ? `<p class="notice">${tr('Η προηγούμενη αίτησή σου απορρίφθηκε.')}${g.application.review_note ? ' ' + esc(g.application.review_note) : ''}</p>`
        : '';
    app.innerHTML = `${back}
        <h1>🎙️ ${tr('Γίνε πιστοποιημένος ξεναγός')}</h1>
        <p class="muted small">${tr('Οι ξεναγοί φτιάχνουν θεματικές διαδρομές με στάσεις, ιστορίες και κουίζ στην πόλη τους.')}</p>
        ${statusHtml}
        ${!g.is_guide && !g.eligible ? renderGateCard(tr('Προϋποθέσεις αίτησης ξεναγού'), g) : ''}
        ${!g.is_guide && g.eligible && g.application?.status !== 'pending' ? `<form id="guide-app" class="stack-form" style="margin-top:1rem">
            <label>${tr('Τι ξεναγήσεις θέλεις να φτιάξεις; (τουλάχιστον 20 χαρακτήρες)')}
                <textarea name="pitch" rows="4" minlength="20" maxlength="2000" required placeholder="${tr('π.χ. Θέλω να φτιάξω διαδρομές για τη βυζαντινή ιστορία και το street art της πόλης.')}"></textarea></label>
            <label>${tr('Θεματικές ετικέτες (προαιρετικό)')}
                <input name="sample_topics" maxlength="300" placeholder="${tr('Ιστορία, Αρχιτεκτονική, Γαστρονομία')}"></label>
            <p class="error" id="err" role="alert"></p>
            <button class="button button--route" type="submit">${tr('Υποβολή αίτησης')}</button>
        </form>` : ''}`;
    app.querySelector('[data-back]')?.addEventListener('click', () => goBack('profile'));
    const form = app.querySelector('#guide-app');
    form?.addEventListener('submit', async (ev) => {
        ev.preventDefault();
        const err = app.querySelector('#err');
        const btn = form.querySelector('button[type=submit]');
        err.textContent = '';
        btn.disabled = true;
        try {
            await api('/guide-applications', { method: 'POST', body: { pitch: form.pitch.value.trim(), sample_topics: form.sample_topics.value.trim() || null } });
            viewGuideApply();
        } catch (x) {
            err.textContent = Object.values(x.fields || {})[0] || x.message;
            btn.disabled = false;
        }
    });
}
