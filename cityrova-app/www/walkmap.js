// The map on the walk screen: your own line as you walk (read from the phone, never from the server), the
// locked place cards around you, and only those Walking Buddies who chose to share this walk of theirs with
// you (their rounded dot, as on their live map). Nobody else appears and nothing new is shared.
// The walk screen redraws often, so one map element lives for the whole walk and moves into each redraw.
// Shares app.js's helpers; only functions are used from it at run time, so the import cycles are safe.

import { tr } from './i18n.js';
import { api, esc, name, leafletMap, onLeave, Recorder } from './app.js';
import { lockedCards } from './coach.js';
import { mountChestPins, unmountChestPins } from './chests.js';

const KEY = 'crv.walkMap';
const TRACK_MS = 5000;
const BUDDIES_MS = 20000;

let state = null;

export const walkMapOn = () => localStorage.getItem(KEY) !== '0';

/** The slot and its toggle, for the walk screen while a walk runs. */
export function walkMapSlot() {
    return `<div class="walkmap">
        ${walkMapOn() ? '<div class="walkmap__slot" data-walkmap></div>' : ''}
        <button type="button" class="walkmap__toggle" data-walkmap-toggle>${walkMapOn() ? tr('Κρύψε τον χάρτη') : tr('🗺️ Δείξε τον χάρτη')}</button>
    </div>`;
}

/** After each redraw of the walk screen: puts the living map into its slot. */
export function mountWalkMap(root, live, redraw) {
    root.querySelector('[data-walkmap-toggle]')?.addEventListener('click', () => {
        localStorage.setItem(KEY, walkMapOn() ? '0' : '1');
        redraw();
    });
    const slot = root.querySelector('[data-walkmap]');
    if (!slot || !Recorder) return;
    if (!state) start(live);
    slot.replaceWith(state.el);
    state.map?.invalidateSize();
}

function start(live) {
    const el = document.createElement('div');
    el.className = 'walkmap__map';
    state = { el, map: null, clientId: live.clientSessionId, after: 0, lines: {}, me: null, centred: false, follow: true, buddies: {}, timers: [] };
    const s = state;
    onLeave(stop);
    // The element must be in the page before Leaflet measures it.
    requestAnimationFrame(async () => {
        if (state !== s) return;
        s.map = await leafletMap(el);
        if (state !== s) return;
        s.map.setView([35.3387, 25.1442], 16);
        s.map.on('dragstart', () => { s.follow = false; });
        drawCards(s);
        mountChestPins(s.map);
        track(s);
        buddies(s);
    });
}

function stop() {
    if (state) unmountChestPins();
    state?.timers.forEach(clearTimeout);
    state = null;
}

async function track(s) {
    if (state !== s) return;
    if (!document.hidden) {
        try {
            const r = await Recorder.track({ after: s.after });
            if (state !== s) return;
            if (r.clientSessionId && r.clientSessionId !== s.clientId) {
                // A new walk: start a new line.
                Object.values(s.lines).forEach((l) => l.remove());
                Object.assign(s, { clientId: r.clientSessionId, after: 0, lines: {}, centred: false, follow: true });
            }
            draw(s, r.points || []);
        } catch { /* the next tick tries again */ }
    }
    s.timers.push(setTimeout(() => track(s), TRACK_MS));
}

function draw(s, points) {
    const L = window.L;
    let last = null;
    for (const [id, segment, lat, lng] of points) {
        s.after = Math.max(s.after, id);
        // A pause starts a new piece, so no straight line jumps across it.
        s.lines[segment] ??= L.polyline([], { className: 'walkmap__line', weight: 6 }).addTo(s.map);
        s.lines[segment].addLatLng([lat, lng]);
        last = [lat, lng];
    }
    if (!last) return;
    s.me ??= L.circleMarker(last, { radius: 9, className: 'walkmap__me' }).addTo(s.map);
    s.me.setLatLng(last);
    if (!s.centred) {
        s.map.setView(last, 17);
        s.centred = true;
    } else if (s.follow && !s.map.getBounds().pad(-0.25).contains(last)) {
        s.map.panTo(last);
    }
}

async function drawCards(s) {
    const L = window.L;
    for (const [lat, lng, kind, rare] of await lockedCards()) {
        if (state !== s) return;
        L.marker([lat, lng], {
            icon: L.divIcon({ className: '', html: `<span class="ppin ${rare ? 'ppin--rare' : ''}" title="${esc(kind)}">?</span>`, iconSize: [30, 30], iconAnchor: [15, 15] }),
            keyboard: false,
            interactive: false,
        }).addTo(s.map);
    }
}

/** Buddies who share their live walk with you: their rounded dot and name, every 20 s. */
async function buddies(s) {
    if (state !== s) return;
    if (!document.hidden) {
        try {
            const list = (await api('/live-locations')).data || [];
            if (state !== s) return;
            const L = window.L;
            const seen = new Set();
            for (const w of list) {
                if (!w.position) continue;
                seen.add(w.session_id);
                const at = [w.position.lat, w.position.lng];
                const m = s.buddies[w.session_id] ??= L.marker(at, {
                    icon: L.divIcon({ className: '', html: `<span class="walkmap__buddy">${esc(name(w.walker))}</span>`, iconSize: null, iconAnchor: [0, 0] }),
                    keyboard: false,
                }).addTo(s.map);
                m.setLatLng(at);
            }
            for (const [id, m] of Object.entries(s.buddies)) {
                if (!seen.has(Number(id))) {
                    m.remove();
                    delete s.buddies[id];
                }
            }
        } catch { /* offline: try again later */ }
    }
    s.timers.push(setTimeout(() => buddies(s), BUDDIES_MS));
}
