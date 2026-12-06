// CITYROVA app shell (Phase 4): sign-in, walk recorder driving the native WalkRecorder plugin, my walks.
// No bundler: www/vendor/capacitor.js is @capacitor/core's browser build (copied by "npm run sync").

const DEFAULT_API = 'http://10.0.2.2/cityrova/api/v1';
const Cap = window.capacitorExports?.Capacitor ?? window.Capacitor;
const native = Cap && Cap.isNativePlatform && Cap.isNativePlatform();
const Recorder = native ? window.capacitorExports.registerPlugin('WalkRecorder') : null;

const app = document.getElementById('app');
const tabs = document.getElementById('tabs');

const store = {
    get api() { return localStorage.getItem('crv.api') || DEFAULT_API; },
    set api(v) { localStorage.setItem('crv.api', v); },
    get tokens() { try { return JSON.parse(localStorage.getItem('crv.tokens')); } catch { return null; } },
    set tokens(v) { v ? localStorage.setItem('crv.tokens', JSON.stringify(v)) : localStorage.removeItem('crv.tokens'); },
};

// ------------------------------------------------------------------ helpers

const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const km = (m) => (m / 1000).toLocaleString('el-GR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const clock = (ms) => {
    const s = Math.max(0, Math.floor(ms / 1000));
    const h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60), r = s % 60;
    return (h ? h + ':' + String(m).padStart(2, '0') : m) + ':' + String(r).padStart(2, '0');
};
const pace = (secPerKm) => secPerKm ? Math.floor(secPerKm / 60) + '′' + String(Math.round(secPerKm % 60)).padStart(2, '0') + '″' : '—';
const when = (iso) => new Date(iso).toLocaleString('el-GR', { weekday: 'long', day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit' });
const STATUS = { processing: 'Επεξεργασία', completed: 'Ολοκληρώθηκε', failed: 'Απέτυχε', recording: 'Καταγραφή', paused: 'Παύση' };
const VALIDATION = { valid: null, too_short: 'Πολύ μικρή', suspicious: 'Ύποπτη ταχύτητα', pending: null };

class ApiError extends Error {
    constructor(status, body) {
        super(body?.error?.message || 'Σφάλμα δικτύου');
        this.status = status;
        this.code = body?.error?.code;
        this.fields = body?.error?.fields || {};
    }
}

async function api(path, { method = 'GET', body, auth = true, retry = true } = {}) {
    const headers = { Accept: 'application/json', 'Accept-Language': 'el' };
    if (body !== undefined) headers['Content-Type'] = 'application/json';
    if (auth && store.tokens) headers.Authorization = 'Bearer ' + store.tokens.access_token;
    let res;
    try {
        res = await fetch(store.api + path, { method, headers, body: body !== undefined ? JSON.stringify(body) : undefined });
    } catch (e) {
        console.warn("fetch failed", String(e));
        throw new ApiError(0, { error: { message: 'Δεν υπάρχει σύνδεση με τον διακομιστή.' } });
    }
    const json = await res.json().catch(() => null);
    if (res.status === 401 && auth && retry && store.tokens?.refresh_token) {
        if (await refresh()) return api(path, { method, body, auth, retry: false });
    }
    if (!res.ok) {
        if (res.status === 401 && auth) signOut();
        throw new ApiError(res.status, json);
    }
    return json;
}

let refreshing = null;
async function refresh() {
    refreshing ??= (async () => {
        try {
            const r = await api('/auth/refresh', { method: 'POST', body: { refresh_token: store.tokens.refresh_token }, auth: false, retry: false });
            store.tokens = r.data.tokens;
            await Recorder?.setToken({ token: store.tokens.access_token });
            return true;
        } catch {
            return false;
        } finally {
            setTimeout(() => { refreshing = null; }, 0);
        }
    })();
    return refreshing;
}

function signOut() {
    store.tokens = null;
    Recorder?.setToken({ token: null });
    show('login');
}

// ------------------------------------------------------------------ routing

let current = null;
let cleanup = null;

function show(view, arg) {
    cleanup?.();
    cleanup = null;
    current = view;
    tabs.hidden = view === 'login';
    tabs.querySelectorAll('button').forEach((b) => b.setAttribute('aria-current', b.dataset.tab === view || (view === 'walk' && b.dataset.tab === 'walks') ? 'page' : 'false'));
    ({ login: viewLogin, record: viewRecord, walks: viewWalks, walk: viewWalk, settings: viewSettings })[view](arg);
    window.scrollTo(0, 0);
}

tabs.addEventListener('click', (e) => {
    const b = e.target.closest('button[data-tab]');
    if (b) show(b.dataset.tab);
});

// ------------------------------------------------------------------ sign in

function viewLogin() {
    app.innerHTML = `
        <div class="brand"><strong>CITYROVA</strong><span>Walk. Discover. Connect.</span></div>
        <h1 style="margin-top:2.5rem">Σύνδεση</h1>
        <form id="login" novalidate>
            <label>Email <input name="email" type="email" autocomplete="username" required></label>
            <label>Κωδικός <input name="password" type="password" autocomplete="current-password" required></label>
            <p class="error" id="err" role="alert"></p>
            <button class="button button--route" type="submit">Σύνδεση</button>
        </form>
        <p class="muted small" style="margin-top:1.5rem">Διακομιστής: ${esc(store.api)}</p>`;
    app.querySelector('#login').addEventListener('submit', async (e) => {
        e.preventDefault();
        const f = new FormData(e.target);
        const btn = e.target.querySelector('button');
        btn.disabled = true;
        try {
            const r = await api('/auth/login', { method: 'POST', auth: false, body: { email: f.get('email'), password: f.get('password'), device_name: 'CITYROVA Android' } });
            store.tokens = r.data.tokens;
            await Recorder?.configure({ apiBase: store.api, token: store.tokens.access_token });
            show('record');
        } catch (err) {
            app.querySelector('#err').textContent = err.message;
            btn.disabled = false;
        }
    });
}

// ------------------------------------------------------------------ recorder

let live = { state: 'idle', elapsedMs: 0, distanceMeters: 0, points: 0 };
let liveAt = Date.now();

function setLive(s) {
    live = { ...live, ...s };
    liveAt = Date.now();
    if (current === 'record') renderRecorder();
}

function viewRecord() {
    renderRecorder();
    Recorder?.status().then(setLive);
    const t = setInterval(() => { if (live.state === 'recording') renderClock(); }, 1000);
    cleanup = () => clearInterval(t);
}

function renderClock() {
    const el = app.querySelector('[data-clock]');
    if (el) el.textContent = clock(live.elapsedMs + (live.state === 'recording' ? Date.now() - liveAt : 0));
}

function renderRecorder() {
    if (!native) {
        app.innerHTML = `<h1>Βόλτα</h1><p class="notice">Η καταγραφή χρειάζεται την εφαρμογή Android.</p>`;
        return;
    }
    const s = live;
    const active = s.state === 'recording' || s.state === 'paused';
    const paceNow = s.distanceMeters > 50 ? (s.elapsedMs / 1000) / (s.distanceMeters / 1000) : null;
    app.innerHTML = `
        <div class="brand"><strong>CITYROVA</strong><span>${active ? '' : 'Έτοιμος για βόλτα;'}</span></div>
        <section class="recorder">
            <div class="dial ${s.state === 'paused' ? 'dial--paused' : ''}">
                <p class="state state--${esc(s.state)}"><i></i>${s.state === 'recording' ? 'Καταγραφή' : s.state === 'paused' ? 'Παύση' : 'Έτοιμο'}</p>
                <p class="dial__distance">${km(s.distanceMeters || 0)}<small>km</small></p>
                <div class="dial__facts">
                    <div><strong data-clock>${clock(s.elapsedMs || 0)}</strong><span>χρόνος</span></div>
                    <div><strong>${pace(paceNow)}</strong><span>ρυθμός /km</span></div>
                    <div><strong>${s.points || 0}</strong><span>σημεία</span></div>
                </div>
                <svg viewBox="0 0 400 70" preserveAspectRatio="none" aria-hidden="true">
                    <path d="M0 52 C 60 52, 80 22, 140 30 S 230 60, 290 38 S 370 14, 400 20" fill="none" stroke="${s.state === 'recording' ? '#C2306F' : '#C9D5CF'}" stroke-width="5" stroke-linecap="round"/>
                </svg>
            </div>
            ${active ? `
                <div class="controls">
                    ${s.state === 'recording'
                        ? '<button class="button button--quiet" data-act="pause">Παύση</button>'
                        : '<button class="button" data-act="resume">Συνέχεια</button>'}
                    <button class="button button--route" data-act="finish">Τέλος</button>
                    <button class="button button--danger wide" data-act="cancel">Ακύρωση βόλτας</button>
                </div>`
            : `<button class="button button--route start" data-act="start">Ξεκίνα βόλτα</button>
               <p class="muted small">Η διαδρομή καταγράφεται μόνο όσο τρέχει η βόλτα, με ορατή ειδοποίηση. Η αρχή και το τέλος της, και οι ζώνες απορρήτου σου, δεν εμφανίζονται ποτέ σε άλλους.</p>`}
            <p class="sync"><span>${syncLabel(s)}</span><span>${s.pending ? s.pending + ' σε αναμονή' : ''}</span></p>
            <p class="error" id="err" role="alert"></p>
            <div id="result"></div>
        </section>`;
    app.querySelectorAll('[data-act]').forEach((b) => b.addEventListener('click', () => act(b.dataset.act)));
    if (lastResult) renderResult(lastResult);
}

function syncLabel(s) {
    return ({ ok: 'Συγχρονισμένο', offline: 'Χωρίς σύνδεση: αποθηκεύεται στο κινητό', auth_required: 'Ανανέωση σύνδεσης…', error: 'Θα ξαναδοκιμάσει', not_configured: '' })[s.sync] ?? '';
}

let lastResult = null;

async function act(what) {
    const err = app.querySelector('#err');
    err.textContent = '';
    try {
        if (what === 'start') {
            let perm = await Recorder.checkPermissions();
            if (perm.location !== 'granted') perm = await Recorder.requestPermissions({ permissions: ['location', 'notifications'] });
            if (perm.location !== 'granted') {
                err.textContent = 'Χρειάζεται άδεια τοποθεσίας για την καταγραφή.';
                return;
            }
            lastResult = null;
            await Recorder.start({ liveCheers: false });
        } else if (what === 'finish') {
            if (!confirm('Τέλος βόλτας;')) return;
            // Read the previous id first: the native side may sync the finish before finish() even resolves.
            const before = (await Recorder.status()).lastFinishedServerId;
            await Recorder.finish();
            lastResult = { state: 'sending' };
            awaitProcessed(before);
        } else if (what === 'cancel') {
            if (!confirm('Να ακυρωθεί η βόλτα; Η διαδρομή θα διαγραφεί.')) return;
            await Recorder.cancel();
        } else {
            await Recorder[what]();
        }
        setLive(await Recorder.status());
    } catch (e) {
        err.textContent = e.code === 'PERMISSION' ? 'Χρειάζεται άδεια τοποθεσίας.' : e.message;
    }
}

/** After finish: wait for the phone to send everything, then for the server's worker. */
async function awaitProcessed(before) {
    for (let i = 0; i < 90 && current === 'record' && lastResult; i++) {
        const r = await Recorder.syncNow().catch(() => null);
        const id = r?.lastFinishedServerId;
        if (id && id !== before) {
            lastResult = { state: 'processing', id };
            renderResult(lastResult);
            try {
                const w = (await api('/walk-sessions/' + id)).data;
                if (w.status !== 'processing') {
                    lastResult = { state: 'done', walk: w };
                    renderResult(lastResult);
                    return;
                }
            } catch { /* retry */ }
        } else if (r?.result === 'offline') {
            lastResult = { state: 'offline' };
            renderResult(lastResult);
        }
        await new Promise((ok) => setTimeout(ok, 2000));
    }
    if (current === 'record' && lastResult && lastResult.state !== 'done' && lastResult.state !== 'offline') {
        lastResult = { state: 'later' };
        renderResult(lastResult);
    }
}

function renderResult(r) {
    const box = app.querySelector('#result');
    if (!box) return;
    if (r.state === 'done') {
        const w = r.walk;
        const flag = VALIDATION[w.validation_status];
        box.innerHTML = `<div class="notice"><strong>${km(w.distance_meters)} km σε ${clock(w.active_duration_seconds * 1000)}</strong>
            ${flag ? `<p class="muted small">${esc(flag)}: η βόλτα μένει ιδιωτική.</p>` : ''}
            <div class="row"><button class="button" data-open="${w.id}">Δες τη διαδρομή</button></div></div>`;
        box.querySelector('[data-open]').addEventListener('click', () => show('walk', w.id));
    } else {
        const text = {
            offline: 'Η βόλτα αποθηκεύτηκε στο κινητό και θα σταλεί μόλις υπάρξει σύνδεση.',
            later: 'Η επεξεργασία αργεί. Η βόλτα θα εμφανιστεί στις «Οι βόλτες μου» μόλις ολοκληρωθεί.',
        }[r.state] ?? 'Επεξεργασία της διαδρομής…';
        box.innerHTML = `<p class="notice">${text}</p>`;
    }
}

// ------------------------------------------------------------------ my walks

async function viewWalks() {
    app.innerHTML = `<h1>Οι βόλτες μου</h1><p class="muted" style="margin-top:1rem">Φόρτωση…</p>`;
    try {
        const r = await api('/walk-sessions?limit=50');
        if (current !== 'walks') return;
        app.innerHTML = `<h1>Οι βόλτες μου</h1>${r.data.length ? '' : '<p class="notice">Δεν έχεις καταγράψει ακόμη βόλτα. Πάτα «Βόλτα» για να ξεκινήσεις.</p>'}
            <ul class="walks">${r.data.map((w) => {
                const flag = w.status === 'completed' ? VALIDATION[w.validation_status] : STATUS[w.status];
                return `<li><a href="#" data-id="${w.id}">
                    <strong>${km(w.distance_meters)} km</strong>
                    ${flag ? `<span class="tag tag--${esc(w.status === 'completed' ? w.validation_status : w.status)}">${esc(flag)}</span>` : `<span class="muted">${clock(w.active_duration_seconds * 1000)}</span>`}
                    <span class="when">${esc(w.route?.title || '')}${w.route?.title ? ' · ' : ''}${esc(when(w.started_at))}</span>
                </a></li>`;
            }).join('')}</ul>`;
        app.querySelectorAll('[data-id]').forEach((a) => a.addEventListener('click', (e) => { e.preventDefault(); show('walk', Number(a.dataset.id)); }));
    } catch (e) {
        app.innerHTML = `<h1>Οι βόλτες μου</h1><p class="error" style="margin-top:1rem">${esc(e.message)}</p>`;
    }
}

async function viewWalk(id) {
    app.innerHTML = `<p class="muted">Φόρτωση…</p>`;
    let w;
    try {
        w = (await api('/walk-sessions/' + id)).data;
    } catch (e) {
        app.innerHTML = `<p class="error">${esc(e.message)}</p>`;
        return;
    }
    if (current !== 'walk') return;
    const route = w.route;
    app.innerHTML = `
        <button class="back" data-back>‹ Οι βόλτες μου</button>
        <h1>${esc(route?.title || 'Βόλτα')}</h1>
        <p class="muted">${esc(when(w.started_at))}${w.city ? ' · ' + esc(w.city.name) : ''}</p>
        ${route ? `<div class="map"><canvas width="800" height="600" aria-label="Χάρτης διαδρομής"></canvas>
            <div class="legend"><span class="private">Μόνο εσύ</span><span class="shareable">Μπορεί να κοινοποιηθεί</span></div></div>`
            : `<p class="notice">${w.status === 'processing' ? 'Η διαδρομή επεξεργάζεται ακόμη.' : 'Δεν υπάρχει διαδρομή για αυτή τη βόλτα (πολύ μικρή).'}</p>`}
        <div class="stats">
            <div><strong>${km(w.distance_meters)}</strong><span>km</span></div>
            <div><strong>${clock(w.active_duration_seconds * 1000)}</strong><span>χρόνος</span></div>
            <div><strong>${pace(w.average_pace_sec_per_km)}</strong><span>ρυθμός /km</span></div>
        </div>
        ${route ? `<form id="title"><label>Τίτλος <input name="title" maxlength="120" value="${esc(route.title || '')}"></label>
            <button class="button button--quiet" type="submit">Αποθήκευση τίτλου</button></form>` : ''}
        <div class="row"><button class="button button--danger" data-delete>Διαγραφή βόλτας</button></div>
        <p class="error" id="err" role="alert"></p>`;
    app.querySelector('[data-back]').addEventListener('click', () => show('walks'));
    if (route) {
        drawRoute(app.querySelector('canvas'), route.polyline_private.map(decode), route.polyline_shareable.map(decode));
        app.querySelector('#title').addEventListener('submit', async (e) => {
            e.preventDefault();
            try {
                await api('/routes/' + route.id, { method: 'PATCH', body: { title: new FormData(e.target).get('title') } });
                show('walk', id);
            } catch (err) { app.querySelector('#err').textContent = err.message; }
        });
    }
    app.querySelector('[data-delete]').addEventListener('click', async () => {
        if (!confirm('Να διαγραφεί οριστικά η βόλτα και η διαδρομή της;')) return;
        try {
            await api('/walk-sessions/' + id, { method: 'DELETE' });
            show('walks');
        } catch (err) { app.querySelector('#err').textContent = err.message; }
    });
}

/** Google Encoded Polyline → [[lat, lng], …]. */
function decode(str) {
    const pts = [];
    let i = 0, lat = 0, lng = 0;
    while (i < str.length) {
        for (const axis of [0, 1]) {
            let shift = 0, result = 0, b;
            do { b = str.charCodeAt(i++) - 63; result |= (b & 0x1f) << shift; shift += 5; } while (b >= 0x20 && i < str.length);
            const d = result & 1 ? ~(result >> 1) : result >> 1;
            if (axis === 0) lat += d; else lng += d;
        }
        pts.push([lat / 1e5, lng / 1e5]);
    }
    return pts;
}

/** Draws the owner's full path (grey) under the shareable path (bougainvillea), fitted to the canvas. */
function drawRoute(canvas, privatePieces, sharePieces) {
    const all = privatePieces.flat();
    if (!all.length) return;
    const ctx = canvas.getContext('2d');
    const W = canvas.width, H = canvas.height, pad = 50;
    const lat0 = all.reduce((s, p) => s + p[0], 0) / all.length;
    const kx = Math.cos(lat0 * Math.PI / 180);
    const xs = all.map((p) => p[1] * kx), ys = all.map((p) => p[0]);
    const minX = Math.min(...xs), maxX = Math.max(...xs), minY = Math.min(...ys), maxY = Math.max(...ys);
    const scale = Math.min((W - 2 * pad) / (maxX - minX || 1e-6), (H - 2 * pad) / (maxY - minY || 1e-6));
    const ox = (W - (maxX - minX) * scale) / 2, oy = (H - (maxY - minY) * scale) / 2;
    const at = (p) => [ox + (p[1] * kx - minX) * scale, H - (oy + (p[0] - minY) * scale)];
    ctx.fillStyle = '#DCE5E0';
    ctx.fillRect(0, 0, W, H);
    const stroke = (pieces, color, width) => {
        ctx.strokeStyle = color; ctx.lineWidth = width; ctx.lineCap = 'round'; ctx.lineJoin = 'round';
        pieces.forEach((piece) => {
            ctx.beginPath();
            piece.forEach((p, i) => { const [x, y] = at(p); i ? ctx.lineTo(x, y) : ctx.moveTo(x, y); });
            ctx.stroke();
        });
    };
    stroke(privatePieces, '#8FA3AE', 10);
    stroke(sharePieces, '#C2306F', 10);
    const [sx, sy] = at(all[0]);
    ctx.fillStyle = '#14324A';
    ctx.beginPath(); ctx.arc(sx, sy, 12, 0, Math.PI * 2); ctx.fill();
}

// ------------------------------------------------------------------ settings

function viewSettings() {
    app.innerHTML = `
        <h1>Ρυθμίσεις</h1>
        <form id="settings">
            <label>Διακομιστής API <input name="api" type="url" value="${esc(store.api)}" required></label>
            <button class="button button--quiet" type="submit">Αποθήκευση</button>
        </form>
        <div class="row"><button class="button button--danger" data-signout>Αποσύνδεση</button></div>
        <p class="muted small" style="margin-top:1.5rem">CITYROVA 0.4 · Οι ζώνες απορρήτου (σπίτι, εργασία) ορίζονται από το Κέντρο Ασφάλειας.</p>`;
    app.querySelector('#settings').addEventListener('submit', async (e) => {
        e.preventDefault();
        store.api = String(new FormData(e.target).get('api')).replace(/\/+$/, '');
        await Recorder?.configure({ apiBase: store.api, token: store.tokens?.access_token });
        show('settings');
    });
    app.querySelector('[data-signout]').addEventListener('click', async () => {
        if (store.tokens?.refresh_token) {
            api('/auth/logout', { method: 'POST', body: { refresh_token: store.tokens.refresh_token }, retry: false }).catch(() => {});
        }
        signOut();
    });
}

// ------------------------------------------------------------------ boot

if (Recorder) {
    Recorder.addListener('walkUpdate', setLive);
    Recorder.addListener('authRequired', async () => {
        if (!(await refresh())) signOut();
    });
}

(async () => {
    if (!store.tokens) return show('login');
    await Recorder?.configure({ apiBase: store.api, token: store.tokens.access_token });
    show('record');
})();
