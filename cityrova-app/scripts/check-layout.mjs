// Opens every screen of the app in a headless Chrome or Edge, on small phones, with larger text and in both
// languages, and fails when something is off the screen: a button past the edge, a page that scrolls sideways, a
// button whose text is cut, a screen that throws. Also opens the "⋯" sheet of each screen that has one.
// The same screens also run as the web app (cityrova.gr/app): in a browser without the phone's side, on a phone and on
// a computer, under the website's content rules (CSP).
// No server is needed: the answers were recorded from a test server with invented people (layout-fixtures.json),
// and the page's clock is set to the day they were recorded.
// Run: npm run check:layout             all sizes (about a minute; exit 1 on any problem)
//      npm run check:layout -- --small  also lists what is smaller than 44×44 px
//      npm run check:layout -- --shots <folder>   also keeps a picture of every screen
//      npm run check:layout -- --at 1440,1920   only the web app, at these widths
// To record again after the server's answers change: put the screens to open and a signed-in test account's tokens
// in a file, {"api": "http://localhost:…/api/v1", "tokens": {…}, "screens": [["home"], ["walk", 5], …]}, and run
//      node scripts/check-layout.mjs --record that-file.json
// (never with a real account: the answers go into the repository, which is public).

import { createServer } from 'node:http';
import { existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, extname, join, normalize } from 'node:path';
import { fileURLToPath } from 'node:url';
import { spawn } from 'node:child_process';

const here = dirname(fileURLToPath(import.meta.url));
const www = join(here, '..', 'www');
const FIXTURES = join(here, 'layout-fixtures.json');
const arg = (name) => { const i = process.argv.indexOf(name); return i < 0 ? null : process.argv[i + 1] ?? ''; };
const recording = arg('--record') && JSON.parse(readFileSync(arg('--record'), 'utf8'));
const shots = arg('--shots');
const small = process.argv.includes('--small');

// [width, text size, language, 'web' for the web app]
const SIZES = recording ? [[360, 1, 'el']] : arg('--at') ? arg('--at').split(',').map((w) => [Number(w), 1, 'el', 'web']) : [[320, 1, 'el'], [360, 1, 'el'], [412, 1, 'el'], [360, 1.3, 'el'], [320, 1, 'en'], [360, 1.3, 'en'],
    [390, 1, 'el', 'web'], [820, 1, 'en', 'web'], [1280, 1, 'el', 'web'], [1600, 1, 'en', 'web']];
const saved = recording ? { at: new Date().toISOString(), me: JSON.parse(Buffer.from(recording.tokens.access_token.split('.')[1], 'base64url')).sub, screens: recording.screens, answers: {} } : JSON.parse(readFileSync(FIXTURES, 'utf8'));
const API = recording ? recording.api : 'http://api.test/api/v1';

const browser = [
    process.env.BROWSER,
    'C:/Program Files/Google/Chrome/Application/chrome.exe',
    'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
    'C:/Program Files/Microsoft/Edge/Application/msedge.exe',
    '/usr/bin/google-chrome',
    '/usr/bin/chromium',
    '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
].find((p) => p && existsSync(p));
if (!browser) {
    console.error('No Chrome or Edge found: set BROWSER to one.');
    process.exit(1);
}
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

// ------------------------------------------------------------------ the app's files

const TYPES = { '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.webp': 'image/webp', '.woff2': 'font/woff2', '.json': 'application/json', '.png': 'image/png' };
// What the server adds to the page (WebAppController.php) and allows it (App.php).
const WEB = { base: '/', version: '0000000000', app: '0.0.0', google: true, play: 'https://play.google.com/store/apps/details?id=gr.cityrova.app', lang: '' };
const CSP = "default-src 'self'; img-src 'self' data: https://tile.openstreetmap.org blob:; style-src 'self'; style-src-attr 'unsafe-inline'; script-src 'self'; font-src 'self'; connect-src 'self' https://tiles.openfreemap.org; form-action 'self'; frame-ancestors 'none'; base-uri 'self'; object-src 'none'";
const server = createServer((req, res) => {
    if (/^\/app(\/|$)/.test(req.url) && !/\.\w+$/.test(req.url)) {
        const page = readFileSync(join(www, 'index.html'), 'utf8')
            .replace('<meta charset="utf-8">', `<meta charset="utf-8"><base href="/"><meta name="cityrova-web" content="${JSON.stringify(WEB).replaceAll('"', '&quot;')}">`);
        return res.writeHead(200, { 'content-type': 'text/html; charset=utf-8', 'content-security-policy': CSP }).end(page);
    }
    const file = normalize(join(www, decodeURIComponent(new URL(req.url, 'http://x').pathname).replace(/\/$/, '/index.html')));
    if (!file.startsWith(www) || !existsSync(file) || !extname(file)) return res.writeHead(404).end();
    res.writeHead(200, { 'content-type': TYPES[extname(file)] || 'application/octet-stream' }).end(readFileSync(file));
});
await new Promise((ok) => server.listen(0, 'localhost', ok));
const origin = `http://localhost:${server.address().port}`;

// ------------------------------------------------------------------ the browser, over its DevTools socket

const profile = mkdtempSync(join(tmpdir(), 'cityrova-layout-'));
const chrome = spawn(browser, ['--headless=new', '--remote-debugging-port=0', `--user-data-dir=${profile}`, '--no-first-run', '--no-default-browser-check', '--hide-scrollbars', '--mute-audio',
    ...(recording ? ['--disable-web-security'] : []), // the test server does not know this page's address
    'about:blank'], { stdio: 'ignore' });
const portFile = join(profile, 'DevToolsActivePort');
for (let i = 0; i < 100 && !existsSync(portFile); i++) await sleep(100);
await sleep(100);
const [port, path] = readFileSync(portFile, 'utf8').trim().split('\n');
const ws = new WebSocket(`ws://127.0.0.1:${port}${path}`);
await new Promise((ok, no) => { ws.onopen = ok; ws.onerror = no; });
const waiting = new Map(), listeners = [];
let sent = 0;
ws.onmessage = (m) => {
    const d = JSON.parse(m.data);
    if (!d.id) return listeners.forEach((f) => f(d));
    const [ok, no] = waiting.get(d.id);
    waiting.delete(d.id);
    if (d.error) no(new Error(d.error.message)); else ok(d.result);
};
const send = (method, params = {}, sessionId) => new Promise((ok, no) => {
    const id = ++sent;
    waiting.set(id, [ok, no]);
    ws.send(JSON.stringify({ id, method, params, sessionId }));
});

// ------------------------------------------------------------------ inside the page, before the app starts

/** The server's answers, the clock, and the phone's side of the app (nothing recorded, location allowed). */
function fake({ origin, API, at, answers, tokens, lang, scale, web }) {
    if (location.origin !== origin) return;
    const store = { api: API, lang, seenBoot: '1', tokens: JSON.stringify(tokens) };
    for (const [k, v] of Object.entries(store)) localStorage.setItem('crv.' + k, v);
    if (scale !== 1) document.addEventListener('DOMContentLoaded', () => { document.documentElement.style.fontSize = scale * 100 + '%'; });

    window.__busy = 0;
    window.__seen = {};
    window.__missing = [];
    const real = window.fetch;
    window.fetch = async (url, o = {}) => {
        const u = String(url?.url || url);
        if (!u.startsWith(API)) return u.startsWith(origin) ? real(url, o) : Promise.reject(new TypeError('offline'));
        const key = (o.method || 'GET') + ' ' + u.slice(API.length);
        window.__busy++;
        try {
            // Reads sent together: each is recorded by itself, and answered from its own recording.
            if (key.startsWith('GET /batch?')) {
                if (!answers) return new Response('{}', { status: 404 }); // the app then asks for them one by one
                const data = new URL(u).searchParams.getAll('get[]').map((p) => {
                    if (!answers['GET ' + p]) window.__missing.push('GET ' + p);
                    const [status, body] = answers['GET ' + p] || [404, { error: { code: 'NOT_FOUND', message: 'no recorded answer' } }];
                    return { status, body };
                });
                return new Response(JSON.stringify({ data }), { status: 200, headers: { 'content-type': 'application/json' } });
            }
            if (!answers) {
                const r = await real(url, o);
                window.__seen[key] = [r.status, await r.clone().json().catch(() => null)];
                return r;
            }
            const [status, body] = answers[key] || (key.startsWith('GET ') ? [404, { error: { code: 'NOT_FOUND', message: 'no recorded answer' } }] : [200, { data: {} }]);
            if (!answers[key]) window.__missing.push(key);
            return new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });
        } finally { window.__busy--; }
    };
    if (answers) {
        const shift = new Date(at) - Date.now(), Real = Date;
        window.Date = class extends Real {
            constructor(...a) { if (a.length) super(...a); else super(Real.now() + shift); }
            static now() { return Real.now() + shift; }
        };
    }
    window.__blocked = [];
    document.addEventListener('securitypolicyviolation', (e) => window.__blocked.push(`the content rules block ${e.effectiveDirective} ${e.blockedURI}`));
    if (web) return;
    const known = {
        checkPermissions: { location: 'granted', notifications: 'granted', activity: 'granted' }, requestPermissions: { location: 'granted' },
        config: { apiBase: API, linkHost: 'cityrova.gr', googleSignIn: true, push: false }, status: { state: 'idle' }, track: { points: [] },
    };
    const plugin = () => new Proxy({}, { get: (_, k) => (k === 'then' ? undefined : k === 'addListener' ? async () => ({ remove() {} }) : async () => ({ ...known[k] })) });
    const phone = { Capacitor: { isNativePlatform: () => true, getPlatform: () => 'android', DEBUG: true, convertFileSrc: (x) => x }, registerPlugin: plugin, SystemBars: plugin() };
    Object.defineProperty(window, 'capacitorExports', { get: () => phone, set() {} });
}

/** What is wrong with the screen, or with the sheet that is open on it. */
function measure() {
    const vw = document.documentElement.clientWidth;
    const root = [...document.querySelectorAll('.sheet')].at(-1) || document.getElementById('app');
    const name = (e) => `${e.tagName.toLowerCase()}${String(e.className?.baseVal ?? e.className ?? '').trim().split(/\s+/).filter(Boolean).slice(0, 2).map((c) => '.' + c).join('')} "${(e.innerText || e.getAttribute('aria-label') || e.name || '').trim().replace(/\s+/g, ' ').slice(0, 40)}"`;
    const scrolls = (e) => {
        for (let p = e.parentElement; p && p !== document.body; p = p.parentElement) if (/auto|scroll/.test(getComputedStyle(p).overflowX) && p.scrollWidth > p.clientWidth + 1) return true;
        return false;
    };
    const controls = [...root.querySelectorAll('button, a[href], input:not([type=hidden]), select, textarea, summary, label.pill, label.switch, label.check')].filter((e) => {
        // A closed <details> still has a box for what is in it.
        if (e.closest('.leaflet-container, .maplibregl-map, .visually-hidden') || (!e.matches('summary') && e.closest('details:not([open])'))) return false;
        const r = e.getBoundingClientRect(), s = getComputedStyle(e);
        return r.width > 1 && r.height > 1 && s.visibility !== 'hidden' && s.opacity !== '0';
    });
    const wrong = [], tiny = [];
    if (document.documentElement.scrollWidth > vw + 1 || root.scrollWidth > root.clientWidth + 1) wrong.push('the page scrolls sideways');
    for (const e of controls) {
        const r = e.getBoundingClientRect();
        if ((r.right > vw + 1 || r.left < -1) && !scrolls(e)) wrong.push(`off the screen (${Math.round(r.left)} to ${Math.round(r.right)} of ${vw}): ${name(e)}`);
        if (e.matches('.button') && e.scrollWidth > e.clientWidth + 2) wrong.push(`its text does not fit: ${name(e)}`);
        if (!e.disabled && !(e.matches('input') && e.closest('label')) && (r.height < 43.5 || r.width < 43.5)) tiny.push(`${Math.round(r.width)}×${Math.round(r.height)} ${name(e)}`);
    }
    return { wrong: [...new Set(wrong)], tiny: [...new Set(tiny)] };
}

// ------------------------------------------------------------------ every screen, at one size

async function run([width, scale, lang, web]) {
    const label = `${web ? 'web ' : ''}${width}px ${lang}${scale === 1 ? '' : ` text ${scale * 100}%`}`;
    const computer = width >= 1000, screenHeight = computer ? 800 : 740;
    const api = web ? origin + '/api/v1' : API;
    const { browserContextId } = await send('Target.createBrowserContext');
    const { targetId } = await send('Target.createTarget', { url: 'about:blank', browserContextId });
    const { sessionId } = await send('Target.attachToTarget', { targetId, flatten: true });
    const s = (method, params) => send(method, params, sessionId);
    let errors = [];
    listeners.push((d) => {
        if (d.sessionId === sessionId && d.method === 'Runtime.exceptionThrown') errors.push((d.params.exceptionDetails.exception?.description || d.params.exceptionDetails.text).split('\n').slice(0, 2).join(' '));
    });
    await Promise.all(['Page.enable', 'Runtime.enable', 'Network.enable'].map((m) => s(m)));
    await s('Network.setBlockedURLs', { urls: ['*openfreemap*', '*openstreetmap*', '*tile*', '*google*', '*cityrova.gr*'] });
    await send('Browser.grantPermissions', { origin, permissions: ['geolocation'], browserContextId });
    await s('Emulation.setGeolocationOverride', { latitude: 35.3388, longitude: 25.1345, accuracy: 8 });
    await s('Emulation.setTimezoneOverride', { timezoneId: 'Europe/Athens' });
    await s('Emulation.setDeviceMetricsOverride', { width, height: screenHeight, deviceScaleFactor: 1, mobile: !computer });
    await s('Emulation.setTouchEmulationEnabled', { enabled: !computer });
    await s('Emulation.setFocusEmulationEnabled', { enabled: true });
    await s('Emulation.setEmulatedMedia', { features: [{ name: 'prefers-reduced-motion', value: 'reduce' }, { name: 'prefers-color-scheme', value: 'light' }] });
    // Recorded answers need no sign-in, only a token that says who is looking.
    const tokens = recording?.tokens || { access_token: 'x.' + Buffer.from(JSON.stringify({ sub: saved.me })).toString('base64url') + '.x', refresh_token: 'x' };
    await s('Page.addScriptToEvaluateOnNewDocument', { source: `(${fake})(${JSON.stringify({ origin, API: api, at: saved.at, answers: recording ? null : { ...saved.answers, 'POST /auth/refresh': [200, { data: { tokens } }] }, tokens, lang, scale, web })})` });
    const js = async (expression) => {
        const r = await s('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true });
        if (r.exceptionDetails) throw new Error((r.exceptionDetails.exception?.description || r.exceptionDetails.text).split('\n')[0]);
        return r.result.value;
    };
    /** Until nothing is being asked for, and has not been for a moment. */
    const quiet = async () => { for (let calm = 0, i = 0; calm < 3 && i < 100; i++) { await sleep(recording ? 150 : 40); calm = await js('window.__busy') ? 0 : calm + 1; } };
    await s('Page.navigate', { url: origin + (web ? '/app' : '/') });
    for (let i = 0; i < 100 && !(await js(`!document.getElementById('boot') && document.getElementById('app')?.children.length > 0`).catch(() => false)); i++) await sleep(100);
    await quiet();

    const problems = [], tiny = [], missing = new Set();
    const check = async (screen) => {
        const m = await js(`(${measure})()`);
        problems.push(...m.wrong.map((w) => `${label}, ${screen}: ${w}`));
        tiny.push(...m.tiny.map((w) => `${label}, ${screen}: ${w}`));
        if (shots) {
            const { cssContentSize } = await s('Page.getLayoutMetrics');
            const height = screen.endsWith('⋯') ? screenHeight : Math.min(6000, Math.ceil(cssContentSize.height));
            const { data } = await s('Page.captureScreenshot', { format: 'jpeg', quality: 60, captureBeyondViewport: true, clip: { x: 0, y: 0, width, height, scale: 1 } });
            mkdirSync(shots, { recursive: true });
            writeFileSync(join(shots, `${screen.replace(' ⋯', '-more').replace(/[^\w-]+/g, '-')}-${web ? 'web-' : ''}${width}-${lang}${scale === 1 ? '' : '-large'}.jpg`), Buffer.from(data, 'base64'));
        }
    };
    for (const [i, [view, a]] of saved.screens.entries()) {
        // The same view twice (my walk, someone else's) needs its own name.
        const screen = view + (saved.screens.findIndex(([v]) => v === view) === i ? '' : ' ' + (a?.id ?? a));
        errors = [];
        try {
            await js(`document.querySelectorAll('.sheet, .intro').forEach((x) => x.remove()); import('/app.js').then((m) => m.show(${JSON.stringify(view)}, ${JSON.stringify(a) ?? 'undefined'}))`);
            await quiet();
            await check(screen);
            if (await js(`(() => { const b = document.querySelector('[data-top-more]'); b?.click(); return !!b; })()`)) {
                await sleep(80);
                await check(screen + ' ⋯');
            }
        } catch (e) { problems.push(`${label}, ${screen}: did not open: ${e.message}`); }
        problems.push(...[...new Set([...errors, ...await js('window.__blocked.splice(0)')])].map((e) => `${label}, ${screen}: ${e}`));
        for (const k of await js('window.__missing.splice(0)')) if (k.startsWith('GET ')) missing.add(`${screen}: ${k}`);
        if (recording) Object.assign(saved.answers, await js('window.__seen'));
    }
    return { label, problems, tiny, missing: [...missing] };
}

let results;
try {
    results = await Promise.all(SIZES.map(run));
} finally {
    await send('Browser.close').catch(() => {});
    ws.close();
    server.close();
    await sleep(500);
    chrome.kill();
    try { rmSync(profile, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 }); } catch { /* the system's clean-up takes it */ }
}

if (recording) {
    // One answer per line, so a new recording is easy to read in a diff.
    const lines = Object.entries(saved.answers).sort(([a], [b]) => (a < b ? -1 : 1)).map(([k, v]) => `${JSON.stringify(k)}: ${JSON.stringify(v).split(API.replace(/\/api\/v1$/, '')).join('http://api.test')}`);
    writeFileSync(FIXTURES, `{"at": ${JSON.stringify(saved.at)}, "me": ${JSON.stringify(saved.me)},\n"screens": ${JSON.stringify(saved.screens)},\n"answers": {\n${lines.join(',\n')}\n}}\n`);
    console.log(`recorded ${lines.length} answers for ${saved.screens.length} screens`);
}
const problems = results.flatMap((r) => r.problems), missing = [...new Set(results.flatMap((r) => r.missing))];
if (small) console.log(results.flatMap((r) => r.tiny).join('\n'));
if (missing.length) console.log(`no recorded answer for:\n  ${missing.join('\n  ')}`);
if (problems.length) {
    console.log(problems.join('\n'));
    console.log(`\n${problems.length} problem(s)`);
} else console.log(`layout ok: ${saved.screens.length} screens at ${results.map((r) => r.label).join(', ')}`);
process.exit(problems.length || (missing.length && !recording) ? 1 : 0);
