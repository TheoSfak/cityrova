// «Δείξε πού είμαι» (Stage B): the phone's position shown to chosen people outside a recorded walk.
//  - To friends: Walking Buddies picked in a sheet, for 15 minutes up to the end of the day.
//  - To meet up: inside a walk invite, to its other people, for an hour or until the two are within 40 m.
// While it shares with someone (and the app is on screen) the phone sends its position every 10 seconds;
// a walk being recorded keeps it fresh in the background too. The server keeps only the latest position,
// shows it rounded and never inside a privacy zone, and forgets it once the person shares with nobody.
// Also here: the "Friends on the map" screen, the Feed's "out now" cards and the invite's meet-up map.
// Shares app.js's helpers; only functions are used from it at run time, so the import cycle is safe.

import { tr } from './i18n.js';
import { app, api, esc, name, show, goBack, isCurrent, onLeave, time, leafletMap, askLocation, locationAllowed, backgrounded, BG_RECHECK_MS } from './app.js';
import { buddies, openConversation, sheet } from './social.js';
import { avatar } from './profile.js';
import { confirmSheet, tellSheet } from './leave.js';

const WALK_M_PER_MIN = 80; // about 4.8 km/h

// ====================================================================== the phone's side

const me = { state: null, watch: null, fix: null, sentAt: 0, every: 10000, timer: null, listeners: new Set() };

/** What I share now (from GET /location-shares, or any answer that carries it); starts or stops sending. */
export function setSharing(state) {
    me.state = state;
    me.every = state?.upload_every_ms || 10000;
    apply();
    me.listeners.forEach((fn) => fn(state));
}

/** Asks the server what I share now. Called after signing in and when the app comes back to the screen. */
export async function loadSharing() {
    try {
        setSharing((await api('/location-shares')).data);
    } catch { /* offline: try again on the next resume */ }
    return me.state;
}

/** Signing out: stop sending at once. */
export function stopSending() {
    setSharing(null);
}

export const isSharing = () => !!me.state?.sharing;

/** Runs fn(state) whenever what I share changes, while the current screen is open. */
function onSharing(fn) {
    me.listeners.add(fn);
    onLeave(() => me.listeners.delete(fn));
}

async function apply() {
    const on = isSharing() && document.visibilityState === 'visible';
    if (!on) {
        if (me.watch !== null) navigator.geolocation.clearWatch(me.watch);
        clearInterval(me.timer);
        me.watch = null;
        me.timer = null;
        return;
    }
    if (me.watch !== null || !navigator.geolocation || !(await locationAllowed())) return;
    if (me.watch !== null || !isSharing()) return;
    me.watch = navigator.geolocation.watchPosition((pos) => {
        me.fix = { lat: pos.coords.latitude, lng: pos.coords.longitude, accuracy: Math.round(pos.coords.accuracy), at: Date.now() };
        send();
    }, () => { /* no fix now: the next one is sent */ }, { enableHighAccuracy: true, maximumAge: 5000, timeout: 30000 });
    // Standing still, the phone may not report new fixes: the last one is sent again while it is recent.
    me.timer = setInterval(() => send(), 5000);
}

async function send(force = false) {
    const fix = me.fix;
    if (!isSharing() || !fix || Date.now() - fix.at > 120000) return;
    if (!force && Date.now() - me.sentAt < me.every) return;
    me.sentAt = Date.now();
    try {
        const r = (await api('/me/position', { method: 'POST', body: { lat: fix.lat, lng: fix.lng, accuracy: fix.accuracy } })).data;
        if (r.met_with?.length) metBanner(r.met_with);
        if (!r.sharing || r.met_with?.length) loadSharing();
    } catch { /* offline: the next fix tries again */ }
}

document.addEventListener('visibilitychange', () => {
    if (!me.state) return;
    apply();
    if (document.visibilityState === 'visible') loadSharing().then(() => send(true));
});

/** "You met!" on top of whatever is on screen. */
function metBanner(people) {
    document.querySelector('.toast')?.remove();
    const el = document.createElement('div');
    el.className = 'toast';
    el.setAttribute('role', 'status');
    el.innerHTML = `<span class="toast__icon" aria-hidden="true">🎉</span><span>${tr('Βρεθήκατε με {name}! Η κοινοποίηση της θέσης σταμάτησε.',
        { name: people.map((u) => esc(name(u))).join(', ') })}</span>`;
    document.body.append(el);
    navigator.vibrate?.([60, 60, 60]);
    setTimeout(() => el.remove(), 7000);
}

// ====================================================================== helpers

function metres(a, b) {
    const r = 6371000, rad = Math.PI / 180;
    const dLat = (b.lat - a.lat) * rad, dLng = (b.lng - a.lng) * rad;
    const h = Math.sin(dLat / 2) ** 2 + Math.cos(a.lat * rad) * Math.cos(b.lat * rad) * Math.sin(dLng / 2) ** 2;
    return 2 * r * Math.asin(Math.sqrt(h));
}

/** "300 μ. · ~4 λεπτά με τα πόδια" from my fix to theirs. */
function howFar(from, to) {
    if (!from || !to) return '';
    const m = metres(from, to);
    const dist = m < 1000 ? tr('{n} μ.', { n: Math.round(m / 10) * 10 }) : tr('{n} χλμ.', { n: (m / 1000).toLocaleString(undefined, { maximumFractionDigits: 1 }) });
    const min = Math.max(1, Math.round(m / WALK_M_PER_MIN));
    return `${dist} · ${tr('~{n} λεπτά με τα πόδια', { n: min })}`;
}

const minutesAgo = (iso) => Math.max(0, Math.round((Date.now() - new Date(iso)) / 60000));

/** Where the person is, in words: now, a few minutes ago, hidden in a privacy zone, or nothing yet. */
function stateText(p) {
    if (p.state === 'hidden') return tr('Σε ζώνη απορρήτου: η θέση δεν φαίνεται');
    if (p.state === 'waiting') return tr('Περιμένουμε την πρώτη θέση…');
    if (p.state === 'stale') return tr('Τελευταία θέση πριν από {n} λεπτά', { n: minutesAgo(p.position.recorded_at) });
    return p.walking ? tr('Περπατάει τώρα') : tr('Τώρα');
}

function pin(L, u) {
    return L.divIcon({
        className: 'friend-pin',
        html: `${avatar(u, 'friend-pin__face')}<span class="friend-pin__name">${esc(name(u))}</span>`,
        iconSize: [44, 44],
        iconAnchor: [22, 22],
    });
}

/** Keeps one marker per person on the map; returns the bounds of those with a position. */
function drawPins(map, pins, people) {
    const L = window.L;
    const bounds = L.latLngBounds([]);
    const seen = new Set();
    for (const p of people) {
        const id = p.user.id;
        seen.add(id);
        if (!p.position) {
            pins.get(id)?.remove();
            pins.delete(id);
            continue;
        }
        const at = [p.position.lat, p.position.lng];
        let m = pins.get(id);
        if (!m) {
            m = L.marker(at, { icon: pin(L, p.user), keyboard: false, zIndexOffset: 500 }).addTo(map);
            pins.set(id, m);
        }
        m.setLatLng(at);
        m.getElement()?.classList.toggle('friend-pin--stale', p.state === 'stale');
        bounds.extend(at);
    }
    for (const [id, m] of pins) {
        if (!seen.has(id)) { m.remove(); pins.delete(id); }
    }
    return bounds;
}

/** "Tonight": minutes until 23:59 here, when at least 15 are left. */
function untilTonight() {
    const end = new Date();
    end.setHours(23, 59, 0, 0);
    const min = Math.floor((end - Date.now()) / 60000);
    return min >= 15 ? Math.min(min, 720) : null;
}

// ====================================================================== sharing with friends

/** The sheet: which Walking Buddies see where I am, and for how long. onDone runs after saving or stopping. */
export async function shareSheet(onDone) {
    const tonight = untilTonight();
    const LENGTHS = [[15, tr('15 λεπτά')], [60, tr('1 ώρα')], [180, tr('3 ώρες')], ...(tonight && tonight > 180 ? [[tonight, tr('Μέχρι το βράδυ')]] : [])];
    const el = sheet(`<h2>${tr('Δείξε πού είμαι σε φίλους')}</h2>
        <p class="muted small">${tr('Οι Walking Buddies που διαλέγεις βλέπουν σε χάρτη πού είσαι, στρογγυλεμένο, όσο η εφαρμογή είναι ανοιχτή ή καταγράφεις βόλτα. Μέσα στις ζώνες απορρήτου σου δεν βλέπουν θέση. Σταματά μόνο του στην ώρα που διαλέγεις.')}</p>
        <div id="who"><p class="muted small">${tr('Φόρτωση…')}</p></div>
        <p class="label-like" style="margin-top:1rem">${tr('Για πόσο;')}</p>
        <div class="chips" role="group" aria-label="${tr('Για πόσο;')}">${LENGTHS.map(([m, t], i) =>
            `<button type="button" data-min="${m}" aria-pressed="${i === 1}">${t}</button>`).join('')}</div>
        <p class="error" role="alert"></p>
        <div class="row"><button class="button button--route" data-save>${tr('Δείξε πού είμαι')}</button>
            <button class="button button--quiet" data-stop hidden>${tr('Σταμάτα')}</button>
            <button class="button button--quiet" data-close>${tr('Άκυρο')}</button></div>`);
    const out = el.querySelector('.error');
    let minutes = LENGTHS[1][0];
    el.querySelectorAll('[data-min]').forEach((b) => b.addEventListener('click', () => {
        minutes = Number(b.dataset.min);
        el.querySelectorAll('[data-min]').forEach((x) => x.setAttribute('aria-pressed', String(x === b)));
    }));
    let people, current;
    try {
        [people, current] = await Promise.all([buddies(), api('/location-shares').then((r) => r.data)]);
    } catch (e) {
        out.textContent = e.message;
        return;
    }
    const on = new Set((current.friends?.viewers || []).map((v) => v.user.id));
    el.querySelector('[data-stop]').hidden = on.size === 0;
    el.querySelector('#who').innerHTML = people.length
        ? `<div class="picker">${people.map((u) => `<label class="check"><input type="checkbox" name="v" value="${u.id}" ${on.has(u.id) ? 'checked' : ''}><span>${esc(name(u))}</span></label>`).join('')}</div>`
        : `<p class="notice">${tr('Μόνο Walking Buddies (ακολουθείτε ο ένας τον άλλον) μπορούν να δουν πού είσαι.')}</p>`;
    if (!people.length) el.querySelector('[data-save]').disabled = true;
    const save = async (ids) => {
        out.textContent = '';
        if (ids.length && !(await askLocation())) {
            out.textContent = tr('Η εφαρμογή δεν έχει άδεια για την τοποθεσία. Δώσ’ της την από τις ρυθμίσεις του κινητού.');
            return;
        }
        try {
            const r = (await api('/location-shares', { method: 'PUT', body: { viewer_ids: ids, minutes } })).data;
            setSharing(r);
            el.remove();
            onDone?.(r);
        } catch (e) {
            out.textContent = Object.values(e.fields || {})[0] || e.message;
        }
    };
    el.querySelector('[data-save]').addEventListener('click', () => {
        const ids = [...el.querySelectorAll('input[name=v]:checked')].map((i) => Number(i.value));
        if (!ids.length) { out.textContent = tr('Διάλεξε τουλάχιστον έναν φίλο.'); return; }
        save(ids);
    });
    el.querySelector('[data-stop]').addEventListener('click', () => save([]));
}

/** One line about what I share now, with a button to change or stop it ('' when I share nothing). */
function mineLine(state) {
    const f = state?.friends;
    const meets = state?.pings?.length || 0;
    if (!f && !meets) return '';
    const parts = [];
    if (f) parts.push(tr('Δείχνεις πού είσαι σε {names} έως {time}.', { names: f.viewers.map((v) => esc(name(v.user))).join(', '), time: esc(time(f.expires_at)) }));
    if (meets) parts.push(tr('Και σε μια πρόσκληση για βόλτα, μέχρι να βρεθείτε.'));
    return `<div class="sharing-on" role="status"><span class="sharing-on__dot" aria-hidden="true"></span>
        <span>${parts.join(' ')}</span>
        <span class="sharing-on__acts">${f ? `<button type="button" class="link" data-change>${tr('Αλλαγή')}</button>` : ''}
            <button type="button" class="link" data-stop-all>${tr('Σταμάτα')}</button></span></div>`;
}

function bindMine(box, redraw) {
    box.querySelector('[data-change]')?.addEventListener('click', () => shareSheet(redraw));
    box.querySelector('[data-stop-all]')?.addEventListener('click', async () => {
        if (!(await confirmSheet({ title: tr('Να σταματήσει κάθε κοινοποίηση της θέσης σου;'), yes: tr('Σταμάτα') }))) return;
        try {
            setSharing((await api('/location-shares', { method: 'DELETE' })).data);
            redraw();
        } catch (e) { tellSheet(e.message); }
    });
}

// ====================================================================== Friends on the map

export async function viewFriends() {
    app.innerHTML = `<button class="back" data-back>${tr('‹ Πίσω')}</button>
        <h1>${tr('Φίλοι στον χάρτη')}</h1>
        <div id="mine"></div>
        <div class="lmap-wrap"><div id="lmap" class="lmap"></div></div>
        <ul class="people out-list" id="list"></ul>
        <p class="muted small" style="margin-top:1rem">${tr('Βλέπεις όσους φίλους σού δείχνουν πού είναι, στρογγυλεμένο, μέχρι να το σταματήσουν. Πού είσαι εσύ φαίνεται μόνο σε όσους διαλέξεις.')}</p>`;
    app.querySelector('[data-back]').addEventListener('click', () => goBack('map'));
    const drawMine = () => {
        const box = app.querySelector('#mine');
        if (!box) return;
        const line = mineLine(me.state);
        box.innerHTML = line || `<button type="button" class="button button--route share-me" data-share>📍 ${tr('Δείξε πού είμαι σε φίλους')}</button>`;
        box.querySelector('[data-share]')?.addEventListener('click', () => shareSheet(drawMine));
        bindMine(box, drawMine);
    };
    onSharing(drawMine);
    drawMine();
    loadSharing();

    const map = await leafletMap(app.querySelector('#lmap'));
    if (!isCurrent('friends')) return;
    map.setView(map.home, 13);
    const pins = new Map();
    let mine = null, fitted = false, timer = null, people = [];
    map.on('locatefix', (e) => { mine = e.fix; drawList(); });
    onLeave(() => clearTimeout(timer));

    const drawList = () => {
        const list = app.querySelector('#list');
        if (!list) return;
        list.innerHTML = people.length ? people.map((p) => `
            <li class="out-item">
                <button type="button" class="person" data-at="${p.user.id}">${avatar(p.user, 'mini-avatar')}
                    <span><strong>${esc(name(p.user))}</strong><span class="muted small">${esc(stateText(p))}${p.position && mine ? ' · ' + esc(howFar(mine, p.position)) : ''}</span></span></button>
                <span class="out-item__acts">
                    <button type="button" class="button button--route button--small" data-join="${p.user.id}">🙋 ${tr('Έρχομαι κι εγώ')}</button>
                    <button type="button" class="button button--quiet button--small" data-dm="${p.user.id}">${tr('Μήνυμα')}</button>
                    ${p.session_id ? '' : `<button type="button" class="link" data-hide="${p.user.id}">${tr('Απόκρυψη')}</button>`}
                </span></li>`).join('')
            : `<li class="notice">${tr('Κανείς φίλος δεν σου δείχνει πού είναι αυτή τη στιγμή.')}</li>`;
        const find = (id) => people.find((p) => p.user.id === Number(id));
        list.querySelectorAll('[data-at]').forEach((b) => b.addEventListener('click', () => {
            const p = find(b.dataset.at);
            if (p?.position) map.setView([p.position.lat, p.position.lng], 17);
        }));
        list.querySelectorAll('[data-join]').forEach((b) => b.addEventListener('click', () => show('pingNew', { to: find(b.dataset.join).user })));
        list.querySelectorAll('[data-dm]').forEach((b) => b.addEventListener('click', () => openConversation(Number(b.dataset.dm)).catch((e) => tellSheet(e.message))));
        list.querySelectorAll('[data-hide]').forEach((b) => b.addEventListener('click', async () => {
            await api('/shared-locations/' + b.dataset.hide, { method: 'DELETE' }).catch(() => {});
            poll();
        }));
    };

    const poll = async () => {
        clearTimeout(timer);
        if (backgrounded()) { timer = setTimeout(poll, BG_RECHECK_MS); return; }
        let shared, walks;
        try {
            [shared, walks] = await Promise.all([api('/shared-locations'), api('/live-locations').catch(() => ({ data: [] }))]);
        } catch {
            if (isCurrent('friends')) timer = setTimeout(poll, 30000);
            return;
        }
        if (!isCurrent('friends')) return;
        // Someone sharing a walk with me shows once, with the walk's own map a tap away.
        const byUser = new Map(shared.data.map((p) => [p.user.id, p]));
        for (const w of walks.data) {
            if (!byUser.has(w.walker.id)) {
                byUser.set(w.walker.id, { user: w.walker, session_id: w.session_id, walking: w.walk_state === 'walking', state: w.state, position: w.position });
            }
        }
        people = [...byUser.values()];
        const bounds = drawPins(map, pins, people);
        if (!fitted && bounds.isValid()) {
            fitted = true;
            if (mine) bounds.extend([mine.lat, mine.lng]);
            map.fitBounds(bounds, { padding: [60, 60], maxZoom: 16 });
        }
        drawList();
        timer = setTimeout(poll, shared.meta?.poll_after_ms || 10000);
    };
    poll();
}

/** The Feed's "out now": friends showing me where they are, and a reminder when I show others where I am. */
export function renderOut(list) {
    const box = app.querySelector('#out');
    if (!box) return;
    const line = mineLine(me.state);
    box.innerHTML = line + (list || []).map((p) => `
        <div class="follow-card out-card">
            ${avatar(p.user, 'mini-avatar')}
            <span><strong>${esc(name(p.user))}</strong> ${p.walking ? tr('περπατάει και σου δείχνει πού είναι') : tr('σου δείχνει πού είναι')}</span>
            <span class="out-card__acts">
                <button type="button" class="out-card__go" data-friends>${tr('Χάρτης')} ›</button>
                <button type="button" class="out-card__join" data-join="${p.user.id}">🙋 ${tr('Έρχομαι κι εγώ')}</button>
            </span>
        </div>`).join('');
    box.querySelectorAll('[data-friends]').forEach((b) => b.addEventListener('click', () => show('friends')));
    box.querySelectorAll('[data-join]').forEach((b) => b.addEventListener('click', () =>
        show('pingNew', { to: list.find((p) => p.user.id === Number(b.dataset.join)).user })));
    bindMine(box, () => renderOut(list));
}

// ====================================================================== meeting up in a walk invite

/**
 * The meet-up part of an invite's screen: a button to show the others where I am until we meet, and once
 * someone shares, a small map with them and how far they are. Polls every 10 s while the invite is open.
 */
export function meetSection(box, pingId) {
    let map = null, pins = new Map(), mine = null, last = null, timer = null, fitted = false, busy = false;
    onLeave(() => clearTimeout(timer));

    const draw = async (m) => {
        last = m;
        if (!m.open && !m.people.length && !m.met_with.length) {
            box.innerHTML = '';
            return;
        }
        const met = m.met_with.length
            ? `<p class="notice notice--good">🎉 ${tr('Βρεθήκατε με {name}!', { name: m.met_with.map((u) => esc(name(u))).join(', ') })}</p>` : '';
        const action = !m.open ? ''
            : m.sharing
                ? `<div class="sharing-on" role="status"><span class="sharing-on__dot" aria-hidden="true"></span>
                    <span>${tr('Τους δείχνεις πού είσαι έως {time} ή μέχρι να βρεθείτε.', { time: esc(time(m.expires_at)) })}</span>
                    <span class="sharing-on__acts"><button type="button" class="link" data-meet-stop>${tr('Σταμάτα')}</button></span></div>`
                : m.can_share && !m.met_with.length
                    ? `<button type="button" class="button button--route" data-meet>📍 ${tr('Δείξε πού είμαι μέχρι να βρεθούμε')}</button>
                       <p class="muted small" style="margin-top:0.4rem">${tr('Για μία ώρα, στρογγυλεμένο, μόνο σε όσους είναι σε αυτή την πρόσκληση. Σταματά μόνο του όταν βρεθείτε.')}</p>`
                    : '';
        const showMap = m.people.length > 0 || m.sharing;
        if (!box.querySelector('.meet')) {
            box.innerHTML = `<div class="meet"><h2 class="section-title">${tr('Συνάντηση')}</h2>
                <div data-meet-head></div>
                <div class="lmap-wrap" data-meet-map hidden><div class="lmap lmap--small"></div></div>
                <ul class="people" data-meet-list></ul></div>`;
        }
        box.querySelector('[data-meet-head]').innerHTML = met + action;
        box.querySelector('[data-meet-list]').innerHTML = m.people.map((p) => `
            <li>${avatar(p.user, 'mini-avatar')}<span><strong>${esc(name(p.user))}</strong>
                <span class="muted small">${esc(stateText(p))}${p.position && mine ? ' · ' + esc(howFar(mine, p.position)) : ''}</span></span></li>`).join('')
            || (m.sharing ? `<li class="muted small">${tr('Όταν σου δείξουν κι εκείνοι πού είναι, θα τους δεις εδώ.')}</li>` : '');
        box.querySelector('[data-meet]')?.addEventListener('click', start);
        box.querySelector('[data-meet-stop]')?.addEventListener('click', stop);
        const wrap = box.querySelector('[data-meet-map]');
        wrap.hidden = !showMap;
        if (showMap && !map) {
            map = await leafletMap(wrap.querySelector('.lmap'));
            if (!isCurrent('ping')) return;
            map.setView(map.home, 14);
            map.on('locatefix', (e) => {
                mine = e.fix;
                if (last) draw(last);
            });
        }
        if (map) {
            const bounds = drawPins(map, pins, m.people);
            if (!fitted && bounds.isValid()) {
                fitted = true;
                if (mine) bounds.extend([mine.lat, mine.lng]);
                map.fitBounds(bounds, { padding: [60, 60], maxZoom: 17 });
            }
        }
    };

    const poll = async () => {
        clearTimeout(timer);
        if (backgrounded()) { timer = setTimeout(poll, BG_RECHECK_MS); return; }
        try {
            const m = (await api('/pings/' + pingId + '/meet')).data;
            if (!isCurrent('ping')) return;
            await draw(m);
            if (m.open) timer = setTimeout(poll, m.poll_after_ms || 10000);
        } catch {
            if (isCurrent('ping')) timer = setTimeout(poll, 30000);
        }
    };

    const start = async () => {
        if (busy) return;
        busy = true;
        try {
            if (!(await askLocation())) {
                tellSheet(tr('Χρειάζεται η τοποθεσία'), tr('Η εφαρμογή δεν έχει άδεια για την τοποθεσία. Δώσ’ της την από τις ρυθμίσεις του κινητού.'));
                return;
            }
            await draw((await api('/pings/' + pingId + '/meet', { method: 'POST' })).data);
            await loadSharing();
            send(true);
        } catch (e) {
            tellSheet(Object.values(e.fields || {})[0] || e.message);
        } finally { busy = false; }
    };

    const stop = async () => {
        try {
            await draw((await api('/pings/' + pingId + '/meet', { method: 'DELETE' })).data);
            loadSharing();
        } catch (e) { tellSheet(e.message); }
    };

    poll();
    return { refresh: poll };
}
