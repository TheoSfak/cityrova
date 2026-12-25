// CITYROVA app shell: sign-in, home (live cheers, co-walk tags, feed), walk recorder driving the
// native WalkRecorder plugin (with moments and cheers), map (personal heatmap, city heatmap, curated routes),
// my walks (companions, moments, publishing, Story Card).
// No bundler: www/vendor/capacitor.js is @capacitor/core's browser build (copied by "npm run sync").
// Text: Greek is the source language; tr() gives the English of it (i18n.js) when the app runs in English.

import { tr, locale, intl } from './i18n.js';
import { web, mouse, startHistory, titleFrom } from './web.js';
import { startWide } from './wide.js';
import { startDesk } from './desk.js';
import {
    viewMessages, viewThread, viewFollow, viewChallenges, viewChallenge,
    seenBy, liveShareLabel, liveShareSheet, buddies, sheet,
    reportSheet, myId, myProfile, forgetMe,
} from './social.js';
import { viewEditProfile, viewPeople, viewRequests, viewSafety, viewZone, viewPendingDeletion, avatar } from './profile.js';
import { bindPosts, viewPost, viewSaved, postPhotos, POST_VISIBILITY, CITY_AUDIENCE } from './posts.js';
import { viewCompose } from './compose.js';
import { loadFeed, viewTheme, viewPlacePosts, forgetFeed, staleFeed } from './feed.js';
import { textHtml, postTags, recapBlock, pollBlock, reactedLine, lastComments } from './postparts.js';
import { viewUser } from './people.js';
import { viewBuddies, buddiesCard, viewInvite } from './buddies.js';
import { viewWalkers } from './walkers.js';
import { viewEvents, viewEvent, viewEventEdit, viewEventChat, viewEventPeople } from './groupwalks.js';
import { viewClubs, viewClub, viewClubEdit, viewClubMembers, clubCard, bindClubCards } from './clubs.js';
import { viewPing, viewPingNew } from './pings.js';
import { viewNotifications, setUpPush, startPush } from './notifications.js';
import { checkAnswers, stopAnswers } from './answers.js';
import { viewAchievements, achievementBlock, celebrate, levelBadge } from './points.js';
import { citiesSheet } from './leaderboard.js';
import { viewMonth } from './month.js';
import { viewHome } from './home.js';
import { viewDiscover, viewExplore } from './explore.js';
import { viewPlay } from './playhub.js';
import { viewFriends, loadSharing, stopSending } from './whereabouts.js';
import { viewPlans, viewPlan, viewPlanner, setFollow, followTick, followBanner, bindFollow, walkRouteResult } from './routes.js';
import { viewTours, viewTour, viewTourEdit, viewGuideApply, tourTick, tourBanner, bindTour, profileTours, leaveTour } from './tours.js';
import { mainButton } from './actions.js';
import { viewSquads, viewSquad } from './squads.js';
import { viewBingo } from './bingo.js';
import { viewFog } from './fog.js';
import { viewPlaces } from './places.js';
import { coachButton, coachSheet, syncCoach } from './coach.js';
import { missionSlot, mission, mountPlay, ghost, setGhost, ghostButton, ghostLive, ghostResult } from './play.js';
import { walkMapSlot, mountWalkMap } from './walkmap.js';
import { chestSlot, mountChests } from './chests.js';
import { viewCoupons, viewCoupon } from './coupons.js';
import { closeSheet, confirmSheet, mayLeave, unsaved } from './leave.js';
import { viewSettings } from './settings.js';
import { viewFeatures } from './features.js';
import { keep, kept } from './keep.js';
import { sharePicture } from './sharepic.js';
import { introLeft, introBack, hint, hintDone } from './walkthrough.js';

const Cap = window.capacitorExports?.Capacitor ?? window.Capacitor;
const native = Cap && Cap.isNativePlatform && Cap.isNativePlatform();
/** 'android', 'ios' or 'web' (the app at cityrova.gr/app, or the plain preview of these files). */
const platform = native && Cap.getPlatform ? Cap.getPlatform() : 'web';
const Recorder = native ? window.capacitorExports.registerPlugin('WalkRecorder') : null;
const Share = native ? window.capacitorExports.registerPlugin('Share') : null;
const Files = native ? window.capacitorExports.registerPlugin('Filesystem') : null;
const AppPlugin = native ? window.capacitorExports.registerPlugin('App') : null;
const Links = native ? window.capacitorExports.registerPlugin('Links') : null;
const PushPlugin = native ? window.capacitorExports.registerPlugin('PushNotifications') : null;

// The API server and App Link host this build was made for (gradle: cityrovaApiBase, cityrovaLinkHost;
// Xcode: CITYROVA_API_BASE, CITYROVA_LINK_HOST),
// read from the native side at boot. Only debug builds (and the browser preview) let the server be changed.
const DEBUG = native ? Cap.DEBUG !== false : !web;
// Debug default: the Android emulator reaches the computer as 10.0.2.2, the iOS simulator as localhost.
const build = { apiBase: DEBUG ? (platform === 'ios' ? 'http://localhost/cityrova/api/v1' : 'http://10.0.2.2/cityrova/api/v1') : 'https://cityrova.gr/api/v1', linkHost: null, googleSignIn: false };
if (web) Object.assign(build, { apiBase: location.origin + web.base + 'api/v1', googleSignIn: web.google });

/** A native call that must not hold up the app: resolves to null after ms. */
const within = (promise, ms) => Promise.race([Promise.resolve(promise).catch(() => null), new Promise((r) => setTimeout(() => r(null), ms))]);

/**
 * True while the tab/app is in the background. Every chat, pings, group-walk and live-location poller checks
 * this before hitting the network, so none of them keeps polling every few seconds while the person has
 * switched away (the thing that was costing battery and data for no one looking at the screen). A poller that
 * finds this true just reschedules itself at BG_RECHECK_MS without calling the API; it catches up on its own
 * once the person comes back, within that same short delay.
 */
export const backgrounded = () => document.hidden;
export const BG_RECHECK_MS = 20000;

const app = document.getElementById('app');
const tabs = document.getElementById('tabs');

/** In the browser: the access token, in this page's memory only. The server keeps the rest in a cookie no script can read. */
let webTokens = null;

const store = {
    get api() { return (DEBUG && localStorage.getItem('crv.api')) || build.apiBase; },
    set api(v) { localStorage.setItem('crv.api', v); },
    get tokens() { if (web) return webTokens; try { return JSON.parse(localStorage.getItem('crv.tokens')); } catch { return null; } },
    set tokens(v) {
        if (web) { webTokens = v ? { access_token: v.access_token, refresh_token: 'cookie' } : null; return; }
        const at = Date.now();
        saveTokens(v, at);
        keep('session', { tokens: v ?? null, at });
    },
    // Kept per account, so whoever signs in next on this phone starts with their own.
    get liveCheers() { return own('liveCheers') === '1'; },
    set liveCheers(v) { own('liveCheers', v ? '1' : '0'); },
    get safetyPreset() { return own('safetyPreset') === '1'; },
    set safetyPreset(v) { own('safetyPreset', v ? '1' : '0'); },
    /** The people of the safety check-in, as { id, name }: the name is for telling who does not see the walk. */
    get safetyBuddies() {
        try {
            const a = JSON.parse(own('safetyBuddies'));
            return Array.isArray(a) ? a.map((p) => (typeof p === 'object' && p ? p : { id: Number(p), name: '' })) : [];
        } catch { return []; }
    },
    set safetyBuddies(v) { own('safetyBuddies', JSON.stringify(v)); },
    get welcomeDone() { return own('welcomeDone') === '1'; },
    set welcomeDone(v) { own('welcomeDone', v ? '1' : '0'); },
};

function saveTokens(v, at) {
    v ? localStorage.setItem('crv.tokens', JSON.stringify(v)) : localStorage.removeItem('crv.tokens');
    localStorage.setItem('crv.tokensAt', String(at));
}

/**
 * At launch: the session as it was last saved. The server replaces the refresh token at each renewal, and an app
 * closed soon after one can find the replaced token in localStorage (see keep.js), which would sign the person out.
 */
async function restoreSession() {
    const copy = await within(kept('session'), 3000);
    if (copy && copy.at > Number(localStorage.getItem('crv.tokensAt') || 0)) saveTokens(copy.tokens, copy.at);
    else if (!copy && store.tokens) store.tokens = store.tokens; // signed in before this copy existed
}

/** The signed-in account's id, read from its own access token (so it is known offline too); null when signed out. */
function accountId() {
    try {
        return JSON.parse(atob(store.tokens.access_token.split('.')[1].replace(/-/g, '+').replace(/_/g, '/'))).sub ?? null;
    } catch { return null; }
}

/** Reads (or, with a value, saves) a setting of the signed-in account on this phone. */
function own(key, value) {
    const id = accountId();
    if (id === null) return null;
    if (value === undefined) return localStorage.getItem(`crv.${key}.${id}`);
    localStorage.setItem(`crv.${key}.${id}`, value);
    return value;
}

// Up to 0.19.5 these were kept per phone: they go to the account signed in now, or away when there is none.
for (const key of ['liveCheers', 'safetyPreset', 'safetyBuddies', 'welcomeDone']) {
    const old = localStorage.getItem('crv.' + key);
    if (old === null) continue;
    if (own(key) === null) own(key, old);
    localStorage.removeItem('crv.' + key);
}

// ------------------------------------------------------------------ helpers

const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const km = (m) => (m / 1000).toLocaleString(intl, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const clock = (ms) => {
    const s = Math.max(0, Math.floor(ms / 1000));
    const h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60), r = s % 60;
    return (h ? h + ':' + String(m).padStart(2, '0') : m) + ':' + String(r).padStart(2, '0');
};
const minutes = (sec) => Math.max(1, Math.round(sec / 60)) + (' ' + tr('λεπ.'));
const pace = (secPerKm) => {
    if (!secPerKm) return '—';
    const s = Math.round(secPerKm); // round first, so 719.6 s is 12′00″, not 11′60″
    return Math.floor(s / 60) + '′' + String(s % 60).padStart(2, '0') + '″';
};
const when = (iso) => new Date(iso).toLocaleString(intl, { weekday: 'long', day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit' });
const dateOnly = (iso) => new Date(iso).toLocaleDateString(intl, { day: 'numeric', month: 'long', year: 'numeric' });
const time = (iso) => new Date(iso).toLocaleTimeString(intl, { hour: '2-digit', minute: '2-digit' });
const ago = (iso) => {
    const m = Math.round((Date.now() - new Date(iso)) / 60000);
    if (m < 1) return tr('μόλις τώρα');
    if (m < 60) return m + (' ' + tr('λεπ.'));
    if (m < 1440) return Math.round(m / 60) + (' ' + tr('ώρ.'));
    return new Date(iso).toLocaleDateString(intl, { day: 'numeric', month: 'short' });
};
/** A city's name in the app's language. */
const cityName = (c) => (locale === 'en' && c?.name_en ? c.name_en : c?.name ?? '');
const name = (u) => u?.display_name || (u?.username ? '@' + u.username : tr('Χρήστης'));
const CHEERS = { bravo: ['👏', tr('Μπράβο')], clap: ['🙌', tr('Πάμε')], fire: ['🔥', tr('Φωτιά')], heart: ['❤️', tr('Καρδιά')] };
const VIBES = {
    coffee_walk: ['☕', tr('Βόλτα για καφέ')], sunset: ['🌅', tr('Ηλιοβασίλεμα')], dog_walk: ['🐕', tr('Με τον σκύλο')],
    photo_hunt: ['📷', tr('Κυνήγι φωτογραφιών')], deep_talk: ['💬', tr('Κουβέντα')], sea_breeze: ['🌊', tr('Αύρα της θάλασσας')],
    city_lights: ['🌃', tr('Φώτα της πόλης')], nature: ['🌿', tr('Φύση')],
};
const VISIBILITY = { buddies: 'Walking Buddies', followers: tr('Ακόλουθοι'), public: tr('Δημόσια') };
// What a feed card says about a walk that is no longer ahead (texts shared with the walk screen).
const WALK_STATE = { live: tr('Η βόλτα γίνεται τώρα.'), ended: tr('Η βόλτα έχει γίνει.'), cancelled: tr('Η βόλτα ακυρώθηκε.') };
const STATUS = { processing: tr('Επεξεργασία'), completed: tr('Ολοκληρώθηκε'), failed: tr('Απέτυχε'), recording: tr('Καταγραφή'), paused: tr('Παύση') };
const VALIDATION = { valid: null, too_short: tr('Πολύ μικρή'), suspicious: tr('Ύποπτη ταχύτητα'), pending: null };
/** Anti-cheat: what part of a walk did not count because it went faster than walking. */
const vehicleNote = (w) => (w.vehicle_meters >= 100
    ? `<p class="muted small">🚗 ${tr('{km} km δεν μετρήθηκαν: κινήθηκες πιο γρήγορα από περπάτημα (όχημα ή ποδήλατο).', { km: km(w.vehicle_meters) })}</p>` : '');

/** Copies a link where there is no share sheet. Answers what to tell the person: that it was copied, or the link itself. */
async function copyText(text) {
    try {
        await navigator.clipboard.writeText(text);
        return tr('Το link αντιγράφηκε.');
    } catch { // no clipboard here, or not allowed
        return tr('Δεν αντιγράφηκε. Το link είναι: {url}', { url: text });
    }
}

class ApiError extends Error {
    constructor(status, body) {
        super(body?.error?.message || tr('Σφάλμα δικτύου'));
        this.status = status;
        this.code = body?.error?.code;
        this.fields = body?.error?.fields || {};
    }
}

/** Calls after which the Feed kept for Back no longer holds: whom I block or mute, my city, and what a recap shows. */
const CHANGES_FEED = /^\/users\/\d+\/(block|mute)$|^\/profile\/me$|^\/walk-events\/\d+\/(recap\/name|album\/\d+)$/;

/** Small reads that go to the server together when asked for at the same moment (BatchController.php has the same list). */
const BATCH = /^\/(bingo|conversations\/unread-count|explore\/brief|live-locations|live-walks|location-shares|me\/buddies|me\/cowalk-tags|me\/memories|meta\/announcement|notifications\/unread-count|pings|pings\/pulse|shared-locations|squads)(\?|$)/;
const BATCH_MAX = 20;
let batched = [];
/** Asks for path along with whatever else is asked for now: one request, and one database connection on the server. */
function together(path) {
    if (!batched.length) setTimeout(sendBatch);
    return new Promise((done, fail) => { batched.push({ path, done, fail }); });
}
async function sendBatch() {
    const list = batched.splice(0, BATCH_MAX);
    if (batched.length) setTimeout(sendBatch);
    const alone = (x) => api(x.path, { batch: false }).then(x.done, x.fail);
    if (list.length === 1) return alone(list[0]);
    let parts;
    try {
        parts = (await api('/batch?' + list.map((x) => 'get[]=' + encodeURIComponent(x.path)).join('&'))).data;
    } catch (e) {
        // Offline, signed out or too many requests: the same for all. Anything else may be the fault of one of them.
        return list.forEach([0, 401, 429].includes(e.status) ? (x) => x.fail(e) : alone);
    }
    list.forEach((x, i) => (parts[i].status < 400 ? x.done(parts[i].body) : x.fail(new ApiError(parts[i].status, parts[i].body))));
}

async function api(path, { method = 'GET', body, auth = true, retry = true, batch = true } = {}) {
    if (batch && method === 'GET' && auth && retry && store.tokens && BATCH.test(path)) return together(path);
    const headers = { Accept: 'application/json', 'Accept-Language': locale };
    const form = body instanceof FormData;
    if (body !== undefined && !form) headers['Content-Type'] = 'application/json';
    if (auth && store.tokens) headers.Authorization = 'Bearer ' + store.tokens.access_token;
    if (web) headers['X-Auth-Transport'] = 'cookie';
    let res;
    try {
        res = await fetch(store.api + path, { method, headers, body: body === undefined ? undefined : form ? body : JSON.stringify(body) });
    } catch (e) {
        console.warn("fetch failed", String(e));
        throw new ApiError(0, { error: { message: tr('Δεν υπάρχει σύνδεση με τον διακομιστή.') } });
    }
    let json = null, cut = false;
    try {
        const text = await res.text();
        json = text ? JSON.parse(text) : null;
    } catch { cut = true; }
    if (res.status === 401 && auth && retry && store.tokens?.refresh_token) {
        const renewed = await refresh();
        if (renewed) return api(path, { method, body, auth, retry: false });
        // Not refused, only not reached: still signed in, and the next request tries again.
        if (renewed === null) throw new ApiError(0, { error: { message: tr('Δεν υπάρχει σύνδεση με τον διακομιστή.') } });
    }
    if (!res.ok) {
        if (res.status === 401 && auth) signOut();
        throw new ApiError(res.status, json);
    }
    // The connection was lost in the middle of the answer. Reading can simply be asked again; a change was made.
    if (cut && method === 'GET') {
        if (retry) return api(path, { method, body, auth, retry: false });
        throw new ApiError(0, { error: { message: tr('Δεν υπάρχει σύνδεση με τον διακομιστή.') } });
    }
    if (method !== 'GET' && CHANGES_FEED.test(path)) staleFeed();
    return json;
}

let refreshing = null;
/** Renews the session: true when done, false when the server refuses it, null when it could not be asked now. */
async function refresh() {
    refreshing ??= (async () => {
        try {
            const was = accountId();
            const ask = () => api('/auth/refresh', { method: 'POST', body: { refresh_token: store.tokens?.refresh_token }, auth: false, retry: false });
            // The tabs of a browser share one cookie, and each renewal replaces it: one tab at a time.
            const r = await (web && navigator.locks ? navigator.locks.request('crv-refresh', ask) : ask());
            store.tokens = r.data.tokens;
            if (web && !store.tokens) return false;
            // Somebody else signed in in another tab: this one starts again as them.
            if (web && was !== null && accountId() !== was) {
                location.replace(web.base + 'app');
                return await new Promise(() => {});
            }
            await Recorder?.setToken({ token: store.tokens.access_token });
            return true;
        } catch (e) {
            return e.status === 401 || e.status === 403 ? false : null;
        } finally {
            setTimeout(() => { refreshing = null; }, 0);
        }
    })();
    return refreshing;
}

/** arg goes to the sign-in screen (a notice to show there, the email). */
function signOut(arg) {
    store.tokens = null;
    localStorage.removeItem(SAFETY_APPLIED);
    lastResult = null;
    forgetMe();
    forgetFeed();
    stopSending();
    stopAnswers();
    Recorder?.setToken({ token: null });
    show('login', arg);
}

/** Tells the server that this device is signed out, before signOut() forgets who it was. push: its push token, if it has one. */
function endSession(refreshToken, push) {
    if (web) return endWebSession();
    return api('/auth/logout', { method: 'POST', body: { refresh_token: refreshToken, ...(push ? { push_token: push } : {}) }, retry: false }).catch(() => {});
}

/**
 * In the browser the server must drop the cookie. The cookie itself says which session, so this works however old the
 * page's own token is. Until it has answered, a mark here keeps the next visit from signing in by itself.
 */
const LEFT = 'crv.left';
async function endWebSession() {
    localStorage.setItem(LEFT, '1');
    try {
        await api('/auth/session', { method: 'DELETE', auth: false, retry: false });
        localStorage.removeItem(LEFT);
        otherTabs?.postMessage('out');
    } catch { /* again at the next visit */ }
}

// The browser's tabs share one session: signing in or out in one shows in the others.
const otherTabs = web && window.BroadcastChannel ? new BroadcastChannel('crv') : null;
otherTabs?.addEventListener('message', ({ data }) => {
    if (data === 'out' ? store.tokens : current && AUTH_VIEWS.has(current)) location.reload();
});

// ------------------------------------------------------------------ routing

let current = null;
let currentArg;
let currentTab = 'home';
let cleanup = null;

// Every screen in one place: its handler, and where it belongs for the tab bar and the back stack. A screen
// missing here is a bug render() below catches at once (it throws), instead of a tab silently coming up wrong.
//   [handler]            a root tab (ROOTS) or a pre-auth screen (AUTH_VIEWS, listed below): each needs no tab of
//                        its own, a root tab IS a tab and an auth screen hides the tab bar.
//   [handler, 'profile'] (or 'home'/'discover'/'map'/'record') always that tab, wherever it was opened from.
//   [handler, 'stays']   stays under the tab it was opened from: a shared link, a post, writing a post, a person
//                        and their lists, and a group walk or club with their screens (a walk opens from the
//                        Feed, a club from the Profile tab too).
const SCREENS = {
    login: [viewLogin], register: [viewRegister], checkEmail: [viewCheckEmail], forgot: [viewForgot],
    googleFinish: [viewGoogleFinish], pendingDeletion: [viewPendingDeletion],
    home: [viewHome], discover: [viewDiscover], record: [viewRecord], map: [viewMap], profile: [viewProfile],
    walks: [viewWalks, 'profile'], walk: [viewWalk, 'profile'], settings: [viewSettings, 'profile'], features: [viewFeatures, 'profile'], editProfile: [viewEditProfile, 'profile'],
    requests: [viewRequests, 'profile'], buddies: [viewBuddies, 'profile'], safety: [viewSafety, 'profile'], zone: [viewZone, 'profile'], saved: [viewSaved, 'profile'],
    achievements: [viewAchievements, 'profile'], month: [viewMonth, 'profile'],
    tours: [viewTours, 'discover'], tour: [viewTour, 'discover'], tourEdit: [viewTourEdit, 'discover'], guideApply: [viewGuideApply, 'profile'], squads: [viewSquads, 'profile'], squad: [viewSquad, 'profile'],
    bingo: [viewBingo, 'profile'], fog: [viewFog, 'map'], places: [viewPlaces, 'profile'],
    // The city battle is a sheet over the Profile's Game side (a city_close notification opens it).
    cities: [(id) => { show('profile', 'play'); citiesSheet(Number(id) || null); }, 'profile'],
    coupons: [viewCoupons, 'profile'], coupon: [viewCoupon, 'profile'],
    explore: [viewExplore, 'discover'],
    friends: [viewFriends, 'map'], plans: [viewPlans, 'map'], plan: [viewPlan, 'map'], planner: [viewPlanner, 'map'],
    messages: [viewMessages, 'home'], thread: [viewThread, 'home'], follow: [viewFollow, 'home'], ping: [viewPing, 'home'], pingNew: [viewPingNew, 'home'], notifications: [viewNotifications, 'home'],
    walkers: [viewWalkers, 'discover'], challenges: [viewChallenges, 'profile'], challenge: [viewChallenge, 'profile'], events: [viewEvents, 'discover'], clubs: [viewClubs, 'discover'],
    link: [viewLink, 'stays'], post: [viewPost, 'stays'], compose: [viewCompose, 'stays'], theme: [viewTheme, 'stays'], place: [viewPlacePosts, 'stays'], user: [viewUser, 'stays'], people: [viewPeople, 'stays'],
    event: [viewEvent, 'stays'], eventEdit: [viewEventEdit, 'stays'], eventChat: [viewEventChat, 'stays'], eventPeople: [viewEventPeople, 'stays'],
    club: [viewClub, 'stays'], clubEdit: [viewClubEdit, 'stays'], clubMembers: [viewClubMembers, 'stays'],
};
// The five tabs of the spec (§3.1).
const ROOTS = new Set(['home', 'discover', 'record', 'map', 'profile']);
/** Screens shown before signing in: no tab bar, and Back returns to the sign-in screen. */
const AUTH_VIEWS = new Set(['login', 'register', 'checkEmail', 'forgot', 'googleFinish', 'pendingDeletion']);
/** The tab a screen always belongs under; undefined for a root, an auth screen, or one that "stays". */
const fixedTab = (view) => { const t = SCREENS[view][1]; return t === 'stays' ? undefined : t; };

/**
 * The screens under the current one, for Back. A tab resets it. Opening a screen already in it goes back
 * to that screen (so "Messages" from a thread, or the list after leaving a challenge, does not stack up).
 * Showing the current screen again only redraws it. A screen is the view with its argument, so going from
 * one person to another (or to their followers) steps forward, and Back walks the way back.
 */
const trail = [];
const sameArg = (a, b) => a === b || JSON.stringify(a ?? null) === JSON.stringify(b ?? null);

function show(view, arg) {
    if (ROOTS.has(view) || AUTH_VIEWS.has(view)) {
        trail.length = 0;
    } else if (current && !(current === view && sameArg(currentArg, arg)) && !AUTH_VIEWS.has(current)) {
        const at = trail.findIndex((s) => s.view === view && sameArg(s.arg, arg));
        if (at >= 0) {
            // Back to a screen already open below: it comes back under the tab it had.
            const { tab, i } = trail[at];
            trail.length = at;
            return reopen(view, arg, tab, () => nav?.backTo(i));
        }
        trail.push({ view: current, arg: currentArg, tab: currentTab, i: nav?.here() });
    }
    const move = nav && addressStep(view, arg);
    render(view, arg, fixedTab(view) ?? (SCREENS[view][1] === 'stays' ? (ROOTS.has(current) ? current : currentTab) : view), move);
}

/** In the browser: how the address changes when a screen opens. Null when it does not. */
function addressStep(view, arg) {
    if (view === 'cities' || (current === view && sameArg(currentArg, arg))) return null; // a sheet, or the same screen again
    const inside = !AUTH_VIEWS.has(view);
    // Signing in or out, and the introduction's own steps, leave nothing to go back to.
    const over = current === null || (AUTH_VIEWS.has(current) ? inside : !inside) || document.querySelector('.intro');
    return over ? nav.replace : nav.push;
}

/** Back to the screen below; false when there is none. */
function back() {
    const prev = trail.pop();
    if (!prev) return false;
    reopen(prev.view, prev.arg, prev.tab, () => nav?.backTo(prev.i));
    return true;
}

/** Draws a screen the person is going back to, so it can bring back what they had there (a search). */
let returning = false;
function reopen(view, arg, tab, move) {
    returning = true;
    try {
        render(view, arg, tab, move);
    } finally {
        returning = false;
    }
}

/** move: writes the change in the browser's history, before the screen can go on to another by itself. */
function render(view, arg, tab, move) {
    introLeft();
    cleanup?.();
    cleanup = null;
    current = view;
    currentArg = arg;
    currentTab = tab;
    tabs.hidden = AUTH_VIEWS.has(view);
    document.body.classList.toggle('inside', !tabs.hidden);
    document.body.dataset.view = view;
    app.classList.remove('has-side');
    night(view === 'record');
    tabs.querySelectorAll('button').forEach((b) => b.setAttribute('aria-current', b.dataset.tab === tab ? 'page' : 'false'));
    move?.();
    SCREENS[view][0](arg);
    window.scrollTo(0, 0);
    bootDone();
}

/** The browser's history and addresses (web.js); null in the phone app, which has no address bar. */
const nav = web ? startHistory({
    screen: () => ({ view: current, arg: currentArg, tab: currentTab, trail }),
    blocked: () => !!document.querySelector('.chest-takeover, .sheet, .intro') || unsaved(app),
    unblock: async () => !closeTop() && mayLeave(app),
    unsaved: () => unsaved(app),
    /** The person went Back or Forward to an entry; null for one about something that is gone. */
    apply(entry) {
        const known = entry && SCREENS[entry.view] && AUTH_VIEWS.has(entry.view) !== !!store.tokens;
        openEntry(known ? entry : { view: store.tokens ? 'home' : 'login' }, !known);
    },
}) : null;

/** Shows an entry of the browser's history, with the screens it had below it. */
function openEntry({ view, arg, tab, trail: below = [] }, write = true) {
    trail.length = 0;
    trail.push(...below);
    reopen(view, arg, tab ?? fixedTab(view) ?? (ROOTS.has(view) ? view : 'home'), write ? nav.replace : null);
}

/** The Walk tab is dark, whatever the phone's theme: the page, the tab bar and the phone's own status bar with it. */
const SystemBars = native ? window.capacitorExports.SystemBars : null;
function night(on) {
    if (document.body.classList.contains('night') === on) return;
    document.body.classList.toggle('night', on);
    SystemBars?.setStyle({ style: on ? 'DARK' : 'DEFAULT' }).catch(() => { /* an older WebView keeps its bars */ });
}

/** Swaps the current screen for another without leaving it below (a form that opens what it made). */
function replace(view, arg) {
    render(view, arg, fixedTab(view) ?? currentTab, nav?.replace);
}

/**
 * Out of something that is no longer there (a deleted walk, a chat, a squad left): to the list it was in, and Back
 * never reaches it again. gone: other screens about the same thing that may be below.
 */
function leaveTo(view, arg, gone = []) {
    for (let i = trail.length - 1; i >= 0; i--) if (gone.includes(trail[i].view)) nav?.forget(trail.splice(i, 1)[0].i);
    if (trail.some((s) => s.view === view && sameArg(s.arg, arg))) return show(view, arg);
    return ROOTS.has(view) ? show(view, arg) : replace(view, arg);
}

/** A "‹ Back" button's action: the screen below, else the given tab. */
const goBack = (fallback = 'home') => back() || show(fallback);

/** Runs fn when the person leaves the current screen (timers, maps, sheets). */
function onLeave(fn) {
    const prev = cleanup;
    cleanup = () => { prev?.(); fn(); };
}

const isCurrent = (view) => current === view;
/** Whether the screen is being drawn for someone coming Back to it. */
const isReturning = () => returning;
/** Whether the screen on show is this view with this argument (a push about the chat already open). */
const isShowing = (view, arg) => current === view && sameArg(currentArg, arg);

tabs.querySelectorAll('[data-tab] .tab__label').forEach((s) => { s.textContent = tr(s.textContent.trim()); });
document.documentElement.lang = locale;

/** How much larger the phone's settings make all text, for the letters that must still fit the screen's width (--fvw). */
function textZoom() {
    const e = document.createElement('i');
    e.style.cssText = 'position:absolute;visibility:hidden;font-size:100px';
    document.body.append(e);
    document.documentElement.style.setProperty('--zoom', parseFloat(getComputedStyle(e).fontSize) / 100 || 1);
    e.remove();
}
textZoom();
window.addEventListener('resize', textZoom);

// ------------------------------------------------------------------ loading screen

// The loading screen (index.html #boot) stays until the first screen is drawn, and at least a minimum time,
// so the whole opening (the mark rising, the name, the tagline, the company walking the hill) is seen; then
// it fades out. Only the very first launch waits for all of that: once it has been seen, the splash just
// steps aside for whichever screen is ready first, rather than stalling someone who opens the app five
// times a day on its own logo every time.
const boot = document.getElementById('boot');
const SEEN_BOOT = 'crv.seenBoot';
const firstBoot = !localStorage.getItem(SEEN_BOOT);
localStorage.setItem(SEEN_BOOT, '1');
// Counted from when its animation started, not from page start: a slow phone loads the page late, and the opening
// would otherwise be cut short. Without motion there is no opening to wait for.
const BOOT_MIN_MS = matchMedia('(prefers-reduced-motion: reduce)').matches ? 500 : (firstBoot ? 3000 : 900);
let booted = false;
const bootTagline = boot?.querySelector('.boot__tag');
if (bootTagline) bootTagline.textContent = tr('Βόλτες με παρέα, στην πόλη σου');
function bootDone() {
    if (booted || !boot) return;
    booted = true;
    const started = boot.querySelector('.boot__logo')?.getAnimations?.()[0]?.startTime ?? performance.now();
    setTimeout(() => {
        boot.classList.add('boot--out');
        boot.addEventListener('animationend', (e) => { if (e.target === boot) boot.remove(); });
        setTimeout(() => boot.remove(), 900); // in case the animation never ends (a hidden WebView)
    }, Math.max(0, BOOT_MIN_MS - (performance.now() - started)));
}
// If the boot stalls on something unexpected, the screen under it is still reachable.
setTimeout(bootDone, 15000);

// While the on-screen keyboard is open the tab bar leaves its place to the text (app.css, body.typing). Told by a
// text field having the focus and the page being clearly shorter than it was: closing the keyboard with Back
// leaves the focus where it is, and then the bar must come back.
const WRITES = 'textarea, [contenteditable="true"], input:not([type]), input[type=text], input[type=search], input[type=email], input[type=password], input[type=url], input[type=tel], input[type=number]';
let tallest = { width: 0, height: 0 };
function keyboardCheck() {
    const height = window.visualViewport?.height ?? window.innerHeight;
    if (window.innerWidth !== tallest.width || height > tallest.height) tallest = { width: window.innerWidth, height };
    document.body.classList.toggle('typing', !!document.activeElement?.matches(WRITES) && tallest.height - height > 120);
}
(window.visualViewport ?? window).addEventListener('resize', keyboardCheck);
document.addEventListener('focusin', keyboardCheck);
// Going from one field to the next is not the end of writing: the bar does not flash in between.
document.addEventListener('focusout', () => setTimeout(keyboardCheck, 150));
keyboardCheck();

tabs.addEventListener('click', (e) => {
    const b = e.target.closest('button[data-tab]');
    if (b) show(b.dataset.tab);
});

// ------------------------------------------------------------------ account: sign in, sign up, email check, password reset

/** When finding where the person is was refused. */
export const NO_LOCATION = web ? tr('Ο browser δεν έχει άδεια για την τοποθεσία. Δώσ’ της την από το εικονίδιο δίπλα στη διεύθυνση της σελίδας.')
    : tr('Η εφαρμογή δεν έχει άδεια για την τοποθεσία. Δώσ’ της την από τις ρυθμίσεις του κινητού.');
const DEVICE_NAME = web ? 'CITYROVA web' : platform === 'ios' ? 'CITYROVA iOS' : 'CITYROVA Android';
const USERNAME = /^[a-z0-9](?:[a-z0-9._]{1,28}[a-z0-9])$/;

/** A page of the website (terms, privacy), in the app's language, whatever the browser's is. */
const siteUrl = (path) => store.api.replace(/\/api\/v1\/?$/, '') + path + '?lang=' + (locale === 'en' ? 'en' : 'el');

/** The CITYROVA wordmark: CIT, the mark as its Y (two paths that meet and go on side by side), ROVA. */
const WORDMARK = '<strong role="img" aria-label="CITYROVA">CIT<svg class="brand__y" viewBox="18 12 64 75" aria-hidden="true">'
    + '<path d="M24 18C24 37 44 39 44 53V82" fill="none" stroke="#E0457E" stroke-width="11" stroke-linecap="round"/>'
    + '<path d="M76 18C76 37 56 39 56 53V82" fill="none" stroke="#1C7C8C" stroke-width="11" stroke-linecap="round"/>'
    + '<circle cx="24" cy="18" r="6" fill="#14324A"/><circle cx="76" cy="18" r="6" fill="#14324A"/></svg>ROVA</strong>';

/** The latest date of birth of someone who is 18 today, as YYYY-MM-DD. */
function adultBefore() {
    const d = new Date();
    d.setFullYear(d.getFullYear() - 18);
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
}

/** Shows the server's per-field messages under the fields they belong to; returns true if any was shown. */
function fieldErrors(form, fields) {
    form.querySelectorAll('.field-error').forEach((el) => el.remove());
    let first = null;
    for (const [field, message] of Object.entries(fields || {})) {
        const input = form.querySelector(`[name="${CSS.escape(field)}"]`);
        if (!input) continue;
        const note = document.createElement('small');
        note.className = 'field-error';
        note.textContent = Array.isArray(message) ? message[0] : message;
        (input.closest('label') || input).after(note);
        first ??= input;
    }
    first?.scrollIntoView({ block: 'center' });
    return first !== null;
}

function viewLogin(arg = {}) {
    app.innerHTML = `
        <header class="cover cover--hello"><img src="img/sea-wide.webp" alt="">
            <div class="brand">${WORDMARK}<span>Walk. Discover. Connect.</span></div>
            <p class="display">${tr('Βόλτες με παρέα, στην πόλη σου')}</p></header>
        ${arg.notice ? `<p class="notice" style="margin-top:1rem">${esc(arg.notice)}</p>` : ''}
        <h1 style="margin-top:1rem">${tr('Σύνδεση')}</h1>
        <form id="login" novalidate>
            <label>Email <input name="email" type="email" autocomplete="username" value="${esc(arg.email || '')}" required></label>
            <label>${tr('Κωδικός')} <input name="password" type="password" autocomplete="current-password" required></label>
            <p class="error" id="err" role="alert"></p>
            <div class="row" id="unverified" hidden style="margin-top:0"><button class="button button--quiet" type="button" data-resend>${tr('Στείλε ξανά τον σύνδεσμο')}</button></div>
            <button class="button button--route" type="submit">${tr('Σύνδεση')}</button>
        </form>
        ${build.googleSignIn ? `<div class="or"><span>${tr('ή')}</span></div>
            <button class="button button--quiet button--wide" type="button" data-google><b class="g-mark" aria-hidden="true">G</b> ${tr('Συνέχεια με Google')}</button>` : ''}
        <p style="margin-top:1rem"><button class="linkish" type="button" data-go="forgot">${tr('Ξέχασες τον κωδικό σου;')}</button></p>
        <div class="auth-alt">
            <p class="muted">${tr('Πρώτη φορά στο CITYROVA;')}</p>
            <button class="button button--quiet" type="button" data-go="register">${tr('Δημιουργία λογαριασμού')}</button>
        </div>
        ${DEBUG ? `<p class="muted small" style="margin-top:1.5rem">${tr('Διακομιστής:')} ${esc(store.api)}</p>` : ''}
        ${localStorage.getItem(PENDING) ? `<p class="notice" style="margin-top:1.5rem">${tr('Συνδέσου για να ανοίξει ο σύνδεσμος που σου έστειλαν.')}</p>` : ''}`;
    const form = app.querySelector('#login');
    showPassword(form);
    const err = app.querySelector('#err');
    const unverified = app.querySelector('#unverified');
    app.querySelectorAll('[data-go]').forEach((b) => b.addEventListener('click', () => show(b.dataset.go, { email: form.email.value.trim() })));
    unverified.querySelector('button').addEventListener('click', () => resendVerification(form.email.value.trim(), unverified.querySelector('button'), err));
    app.querySelector('[data-google]')?.addEventListener('click', (e) => googleSignIn(e.currentTarget, err));
    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const f = new FormData(form);
        const btn = form.querySelector('[type=submit]');
        btn.disabled = true;
        unverified.hidden = true;
        try {
            const r = await api('/auth/login', { method: 'POST', auth: false, body: { email: f.get('email'), password: f.get('password'), device_name: DEVICE_NAME } });
            await signedIn(r.data.tokens);
        } catch (error) {
            err.textContent = error.message;
            unverified.hidden = error.code !== 'EMAIL_NOT_VERIFIED';
            btn.disabled = false;
        }
    });
}

async function signedIn(tokens) {
    store.tokens = tokens;
    if (web) localStorage.removeItem(LEFT);
    otherTabs?.postMessage('in');
    forgetMe();
    await Recorder?.configure({ apiBase: store.api, token: tokens.access_token });
    if (!(await deletionPending())) openStart();
}

/** The first screen once signed in: a link waiting to open, else Feed. */
/** After signing in or at launch: a tapped push first, then a shared link, else the Feed. */
async function openStart() {
    loadSharing();
    const opened = await startPush();
    checkAnswers(); // now, so it goes together with what Home asks for
    if (opened) return;
    if (openPendingLink() || openWanted()) return;
    show('home');
}

/** An account waiting to be deleted can sign in only to cancel: shows that screen and answers true. */
async function deletionPending() {
    const me = await within(myProfile(0), 8000); // asked anew, and kept for the screens that follow
    if (!me?.deletion_scheduled_for) return false;
    show('pendingDeletion', { date: me.deletion_scheduled_for, refresh: store.tokens?.refresh_token, done: openStart });
    return true;
}

/**
 * Google's sheet gives an id token; the server signs in the account it belongs to (linking it to an
 * existing account with the same verified email). A new person is asked for the 18+ details first.
 */
async function googleSignIn(btn, err) {
    btn.disabled = true;
    err.textContent = '';
    if (web) return location.assign(web.base + 'app/google/start'); // and back to googleReturn()
    let idToken;
    try {
        idToken = (await Links.googleSignIn()).idToken;
    } catch (e) {
        if (e.code !== 'CANCELLED') err.textContent = tr('Η σύνδεση με Google δεν έγινε. Δοκίμασε ξανά ή συνδέσου με email.');
        btn.disabled = false;
        return;
    }
    try {
        const r = await api('/auth/google', { method: 'POST', auth: false, body: { id_token: idToken, device_name: DEVICE_NAME } });
        await signedIn(r.data.tokens);
    } catch (e) {
        if (e.code === 'REGISTRATION_INCOMPLETE') return show('googleFinish', { idToken });
        err.textContent = e.message;
        btn.disabled = false;
    }
}

/** In the browser, back from Google's page: the server has kept who it was, and signs them in. */
async function googleReturn(result) {
    if (result !== 'ok') return show('login', result === 'cancelled' ? {} : { notice: tr('Η σύνδεση με Google δεν έγινε. Δοκίμασε ξανά ή συνδέσου με email.') });
    try {
        const r = await api('/auth/google/web', { method: 'POST', auth: false, body: { device_name: DEVICE_NAME } });
        await signedIn(r.data.tokens);
    } catch (e) {
        if (e.code === 'REGISTRATION_INCOMPLETE') return show('googleFinish', {});
        show('login', { notice: e.message });
    }
}

/** A new account through Google: the same 18+ declaration, date of birth and consents as the email sign-up. */
function viewGoogleFinish(arg = {}) {
    app.innerHTML = `
        <div class="brand">${WORDMARK}<span>Walk. Discover. Connect.</span></div>
        <h1 style="margin-top:2rem">${tr('Λίγα ακόμα')}</h1>
        <p class="muted" style="margin-top:0.5rem">${tr('Φτιάχνουμε λογαριασμό με το Google σου. Το CITYROVA είναι για ενήλικες, 18 ετών και πάνω.')}</p>
        <form id="google-finish" novalidate>
            <label>${tr('Ημερομηνία γέννησης')} <input name="date_of_birth" type="date" max="${adultBefore()}" required>
                <small class="muted">${tr('Δεν φαίνεται πουθενά. Τη χρειαζόμαστε μόνο για να ξέρουμε ότι είσαι ενήλικος.')}</small></label>
            <label>${tr('Πόλη')} <select name="city_id"><option value="">${tr('Θα τη διαλέξω αργότερα')}</option></select></label>
            ${consentBoxes()}
            <p class="error" id="err" role="alert"></p>
            <button class="button button--route" type="submit">${tr('Δημιουργία λογαριασμού')}</button>
        </form>
        <p style="margin-top:1rem"><button class="linkish" type="button" data-login>${tr('Πίσω στη σύνδεση')}</button></p>`;
    const form = app.querySelector('#google-finish');
    const err = app.querySelector('#err');
    app.querySelector('[data-login]').addEventListener('click', () => show('login'));
    loadCityOptions(form.city_id);
    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        err.textContent = '';
        const f = new FormData(form);
        const local = {};
        const dob = f.get('date_of_birth');
        if (!dob) local.date_of_birth = tr('Συμπλήρωσε την ημερομηνία γέννησης.');
        else if (dob > adultBefore()) local.date_of_birth = tr('Πρέπει να είσαι τουλάχιστον 18 ετών.');
        Object.assign(local, missingConsents(f));
        if (fieldErrors(form, local)) return;
        const btn = form.querySelector('[type=submit]');
        btn.disabled = true;
        try {
            const r = await api(web ? '/auth/google/web' : '/auth/google', {
                method: 'POST', auth: false, body: {
                    id_token: arg?.idToken, device_name: DEVICE_NAME, date_of_birth: dob,
                    city_id: f.get('city_id') ? Number(f.get('city_id')) : null,
                    confirm_age_18: true, accept_terms: true, accept_privacy: true,
                },
            });
            await signedIn(r.data.tokens);
        } catch (error) {
            if (error.code === 'INVALID_GOOGLE_TOKEN') { show('login'); return; }
            if (!fieldErrors(form, error.fields)) err.textContent = error.message;
            btn.disabled = false;
        }
    });
}

const consentBoxes = () => `
            <label class="switch"><input type="checkbox" name="confirm_age_18" value="1"> <span>${tr('Είμαι 18 ετών ή μεγαλύτερος/η.')}</span></label>
            <label class="switch"><input type="checkbox" name="accept_terms" value="1"> <span>${tr('Δέχομαι τους')} <a href="${esc(siteUrl('/terms'))}" target="_blank" rel="noopener">${tr('Όρους χρήσης')}</a>.</span></label>
            <label class="switch"><input type="checkbox" name="accept_privacy" value="1"> <span>${tr('Διάβασα την')} <a href="${esc(siteUrl('/privacy'))}" target="_blank" rel="noopener">${tr('Πολιτική απορρήτου')}</a>.</span></label>`;

function missingConsents(f) {
    const out = {};
    for (const box of ['confirm_age_18', 'accept_terms', 'accept_privacy']) {
        if (!f.get(box)) out[box] = tr('Χρειάζεται για να φτιάξεις λογαριασμό.');
    }
    return out;
}

/** Puts "Show" inside every password field of a form: a long password is hard to type unseen on a phone. */
function showPassword(form) {
    for (const input of form.querySelectorAll('input[type=password]')) {
        const box = document.createElement('span');
        box.className = 'pw';
        input.replaceWith(box);
        box.append(input);
        box.insertAdjacentHTML('beforeend', `<button type="button" class="linkish" aria-pressed="false">${tr('Δείξε')}</button>`);
        const btn = box.lastElementChild;
        btn.addEventListener('click', () => {
            const on = input.type === 'password';
            input.type = on ? 'text' : 'password';
            btn.textContent = on ? tr('Κρύψε') : tr('Δείξε');
            btn.setAttribute('aria-pressed', String(on));
        });
    }
}

// Countries and their cities, fetched once per app start (each country's list only when it is picked).
let countryList = null;
const countryCities = new Map();
const keepOnSuccess = (promise, drop) => promise.catch((e) => { drop(); throw e; });
function loadCountries() {
    countryList ??= keepOnSuccess(api('/countries', { auth: false }).then((r) => r.data
        .map((c) => ({ code: c.code, name: locale === 'en' ? c.name_en : c.name }))
        .sort((a, b) => a.name.localeCompare(b.name, intl))), () => { countryList = null; });
    return countryList;
}
function loadCitiesIn(code) {
    if (!countryCities.has(code)) {
        countryCities.set(code, keepOnSuccess(api('/cities?country=' + encodeURIComponent(code), { auth: false })
            .then((r) => r.data), () => countryCities.delete(code)));
    }
    return countryCities.get(code);
}

/** The country to open a picker on: the chosen city's, else the user's own city's, else the phone's region. */
async function pickerCountry(selected, list) {
    const known = (code) => (list.some((c) => c.code === code) ? code : null);
    if (selected?.country_code) return known(selected.country_code);
    const id = Number(selected?.id ?? selected) || null;
    let code = id ? await api('/cities/' + id, { auth: false }).then((r) => r.data.country_code).catch(() => null) : null;
    if (!code && store.tokens) {
        code = await myId().then((me) => (me ? api('/users/' + me).then((r) => r.data.city?.country_code) : null)).catch(() => null);
    }
    const region = (navigator.language || '').split('-')[1]?.toUpperCase();
    return known(code) || known(region) || (locale === 'el' ? known('GR') : null);
}

/**
 * Country first, then city. Puts a "Country" list before the city list's label and fills the city list
 * with that country's cities, largest first. `selected` is a city id or city to show as chosen.
 * The city list keeps its own empty option ("Later", "All cities") when it has one.
 */
async function loadCityOptions(select, selected = null) {
    const holder = select.closest('label') || select;
    let country = select.countrySelect;
    if (!country) {
        const label = document.createElement('label');
        label.className = holder.className;
        label.style.cssText = holder.style.cssText;
        label.innerHTML = `${tr('Χώρα')} <select data-country></select>`;
        holder.before(label);
        country = label.querySelector('select');
        select.countrySelect = country;
        select.emptyOption = select.querySelector('option[value=""]')?.outerHTML ?? '';
        country.addEventListener('change', async () => {
            await fillCities(select, country.value).catch(() => {});
            select.dispatchEvent(new Event('change', { bubbles: true }));
        });
    }
    try {
        const list = await loadCountries();
        const code = await pickerCountry(selected, list);
        country.innerHTML = (code ? '' : `<option value="">${tr('Διάλεξε χώρα')}</option>`)
            + list.map((c) => `<option value="${esc(c.code)}">${esc(c.name)}</option>`).join('');
        country.value = code ?? '';
        await fillCities(select, country.value);
        const id = selected?.id ?? selected;
        if (id && select.querySelector(`option[value="${Number(id)}"]`)) select.value = String(Number(id));
    } catch {
        // Offline: the lists stay as they are and the form says what is missing when it is sent.
    }
}

async function fillCities(select, code) {
    const cities = code ? await loadCitiesIn(code) : [];
    select.innerHTML = select.emptyOption + cities.map((c) => `<option value="${c.id}">${esc(cityName(c))}</option>`).join('');
}

/** Asks for a new verification email, then shows the "check your email" screen. */
async function resendVerification(email, btn, err) {
    btn.disabled = true;
    try {
        await api('/auth/resend-verification', { method: 'POST', auth: false, body: { email } });
        show('checkEmail', { email, resent: true });
    } catch (e) {
        err.textContent = e.message;
        btn.disabled = false;
    }
}

function viewRegister(arg = {}) {
    app.innerHTML = `
        <div class="brand">${WORDMARK}<span>Walk. Discover. Connect.</span></div>
        <h1 style="margin-top:1.4rem">${tr('Δημιουργία λογαριασμού')}</h1>
        <p class="muted small" style="margin-top:0.5rem">${tr('Το CITYROVA είναι για ενήλικες, 18 ετών και πάνω.')}</p>
        ${build.googleSignIn ? `<div id="with-google"><button class="button button--quiet button--wide" type="button" data-google style="margin-top:1rem"><b class="g-mark" aria-hidden="true">G</b> ${tr('Συνέχεια με Google')}</button>
            <p class="error" id="google-err" role="alert"></p><div class="or"><span>${tr('ή με το email σου')}</span></div></div>` : ''}
        <p class="steps" id="steps" role="status"></p>
        <form id="register" novalidate>
            <div class="step" data-step="1">
            <label>${tr('Όνομα')} <input name="display_name" autocomplete="name" maxlength="60" required>
                <small class="muted">${tr('Έτσι σε βλέπουν οι άλλοι. Μπορεί να είναι και μόνο το μικρό σου.')}</small></label>
            <label>${tr('Όνομα χρήστη')}
                <span class="handle"><span aria-hidden="true">@</span><input name="username" autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="30" required></span>
                <small class="muted" id="username-note" aria-live="polite">${tr('3 έως 30 πεζά λατινικά, αριθμοί, τελεία ή κάτω παύλα.')}</small></label>
            </div>
            <div class="step" data-step="2" hidden>
            <label>Email <input name="email" type="email" autocomplete="email" value="${esc(arg.email || '')}" required></label>
            <label>${tr('Κωδικός')} <input name="password" type="password" autocomplete="new-password" minlength="10" maxlength="128" required>
                <small class="muted">${tr('Τουλάχιστον 10 χαρακτήρες.')}</small></label>
            </div>
            <div class="step" data-step="3" hidden>
            <label>${tr('Ημερομηνία γέννησης')} <input name="date_of_birth" type="date" max="${adultBefore()}" required>
                <small class="muted">${tr('Δεν φαίνεται πουθενά. Τη χρειαζόμαστε μόνο για να ξέρουμε ότι είσαι ενήλικος.')}</small></label>
            <label>${tr('Πόλη')} <select name="city_id"><option value="">${tr('Θα τη διαλέξω αργότερα')}</option></select></label>
            ${consentBoxes()}
            </div>
            <p class="error" id="err" role="alert"></p>
            <button class="button button--route" type="submit"></button>
            <button class="button button--quiet" type="button" data-step-back hidden>${tr('Προηγούμενο βήμα')}</button>
        </form>
        <p style="margin-top:1rem"><button class="linkish" type="button" data-login>${tr('Έχεις ήδη λογαριασμό; Σύνδεση')}</button></p>`;
    const form = app.querySelector('#register');
    const err = app.querySelector('#err');
    const note = app.querySelector('#username-note');
    const hint = note.textContent;
    app.querySelector('[data-login]').addEventListener('click', () => show('login', { email: form.email.value.trim() }));
    app.querySelector('[data-google]')?.addEventListener('click', (e) => googleSignIn(e.currentTarget, app.querySelector('#google-err')));
    showPassword(form);

    // One thing at a time: who I am, how I sign in, and what the law and the maps need.
    let step = 1;
    const go = (n, focus = true) => {
        step = n;
        form.querySelectorAll('[data-step]').forEach((s) => { s.hidden = Number(s.dataset.step) !== n; });
        app.querySelector('#steps').innerHTML = `<span>${tr('Βήμα {i} από {n}', { i: n, n: 3 })}</span>${[1, 2, 3].map((i) => `<i class="${i <= n ? 'on' : ''}"></i>`).join('')}`;
        app.querySelector('#with-google')?.toggleAttribute('hidden', n !== 1);
        form.querySelector('[data-step-back]').hidden = n === 1;
        form.querySelector('[type=submit]').textContent = n < 3 ? tr('Συνέχεια') : tr('Δημιουργία λογαριασμού');
        err.textContent = '';
        if (!focus) return;
        window.scrollTo(0, 0);
        form.querySelector(`[data-step="${n}"] input`).focus();
    };
    /** Shows what is wrong next to its field, on the step the first of them is on. */
    const wrong = (fields) => {
        if (!fieldErrors(form, fields)) return false;
        const at = Number(form.querySelector('.field-error').closest('[data-step]')?.dataset.step || step);
        if (at !== step) go(at);
        return true;
    };
    go(1, false);
    form.querySelector('[data-step-back]').addEventListener('click', () => go(step - 1));

    loadCityOptions(form.city_id);

    // The username is checked as it is typed (after a short pause), so a taken one shows before sending.
    let timer = null;
    let asked = '';
    form.username.addEventListener('input', () => {
        // Usernames are lowercase: show it as it will be saved (phone keyboards capitalise the first letter).
        if (/[A-Z]/.test(form.username.value)) form.username.value = form.username.value.toLowerCase();
        const value = form.username.value.trim();
        clearTimeout(timer);
        note.className = 'muted';
        if (!value) { note.textContent = hint; return; }
        if (!USERNAME.test(value)) { note.textContent = hint; note.className = 'field-hint--bad'; return; }
        note.textContent = tr('Έλεγχος…');
        timer = setTimeout(async () => {
            asked = value;
            try {
                const r = await api('/auth/username-available?username=' + encodeURIComponent(value), { auth: false });
                if (asked !== value || form.username.value.trim().toLowerCase() !== value) return;
                note.textContent = r.data.available ? tr('Διαθέσιμο.') : tr('Το έχει ήδη κάποιος. Δοκίμασε άλλο.');
                note.className = r.data.available ? 'field-hint--good' : 'field-hint--bad';
            } catch {
                note.textContent = hint;
            }
        }, 450);
    });
    onLeave(() => clearTimeout(timer));

    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        err.textContent = '';
        const f = new FormData(form);
        const local = {};
        if ((f.get('display_name') || '').trim().length < 2) local.display_name = tr('Γράψε ένα όνομα, τουλάχιστον 2 χαρακτήρες.');
        if (!USERNAME.test((f.get('username') || '').trim().toLowerCase())) local.username = tr('3 έως 30 πεζά λατινικά, αριθμοί, τελεία ή κάτω παύλα.');
        if (!/^\S+@\S+\.\S+$/.test((f.get('email') || '').trim())) local.email = tr('Γράψε ένα έγκυρο email.');
        if ((f.get('password') || '').length < 10) local.password = tr('Τουλάχιστον 10 χαρακτήρες.');
        const dob = f.get('date_of_birth');
        if (!dob) local.date_of_birth = tr('Συμπλήρωσε την ημερομηνία γέννησης.');
        else if (dob > adultBefore()) local.date_of_birth = tr('Πρέπει να είσαι τουλάχιστον 18 ετών.');
        Object.assign(local, missingConsents(f));
        // Only what this step asked for; the last one looks at everything again.
        const asked = [...form.querySelectorAll(`[data-step="${step}"] [name]`)].map((el) => el.name);
        if (step < 3) {
            if (!fieldErrors(form, Object.fromEntries(Object.entries(local).filter(([k]) => asked.includes(k))))) go(step + 1);
            return;
        }
        if (wrong(local)) return;
        const btn = form.querySelector('[type=submit]');
        btn.disabled = true;
        const email = f.get('email').trim();
        try {
            await api('/auth/register', {
                method: 'POST', auth: false, body: {
                    display_name: f.get('display_name').trim(),
                    username: f.get('username').trim().toLowerCase(),
                    email,
                    password: f.get('password'),
                    date_of_birth: dob,
                    city_id: f.get('city_id') ? Number(f.get('city_id')) : null,
                    confirm_age_18: true, accept_terms: true, accept_privacy: true,
                },
            });
            show('checkEmail', { email });
        } catch (error) {
            if (!wrong(error.fields)) err.textContent = error.message;
            btn.disabled = false;
        }
    });
}

function viewCheckEmail(arg = {}) {
    const email = arg.email || '';
    app.innerHTML = `
        <div class="brand">${WORDMARK}<span>Walk. Discover. Connect.</span></div>
        <div class="auth-mail" aria-hidden="true">✉️</div>
        <h1>${tr('Έλεγξε το email σου')}</h1>
        <p style="margin-top:0.8rem">${tr('Αν το {email} δεν έχει ήδη λογαριασμό, σου στείλαμε σύνδεσμο επιβεβαίωσης. Άνοιξέ τον και μετά συνδέσου εδώ.', { email: `<strong>${esc(email)}</strong>` })}</p>
        <p class="muted small" style="margin-top:0.6rem">${tr('Δεν ήρθε σε λίγα λεπτά; Κοίτα και στα ανεπιθύμητα, ή ζήτα να σου τον στείλουμε ξανά.')}</p>
        ${arg.resent ? `<p class="notice">${tr('Σου τον στείλαμε ξανά.')}</p>` : ''}
        <p class="error" id="err" role="alert"></p>
        <div class="stack-buttons" style="margin-top:1.2rem">
            <button class="button button--route" type="button" data-login>${tr('Σύνδεση')}</button>
            ${email ? `<button class="button button--quiet" type="button" data-resend>${tr('Στείλε ξανά τον σύνδεσμο')}</button>` : ''}
        </div>`;
    app.querySelector('[data-login]').addEventListener('click', () => show('login', { email }));
    const resend = app.querySelector('[data-resend]');
    resend?.addEventListener('click', () => resendVerification(email, resend, app.querySelector('#err')));
}

function viewForgot(arg = {}) {
    app.innerHTML = `
        <div class="brand">${WORDMARK}<span>Walk. Discover. Connect.</span></div>
        <h1 style="margin-top:2rem">${tr('Νέος κωδικός')}</h1>
        <p class="muted" style="margin-top:0.5rem">${tr('Γράψε το email του λογαριασμού σου. Θα σου στείλουμε σύνδεσμο για να ορίσεις νέο κωδικό.')}</p>
        <form id="forgot" novalidate>
            <label>Email <input name="email" type="email" autocomplete="email" value="${esc(arg.email || '')}" required></label>
            <p class="error" id="err" role="alert"></p>
            <button class="button button--route" type="submit">${tr('Στείλε μου σύνδεσμο')}</button>
        </form>
        <p style="margin-top:1rem"><button class="linkish" type="button" data-login>${tr('Πίσω στη σύνδεση')}</button></p>`;
    const form = app.querySelector('#forgot');
    const err = app.querySelector('#err');
    app.querySelector('[data-login]').addEventListener('click', () => show('login', { email: form.email.value.trim() }));
    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const email = form.email.value.trim();
        if (!/^\S+@\S+\.\S+$/.test(email)) { err.textContent = tr('Γράψε ένα έγκυρο email.'); return; }
        const btn = form.querySelector('[type=submit]');
        btn.disabled = true;
        try {
            await api('/auth/forgot-password', { method: 'POST', auth: false, body: { email } });
            form.outerHTML = `<p class="notice">${tr('Αν υπάρχει λογαριασμός με το {email}, σου στείλαμε σύνδεσμο. Άνοιξέ τον, όρισε νέο κωδικό και μετά συνδέσου εδώ.', { email: `<strong>${esc(email)}</strong>` })}</p>`;
        } catch (error) {
            err.textContent = error.message;
            btn.disabled = false;
        }
    });
}

// ------------------------------------------------------------------ icons and walking days

/** Line icons for the app's own buttons (currentColor, so each button colours its own). */
export const ICON = {
    bell: '<svg class="icon-svg" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>',
    plus: '<svg class="icon-svg" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>',
    walk: '<svg class="icon-svg" viewBox="0 0 24 24" aria-hidden="true"><circle cx="13" cy="4.5" r="2"/><path d="M10 21l2-6 3 3v3M9 11l3-3 3 3 3 1M12 8l-1 5-3 2"/></svg>',
    chat: '<svg class="icon-svg" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 5h16v11H9l-5 4z"/></svg>',
    group: '<svg class="icon-svg" viewBox="0 0 24 24" aria-hidden="true"><circle cx="9" cy="8" r="3"/><circle cx="17" cy="9" r="2.4"/><path d="M3 19c.5-3 3-5 6-5s5.5 2 6 5M15 14.5c3 0 5 1.5 5.5 4.5"/></svg>',
    check: '<svg class="icon-svg" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>',
    pin: '<svg class="icon-svg" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 21s-6.5-5.6-6.5-10.8a6.5 6.5 0 0 1 13 0C18.500 15.400 12 21 12 21z"/><circle cx="12" cy="10.200" r="2.300"/></svg>',
    shield: '<svg class="icon-svg" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3.5l7 2.600v5.400c0 4.300-2.900 7.400-7 9-4.100-1.600-7-4.700-7-9V6.100z"/><path d="M9 12l2.200 2.200L15.200 10"/></svg>',
    heart: '<svg class="icon-svg" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 19.500C5 15 4 11.500 4 9.300A4 4 0 0 1 12 7.800a4 4 0 0 1 8 1.500c0 2.200-1 5.700-8 10.200z"/></svg>',
    flag: '<svg class="icon-svg" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 21V4M6 5h11l-2.500 3.500L17 12H6"/></svg>',
    back: '<svg class="icon-svg" viewBox="0 0 24 24" aria-hidden="true"><path d="M14.500 6l-6 6 6 6"/></svg>',
    down: '<svg class="icon-svg" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9.500l6 6 6-6"/></svg>',
    search: '<svg class="icon-svg" viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="6"/><path d="M15.500 15.500L20 20"/></svg>',
    pen: '<svg class="icon-svg" viewBox="0 0 24 24" aria-hidden="true"><path d="M4.500 19.500l1-4L16 5l3 3L8.500 18.500z"/><path d="M13.500 7.500l3 3"/></svg>',
    map: '<svg class="icon-svg" viewBox="0 0 24 24" aria-hidden="true"><path d="M3.500 6.200l5.500-2 6 2 5.500-2v13.600l-5.500 2-6-2-5.500 2z"/><path d="M9 4.200v13.600M15 6.200v13.600"/></svg>',
    gift: '<svg class="icon-svg" viewBox="0 0 24 24" aria-hidden="true"><rect x="4.500" y="9" width="15" height="11" rx="1.500"/><path d="M4.500 13h15M12 9v11M12 9C9 9 7.500 7.500 8 6s3-1 4 3c1-4 3.500-4.500 4-3s-1 3-4 3z"/></svg>',
    cup: '<svg class="icon-svg" viewBox="0 0 24 24" aria-hidden="true"><path d="M7.500 4h9v5a4.500 4.500 0 0 1-9 0zM7.500 5.500h-3c0 3 1 4.500 3.300 4.700M16.500 5.500h3c0 3-1 4.500-3.300 4.700M12 13.500V17M8.500 20h7M9.500 20c0-2 1-3 2.500-3s2.500 1 2.500 3"/></svg>',
    gear: '<svg class="icon-svg" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7.500h9M17.500 7.500H20M4 16.500h2.500M11 16.500h9"/><circle cx="15.200" cy="7.500" r="2.300"/><circle cx="8.700" cy="16.500" r="2.300"/></svg>',
    steps: '<svg class="icon-svg" viewBox="0 0 24 24" aria-hidden="true"><path d="M8.200 3.500c1.600 0 2.400 1.700 2.400 3.800s-.7 3.700-2.400 3.700S5.800 9.400 5.800 7.300 6.600 3.500 8.200 3.500z"/><path d="M6.200 13.400h4v1.100a2 2 0 0 1-4 0z"/><path d="M15.800 7.500c1.600 0 2.400 1.700 2.400 3.800s-.7 3.700-2.400 3.700-2.400-1.600-2.400-3.700.8-3.800 2.400-3.800z"/><path d="M13.800 17.400h4v1.100a2 2 0 0 1-4 0z"/></svg>',
    flame: '<svg class="icon-svg icon-svg--fill" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2c1 4 5 6 5 11a5 5 0 0 1-10 0c0-2 1-3.5 2-4.5 0 2 1 3 2 3 0-3-1-5 1-9.5z"/></svg>',
    more: '<svg class="icon-svg icon-svg--fill" viewBox="0 0 24 24" aria-hidden="true"><circle cx="5" cy="12" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="19" cy="12" r="2"/></svg>',
    share: '<svg class="icon-svg" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 15V4M8 7.500L12 3.500l4 4M5 12.500V20h14v-7.500"/></svg>',
    out: '<svg class="icon-svg" viewBox="0 0 24 24" aria-hidden="true"><path d="M13 5h6v6M19 5l-8.500 8.500M17 14v5H5V7h5"/></svg>',
    mute: '<svg class="icon-svg" viewBox="0 0 24 24" aria-hidden="true"><path d="M8.500 5.200A6 6 0 0 1 18 10c0 2.200.4 3.800.9 5M16 17H4s2.500-2 2.500-7c0-.6.1-1.200.2-1.700M10.300 20.500a1.940 1.940 0 0 0 3.400 0M4 4l16 16"/></svg>',
    block: '<svg class="icon-svg" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="8"/><path d="M6.500 6.500l11 11"/></svg>',
    trash: '<svg class="icon-svg" viewBox="0 0 24 24" aria-hidden="true"><path d="M4.500 7h15M9.500 7V4.500h5V7M6.500 7l1 12.500h9l1-12.500M10.500 10.500v6M13.500 10.500v6"/></svg>',
    route: '<svg class="icon-svg" viewBox="0 0 24 24" aria-hidden="true"><circle cx="6" cy="18.500" r="2"/><circle cx="18" cy="5.500" r="2"/><path d="M8 18.500h7a3.300 3.300 0 0 0 0-6.500H9a3.200 3.200 0 0 1 0-6.500h7"/></svg>',
    calendar: '<svg class="icon-svg" viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="5.500" width="16" height="14.500" rx="2"/><path d="M4 10h16M8.500 3.500v4M15.500 3.500v4M12 12.500v5M9.500 15h5"/></svg>',
    repeat: '<svg class="icon-svg" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 11V9.500A3.500 3.500 0 0 1 8.500 6H18M15.500 3.500L18 6l-2.500 2.500M19 13v1.500a3.500 3.500 0 0 1-3.500 3.500H6M8.500 20.500L6 18l2.500-2.500"/></svg>',
    leave: '<svg class="icon-svg" viewBox="0 0 24 24" aria-hidden="true"><path d="M10 4.500H5.500v15H10M10 12h9.500M16 8.500l3.500 3.500-3.500 3.500"/></svg>',
    qr: '<svg class="icon-svg" viewBox="0 0 24 24" aria-hidden="true"><path d="M4.500 4.500h5v5h-5zM14.500 4.500h5v5h-5zM4.500 14.500h5v5h-5zM14.500 14.500h2v2M19.500 14.500v5h-5v-1.500"/></svg>',
    trophy: '<svg class="icon-svg" viewBox="0 0 24 24" aria-hidden="true"><path d="M8 4h8v5a4 4 0 0 1-8 0zM8 5.500H5c0 3 1 4.500 3.200 4.700M16 5.500h3c0 3-1 4.500-3.200 4.700M12 13v3.500M8.500 20h7M10 20c0-2 .7-3.500 2-3.500s2 1.500 2 3.500"/></svg>',
    person: '<svg class="icon-svg" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="3.500"/><path d="M5 20c.6-4 3.400-6 7-6s6.400 2 7 6"/></svg>',
    play: '<svg class="icon-svg icon-svg--fill" viewBox="0 0 24 24" aria-hidden="true"><path d="M7.500 4.800v14.400a.8.8 0 0 0 1.200.7l11.500-7.200a.8.8 0 0 0 0-1.400L8.700 4.100a.8.8 0 0 0-1.200.7z"/></svg>',
};

const dayKey = (d) => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');

/**
 * The days (on this phone's calendar) of the person's recent walks that count: completed and valid, as for the
 * achievements. The newest 50 walks are enough for any streak worth showing.
 */
async function walkDays() {
    const r = await api('/walk-sessions?limit=50');
    return new Set(r.data.filter((w) => w.status === 'completed' && w.validation_status === 'valid').map((w) => dayKey(new Date(w.started_at))));
}

/** Days in a row with a walk, up to today (or up to yesterday, while today has none yet). */
function streakOf(days) {
    const d = new Date();
    if (!days.has(dayKey(d))) d.setDate(d.getDate() - 1);
    let n = 0;
    while (days.has(dayKey(d))) { n++; d.setDate(d.getDate() - 1); }
    return n;
}

/** The last seven days, oldest first, each with whether a walk counted on it: the Profile's week strip. */
function lastWeek(days) {
    const out = [];
    for (let i = 6; i >= 0; i--) {
        const d = new Date();
        d.setDate(d.getDate() - i);
        out.push({ label: d.toLocaleDateString(intl, { weekday: 'narrow' }), full: d.toLocaleDateString(intl, { weekday: 'long' }), walked: days.has(dayKey(d)), today: i === 0 });
    }
    return out;
}

// ------------------------------------------------------------------ for the Feed (home.js): live cheers, co-walk tags, feed

function renderLive(walks) {
    const box = app.querySelector('#live');
    if (!box) return;
    box.innerHTML = walks.map((w) => `
        <article class="live-card" data-session="${w.session_id}">
            <p class="live-card__who"><i class="dot ${w.state === 'paused' ? 'dot--paused' : ''}"></i>
                <strong>${esc(name(w.walker))}</strong> ${w.state === 'paused' ? tr('έκανε μια στάση') : tr('περπατάει τώρα')}</p>
            <p class="live-card__facts">${w.distance_meters ? km(w.distance_meters) + ' km · ' : ''}${tr('από τις')} ${esc(time(w.started_at))}${w.cheer_count ? ` · ${w.cheer_count} cheers` : ''}</p>
            <div class="cheers" role="group" aria-label="${tr('Στείλε cheer')}">
                ${Object.entries(CHEERS).map(([type, [icon, label]]) =>
                    `<button type="button" data-cheer="${type}" ${w.can_cheer ? '' : 'disabled'} aria-label="${label}"><span aria-hidden="true">${icon}</span>${label}</button>`).join('')}
            </div>
            ${w.can_cheer ? '' : `<p class="muted small">${w.my_cheers ? tr('Το cheer σου στάλθηκε.') : ''}</p>`}
            <button type="button" class="live-card__join" data-join>🙋 ${tr('Έρχομαι κι εγώ')}</button>
        </article>`).join('');
    box.querySelectorAll('[data-join]').forEach((b) => b.addEventListener('click', () => {
        const w = walks.find((x) => x.session_id === Number(b.closest('[data-session]').dataset.session));
        if (w) show('pingNew', { to: w.walker });
    }));
    box.querySelectorAll('[data-cheer]').forEach((b) => b.addEventListener('click', async () => {
        const card = b.closest('[data-session]');
        card.querySelectorAll('[data-cheer]').forEach((x) => { x.disabled = true; });
        try {
            await api('/walk-sessions/' + card.dataset.session + '/cheers', { method: 'POST', body: { type: b.dataset.cheer } });
            card.querySelector('.error')?.remove();
            card.querySelector('.cheers').insertAdjacentHTML('afterend', `<p class="muted small">${tr('Στάλθηκε')} ${CHEERS[b.dataset.cheer][0]}</p>`);
            navigator.vibrate?.(30);
        } catch (e) {
            card.querySelector('.error')?.remove();
            card.querySelector('.cheers').insertAdjacentHTML('afterend', `<p class="error small" role="alert">${esc(e.message)}</p>`);
            card.querySelectorAll('[data-cheer]').forEach((x) => { x.disabled = false; });
        }
    }));
}

async function loadTags() {
    try {
        const r = await api('/me/cowalk-tags?status=invited');
        const box = app.querySelector('#tags');
        if (!box || current !== 'home') return;
        box.innerHTML = r.data.map((t) => `
            <article class="invite" data-session="${t.session_id}">
                <p><strong>${esc(name(t.owner))}</strong> ${tr('σε πρόσθεσε ως συνοδοιπόρο σε μια βόλτα.')}</p>
                <p class="muted small">${esc(when(t.started_at))}${t.distance_meters ? ' · ' + km(t.distance_meters) + ' km' : ''}</p>
                <div class="row">
                    <button class="button" data-decision="accept">${tr('Ήμουν κι εγώ')}</button>
                    <button class="button button--quiet" data-decision="decline">${tr('Όχι')}</button>
                </div>
                <p class="muted small">${tr('Αν δεχτείς, η βόλτα εμφανίζεται στη ροή ως κοινή και στο προφίλ σου.')}</p>
            </article>`).join('');
        box.querySelectorAll('[data-decision]').forEach((b) => b.addEventListener('click', async () => {
            const card = b.closest('[data-session]');
            try {
                await api('/walk-sessions/' + card.dataset.session + '/companions/me', { method: 'PUT', body: { decision: b.dataset.decision } });
                card.remove();
                if (b.dataset.decision === 'accept') loadFeed();
            } catch (e) { app.querySelector('#err').textContent = e.message; }
        }));
    } catch { /* the feed still loads */ }
}

async function loadAnnouncement() {
    const box = app.querySelector('#ann');
    if (!box) return;
    try {
        const r = await api('/meta/announcement');
        const a = r.data;
        if (!a || !a.id || current !== 'home') return;
        let dismissed = null;
        try { dismissed = localStorage.getItem('crv_ann_dismissed'); } catch {}
        if (dismissed === String(a.id)) return;
        const tone = ['info', 'promo', 'warn'].includes(a.tone) ? a.tone : 'info';
        box.innerHTML = `<aside class="ann ann--${tone}" role="region">
            <div class="ann__body">
                ${a.title ? `<strong class="ann__title">${esc(a.title)}</strong>` : ''}
                ${a.body ? `<p class="ann__text">${esc(a.body)}</p>` : ''}
            </div>
            <button type="button" class="ann__close" aria-label="${tr('Κλείσιμο')}">×</button>
        </aside>`;
        box.querySelector('.ann__close')?.addEventListener('click', () => {
            try { localStorage.setItem('crv_ann_dismissed', String(a.id)); } catch {}
            box.innerHTML = '';
        });
    } catch { /* announcement is optional */ }
}

/** Draws the route of each walk post in box that has not been drawn yet. */
function drawPostMaps(box, posts) {
    box.querySelectorAll('canvas[data-post]:not([data-drawn])').forEach((c) => {
        const p = posts.find((x) => x.id === Number(c.dataset.post));
        if (!p) return;
        c.dataset.drawn = '1';
        drawLine(c, p.walk.route.polyline_shareable.map(decode), { pins: p.walk.moments.map((m) => m.pin).filter(Boolean) });
    });
}

const AUDIENCE = { ...POST_VISIBILITY, ...CITY_AUDIENCE };
const REACTIONS = { like: ['👍', tr('Μου αρέσει')], kudos: ['🙌', 'Kudos'], fire: ['🔥', tr('Φωτιά')], heart: ['❤️', tr('Καρδιά')] };

/**
 * A post card. opts.full: the post screen's card (every photo, album photos removable by whoever may).
 * Wired by posts.js bindPosts().
 */
function postCard(p, opts = {}) {
    const w = p.walk;
    const photos = postPhotos(p);
    const shown = opts.full ? photos : photos.slice(0, 4);
    const people = w?.companions?.length ? ` ${tr('με')} ${w.companions.map((c) => `<button type="button" class="post__with" data-person="${c.id}">${esc(name(c))}</button>`).join(', ')}` : '';
    // Co-walk album photos: the post's owner, or whoever added the photo, can take it out on the post screen.
    const removable = (m) => opts.full && opts.me && p.type === 'co_walk' && p.media.includes(m)
        && (p.is_mine || (m.added_by ?? p.author.id) === opts.me);
    const comments = p.comment_count === 0 ? tr('Σχόλιο') : p.comment_count === 1 ? tr('1 σχόλιο') : tr('{n} σχόλια', { n: p.comment_count });
    return `<article class="post post--more" data-post-id="${p.id}">
        <button type="button" class="post__more" data-more aria-label="${tr('Επιλογές ανάρτησης')}">⋯</button>
        <header>${avatar(p.author, 'mini-avatar')}<div><button type="button" class="post__who" data-author><strong>${esc(name(p.author))}</strong></button>${people}${p.club ? ` <span class="muted small">· <button type="button" class="post__club" data-club-of>${esc(p.club.name)}</button></span>` : ''}${p.type === 'club_announcement' ? ` <span class="tag">📣 ${tr('Ανακοίνωση')}</span>` : ''}
            <span class="muted small"> · ${esc(ago(p.created_at))}${p.edited ? ' · ' + tr('επεξεργάστηκε') : ''}${p.is_mine && AUDIENCE[p.visibility] ? ' · ' + esc(p.type === 'walk_recap' && p.visibility === 'private' ? tr('Μόνο όσοι ήρθαν') : AUDIENCE[p.visibility]) : ''}</span></div></header>
        ${postTags(p)}
        ${p.type === 'achievement' && p.achievement ? achievementBlock(p.achievement) : ''}
        ${p.text ? `<p class="post__text" ${opts.full ? '' : 'data-open'}>${textHtml(p.text, p.mentions)}</p>` : ''}
        ${pollBlock(p)}
        ${recapBlock(p)}
        ${p.walk_event ? `<button type="button" class="post__event" data-event-of>
            <strong>🚶 ${esc(p.walk_event.title)}</strong>
            <span class="muted small">${esc(when(p.walk_event.starts_at))}</span>
            <span class="muted small">📍 ${esc(p.walk_event.meeting_point_label)} · ${p.walk_event.participant_count === 1 ? tr('1 συμμετέχει') : tr('{n} συμμετέχουν', { n: p.walk_event.participant_count })}</span>
            ${WALK_STATE[p.walk_event.phase] ? `<span class="tag">${WALK_STATE[p.walk_event.phase]}</span>` : ''}
        </button>` : p.type === 'walk_invitation' ? `<p class="muted small">${tr('Η ομαδική βόλτα δεν είναι πια διαθέσιμη.')}</p>` : ''}
        ${w ? `
            ${w.route.polyline_shareable.length ? `<canvas class="post__map" data-post="${p.id}" ${opts.full ? '' : 'data-open'} width="800" height="440" aria-label="${tr('Η διαδρομή')}"></canvas>` : ''}
            <div class="post__stats">
                <span><strong>${km(w.distance_meters)}</strong> km</span>
                <span><strong>${clock(w.duration_seconds * 1000)}</strong></span>
                ${w.vibe_tag ? `<span>${VIBES[w.vibe_tag][0]} ${esc(VIBES[w.vibe_tag][1])}</span>` : ''}
                ${w.cheer_count ? `<span>👏 ${w.cheer_count}</span>` : ''}
            </div>
            ${w.route.title ? `<p class="small"><strong>${esc(w.route.title)}</strong></p>` : ''}
            ${(w.moments || []).filter((m) => m.caption).slice(0, opts.full ? 50 : 2).map((m) => `<p class="small muted">${m.vibe_tag ? VIBES[m.vibe_tag][0] + ' ' : ''}${esc(m.caption)}</p>`).join('')}` : ''}
        ${shown.length ? `<div class="thumbs thumbs--${Math.min(shown.length, 4)}${opts.full ? ' thumbs--all' : ''}">${shown.map((m, i) => `<span class="thumb">
            <img src="${esc(mediaUrl(shown.length === 1 ? m.url || m.thumb_url : m.thumb_url))}" alt="" loading="lazy" data-photo="${i}">
            ${i === 3 && !opts.full && photos.length > 4 ? `<span class="thumb__more" aria-hidden="true">+${photos.length - 4}</span>` : ''}
            ${removable(m) ? `<button type="button" class="thumb__x" data-unphoto="${m.id}" aria-label="${tr('Αφαίρεση φωτογραφίας')}">×</button>` : ''}
        </span>`).join('')}</div>` : ''}
        <div class="reacts" role="group" aria-label="${tr('Αντιδράσεις')}">
            ${Object.entries(REACTIONS).map(([t, [icon, label]]) => {
                const n = p.reactions?.[t] || 0;
                return `<button type="button" data-react="${t}" aria-pressed="${p.my_reaction === t}" title="${esc(label)}" aria-label="${esc(label)}${n ? ' ' + n : ''}"><span aria-hidden="true">${icon}</span>${n ? ` <b>${n}</b>` : ''}</button>`;
            }).join('')}
        </div>
        ${reactedLine(p)}
        ${lastComments(p, opts.full)}
        <div class="post__actions">
            <button type="button" data-comments>💬 ${comments}</button>
            <button type="button" data-save aria-pressed="${!!p.saved}">${p.saved ? '🔖 ' + tr('Αποθηκεύτηκε') : '🔖 ' + tr('Αποθήκευση')}</button>
        </div>
    </article>`;
}

/** Signed media URLs carry the server's own host; on the emulator that is the host machine, i.e. the API host. */
function mediaUrl(u) {
    if (!u) return '';
    try {
        const url = new URL(u), apiOrigin = new URL(store.api).origin;
        if (['localhost', '127.0.0.1'].includes(url.hostname) && new URL(apiOrigin).hostname !== url.hostname) {
            return apiOrigin + url.pathname + url.search;
        }
    } catch { /* leave it */ }
    return u;
}

// ------------------------------------------------------------------ recorder

let live = { state: 'idle', elapsedMs: 0, distanceMeters: 0, points: 0 };
let liveAt = Date.now();
/** Whether a walk is being recorded, or is paused. */
const walking = () => live.state === 'recording' || live.state === 'paused';

/** The most people who can follow one walk (LiveLocationService::MAX_VIEWERS). */
const MAX_VIEWERS = 10;
/** The walk whose safety check-in is already set, with the names left out: { session, missing }. */
const SAFETY_APPLIED = 'crv.safetyApplied';

/**
 * The safety check-in of the walk under way. state: 'waiting' (not on the server yet, tried again by itself),
 * 'failed' (nobody sees the walk) or ''. missing: the names of the chosen people who do not see it.
 */
let safety = { session: null };

/**
 * Shares a new walk with the people of the safety check-in, once. It is never set twice: after a restart of the
 * app during the walk, whatever the walker changed by hand stays, and only who sees it now is read again.
 */
async function applySafetyPreset(s) {
    if ((s.state !== 'recording' && s.state !== 'paused') || !s.clientSessionId) return;
    if (safety.session !== s.clientSessionId) {
        clearTimeout(safety.retry);
        safety = { session: s.clientSessionId, state: '', missing: [], done: false, busy: false, retry: null };
    }
    const run = safety;
    if (run.done || run.busy || run.retry) return;
    let applied = null;
    try { applied = JSON.parse(localStorage.getItem(SAFETY_APPLIED)); } catch { /* set again */ }
    if (applied?.session !== run.session) applied = null;
    const chosen = store.safetyPreset && !applied ? store.safetyBuddies : [];
    const people = chosen.slice(0, MAX_VIEWERS);
    if (!s.serverId) {
        if (people.length) run.state = 'waiting';
        return;
    }
    run.busy = true;
    try {
        const r = (await api('/walk-sessions/' + s.serverId + '/live-location',
            people.length ? { method: 'PUT', body: { viewer_ids: people.map((p) => p.id) } } : {})).data;
        if (run.done) return; // changed by hand meanwhile
        const out = new Set(r.skipped_ids || []);
        run.missing = applied ? applied.missing || [] : chosen.filter((p) => out.has(p.id) || !people.includes(p)).map((p) => p.name);
        run.state = '';
        run.done = true;
        if (people.length) localStorage.setItem(SAFETY_APPLIED, JSON.stringify({ session: run.session, missing: run.missing }));
        seenBy(s.serverId, r.viewers);
    } catch (e) {
        if (run.done) return;
        if (e.status === 0 || e.status === 429 || e.status >= 500) {
            if (people.length) run.state = 'waiting';
            run.retry = setTimeout(() => { run.retry = null; if (safety === run) applySafetyPreset(live); }, e.status === 429 ? 300000 : 30000);
        } else {
            // Refused: none of them is a buddy any more, or the server has closed the walk.
            run.done = true;
            run.state = people.length ? 'failed' : '';
            run.missing = chosen.map((p) => p.name);
            run.why = e.status === 422 ? '' : e.message;
        }
    } finally {
        run.busy = false;
        if (safety === run && current === 'record') renderRecorder();
    }
}

/** The walker chose by hand who sees this walk: that stands, and the check-in has nothing more to say. */
function safetyByHand() {
    clearTimeout(safety.retry);
    Object.assign(safety, { state: '', missing: [], done: true, retry: null });
    localStorage.setItem(SAFETY_APPLIED, JSON.stringify({ session: safety.session, missing: [] }));
    if (current === 'record') renderRecorder();
}

/** What the safety check-in could not do: a walker who counts on it must know that someone does not see them. */
function safetyNote(s) {
    if (safety.session !== s.clientSessionId || (!safety.state && !safety.missing.length)) return '';
    const known = safety.missing.filter(Boolean);
    const names = known.length === safety.missing.length ? known.join(', ') : '';
    const text = safety.state === 'waiting'
        ? tr('Κανείς δεν σε βλέπει ακόμη. Η κοινοποίηση ξεκινά μόνη της μόλις υπάρξει σύνδεση.')
        : safety.why ? safety.why
        : names ? tr('Δεν σε βλέπουν: {names}. Ίσως δεν είστε πια Walking Buddies.', { names })
            : tr('Δεν σε βλέπουν {n} από όσους διάλεξες. Ίσως δεν είστε πια Walking Buddies.', { n: safety.missing.length });
    return `<div class="notice" role="status"><strong>🛡️ ${safety.state ? tr('Κανείς δεν βλέπει πού είσαι') : tr('Δεν σε βλέπουν όλοι')}</strong>
        <p class="small">${esc(text)}</p>
        ${safety.state === 'waiting' ? '' : `<div class="row"><button type="button" class="button button--quiet" data-share-live>${tr('Διάλεξε ποιοι σε βλέπουν')}</button></div>`}</div>`;
}

function setLive(s) {
    live = { ...live, ...s };
    liveAt = Date.now();
    applySafetyPreset(live);
    followTick(live);
    // A tour's stops: the recorder's last fix, asked for only while a tour is on.
    tourTick(live, () => (Recorder ? Recorder.status().then((x) => x.lastFix || null) : Promise.resolve(null)));
    if (current === 'record') renderRecorder(true);
}

let cheers = { count: 0, recent: [], sessionId: null };

function viewRecord() {
    renderRecorder();
    Recorder?.status().then(setLive);
    const t = setInterval(() => { if (live.state === 'recording') renderClock(); }, 1000);
    // Cheers arrive on the server; while the walk is open, look every 20 s and buzz when a new one lands.
    // Deliberately not paused by backgrounded(): the phone is likely locked, in a pocket, mid-walk, and the
    // buzz is the point of this one poller.
    let poll = null;
    const pollCheers = async () => {
        const id = live.serverId;
        if (id && (live.state === 'recording' || live.state === 'paused')) {
            try {
                const w = (await api('/walk-sessions/' + id)).data;
                if (cheers.sessionId !== id) cheers = { count: w.cheer_count, recent: w.cheers || [], sessionId: id };
                else if (w.cheer_count > cheers.count) {
                    navigator.vibrate?.([60, 80, 60]);
                    cheers = { count: w.cheer_count, recent: w.cheers || [], sessionId: id, fresh: true };
                }
                renderCheers();
            } catch { /* offline: try again later */ }
        }
        if (current === 'record') poll = setTimeout(pollCheers, 20000);
    };
    pollCheers();
    onLeave(() => { clearInterval(t); clearTimeout(poll); });
}

function renderCheers() {
    const box = app.querySelector('#cheers');
    if (!box) return;
    if (!cheers.count) { box.innerHTML = ''; return; }
    const last = cheers.recent[0];
    box.innerHTML = `<p class="cheer-toast ${cheers.fresh ? 'cheer-toast--fresh' : ''}">
        <span class="cheer-toast__icon" aria-hidden="true">${last ? CHEERS[last.type][0] : '👏'}</span>
        <span>${last ? `<strong>${esc(name(last.sender))}</strong> ${tr('σου έστειλε cheer')}` : 'Cheers'} ${tr('· σύνολο')} ${cheers.count}</span></p>`;
    cheers.fresh = false;
}

function renderClock() {
    const el = app.querySelector('[data-clock]');
    if (el) el.textContent = clock(live.elapsedMs + (live.state === 'recording' ? Date.now() - liveAt : 0));
}

/** Whether "Make it a game" is open; the screen is redrawn often, and it stays as the person left it. */
let gameOpen = false;
let watchers = { at: 0, list: [] };

/** What to say over the Start button, by the time of day. */
function niceTime() {
    const h = new Date().getHours();
    return h >= 5 && h < 12 ? tr('Ωραίο πρωί για βόλτα') : h >= 12 && h < 17 ? tr('Ωραία μέρα για βόλτα')
        : h >= 17 && h < 20 ? tr('Ωραίο απόγευμα για βόλτα') : tr('Ωραία βραδιά για βόλτα');
}

/** The Walk tab before a walk: one big Start, who will see you, and everything playful folded in one row. */
function idleHtml(s) {
    const people = store.safetyPreset ? store.safetyBuddies : [];
    const names = people.map((p) => p.name).filter(Boolean);
    return `
        <header class="go__head"><h1>${niceTime()}</h1></header>
        ${hint('record')}
        ${tourBanner(false) || followBanner(false)}
        <div class="go">
            <button type="button" class="go__start" data-act="start">${ICON.steps}<span>${tr('Ξεκίνα')}</span></button>
            <span class="go__faces" id="faces" aria-hidden="true"></span>
        </div>
        <p class="error" id="err" role="alert"></p>
        <div id="result"></div>
        <button type="button" class="go__who" data-safety-pick>${people.length
            ? esc(tr('Θα σε βλέπουν: {names}', { names: names.length ? names.slice(0, 3).join(', ') + (names.length > 3 ? ' +' + (names.length - 3) : '') : String(people.length) }))
            : tr('Κανείς δεν θα βλέπει πού είσαι')}<span>${people.length ? tr('Αλλαγή') : tr('Διάλεξε άτομα')}</span></button>
        <div class="pills">
            <label class="pill"><input type="checkbox" data-safety ${store.safetyPreset ? 'checked' : ''}>${ICON.shield}
                <span><strong>${tr('Ασφάλεια')}</strong><span>${people.length ? (people.length === 1 ? tr('1 άτομο') : tr('{n} άτομα', { n: people.length })) : tr('Live τοποθεσία')}</span></span></label>
            <label class="pill"><input type="checkbox" data-live ${store.liveCheers ? 'checked' : ''}>${ICON.heart}
                <span><strong>Cheers</strong><span>${tr('Χωρίς τοποθεσία')}</span></span></label>
        </div>
        <details class="game" data-game ${gameOpen ? 'open' : ''}>
            <summary><span><strong>${tr('Κάν’ το παιχνίδι')}</strong><span>${tr('Αποστολές, σεντούκια, προπονητής, κόντρα')}</span></span>${ICON.down}</summary>
            ${missionSlot()}
            ${chestSlot()}
            ${coachButton()}
            ${ghostButton()}
        </details>
        <details class="privacy"><summary>${tr('Η αρχή και το τέλος δεν φαίνονται ποτέ σε άλλους')}</summary>
            <p>${platform === 'ios'
                ? tr('Η διαδρομή καταγράφεται μόνο όσο τρέχει η βόλτα· με την οθόνη κλειστή, το iPhone δείχνει την ένδειξη τοποθεσίας. Η αρχή και το τέλος της, και οι ζώνες απορρήτου σου, δεν εμφανίζονται ποτέ σε άλλους.')
                : tr('Η διαδρομή καταγράφεται μόνο όσο τρέχει η βόλτα, με ορατή ειδοποίηση. Η αρχή και το τέλος της, και οι ζώνες απορρήτου σου, δεν εμφανίζονται ποτέ σε άλλους.')}</p>
            <p>${tr('Με τα Cheers, οι Walking Buddies σου μαθαίνουν ότι περπατάς (μόνο απόσταση). Με την Ασφάλεια, όσοι διάλεξες βλέπουν πού είσαι.')}</p></details>
        ${s.pending ? `<p class="sync"><span>${syncLabel(s)}</span><span>${s.pending} ${tr('σε αναμονή')}</span></p>` : ''}`;
}

/** The faces of the people who will see the walk, on the ring around Start. */
async function bindIdle() {
    app.querySelector('[data-game]').addEventListener('toggle', (e) => { gameOpen = e.target.open; });
    const chosen = new Set(store.safetyPreset ? store.safetyBuddies.map((p) => p.id) : []);
    if (!chosen.size) return;
    if (Date.now() - watchers.at > 300000) {
        watchers = { at: Date.now(), list: await buddies().catch(() => []) };
    }
    const box = app.querySelector('#faces');
    if (box) box.innerHTML = watchers.list.filter((u) => chosen.has(u.id)).slice(0, 3).map((u) => avatar(u, 'mini-avatar')).join('');
}

/** The Walk tab during a walk: the distance, pause and end right under it, then everything else. */
function activeHtml(s) {
    const paceNow = s.distanceMeters > 50 ? (s.elapsedMs / 1000) / (s.distanceMeters / 1000) : null;
    return `
        <section class="recorder">
            <div class="dial ${s.state === 'paused' ? 'dial--paused' : ''}">
                <p class="state state--${esc(s.state)}"><i></i>${s.state === 'recording' ? tr('Καταγραφή') : tr('Παύση')}</p>
                <p class="dial__distance" data-now>${km(s.distanceMeters || 0)}<small>km</small></p>
                <div class="dial__facts">
                    <div><strong data-clock data-now>${clock(s.elapsedMs || 0)}</strong><span>${tr('χρόνος')}</span></div>
                    <div><strong data-now>${pace(paceNow)}</strong><span>${tr('ρυθμός /km')}</span></div>
                </div>
                <svg viewBox="0 0 400 70" preserveAspectRatio="none" aria-hidden="true">
                    <path d="M0 52 C 60 52, 80 22, 140 30 S 230 60, 290 38 S 370 14, 400 20" fill="none" stroke="${s.state === 'recording' ? '#F0407F' : 'rgba(255,255,255,0.22)'}" stroke-width="6" stroke-linecap="round"/>
                </svg>
            </div>
            ${watchBanner(s)}
            ${safetyNote(s)}
            <div class="controls">
                ${s.state === 'recording'
                    ? `<button class="button button--quiet" data-act="pause">${tr('⏸ Παύση')}</button>`
                    : `<button class="button button--quiet" data-act="resume">${tr('▶ Συνέχεια')}</button>`}
                <button class="button button--route" data-act="finish">${tr('Τέλος')}</button>
            </div>
            <p class="error" id="err" role="alert"></p>
            <div id="result"></div>
            <div id="cheers" aria-live="polite"></div>
            <div class="during">
                <button class="button button--moment" data-moment>${tr('＋ Στιγμή της βόλτας')}</button>
                <button class="button button--quiet" data-share-live>${esc(liveShareLabel(s.serverId))}</button>
            </div>
            <div data-now>${ghostLive(s)}</div>
            ${chestSlot()}
            ${walkMapSlot()}
            <label class="switch"><input type="checkbox" data-live ${s.liveCheers ? 'checked' : ''}>
                <span>${tr('Οι Walking Buddies μου βλέπουν ότι περπατάω και μου στέλνουν cheers')}</span></label>
            ${coachButton()}
            ${missionSlot()}
            ${tourBanner(true)}
            ${followBanner(true)}
            <p class="sync" data-now><span>${syncLabel(s)}</span><span>${s.pending ? s.pending + (' ' + tr('σε αναμονή')) : `${s.points || 0} ${tr('σημεία GPS')}`}</span></p>
            <button class="button button--danger wide" data-act="cancel">${tr('Ακύρωση βόλτας')}</button>
        </section>`;
}

const NO_WALKS = web ? tr('Δεν έχεις καταγράψει ακόμη βόλτα. Οι βόλτες καταγράφονται με την εφαρμογή στο κινητό.')
    : tr('Δεν έχεις καταγράψει ακόμη βόλτα. Πάτα «Βόλτα» για να ξεκινήσεις.');

/** In the browser a route cannot be walked: says where it can. */
export function walkOnPhone() {
    sheet(`<h2>${tr('Περπάτησέ την με το κινητό')}</h2>
        <p>${tr('Η βόλτα καταγράφεται με την εφαρμογή. Άνοιξε εκεί την ίδια διαδρομή, με τον ίδιο λογαριασμό, και πάτα «Περπάτησέ την».')}</p>
        <div class="row"><a class="button button--route" href="${esc(web.play)}" target="_blank" rel="noopener">${tr('Η εφαρμογή στο Google Play')}</a>
            <button type="button" class="button button--quiet" data-close>${tr('Κλείσιμο')}</button></div>`);
}

/** The Walk tab where walks are not recorded: in the browser. */
function recordElsewhere() {
    app.innerHTML = `<header class="go__head"><h1>${tr('Βόλτα')}</h1></header>
        <p class="notice">${tr('Η βόλτα καταγράφεται με την εφαρμογή στο κινητό. Από εδώ σχεδιάζεις διαδρομές και βλέπεις τις βόλτες που έκανες.')}</p>
        <div class="stack-buttons" style="margin-top:1.2rem">
            <button type="button" class="button button--route" data-to="planner">${tr('Σχεδίασε διαδρομή')}</button>
            <button type="button" class="button button--quiet" data-to="walks">${tr('Οι βόλτες μου')}</button>
            ${web ? `<a class="button button--quiet" href="${esc(web.play)}" target="_blank" rel="noopener">${tr('Η εφαρμογή στο Google Play')}</a>` : ''}
        </div>`;
    app.querySelectorAll('[data-to]').forEach((b) => b.addEventListener('click', () => show(b.dataset.to)));
}

/** The Walk screen as it was last drawn: its first element, and its page without the parts marked data-now. */
let drawn = { root: null, shape: '' };

/**
 * update: only news from the recorder (a new fix every few seconds). As long as the page has the same parts, only the
 * numbers marked data-now are written again, so nothing jumps, closes or loses a tap while the walk goes on.
 */
function renderRecorder(update = false) {
    if (!native) return recordElsewhere();
    const s = live;
    const active = s.state === 'recording' || s.state === 'paused';
    const next = document.createElement('template');
    next.innerHTML = active ? activeHtml(s) : idleHtml(s);
    const values = [...next.content.querySelectorAll('[data-now]')].map((el) => {
        const value = el.innerHTML;
        el.innerHTML = '';
        return value;
    });
    const shape = (s.clientSessionId || '') + next.innerHTML;
    const same = update && shape === drawn.shape && drawn.root?.isConnected;
    if (!same) app.replaceChildren(next.content);
    app.querySelectorAll('[data-now]').forEach((el, i) => { if (el.innerHTML !== values[i]) el.innerHTML = values[i]; });
    if (same) return;
    drawn = { root: app.firstElementChild, shape };
    app.querySelectorAll('[data-act]').forEach((b) => b.addEventListener('click', () => act(b.dataset.act)));
    app.querySelector('[data-watch="finish"]')?.addEventListener('click', () => act('finish', { at: live.stillSince }));
    app.querySelector('[data-watch="keep"]')?.addEventListener('click', async () => {
        await Recorder.keepWalking().catch(() => {});
        live.watch = null;
        renderRecorder();
    });
    app.querySelector('[data-moment]')?.addEventListener('click', () => momentSheet({ sessionId: live.serverId, live: true }));
    app.querySelector('[data-live]')?.addEventListener('change', (e) => toggleLive(e.target));
    app.querySelector('[data-safety]')?.addEventListener('change', (e) => {
        if (e.target.checked && !store.safetyBuddies.length) {
            e.target.checked = false;
            safetyPresetSheet();
            return;
        }
        store.safetyPreset = e.target.checked;
        renderRecorder();
    });
    app.querySelector('[data-safety-pick]')?.addEventListener('click', () => safetyPresetSheet());
    app.querySelectorAll('[data-share-live]').forEach((b) => b.addEventListener('click', () => liveShareSheet(live.serverId, safetyByHand)));
    mountChests(active, s.clientSessionId);
    if (active) mountWalkMap(app, s, () => { if (current === 'record') renderRecorder(); });
    app.querySelector('[data-coach]')?.addEventListener('click', () => coachSheet(() => { if (current === 'record') renderRecorder(); }));
    mountPlay(() => { if (current === 'record') renderRecorder(); });
    bindFollow(app, () => renderRecorder());
    bindTour(app, () => renderRecorder());
    if (active) renderCheers();
    if (!active) bindIdle();
    if (lastResult) renderResult(lastResult);
}

/**
 * The phone's own "Still walking?" and "In a vehicle?" (WalkWatch in the recorder), with the same buttons as its
 * notification. Ending from here ends the walk where the walker stopped.
 */
function watchBanner(s) {
    if (s.watch === 'still') {
        const minutes = s.stillSince ? Math.max(1, Math.round((Date.now() - s.stillSince) / 60000)) : 15;
        return `<div class="notice watch" role="status"><strong>🧍 ${tr('Περπατάς ακόμα;')}</strong>
            <p class="small" data-now>${tr('Δεν έχεις κουνηθεί εδώ και {n} λεπτά. Αν η βόλτα τελείωσε, κλείσ’ την: θα τελειώσει εκεί που σταμάτησες.', { n: minutes })}</p>
            <div class="row"><button class="button button--route" data-watch="finish">${tr('Τέλος βόλτας')}</button>
                <button class="button button--quiet" data-watch="keep">${tr('Συνεχίζω')}</button></div></div>`;
    }
    if (s.watch === 'vehicle') {
        return `<div class="notice watch" role="status"><strong>🚗 ${tr('Κινείσαι με όχημα;')}</strong>
            <p class="small">${tr('Ό,τι διανύεις πιο γρήγορα από περπάτημα δεν μετράει στη βόλτα. Αν μπήκες σε αμάξι ή λεωφορείο, βάλ’ την σε παύση.')}</p>
            <div class="row"><button class="button button--quiet" data-act="pause">${tr('⏸ Παύση')}</button>
                <button class="button button--route" data-act="finish">${tr('Τέλος')}</button></div></div>`;
    }
    return '';
}

async function toggleLive(input) {
    const on = input.checked;
    store.liveCheers = on;
    if (live.state !== 'recording' && live.state !== 'paused') return;
    const err = app.querySelector('#err');
    try {
        const r = await Recorder.setLiveCheers({ enabled: on });
        // Not on the server yet (offline start): the create call will carry the choice.
        if (r.serverId) await api('/walk-sessions/' + r.serverId, { method: 'PATCH', body: { live_cheers_enabled: on } });
        live.liveCheers = on;
    } catch (e) {
        input.checked = !on;
        await Recorder.setLiveCheers({ enabled: !on }).catch(() => {});
        err.textContent = e.code === 'CHEERS_DISABLED' ? tr('Έχεις κλείσει τα cheers. Τα ανοίγεις από το Προφίλ, στις Ρυθμίσεις.') : e.message;
    }
}

async function safetyPresetSheet() {
    const el = sheet(`<h2>🛡️ ${tr('Έλεγχος ασφαλείας')}</h2>
        <p class="muted small">${tr('Διάλεξε ποιοι Walking Buddies θα βλέπουν αυτόματα το σημείο σου όταν ξεκινάς βόλτα.')}</p>
        <div id="safety-who"><p class="muted small">${tr('Φόρτωση…')}</p></div>
        <p class="error" role="alert"></p>
        <div class="row"><button class="button button--route" data-save>${tr('Αποθήκευση')}</button>
            <button class="button button--quiet" data-close>${tr('Άκυρο')}</button></div>`);
    const out = el.querySelector('.error');
    try {
        const people = await buddies();
        const saved = new Set(store.safetyBuddies.map((p) => p.id));
        el.querySelector('#safety-who').innerHTML = people.length
            ? `<div class="picker">${people.map((u) => `<label class="check"><input type="checkbox" name="sv" value="${u.id}" ${saved.has(u.id) ? 'checked' : ''}><span>${esc(name(u))}</span></label>`).join('')}</div>`
            : `<p class="notice">${tr('Μόνο Walking Buddies (ακολουθείτε ο ένας τον άλλον) μπορούν να δουν πού περπατάς.')}</p>`;
    } catch (e) {
        out.textContent = e.message;
        return;
    }
    el.querySelector('[data-save]').addEventListener('click', () => {
        const picked = [...el.querySelectorAll('input[name=sv]:checked')].map((i) => ({ id: Number(i.value), name: i.closest('label').textContent.trim() }));
        if (picked.length > MAX_VIEWERS) {
            out.textContent = tr('Έως {n} άτομα.', { n: MAX_VIEWERS });
            return;
        }
        store.safetyBuddies = picked;
        store.safetyPreset = picked.length > 0;
        el.remove();
        if (current === 'record') renderRecorder();
    });
}

function syncLabel(s) {
    return ({ ok: tr('Συγχρονισμένο'), offline: tr('Χωρίς σύνδεση: αποθηκεύεται στο κινητό'), auth_required: tr('Ανανέωση σύνδεσης…'), error: tr('Θα ξαναδοκιμάσει'), not_configured: '' })[s.sync] ?? '';
}

let lastResult = null;

async function act(what, opts = {}) {
    const err = app.querySelector('#err');
    err.textContent = '';
    try {
        if (what === 'start') {
            let perm = await Recorder.checkPermissions();
            if (perm.location !== 'granted') perm = await Recorder.requestPermissions({ permissions: ['location', 'notifications'] });
            if (perm.location !== 'granted') {
                err.textContent = tr('Χρειάζεται άδεια τοποθεσίας για την καταγραφή.');
                return;
            }
            // Steps (anti-cheat) are asked once; the walk records the same without them.
            if (perm.activity === 'prompt' && !localStorage.getItem('crv.askedSteps')) {
                localStorage.setItem('crv.askedSteps', '1');
                await Recorder.requestPermissions({ permissions: ['activity'] }).catch(() => {});
            }
            hintDone('record'); // it was about the questions just answered
            lastResult = null;
            cheers = { count: 0, recent: [], sessionId: null };
            seenBy(null, []);
            // The coach's phrases in today's language and the locked cards as they are now.
            await syncCoach(true);
            await Recorder.start({ liveCheers: !!app.querySelector('[data-live]')?.checked });
        } else if (what === 'finish') {
            if (!(await confirmSheet({ title: tr('Τέλος βόλτας;'), yes: tr('Τέλος'), no: tr('Συνεχίζω') }))) return;
            // Read the previous id first: the native side may sync the finish before finish() even resolves.
            const before = (await Recorder.status()).lastFinishedServerId;
            await Recorder.finish(opts.at ? { at: opts.at } : {});
            // The race lasts one walk: its result is told with this walk's, then it is off.
            lastResult = { state: 'sending', ghost: ghost() };
            setGhost(null);
            awaitProcessed(before);
        } else if (what === 'cancel') {
            if (!(await confirmSheet({ title: tr('Να ακυρωθεί η βόλτα;'), text: tr('Η διαδρομή θα διαγραφεί.'), yes: tr('Ακύρωση βόλτας'), no: tr('Όχι'), danger: true }))) return;
            await Recorder.cancel();
        } else {
            await Recorder[what]();
        }
        setLive(await Recorder.status());
    } catch (e) {
        err.textContent = e.code === 'PERMISSION' ? tr('Χρειάζεται άδεια τοποθεσίας.') : e.message;
    }
}

let waiting = 0; // which finished walk is being waited for: a newer one takes over
/**
 * After finish: wait for the phone to send everything, then for the server's worker. It goes on when the person
 * looks at another tab: the Walk tab shows how it ended whenever they come back to it.
 */
async function awaitProcessed(before) {
    const mine = ++waiting;
    const alive = () => mine === waiting && !!lastResult;
    for (let i = 0; i < 90 && alive(); i++) {
        const r = await Recorder.syncNow().catch(() => null);
        if (!alive()) return;
        const id = r?.lastFinishedServerId;
        if (id && id !== before) {
            lastResult = { ...lastResult, state: 'processing', id };
            renderResult(lastResult);
            try {
                const w = (await api('/walk-sessions/' + id)).data;
                if (!alive()) return;
                if (w.status !== 'processing') {
                    forgetMe(); // the level may have changed
                    lastResult = { ...lastResult, state: 'done', walk: w };
                    renderResult(lastResult);
                    // Badges the walk unlocked (the worker checks them while processing it).
                    setTimeout(() => { if (current === 'record') celebrate(); }, 1500);
                    return;
                }
            } catch { /* retry */ }
        } else if (r?.result === 'offline') {
            lastResult = { ...lastResult, state: 'offline' };
            renderResult(lastResult);
        }
        await new Promise((ok) => setTimeout(ok, 2000));
    }
    if (alive() && lastResult.state !== 'done' && lastResult.state !== 'offline') {
        lastResult = { ...lastResult, state: 'later' };
        renderResult(lastResult);
    }
}

function renderResult(r) {
    const box = app.querySelector('#result');
    if (!box) return;
    if (r.state === 'done') {
        const w = r.walk;
        const flag = VALIDATION[w.validation_status];
        box.innerHTML = `<div class="notice"><strong>${km(w.distance_meters)} ${tr('km σε')} ${clock(w.active_duration_seconds * 1000)}</strong>
            ${flag ? `<p class="muted small">${esc(flag)}${tr(': η βόλτα μένει ιδιωτική.')}</p>` : `<p class="muted small">${tr('Στη διαδρομή προσθέτεις συνοδοιπόρους, τη μοιράζεσαι ή φτιάχνεις Story Card.')}</p>`}
            ${vehicleNote(w)}
            ${flag ? '' : ghostResult(w, r.ghost)}
            ${flag ? '' : `<p style="margin-top:0.6rem">${tr('Μπράβο! Θες να μοιραστείς μια στιγμή με την πόλη σου;')}</p>`}
            <div class="row">${flag ? '' : `<button class="button button--route" data-moment>${tr('Γράψε κάτι')}</button>`}
                <button class="button button--quiet" data-open="${w.id}">${tr('Δες τη διαδρομή')}</button></div>
            ${flag ? '' : `<p class="muted small">${tr('Στην ανάρτηση μπαίνουν μόνο τα χιλιόμετρα και ο χρόνος, όχι από πού πέρασες.')}</p>`}</div>`;
        box.querySelector('[data-open]').addEventListener('click', () => show('walk', w.id));
        box.querySelector('[data-moment]')?.addEventListener('click', () => show('compose', {
            text: tr('🚶 {km} km σε {time}', { km: km(w.distance_meters), time: minutes(w.active_duration_seconds) }), audience: 'city',
        }));
        // The walk may have done today's mission while it was processed.
        if (!r.missionChecked) {
            r.missionChecked = true;
            setTimeout(() => { if (current === 'record') mission(app.querySelector('#mission'), true); }, 3000);
        }
    } else {
        const text = {
            offline: tr('Η βόλτα αποθηκεύτηκε στο κινητό και θα σταλεί μόλις υπάρξει σύνδεση.'),
            later: tr('Η επεξεργασία αργεί. Η βόλτα θα εμφανιστεί στις «Οι βόλτες μου» μόλις ολοκληρωθεί.'),
        }[r.state] ?? tr('Επεξεργασία της διαδρομής…');
        box.innerHTML = `<p class="notice">${text}</p>`;
    }
}

// ------------------------------------------------------------------ my walks

async function viewWalks() {
    const head = `<button class="back" data-back>${tr('‹ Πίσω')}</button><h1>${tr('Οι βόλτες μου')}</h1>`;
    app.innerHTML = `${head}<p class="muted" style="margin-top:1rem">${tr('Φόρτωση…')}</p>`;
    const bindHead = () => app.querySelector('[data-back]').addEventListener('click', () => goBack('profile'));
    bindHead();
    try {
        const r = await api('/walk-sessions?limit=50');
        if (current !== 'walks') return;
        app.innerHTML = `${head}${r.data.length ? '' : `<p class="notice">${NO_WALKS}</p>`}${walkRows(r.data)}`;
        bindHead();
        bindWalkRows();
    } catch (e) {
        if (current !== 'walks') return;
        app.innerHTML = `${head}<p class="error" style="margin-top:1rem">${esc(e.message)}</p>`;
        bindHead();
    }
}

async function viewWalk(id) {
    const head = `<button class="back" data-back>${tr('‹ Πίσω')}</button>`;
    const bindHead = () => app.querySelector('[data-back]').addEventListener('click', () => goBack('profile'));
    app.innerHTML = `${head}<p class="muted" style="margin-top:1rem">${tr('Φόρτωση…')}</p>`;
    bindHead();
    let w, moments = [], companions = [], together = [];
    try {
        w = (await api('/walk-sessions/' + id)).data;
        if (w.route) {
            [moments, companions] = await Promise.all([
                api('/walk-sessions/' + id + '/moments').then((r) => r.data).catch(() => []),
                api('/walk-sessions/' + id + '/companions').then((r) => r.data).catch(() => []),
            ]);
        }
        if (w.status === 'completed' && w.validation_status === 'valid') {
            together = await api('/walk-sessions/' + id + '/together').then((r) => r.data).catch(() => []);
        }
    } catch (e) {
        if (current !== 'walk') return;
        app.innerHTML = `${head}<p class="notice">${esc(e.message)}</p>`;
        bindHead();
        return;
    }
    if (current !== 'walk') return;
    const route = w.route;
    const valid = w.status === 'completed' && w.validation_status === 'valid';
    const shareable = valid && route && route.polyline_shareable.length > 0;
    const published = route && route.visibility !== 'private';
    app.innerHTML = `
        <button class="back" data-back>${tr('‹ Πίσω')}</button>
        <h1>${esc(route?.title || tr('Βόλτα'))}</h1>
        <p class="muted">${esc(when(w.started_at))}${w.city ? ' · ' + esc(cityName(w.city)) : ''}</p>
        ${route ? `<div class="lmap-wrap"><div id="lmap" class="lmap lmap--small" aria-label="${tr('Χάρτης διαδρομής')}"></div></div>
            <div class="legend"><span class="private">${tr('Μόνο εσύ')}</span><span class="shareable">${tr('Μπορεί να κοινοποιηθεί')}</span></div>`
            : `<p class="notice">${w.status === 'processing' ? tr('Η διαδρομή επεξεργάζεται ακόμη.') : tr('Δεν υπάρχει διαδρομή για αυτή τη βόλτα (πολύ μικρή).')}</p>`}
        <div class="stats">
            <div><strong>${km(w.distance_meters)}</strong><span>km</span></div>
            <div><strong>${clock(w.active_duration_seconds * 1000)}</strong><span>${tr('χρόνος')}</span></div>
            <div><strong>${pace(w.average_pace_sec_per_km)}</strong><span>${tr('ρυθμός /km')}</span></div>
        </div>
        ${vehicleNote(w)}
        ${walkRouteResult(w)}
        ${w.cheer_count ? `<section class="block"><h2>👏 ${w.cheer_count} ${tr('cheers στη βόλτα')}</h2>
            <ul class="people">${(w.cheers || []).map((c) => `<li><span aria-hidden="true">${CHEERS[c.type][0]}</span> ${esc(name(c.sender))} <span class="muted small">${esc(time(c.created_at))}</span></li>`).join('')}</ul></section>` : ''}
        ${together.length ? `<section class="block block--together">${together.map((t) => `
            <p class="together-card">🚶‍♀️🚶 <strong>${esc(name(t.buddy))} & ${tr('εσύ')}</strong>, ${km(t.together_meters)} km ${tr('μαζί')}
            <span class="muted small">(${clock(t.together_seconds * 1000)})</span></p>`).join('')}</section>` : ''}
        ${route ? `<section class="block"><h2>${tr('Στιγμές')}</h2>
            ${moments.length ? `<ul class="moments">${moments.map((m) => `<li>
                ${m.photo?.thumb_url ? `<img src="${esc(mediaUrl(m.photo.thumb_url))}" alt="">` : `<span class="moments__wait">${m.photo ? tr('Επεξεργασία…') : (m.vibe_tag ? VIBES[m.vibe_tag][0] : '✎')}</span>`}
                <div><p>${m.vibe_tag ? VIBES[m.vibe_tag][0] + ' ' + esc(VIBES[m.vibe_tag][1]) : ''}</p>${m.caption ? `<p class="small">${esc(m.caption)}</p>` : ''}
                <p class="muted small">${esc(time(m.taken_at))}${m.position ? '' : (' ' + tr('· χωρίς σημείο'))}</p></div>
                <button class="icon" data-del-moment="${m.id}" aria-label="${tr('Διαγραφή στιγμής')}">✕</button></li>`).join('')}</ul>`
                : `<p class="muted small">${tr('Φωτογραφίες και σημειώσεις από τη βόλτα. Στον χάρτη των άλλων μπαίνουν μόνο πάνω στο κοινό κομμάτι της διαδρομής.')}</p>`}
            <div class="row"><button class="button button--quiet" data-add-moment>${tr('＋ Στιγμή')}</button></div></section>` : ''}
        ${valid ? `<section class="block"><h2>${tr('Συνοδοιπόροι')}</h2>
            ${companions.length ? `<ul class="people">${companions.map((c) => `<li><button type="button" class="linkish" data-user="${c.user.id}">${esc(name(c.user))}</button>
                <span class="tag tag--${c.status}">${{ invited: tr('Περιμένει'), accepted: tr('Επιβεβαίωσε'), declined: tr('Αρνήθηκε') }[c.status]}</span>
                <button class="icon" data-untag="${c.user.id}" aria-label="${tr('Αφαίρεση')}">✕</button></li>`).join('')}</ul>` : `<p class="muted small">${tr('Περπάτησες με Walking Buddies; Πρόσθεσέ τους· η βόλτα γίνεται κοινή όταν επιβεβαιώσουν.')}</p>`}
            <div class="row"><button class="button button--quiet" data-tag>${tr('＋ Πρόσθεσε συνοδοιπόρο')}</button></div>
            <div id="picker"></div></section>` : ''}
        ${shareable ? `<section class="block"><h2>${tr('Κοινοποίηση')}</h2>
            ${published ? `<p>${tr('Δημοσιευμένη:')} <strong>${esc(VISIBILITY[route.visibility] || route.visibility)}</strong></p>
                ${route.web_url ? `<p class="small muted">${tr('Δημόσια σελίδα:')} ${esc(route.web_url)}</p>` : ''}` : ''}
            <form id="publish">
                <label>${tr('Ποιοι τη βλέπουν')} <select name="visibility" ${published ? '' : 'data-usual'}>${Object.entries(VISIBILITY).map(([v, l]) => `<option value="${v}" ${route.visibility === v ? 'selected' : ''}>${l}</option>`).join('')}</select></label>
                <label>${tr('Κείμενο')} <textarea name="text" maxlength="2000" rows="2" placeholder="${tr('Πώς ήταν η βόλτα;')}"></textarea></label>
                <button class="button button--route" type="submit">${published ? tr('Ενημέρωση') : tr('Δημοσίευση στη ροή')}</button>
            </form>
            ${published ? `<div class="row"><button class="button button--quiet" data-unpublish>${tr('Απόσυρση')}</button></div>` : ''}
            <p class="muted small">${tr('Οι άλλοι βλέπουν μόνο τη ροζ γραμμή: η αρχή, το τέλος και οι ζώνες απορρήτου σου μένουν κρυφά.')}</p>
            <div class="row"><button class="button" data-story>Story Card</button></div>
            <div id="story"></div></section>` : ''}
        ${route ? `<form id="title"><label>${tr('Τίτλος')} <input name="title" maxlength="120" value="${esc(route.title || '')}"></label>
            <button class="button button--quiet" type="submit">${tr('Αποθήκευση τίτλου')}</button></form>` : ''}
        <div class="row"><button class="button button--danger" data-delete>${tr('Διαγραφή βόλτας')}</button></div>
        <p class="error" id="err" role="alert"></p>`;

    const err = (e) => { app.querySelector('#err').textContent = e.message; };
    const on = (sel, fn) => app.querySelectorAll(sel).forEach((el) => el.addEventListener('click', () => fn(el).catch?.(err)));
    app.querySelector('[data-back]').addEventListener('click', () => goBack('profile'));
    if (route) {
        leafletMap(app.querySelector('#lmap')).then((map) => {
            if (!isCurrent('walk')) return;
            const bounds = drawWalkRoute(map, route.polyline_private.map(decode), route.polyline_shareable.map(decode));
            if (bounds.isValid()) map.fitBounds(bounds, { padding: [30, 30], maxZoom: 17 });
        });
        app.querySelector('#title').addEventListener('submit', async (e) => {
            e.preventDefault();
            try {
                await api('/routes/' + route.id, { method: 'PATCH', body: { title: new FormData(e.target).get('title') } });
                show('walk', id);
            } catch (x) { err(x); }
        });
    }
    on('[data-add-moment]', async () => momentSheet({ sessionId: id, onDone: () => show('walk', id) }));
    on('[data-del-moment]', async (b) => {
        if (!(await confirmSheet({ title: tr('Να διαγραφεί η στιγμή;'), yes: tr('Διαγραφή'), danger: true }))) return;
        await api('/walk-sessions/' + id + '/moments/' + b.dataset.delMoment, { method: 'DELETE' });
        show('walk', id);
    });
    on('[data-untag]', async (b) => {
        await api('/walk-sessions/' + id + '/companions/' + b.dataset.untag, { method: 'DELETE' });
        show('walk', id);
    });
    on('[data-tag]', async () => companionPicker(id, companions));
    app.querySelectorAll('.people [data-user]').forEach((b) => b.addEventListener('click', () => show('user', Number(b.dataset.user))));
    app.querySelector('[data-open-plan]')?.addEventListener('click', (e) => show('plan', Number(e.target.dataset.openPlan)));
    // Not published yet: it opens at what I chose in Settings for my posts.
    const usual = app.querySelector('#publish [data-usual]');
    if (usual) {
        usual.addEventListener('change', () => usual.removeAttribute('data-usual'));
        myProfile().then((me) => {
            const v = me?.privacy?.default_post_visibility;
            if (VISIBILITY[v] && usual.matches('[data-usual]')) usual.value = v;
        });
    }
    app.querySelector('#publish')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const f = new FormData(e.target);
        try {
            await api('/routes/' + route.id + '/publish', { method: 'POST', body: { visibility: f.get('visibility'), text: f.get('text') || null } });
            show('walk', id);
        } catch (x) { err(x); }
    });
    on('[data-unpublish]', async () => {
        if (!(await confirmSheet({ title: tr('Να αποσυρθεί η βόλτα;'), text: tr('Η βόλτα θα γίνει ξανά ιδιωτική.'), yes: tr('Απόσυρση') }))) return;
        await api('/routes/' + route.id + '/unpublish', { method: 'POST' });
        show('walk', id);
    });
    on('[data-story]', async (b) => {
        b.disabled = true;
        try { await storyCard(w, moments, companions); } finally { b.disabled = false; }
    });
    app.querySelector('[data-delete]').addEventListener('click', async () => {
        if (!(await confirmSheet({ title: tr('Να διαγραφεί οριστικά η βόλτα και η διαδρομή της;'), yes: tr('Διαγραφή'), danger: true }))) return;
        try {
            await api('/walk-sessions/' + id, { method: 'DELETE' });
            leaveTo('walks', undefined, ['walk']);
        } catch (x) { err(x); }
    });
}

/** Buddies to tag, with people from an overlapping group walk first. */
async function companionPicker(sessionId, existing) {
    const box = app.querySelector('#picker');
    box.innerHTML = `<p class="muted small">${tr('Φόρτωση…')}</p>`;
    const [buddies, suggested] = await Promise.all([
        api('/me/buddies?limit=100').then((r) => r.data),
        api('/walk-sessions/' + sessionId + '/companions/suggestions').then((r) => r.data).catch(() => []),
    ]);
    const taken = new Set(existing.map((c) => c.user.id));
    const hint = new Map(suggested.map((s) => [s.user.id, s.walk_event_title]));
    const people = buddies.map((b) => b.user || b).filter((u) => !taken.has(u.id))
        .sort((a, b) => (hint.has(b.id) ? 1 : 0) - (hint.has(a.id) ? 1 : 0));
    if (!people.length) {
        box.innerHTML = `<p class="notice">${tr('Μόνο Walking Buddies (ακολουθείτε ο ένας τον άλλον) μπορούν να μπουν ως συνοδοιπόροι.')}</p>`;
        return;
    }
    box.innerHTML = `<form id="tagform" class="picker">${people.map((u) => `<label class="check"><input type="checkbox" name="u" value="${u.id}">
        <span>${esc(name(u))}${hint.has(u.id) ? `<small class="muted"> · ${esc(hint.get(u.id))}</small>` : ''}</span></label>`).join('')}
        <button class="button" type="submit">${tr('Αποστολή πρόσκλησης')}</button></form>`;
    box.querySelector('#tagform').addEventListener('submit', async (e) => {
        e.preventDefault();
        const ids = new FormData(e.target).getAll('u').map(Number);
        if (!ids.length) return;
        try {
            await api('/walk-sessions/' + sessionId + '/companions', { method: 'POST', body: { user_ids: ids } });
            show('walk', sessionId);
        } catch (x) { app.querySelector('#err').textContent = x.message; }
    });
}

// ------------------------------------------------------------------ walk moments

/** A sheet over the screen (outside #app, so live recorder updates do not close it). */
function momentSheet({ sessionId, live: during = false, onDone }) {
    const el = sheet(`<form novalidate>
        <h2>${tr('Στιγμή της βόλτας')}</h2>
        <label class="photo-pick"><input type="file" name="file" accept="image/*"><span>${tr('📷 Φωτογραφία (προαιρετικά)')}</span></label>
        <fieldset class="vibes"><legend>Vibe</legend>${Object.entries(VIBES).map(([v, [icon, label]]) =>
            `<label><input type="radio" name="vibe" value="${v}"><span>${icon} ${label}</span></label>`).join('')}</fieldset>
        <label>${tr('Λεζάντα')} <textarea name="caption" maxlength="280" rows="2"></textarea></label>
        ${during ? `<p class="muted small">${tr('Το σημείο κρατιέται στρογγυλεμένο· οι άλλοι βλέπουν την καρφίτσα μόνο πάνω στο κοινό κομμάτι της διαδρομής.')}</p>` : ''}
        <p class="error" role="alert"></p>
        <div class="row"><button class="button button--route" type="submit">${tr('Αποθήκευση')}</button><button class="button button--quiet" type="button" data-close>${tr('Άκυρο')}</button></div>
    </form>`);
    const form = el.querySelector('form'), out = el.querySelector('.error');
    const file = form.elements.file;
    file.addEventListener('change', () => { form.querySelector('.photo-pick span').textContent = file.files[0] ? '📷 ' + file.files[0].name : tr('📷 Φωτογραφία (προαιρετικά)'); });
    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        out.textContent = '';
        if (!sessionId) { out.textContent = tr('Η βόλτα δεν έχει φτάσει ακόμη στον διακομιστή. Δοκίμασε σε λίγο.'); return; }
        const f = new FormData(form);
        const btn = form.querySelector('[type=submit]');
        btn.disabled = true;
        try {
            const body = { vibe_tag: f.get('vibe') || null, caption: (f.get('caption') || '').trim() || null, taken_at: new Date().toISOString() };
            if (file.files[0]) {
                const up = new FormData();
                up.append('purpose', 'moment');
                up.append('file', file.files[0]);
                body.media_id = (await api('/media', { method: 'POST', body: up })).data.id;
            }
            if (during) {
                const fix = (await Recorder.status()).lastFix;
                if (fix) { body.lat = fix.lat; body.lng = fix.lng; }
            }
            await api('/walk-sessions/' + sessionId + '/moments', { method: 'POST', body });
            el.remove();
            navigator.vibrate?.(30);
            onDone?.();
        } catch (x) {
            out.textContent = Object.values(x.fields)[0] || x.message;
            btn.disabled = false;
        }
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

/** Draws the owner's full path (grey) under the shareable path (bougainvillea) on a real map; returns its bounds. */
function drawWalkRoute(map, privatePieces, sharePieces) {
    const L = window.L;
    const group = L.featureGroup().addTo(map);
    const draw = (pieces, className) => pieces.forEach((piece) => {
        if (piece.length > 1) L.polyline(piece, { className, interactive: false }).addTo(group);
    });
    draw(privatePieces, 'walk-line--private');
    draw(sharePieces, 'walk-line--shareable');
    const start = privatePieces.flat()[0];
    if (start) L.circleMarker(start, { radius: 7, className: 'walk-line__start', interactive: false }).addTo(group);
    return group.getBounds();
}

/** Fits pieces of [lat, lng] into a w×h box (north up, proportions kept) and returns a projector. */
function fit(pieces, x, y, w, h, pad) {
    const all = pieces.flat();
    const lat0 = all.reduce((s, p) => s + p[0], 0) / all.length;
    const kx = Math.cos(lat0 * Math.PI / 180);
    const xs = all.map((p) => p[1] * kx), ys = all.map((p) => p[0]);
    const minX = Math.min(...xs), maxX = Math.max(...xs), minY = Math.min(...ys), maxY = Math.max(...ys);
    const scale = Math.min((w - 2 * pad) / (maxX - minX || 1e-6), (h - 2 * pad) / (maxY - minY || 1e-6));
    const ox = x + (w - (maxX - minX) * scale) / 2, oy = y + (h - (maxY - minY) * scale) / 2;
    return (p) => [ox + (p[1] * kx - minX) * scale, oy + (maxY - p[0]) * scale];
}

function strokePieces(ctx, pieces, at, color, width) {
    ctx.strokeStyle = color; ctx.lineWidth = width; ctx.lineCap = 'round'; ctx.lineJoin = 'round';
    pieces.forEach((piece) => {
        ctx.beginPath();
        piece.forEach((p, i) => { const [x, y] = at(p); i ? ctx.lineTo(x, y) : ctx.moveTo(x, y); });
        ctx.stroke();
    });
}

function drawPin(ctx, x, y, r) {
    ctx.fillStyle = '#FFFFFF'; ctx.beginPath(); ctx.arc(x, y, r, 0, Math.PI * 2); ctx.fill();
    ctx.lineWidth = r * 0.45; ctx.strokeStyle = '#14324A'; ctx.stroke();
}

/** The shareable line only (feed cards, Story Card): white casing under bougainvillea, moment pins on top. */
function drawLine(canvas, pieces, { pins = [] } = {}) {
    if (!pieces.flat().length) return;
    const ctx = canvas.getContext('2d');
    const W = canvas.width, H = canvas.height;
    ctx.fillStyle = '#DCE5E0';
    ctx.fillRect(0, 0, W, H);
    const at = fit(pieces, 0, 0, W, H, 40);
    strokePieces(ctx, pieces, at, '#FFFFFF', 16);
    strokePieces(ctx, pieces, at, '#C2306F', 8);
    pins.forEach((p) => { const [x, y] = at([p.lat, p.lng]); drawPin(ctx, x, y, 9); });
}

/** Like the server's Geo::snap: the nearest point ON the shareable line within maxMeters, or null. */
function snap(lat, lng, pieces, maxMeters = 40) {
    const kx = 111195.08 * Math.cos(lat * Math.PI / 180), ky = 111195.08;
    let best = null, bestD = maxMeters;
    for (const piece of pieces) {
        for (let i = 0; i < piece.length; i++) {
            const a = piece[i], b = piece[Math.min(i + 1, piece.length - 1)];
            const ax = (a[1] - lng) * kx, ay = (a[0] - lat) * ky, bx = (b[1] - lng) * kx, by = (b[0] - lat) * ky;
            const dx = bx - ax, dy = by - ay, len = dx * dx + dy * dy;
            const t = len ? Math.max(0, Math.min(1, -(ax * dx + ay * dy) / len)) : 0;
            const px = ax + t * dx, py = ay + t * dy, d = Math.hypot(px, py);
            if (d <= bestD) { bestD = d; best = { lat: lat + py / ky, lng: lng + px / kx }; }
        }
    }
    return best;
}

function loadImage(src) {
    return new Promise((ok) => {
        const img = new Image();
        img.crossOrigin = 'anonymous'; // the media server answers CORS for the app origin, so the canvas stays exportable
        img.onload = () => ok(img);
        img.onerror = () => ok(null);
        img.src = src;
    });
}

function roundRect(ctx, x, y, w, h, r) {
    ctx.beginPath();
    ctx.moveTo(x + r, y); ctx.arcTo(x + w, y, x + w, y + h, r); ctx.arcTo(x + w, y + h, x, y + h, r);
    ctx.arcTo(x, y + h, x, y, r); ctx.arcTo(x, y, x + w, y, r); ctx.closePath();
}

/**
 * Story Card, 1080×1920: the shareable line only (never the private line, start or end), moment pins
 * snapped onto it, stats, vibe, companions who confirmed, and the first moment photo. Shared as a PNG.
 */
async function storyCard(w, moments, companions) {
    const pieces = w.route.polyline_shareable.map(decode);
    const photo = moments.find((m) => m.photo?.url);
    const img = photo ? await loadImage(mediaUrl(photo.photo.url)) : null;
    const c = document.createElement('canvas');
    c.width = 1080; c.height = 1920;
    const ctx = c.getContext('2d');
    const font = (size, weight = 700) => `${weight} ${size}px "Segoe UI", Roboto, "Noto Sans", sans-serif`;

    ctx.fillStyle = '#14324A';
    ctx.fillRect(0, 0, 1080, 1920);
    ctx.fillStyle = '#FFFFFF';
    ctx.font = font(44, 800);
    ctx.letterSpacing = '10px';
    ctx.fillText('CITYROVA', 60, 120);
    ctx.letterSpacing = '0px';
    ctx.fillStyle = '#B8C7CF';
    ctx.font = font(30, 600);
    ctx.fillText('Walk. Discover. Connect.', 60, 168);

    // Photo band, then the map; without a photo the map takes the space.
    let mapY = 220, mapH = 1000;
    if (img) {
        const ph = 560;
        ctx.save(); roundRect(ctx, 60, 220, 960, ph, 36); ctx.clip();
        const s = Math.max(960 / img.width, ph / img.height);
        ctx.drawImage(img, 60 + (960 - img.width * s) / 2, 220 + (ph - img.height * s) / 2, img.width * s, img.height * s);
        ctx.restore();
        mapY = 220 + ph + 30; mapH = 600;
    }
    ctx.save(); roundRect(ctx, 60, mapY, 960, mapH, 36); ctx.clip();
    ctx.fillStyle = '#DCE5E0'; ctx.fillRect(60, mapY, 960, mapH);
    const at = fit(pieces, 60, mapY, 960, mapH, 70);
    strokePieces(ctx, pieces, at, '#FFFFFF', 30);
    strokePieces(ctx, pieces, at, '#C2306F', 16);
    moments.forEach((m) => {
        const pin = m.position && snap(m.position.lat, m.position.lng, pieces);
        if (pin) { const [x, y] = at([pin.lat, pin.lng]); drawPin(ctx, x, y, 16); }
    });
    ctx.restore();

    let y = mapY + mapH + 130;
    ctx.fillStyle = '#FFFFFF';
    ctx.font = font(150, 800);
    const dist = km(w.distance_meters);
    ctx.fillText(dist, 60, y);
    const dw = ctx.measureText(dist).width;
    ctx.font = font(52, 700);
    ctx.fillStyle = '#B8C7CF';
    ctx.fillText('km', 60 + dw + 18, y);
    y += 80;
    ctx.font = font(44, 600);
    ctx.fillStyle = '#FFFFFF';
    ctx.fillText(`${clock(w.active_duration_seconds * 1000)}  ·  ${pace(w.average_pace_sec_per_km)} /km${w.cheer_count ? '  ·  👏 ' + w.cheer_count : ''}`, 60, y);
    const vibe = (() => {
        const n = {}; moments.forEach((m) => { if (m.vibe_tag) n[m.vibe_tag] = (n[m.vibe_tag] || 0) + 1; });
        return Object.keys(n).sort((a, b) => n[b] - n[a])[0];
    })();
    const line2 = [w.route.title, vibe ? VIBES[vibe][0] + ' ' + VIBES[vibe][1] : null].filter(Boolean).join('  ·  ');
    if (line2) { y += 70; ctx.fillStyle = '#E0457E'; ctx.font = font(42, 700); ctx.fillText(line2.slice(0, 44), 60, y); }
    const withWho = companions.filter((x) => x.status === 'accepted').map((x) => name(x.user));
    if (withWho.length) { y += 64; ctx.fillStyle = '#B8C7CF'; ctx.font = font(38, 600); ctx.fillText(((tr('με') + ' ') + withWho.join(', ')).slice(0, 50), 60, y); }
    ctx.fillStyle = '#B8C7CF';
    ctx.font = font(34, 600);
    ctx.fillText('cityrova.gr', 60, 1860);

    const data = c.toDataURL('image/png');
    const box = app.querySelector('#story');
    if (box) box.innerHTML = `<img class="story-preview" src="${data}" alt="Story Card">`;
    // A public route travels with its link; otherwise only the picture is shared.
    await sharePicture(data, 'cityrova-story-' + w.id, { text: w.route.web_url, title: tr('Μοιράσου τη βόλτα') });
}


// ------------------------------------------------------------------ map

const PERIODS = { day: tr('Σήμερα'), week: tr('Εβδομάδα'), month: tr('Μήνας'), year: tr('Έτος'), all: tr('Όλα') };
const DIFFICULTY = { easy: tr('Εύκολη'), moderate: tr('Μέτρια'), hard: tr('Απαιτητική') };
const mapState = { seg: 'me', period: 'month', city: null };
let tileConfig = null;
let cities = null;
let vectorLoad = null; // the vector style once MapLibre is ready, or false for the raster tiles
let webgl2 = null;

/** Map credits ({text, url} pairs) as the HTML Leaflet's attribution control takes, built as DOM nodes. */
function mapCredits(list) {
    const box = document.createElement('span');
    list.forEach(({ text, url }, i) => {
        const part = document.createElement(url ? 'a' : 'span');
        if (url) { part.href = url; part.rel = 'noopener'; }
        part.textContent = text;
        box.append(...(i ? [' ', part] : [part]));
    });
    return box.innerHTML;
}

/** Place and street names in the app's language, the local name when there is none. */
function localizeLabels(style) {
    const name = locale === 'el'
        ? ['coalesce', ['get', 'name:el'], ['get', 'name']]
        : ['coalesce', ['get', 'name:en'], ['get', 'name:latin'], ['get', 'name']];
    for (const layer of style.layers || []) {
        const field = layer.layout?.['text-field'];
        if (field && /["{]name[:_"}]/.test(JSON.stringify(field))) layer.layout['text-field'] = name;
    }
    return style;
}

const loadFile = (tag, attrs) => new Promise((resolve, reject) => {
    const node = Object.assign(document.createElement(tag), attrs, { onload: resolve, onerror: () => reject(new Error(attrs.src || attrs.href)) });
    document.head.append(node);
});

/**
 * The vector map (MapLibre inside Leaflet, OpenFreeMap by default), loaded the first time a map opens.
 * Resolves to the style with labels in the app's language, or to false for the raster tiles: no style
 * set, no WebGL2 on this phone, or a failure (tried again on the next map).
 */
function vectorStyle() {
    webgl2 ??= (() => {
        try {
            const gl = document.createElement('canvas').getContext('webgl2');
            gl?.getExtension('WEBGL_lose_context')?.loseContext();
            return !!gl;
        } catch { return false; }
    })();
    if (!tileConfig.style_url || !webgl2) return Promise.resolve(false);
    vectorLoad ??= (async () => {
        const [maplibre, res] = await Promise.all([import('./vendor/maplibre/maplibre-gl.js'), fetch(tileConfig.style_url)]);
        if (!res.ok) throw new Error('map style ' + res.status);
        const style = localizeLabels(await res.json());
        maplibre.setWorkerUrl(new URL('vendor/maplibre/maplibre-gl-worker.js', document.baseURI).href);
        window.maplibregl = maplibre;
        await Promise.all([
            window.L.maplibreGL ? null : loadFile('script', { src: 'vendor/maplibre/leaflet-maplibre-gl.js' }),
            loadFile('link', { rel: 'stylesheet', href: 'vendor/maplibre/maplibre-gl.css' }),
        ]);
        return style;
    })().catch((e) => {
        console.warn('Vector map unavailable, using raster tiles', e);
        vectorLoad = null;
        return false;
    });
    return vectorLoad;
}

/** A Leaflet map in `el` with the server's map background; returns the map (removed on the next view). */
/** Where a city's map opens, as [lat, lng]: its centre, asked once and kept on the phone; null when not known. */
const HERAKLION = [35.3387, 25.1442];
const places = new Map();
/** The kept one, my city's: [slug, [lat, lng]], or [] when there is none yet. */
function keptPlace() {
    const [slug, lat, lng] = (own('cityAt') || '').split('|');
    return slug ? [slug, [Number(lat), Number(lng)]] : [];
}
function cityPlace(slug) {
    if (!slug) return Promise.resolve(null);
    if (!places.has(slug)) {
        const [kept, at] = keptPlace();
        places.set(slug, kept === slug ? Promise.resolve(at)
            : api('/heatmap/city?period=all&city=' + encodeURIComponent(slug)).then(({ data: { center } }) => {
                if (!center) return null;
                myProfile().then((me) => { if (me?.profile?.city?.slug === slug) own('cityAt', `${slug}|${center.lat}|${center.lng}`); });
                return [center.lat, center.lng];
            }).catch(() => { places.delete(slug); return null; }));
    }
    return places.get(slug);
}

/** A map with my dot on it. map.home: where to open it when nothing else says so, the centre of my city. */
async function leafletMap(el) {
    const home = within(myProfile().then((me) => cityPlace(me?.profile?.city?.slug)), 2500);
    tileConfig ??= (await api('/map/config', { auth: false })).data;
    const [style, at] = await Promise.all([vectorStyle(), home]);
    const map = window.L.map(el, { zoomControl: false, attributionControl: true, maxZoom: tileConfig.max_zoom });
    if (style) {
        window.L.maplibreGL({
            style: JSON.parse(JSON.stringify(style)),
            maxZoom: tileConfig.max_zoom,
            attributionControl: { customAttribution: mapCredits(tileConfig.style_attribution || []) },
        }).addTo(map);
    } else {
        const credits = mapCredits([{ text: tileConfig.attribution, url: tileConfig.attribution_url }]);
        window.L.tileLayer(tileConfig.tile_url, { maxZoom: tileConfig.max_zoom, attribution: credits }).addTo(map);
    }
    window.L.control.zoom({ position: 'bottomright' }).addTo(map);
    map.home = at || keptPlace()[1] || HERAKLION;
    // Left in the middle of a zoom, Leaflet would still finish it a moment later, on a map that is gone.
    const remove = map.remove;
    map.remove = () => { map._animatingZoom = false; return remove.call(map); };
    const prev = cleanup;
    cleanup = () => { prev?.(); map.remove(); };
    locateMe(map);
    return map;
}

/** Whether the phone (or the browser) already lets the app read the location, without asking. */
async function locationAllowed() {
    if (Recorder) return (await Recorder.checkPermissions().catch(() => null))?.location === 'granted';
    const p = await navigator.permissions?.query({ name: 'geolocation' }).catch(() => null);
    return p?.state === 'granted';
}

/** Asks for the location when it is not allowed yet (the phone's own prompt); true once it is. */
async function askLocation() {
    if (await locationAllowed()) return true;
    if (Recorder) return (await Recorder.requestPermissions({ permissions: ['location'] }).catch(() => null))?.location === 'granted';
    if (!navigator.geolocation) return false;
    return new Promise((ok) => navigator.geolocation.getCurrentPosition(() => ok(true), (e) => ok(e.code !== 1), { timeout: 15000 }));
}

/**
 * "Where am I" on a map: a button over the zoom buttons, and a blue dot with the accuracy around it and, when
 * the phone has a compass, a cone the way it faces. It follows the phone while the map is open. The position
 * stays on the phone: nothing is sent. It starts by itself when location is already allowed; the button asks.
 * The first tap (or the first fix after it) centres the map on the dot.
 */
function locateMe(map) {
    if (!navigator.geolocation) return;
    const L = window.L;
    let watch = null, dot = null, ring = null, fix = null, centre = false;
    const control = L.control({ position: 'bottomright' });
    control.onAdd = () => {
        const box = L.DomUtil.create('div', 'leaflet-bar locate');
        box.innerHTML = `<button type="button" aria-pressed="false" title="${tr('Πού είμαι')}" aria-label="${tr('Πού είμαι')}">
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3"/><circle cx="12" cy="12" r="8" fill="none"/></svg></button>`;
        L.DomEvent.disableClickPropagation(box);
        return box;
    };
    control.addTo(map);
    const button = control.getContainer().querySelector('button');
    const note = (text) => {
        map.getContainer().querySelector('.locate-note')?.remove();
        if (!text) return;
        const p = document.createElement('p');
        p.className = 'locate-note';
        p.setAttribute('role', 'status');
        p.textContent = text;
        map.getContainer().append(p);
        setTimeout(() => p.remove(), 6000);
    };
    // The compass: deviceorientationabsolute gives alpha against north; the cone turns the other way.
    const facing = (e) => {
        const cone = dot?.getElement()?.querySelector('.me-dot__cone');
        if (!cone || e.alpha === null || e.alpha === undefined) return;
        cone.hidden = false;
        cone.style.transform = `rotate(${Math.round((360 - e.alpha) % 360)}deg)`;
    };
    const place = (pos) => {
        const at = [pos.coords.latitude, pos.coords.longitude];
        fix = at;
        if (!dot) {
            ring = L.circle(at, { radius: pos.coords.accuracy, className: 'me-acc', interactive: false }).addTo(map);
            dot = L.marker(at, {
                icon: L.divIcon({ className: 'me-dot', html: '<i class="me-dot__cone" hidden></i><i class="me-dot__core"></i>', iconSize: [22, 22] }),
                interactive: false, keyboard: false, zIndexOffset: 1000,
            }).addTo(map);
            window.addEventListener('deviceorientationabsolute', facing);
        } else {
            dot.setLatLng(at);
            ring.setLatLng(at).setRadius(pos.coords.accuracy);
        }
        // Without a compass, the direction of travel when walking.
        const h = pos.coords.heading;
        if (h !== null && h !== undefined && !Number.isNaN(h) && (pos.coords.speed ?? 0) > 0.5) facing({ alpha: 360 - h });
        button.setAttribute('aria-pressed', 'true');
        // Screens that show how far others are listen for this.
        map.fire('locatefix', { fix: { lat: at[0], lng: at[1] } });
        if (centre) {
            centre = false;
            map.setView(at, Math.max(map.getZoom() || 0, 16));
        }
    };
    const failed = (e) => {
        button.setAttribute('aria-pressed', 'false');
        if (centre) note(e.code === 1
            ? NO_LOCATION
            : tr('Δεν βρέθηκε η θέση σου. Έλεγξε ότι η τοποθεσία είναι ανοιχτή και δοκίμασε ξανά.'));
        centre = false;
    };
    const start = () => {
        if (watch !== null) return;
        watch = navigator.geolocation.watchPosition(place, failed, { enableHighAccuracy: true, maximumAge: 5000, timeout: 20000 });
    };
    button.addEventListener('click', async () => {
        if (fix) { map.setView(fix, Math.max(map.getZoom() || 0, 16)); return; }
        centre = true;
        if (Recorder && !(await locationAllowed())) {
            const perm = await Recorder.requestPermissions({ permissions: ['location'] }).catch(() => null);
            if (perm?.location !== 'granted') { failed({ code: 1 }); return; }
        }
        if (watch !== null) { navigator.geolocation.clearWatch(watch); watch = null; }
        start();
    });
    locationAllowed().then((yes) => { if (yes && map.getContainer().isConnected) start(); });
    onLeave(() => {
        if (watch !== null) navigator.geolocation.clearWatch(watch);
        window.removeEventListener('deviceorientationabsolute', facing);
    });
}

function addCells(map, cells, levelOf, bounds) {
    for (const c of cells) {
        const poly = window.L.polygon(c.boundary, { className: 'heat heat--' + levelOf(c), interactive: false }).addTo(map);
        bounds.extend(poly.getBounds());
    }
}

/** Route lines (navy on a white casing) with a start dot; onTap gets the route. */
function addRoutes(map, routes, bounds, onTap, cls = 'mroute') {
    const layers = new Map();
    for (const r of routes) {
        const parts = [];
        for (const p of r.polyline || []) {
            const line = decode(p);
            if (line.length < 2) continue;
            parts.push(window.L.polyline(line, { className: cls + '__casing', interactive: false }));
            parts.push(window.L.polyline(line, { className: cls }));
        }
        if (!parts.length) continue;
        const group = window.L.featureGroup(parts).addTo(map);
        const first = parts[0].getLatLngs()[0];
        window.L.circleMarker(first, { radius: 6, className: cls + '__start' }).addTo(group);
        if (onTap) group.on('click', () => onTap(r));
        bounds.extend(group.getBounds());
        layers.set(r.id ?? r.route_id, group);
    }
    return layers;
}

function fitTo(map, bounds, center) {
    if (bounds.isValid()) map.fitBounds(bounds, { padding: [20, 20], maxZoom: 16 });
    else if (center) map.setView([center.lat, center.lng], 13);
    else map.setView(map.home, 13);
}

/** The Map tab's header: its name with the city beside it, and one row of tabs, the fog being one of them. */
export function mapHeader(active) {
    return `<header class="bar"><h1>${tr('Χάρτης')}</h1>${active === 'city' || active === 'curated' ? cityButton() : ''}</header>
        <div class="segments segments--4" role="tablist">
            ${[['me', tr('Εγώ')], ['fog', tr('Ομίχλη')], ['city', tr('Πόλη')], ['curated', tr('Επιλεγμένες')]].map(([k, t]) =>
                `<button type="button" role="tab" data-seg="${k}" aria-selected="${k === active}">${t}</button>`).join('')}
        </div>`;
}

/** Wires the header's tabs, and puts the friends pill and the routes button on the map. */
export function bindMapHeader(view) {
    app.querySelectorAll('[data-seg]').forEach((b) => b.addEventListener('click', () => {
        if (b.getAttribute('aria-selected') === 'true') return;
        if (b.dataset.seg === 'fog') return show('fog');
        mapState.seg = b.dataset.seg;
        show('map');
    }));
    cityButton(() => show('map'));
    const wrap = app.querySelector('.lmap-wrap');
    if (!wrap) return;
    wrap.insertAdjacentHTML('beforeend', `
        <button type="button" class="map-friends" data-friends>📍 ${tr('Φίλοι')}</button>
        <button type="button" class="map-friends map-friends--right" data-plans>✏️ ${tr('Διαδρομές')}</button>`);
    wrap.querySelector('[data-friends]').addEventListener('click', () => show('friends'));
    wrap.querySelector('[data-plans]').addEventListener('click', () => show('plans'));
    friendsOnMap().then((n) => {
        const pill = isCurrent(view) && wrap.querySelector('[data-friends]');
        if (!pill || !n) return;
        pill.classList.add('map-friends--live');
        pill.textContent = '📍 ' + (n === 1 ? tr('1 φίλος στον χάρτη') : tr('{n} φίλοι στον χάρτη', { n }));
    });
}

/** How many friends show you where they are or share a walk with you right now (cached for a minute). */
let friendsCount = { at: 0, n: 0 };
async function friendsOnMap() {
    if (Date.now() - friendsCount.at < 60000) return friendsCount.n;
    const [shared, walks] = await Promise.all([
        api('/shared-locations').then((r) => r.data || []).catch(() => []),
        api('/live-locations').then((r) => r.data || []).catch(() => []),
    ]);
    const ids = new Set([...shared.map((p) => p.user?.id), ...walks.map((w) => w.walker?.id)].filter(Boolean));
    friendsCount = { at: Date.now(), n: ids.size };
    return ids.size;
}

async function viewMap() {
    const seg = mapState.seg;
    app.innerHTML = `${mapHeader(seg)}
        ${hint('map')}
        <div id="map-tools"></div>
        <div class="lmap-wrap"><div id="lmap" class="lmap"></div></div>
        <div id="map-body"><p class="muted" style="margin-top:1rem">${tr('Φόρτωση…')}</p></div>`;
    bindMapHeader('map');
    try {
        if (seg !== 'me') await ensureCity();
        if (current !== 'map' || mapState.seg !== seg) return;
        await ({ me: mapPersonal, city: mapCity, curated: mapCurated })[seg]();
    } catch (e) {
        if (current !== 'map') return;
        app.querySelector('#map-body').innerHTML = `<p class="error" style="margin-top:1rem">${esc(e.message)}</p>`;
    }
}

/** The city to open first: the profile's city, else the city of the latest walk, else the first one. */
async function homeCity() {
    const own = (await myProfile())?.profile?.city?.slug;
    const walked = own ? null : await api('/walk-sessions?limit=1').then((r) => r.data[0]?.city?.slug).catch(() => null);
    const slug = own || walked;
    return cities.some((c) => c.slug === slug) ? slug : null; // not known yet: they are asked, not given a stranger's city
}

async function mapPersonal() {
    const tools = app.querySelector('#map-tools');
    tools.innerHTML = `<div class="chips chips--fit">${Object.entries(PERIODS).map(([k, t]) =>
        `<button type="button" data-period="${k}" aria-pressed="${k === mapState.period}">${t}</button>`).join('')}</div>`;
    tools.querySelectorAll('[data-period]').forEach((b) => b.addEventListener('click', () => { mapState.period = b.dataset.period; show('map'); }));
    const [r, map] = await Promise.all([api('/heatmap/personal?period=' + mapState.period), leafletMap(app.querySelector('#lmap'))]);
    if (current !== 'map') return;
    const d = r.data, max = d.max_walks || 1;
    const bounds = window.L.latLngBounds([]);
    addCells(map, d.cells, (c) => max <= 1 ? 3 : 1 + Math.round(((c.walks - 1) / (max - 1)) * 4), bounds);
    addRoutes(map, d.routes, bounds, (w) => show('walk', w.session_id));
    fitTo(map, bounds);
    const body = app.querySelector('#map-body');
    body.innerHTML = `
        <div class="stats">
            <div><strong>${d.stats.walks}</strong><span>${tr('βόλτες')}</span></div>
            <div><strong>${km(d.stats.distance_meters)}</strong><span>km</span></div>
            <div><strong>${d.stats.cells}</strong><span>${tr('περιοχές')}</span></div>
        </div>
        ${d.cells.length ? '' : `<p class="notice">${tr('Δεν υπάρχουν βόλτες σε αυτή την περίοδο. Οι περιοχές σου εμφανίζονται εδώ όταν ολοκληρώσεις μια βόλτα.')}</p>`}
        <p class="muted small" style="margin-top:1rem">${mouse ? tr('Ο χάρτης σου είναι ιδιωτικός: μόνο εσύ τον βλέπεις, μαζί με την αρχή και το τέλος κάθε βόλτας. Κάνε κλικ σε μια διαδρομή για να την ανοίξεις.')
            : tr('Ο χάρτης σου είναι ιδιωτικός: μόνο εσύ τον βλέπεις, μαζί με την αρχή και το τέλος κάθε βόλτας. Πάτα μια διαδρομή για να την ανοίξεις.')}</p>
        ${d.truncated ? `<p class="muted small">${tr('Εμφανίζονται οι πιο πρόσφατες βόλτες της περιόδου.')}</p>` : ''}`;
}

/** The city and curated maps, before there is a city to show. */
function noCity() {
    app.querySelector('.lmap-wrap').hidden = true;
    app.querySelector('#map-body').innerHTML = `<p class="notice">${tr('Διάλεξε πόλη πάνω δεξιά για να δεις τον χάρτη και τις διαδρομές της.')}</p>`;
}

async function mapCity() {
    if (!mapState.city) return noCity();
    const q = encodeURIComponent(mapState.city);
    const [h, cur, map] = await Promise.all([
        api('/heatmap/city?period=all&city=' + q), api('/routes/curated?city=' + q), leafletMap(app.querySelector('#lmap')),
    ]);
    if (current !== 'map') return;
    const d = h.data, bounds = window.L.latLngBounds([]);
    addCells(map, d.cells, (c) => c.level, bounds);
    addRoutes(map, cur.data, bounds, (r) => curatedDetail(r));
    fitTo(map, bounds, d.center);
    app.querySelector('#map-body').innerHTML = `
        <div class="heat-legend"><span>${tr('Λιγότερη κίνηση')}</span>${[1, 2, 3, 4, 5].map((l) => `<i class="heat-swatch heat--${l}"></i>`).join('')}<span>${tr('Περισσότερη')}</span></div>
        ${d.cells.length ? '' : `<p class="notice">${tr('Δεν υπάρχουν ακόμη αρκετές βόλτες για να δημοσιευτεί ο χάρτης της πόλης.')}</p>`}
        <p class="muted small" style="margin-top:1rem">${tr('Ο χάρτης της πόλης δείχνει μόνο περιοχές όπου περπάτησαν τουλάχιστον')} ${d.k_anonymity} ${tr('διαφορετικοί άνθρωποι, με καθυστέρηση')} ${d.delay_hours} ${tr('ωρών, χωρίς αριθμούς και χωρίς την αρχή ή το τέλος καμίας βόλτας. Μπορείς να μην συμμετέχεις από τις Ρυθμίσεις.')}</p>
        ${cur.data.length ? `<p class="muted small">${tr('Οι γραμμές είναι οι επιλεγμένες διαδρομές της πόλης.')}</p>` : ''}`;
}

async function mapCurated() {
    if (!mapState.city) return noCity();
    const [r, map] = await Promise.all([api('/routes/curated?city=' + encodeURIComponent(mapState.city)), leafletMap(app.querySelector('#lmap'))]);
    if (current !== 'map') return;
    const bounds = window.L.latLngBounds([]);
    const layers = addRoutes(map, r.data, bounds, (route) => curatedDetail(route));
    fitTo(map, bounds);
    if (!r.data.length) cityPlace(mapState.city).then((at) => { if (at && current === 'map') map.setView(at, 13); });
    const body = app.querySelector('#map-body');
    if (!r.data.length) {
        body.innerHTML = `<p class="notice">${tr('Δεν υπάρχουν ακόμη επιλεγμένες διαδρομές σε αυτή την πόλη.')}</p>`;
        return;
    }
    body.innerHTML = curatedList(r.data);
    body.querySelectorAll('[data-route]').forEach((b) => b.addEventListener('click', () => {
        const route = r.data.find((c) => c.id === Number(b.dataset.route));
        const layer = layers.get(route.id);
        if (layer) map.fitBounds(layer.getBounds(), { padding: [24, 24], maxZoom: 17 });
        curatedDetail(route);
    }));
}

/** The line of a ready route: one piece, or several when parts of it are hidden. */
const lineOf = (r) => [r.polyline_shareable ?? r.polyline ?? []].flat().filter(Boolean);

/** Follows a ready route on the next walk: only on the phone, with no time on a leaderboard. */
function walkReady(r) {
    if (web) return walkOnPhone();
    leaveTour();
    setFollow({ id: 'ready' + r.id, title: r.title || tr('Διαδρομή'), polyline: lineOf(r), distance_meters: r.distance_meters, local: true });
    show('record');
}

/** Bottom sheet with a curated route's description and photos. */
async function curatedDetail(route) {
    const el = sheet(`<h2>${esc(route.title || tr('Διαδρομή'))}</h2>
        <p class="muted small" style="margin-top:0.3rem">${km(route.distance_meters)} km${route.estimated_minutes ? ' · ~' + route.estimated_minutes + (' ' + tr('λεπ.')) : ''}${route.difficulty ? ' · ' + esc(DIFFICULTY[route.difficulty] || '') : ''} · ${route.author ? (tr('από') + ' ') + esc(name(route.author)) : tr('Από την ομάδα CITYROVA')}</p>
        ${route.description ? `<p style="margin-top:0.8rem;white-space:pre-line">${esc(route.description)}</p>` : ''}
        <div class="thumbs" id="curated-photos"></div>
        <p class="error" role="alert"></p>
        <div class="row"><button class="button button--route" data-walk>${tr('Περπάτησέ την')}</button>${route.web_url ? `<button class="button button--quiet" data-open>${tr('Άνοιγμα σελίδας')}</button>` : ''}
            <button class="button button--quiet" data-report hidden>${tr('Αναφορά')}</button><button class="button button--quiet" data-close>${tr('Κλείσιμο')}</button></div>`);
    const close = () => el.remove();
    el.querySelector('[data-open]')?.addEventListener('click', () => window.open(route.web_url, '_blank'));
    const walk = el.querySelector('[data-walk]');
    walk.addEventListener('click', async () => {
        walk.disabled = true;
        try {
            const r = lineOf(route).length ? route : (await api('/routes/curated/' + route.id)).data;
            if (!lineOf(r).length) throw new Error(tr('Η διαδρομή δεν έχει γραμμή στον χάρτη.'));
            close();
            walkReady(r);
        } catch (e) {
            el.querySelector('.error').textContent = e.message;
            walk.disabled = false;
        }
    });
    // People's featured routes can be reported (team routes have no author).
    const report = el.querySelector('[data-report]');
    if (route.author) myId().then((me) => { report.hidden = route.author.id === me; });
    report.addEventListener('click', () => { close(); reportSheet('route', route.id, { user: route.author }); });
    try {
        const full = (await api('/routes/curated/' + route.id)).data;
        const box = el.querySelector('#curated-photos');
        if (box && full.photos.length) {
            box.innerHTML = full.photos.map((p) => `<img src="${esc(mediaUrl(p.thumb_url))}" alt="${esc(p.caption || '')}">`).join('');
        }
    } catch { /* photos are optional */ }
}

// ------------------------------------------------------------------ shared links (App Links, Play Install Referrer)

const PENDING = 'crv.pendingLink';
const REFERRER_CHECKED = 'crv.referrerChecked';
const LINK_TYPES = /^(?:(route|walk|club|user|city|plan|tour):[1-9]\d{0,17}|invite:[a-z0-9]{10})$/;

/** What to ask the server about: an App Link's path, or a Play referrer "type:id" (or "invite:code"); null for anything else. */
function linkTarget(value) {
    if (!value) return null;
    if (web && /^\/[a-z@]/.test(value)) return value; // from one of the site's own pages: ?open=/r/…
    try {
        const u = new URL(value);
        if (u.protocol === 'https:' && (!build.linkHost || u.hostname === build.linkHost)) return u.pathname;
        if (u.protocol === 'https:' || u.protocol === 'http:') return null;
    } catch { /* not a URL: a referrer value */ }
    let v = String(value);
    const m = /(?:^|&)referrer=([^&]*)/.exec(v);
    if (m) v = m[1];
    for (let i = 0; i < 2 && v.includes('%'); i++) {
        try { v = decodeURIComponent(v); } catch { break; }
    }
    return LINK_TYPES.test(v) ? v : null;
}

/** Keeps the link until the person is signed in, then opens it. */
function queueLink(value) {
    const target = linkTarget(value);
    if (!target) return;
    localStorage.setItem(PENDING, target);
    if (store.tokens && current && !AUTH_VIEWS.has(current)) openPendingLink();
}

function openPendingLink() {
    const target = localStorage.getItem(PENDING);
    if (!target || !store.tokens) return false;
    localStorage.removeItem(PENDING);
    show('link', target);
    return true;
}

async function viewLink(target) {
    app.innerHTML = `<p class="muted" style="margin-top:2rem">${tr('Άνοιγμα συνδέσμου…')}</p>`;
    let link;
    try {
        link = (await api('/links/resolve?target=' + encodeURIComponent(target))).data;
    } catch (e) {
        if (current !== 'link') return;
        linkError(e.status === 404 ? tr('Δεν βρέθηκε, ή δεν είναι πια διαθέσιμο σε σένα.') : e.message);
        return;
    }
    if (current !== 'link') return;
    if (link.type === 'city') {
        Object.assign(mapState, { seg: 'city', city: link.slug });
        return show('map');
    }
    if (link.type === 'plan') return replace('plan', link.id);
    if (link.type === 'tour') return replace('tour', link.id);
    if (link.type === 'post') return replace('post', link.id);
    if (link.type === 'invite') return viewInvite(link);
    try {
        await ({ route: linkRoute, walk: linkWalk, club: linkClub, user: linkUser })[link.type](link);
    } catch (e) {
        if (current === 'link') linkError(e.message);
    }
}

function linkError(message) {
    app.innerHTML = `<h1>${tr('Ο σύνδεσμος δεν ανοίγει')}</h1><p class="notice" style="margin-top:1rem">${esc(message)}</p>
        <div class="row"><button class="button button--route" data-home>${tr('Στην αρχική')}</button></div>`;
    app.querySelector('[data-home]').addEventListener('click', () => show('home'));
}

/** Shared header: back to home, title, one muted line. */
function linkHead(title, line) {
    return `<button class="back" data-home>${tr('‹ Πίσω')}</button><h1>${esc(title)}</h1>${line ? `<p class="muted small" style="margin-top:0.3rem">${line}</p>` : ''}`;
}

function linkBind(link) {
    app.querySelector('[data-home]')?.addEventListener('click', () => goBack());
    app.querySelector('[data-web]')?.addEventListener('click', () => window.open(link.web_url, '_blank'));
}

async function linkRoute(link) {
    const r = link.route ?? (await api('/routes/curated/' + link.id)).data;
    // Team routes have no author; people's routes can be reported, except by their author.
    const canReport = !!r.author && r.author.id !== await myId();
    if (current !== 'link') return;
    const duration = r.duration_seconds ?? (r.estimated_minutes ? r.estimated_minutes * 60 : null);
    const difficulty = r.curated?.difficulty ?? r.difficulty;
    app.innerHTML = `${/* esc-check: linkHead() escapes its title */ linkHead(r.title || link.title || tr('Διαδρομή'), r.author ? (tr('από') + ' ') + esc(name(r.author)) : tr('Από την ομάδα CITYROVA'))}
        <div class="lmap-wrap" style="margin-top:1rem"><div id="lmap" class="lmap"></div></div>
        <div class="stats">
            <div><strong>${km(r.distance_meters)}</strong><span>km</span></div>
            <div><strong>${duration ? minutes(duration) : '—'}</strong><span>${r.duration_seconds ? tr('διάρκεια') : tr('περίπου')}</span></div>
            <div><strong>${difficulty ? esc(DIFFICULTY[difficulty] || '—') : esc(cityName(r.city) || '—')}</strong><span>${difficulty ? tr('δυσκολία') : tr('πόλη')}</span></div>
        </div>
        ${r.description ? `<p style="margin-top:1rem;white-space:pre-line">${esc(r.description)}</p>` : ''}
        ${lineOf(r).length ? mainButton('data-walk', 'play', tr('Περπάτησέ την')) : ''}
        <div class="row">${link.web_url ? `<button class="button button--quiet" data-web>${tr('Άνοιγμα σελίδας')}</button>` : ''}
            ${canReport ? `<button class="button button--quiet" data-report>${tr('Αναφορά')}</button>` : ''}</div>`;
    linkBind(link);
    app.querySelector('[data-report]')?.addEventListener('click', () => reportSheet('route', r.id, { user: r.author, onBlocked: () => show('home') }));
    app.querySelector('[data-walk]')?.addEventListener('click', () => walkReady(r));
    const map = await leafletMap(app.querySelector('#lmap'));
    const bounds = window.L.latLngBounds([]);
    addRoutes(map, [{ id: r.id, polyline: r.polyline_shareable ?? r.polyline ?? [] }], bounds, null);
    fitTo(map, bounds, r.city?.center);
}

/** A shared link to a group walk or a club opens its screen, with "Open page" for the website's. */
function linkWalk(link) {
    return viewEvent(link.id, 'link', link.web_url);
}

function linkClub(link) {
    return viewClub(link.id, 'link', link.web_url);
}

/** A shared link to a person opens their profile, with "Open page" for the website's. */
function linkUser(link) {
    return viewUser(link.id, 'link', link.web_url);
}

// ------------------------------------------------------------------ profile tab

/** Rows of walks; a tap opens the walk. */
function walkRows(list) {
    return `<ul class="walks">${list.map((w) => {
        const flag = w.status === 'completed' ? VALIDATION[w.validation_status] : STATUS[w.status];
        return `<li><a href="#" data-id="${w.id}">
            <strong>${km(w.distance_meters)} km</strong>
            ${flag ? `<span class="tag tag--${esc(w.status === 'completed' ? w.validation_status : w.status)}">${esc(flag)}</span>` : `<span class="muted">${clock(w.active_duration_seconds * 1000)}</span>`}
            <span class="when">${esc(w.route?.title || '')}${w.route?.title ? ' · ' : ''}${esc(when(w.started_at))}</span>
        </a></li>`;
    }).join('')}</ul>`;
}

function bindWalkRows() {
    app.querySelectorAll('[data-id]').forEach((a) => a.addEventListener('click', (e) => { e.preventDefault(); show('walk', Number(a.dataset.id)); }));
}

/** The Profile's two sides: "me" (who I am, my walks, clubs and posts) and "play" (everything that is a game). */
const profileHead = (side) => `<header class="bar bar--switch">
        <div class="segments segments--2" role="tablist">
            <button type="button" role="tab" data-side="me" aria-selected="${side === 'me'}">${tr('Εγώ')}</button>
            <button type="button" role="tab" data-side="play" aria-selected="${side === 'play'}">${tr('Παιχνίδι')}</button>
        </div>
        <button type="button" class="round round--soft" data-settings aria-label="${tr('Ρυθμίσεις')}">${ICON.gear}</button></header>`;

async function viewProfile(arg) {
    const side = arg === 'play' ? 'play' : 'me';
    // Still this side of the Profile: switching sides redraws the same screen.
    const alive = () => current === 'profile' && (currentArg === 'play' ? 'play' : 'me') === side;
    app.innerHTML = `${profileHead(side)}<div id="side"><p class="muted" style="margin-top:1rem">${tr('Φόρτωση…')}</p></div>`;
    app.querySelectorAll('[data-side]').forEach((b) => b.addEventListener('click', () => {
        if (b.dataset.side !== side) show('profile', b.dataset.side === 'play' ? 'play' : undefined);
    }));
    app.querySelector('[data-settings]').addEventListener('click', () => show('settings'));
    const root = app.querySelector('#side');
    if (side === 'play') return viewPlay(root);
    let u, walks;
    try {
        const id = await myId();
        [u, walks] = await Promise.all([
            api('/users/' + id).then((r) => r.data),
            api('/walk-sessions?limit=3').then((r) => r.data).catch(() => null),
        ]);
    } catch (e) {
        if (alive()) root.innerHTML = `<p class="error" style="margin-top:1rem">${esc(e.message)}</p>`;
        return;
    }
    if (!alive()) return;
    const row = (go, icon, label) => `<button type="button" data-go="${go}"><span class="menu__main"><i class="menu__ico" aria-hidden="true">${icon}</i><span>${label}</span></span><span aria-hidden="true">›</span></button>`;
    root.innerHTML = `
        <header class="me me--big">
            <button type="button" class="me__edit" data-go="editProfile" aria-label="${tr('Επεξεργασία προφίλ')}">${avatar(u)}<span class="me__pen">${ICON.pen}</span></button>
            <div><h1>${esc(name(u))}</h1>
                <p class="muted">@${esc(u.username)}${u.city ? ', ' + esc(cityName(u.city)) : ''}</p>
                ${levelBadge(u.level)}${u.guide ? `<p class="guide-chip">🎧 ${tr('Πιστοποιημένος ξεναγός')}</p>` : ''}</div>
        </header>
        ${u.bio ? `<p style="margin-top:1rem;white-space:pre-line">${esc(u.bio)}</p>` : ''}
        <div class="stats stats--links">
            <button type="button" data-jump><strong>${u.counts.posts ?? 0}</strong><span>${u.counts.posts === 1 ? tr('ανάρτηση') : tr('αναρτήσεις')}</span></button>
            <button type="button" data-people="followers"><strong>${u.counts.followers ?? 0}</strong><span>${u.counts.followers === 1 ? tr('ακόλουθος') : tr('ακόλουθοι')}</span></button>
            <button type="button" data-people="following"><strong>${u.counts.following ?? 0}</strong><span>${tr('ακολουθεί')}</span></button>
        </div>
        <div id="requests"></div>
        <section class="week" id="week" aria-label="${tr('Η εβδομάδα σου')}" hidden></section>
        <div id="buddies-card" class="buddies-slot"></div>
        <div class="section-head"><h2 class="section-title">${tr('Πρόσφατες βόλτες')}</h2>
            <button type="button" class="linkish" data-go="walks">${tr('Όλες')} ›</button></div>
        ${walks === null ? `<p class="error">${tr('Δεν φόρτωσαν οι βόλτες σου.')}</p>` : walks.length ? walkRows(walks) : `<p class="notice">${NO_WALKS}</p>`}
        <section id="my-tours" hidden></section>
        <nav class="menu" aria-label="${tr('Προφίλ')}">
            ${row('safety', '🛡️', tr('Κέντρο Ασφάλειας'))}
            ${row('month', '📅', tr('Ο μήνας μου'))}
            ${row('saved', '🔖', tr('Αποθηκευμένα'))}
            ${row('editProfile', '✏️', tr('Επεξεργασία προφίλ'))}
            ${row('features', '🧭', tr('Τι μπορώ να κάνω εδώ'))}
            ${u.guide ? '' : row('guideApply', '🎙️', tr('Γίνε πιστοποιημένος ξεναγός'))}
        </nav>
        <p class="muted small" style="margin-top:0.6rem">${u.profile_visibility === 'public' ? tr('Δημόσιο προφίλ: το βλέπει ο καθένας, και στη σελίδα σου στο cityrova.gr.') : tr('Ιδιωτικό προφίλ: όσοι θέλουν να σε ακολουθήσουν περιμένουν την έγκρισή σου.')}</p>
        <div class="section-head"><h2 class="section-title">Walking Clubs</h2>
            <button type="button" class="linkish" data-go="clubs">${tr('Όλα')} ›</button></div>
        <div id="my-clubs"><p class="muted">${tr('Φόρτωση…')}</p></div>
        <h2 class="section-title" id="my-posts-title">${tr('Οι αναρτήσεις μου')}</h2>
        <div id="my-posts"><p class="muted">${tr('Φόρτωση…')}</p></div>
        <div class="row" hidden><button class="button button--quiet" type="button" data-more-posts>${tr('Περισσότερες')}</button></div>`;
    bindWalkRows();
    app.querySelectorAll('[data-go]').forEach((b) => b.addEventListener('click', () => show(b.dataset.go)));
    app.querySelectorAll('[data-people]').forEach((b) => b.addEventListener('click', () => show('people', { kind: b.dataset.people, id: u.id, mine: true })));
    app.querySelector('[data-jump]').addEventListener('click', () => app.querySelector('#my-posts-title').scrollIntoView({ behavior: 'smooth' }));
    buddiesCard(app.querySelector('#buddies-card'));
    if (u.guide) profileTours(app.querySelector('#my-tours'), u.id, { mine: true });
    walkDays().then((days) => {
        const box = app.querySelector('#week');
        if (!alive() || !box) return;
        const week = lastWeek(days);
        const n = streakOf(days);
        const walked = week.filter((d) => d.walked).length;
        box.innerHTML = `<div class="week__head"><strong>${tr('Η εβδομάδα σου')}</strong>
            ${n >= 2 ? `<span class="week__streak">${ICON.flame}${tr('{n} μέρες στη σειρά', { n })}</span>`
                : `<span class="muted small">${tr('{n} από 7 μέρες', { n: walked })}</span>`}</div>
            <ol class="week__days">${week.map((d) => `<li class="${d.walked ? 'week__on' : ''}${d.today ? ' week__today' : ''}">
                <i></i><span aria-hidden="true">${esc(d.label)}</span>
                <span class="visually-hidden">${esc(d.full)}: ${d.walked ? tr('βόλτα') : tr('χωρίς βόλτα')}</span></li>`).join('')}</ol>`;
        box.hidden = false;
    }).catch(() => { /* the week stays hidden offline */ });

    api('/me/follow-requests?limit=100').then((r) => {
        if (!alive() || !r.data.length) return;
        const n = r.data.length + (r.meta?.next_cursor ? '+' : '');
        app.querySelector('#requests').innerHTML = `<button type="button" class="notice notice--button" data-go-requests>
            ${r.data.length === 1 && !r.meta?.next_cursor ? tr('1 άτομο θέλει να σε ακολουθήσει') : tr('{n} άτομα θέλουν να σε ακολουθήσουν', { n })} ›</button>`;
        app.querySelector('[data-go-requests]').addEventListener('click', () => show('requests'));
    }).catch(() => {});

    api('/clubs?mine=1&limit=20').then((r) => {
        if (!alive()) return;
        const box = app.querySelector('#my-clubs');
        box.innerHTML = r.data.length ? `<ul class="cards">${r.data.map(clubCard).join('')}</ul>` : `<p class="muted">${tr('Δεν είσαι μέλος σε κανένα Walking Club. Θα τα βρεις στην Ανακάλυψη.')}</p>`;
        bindClubCards(box);
    }).catch((e) => { if (alive()) app.querySelector('#my-clubs').innerHTML = `<p class="error">${esc(e.message)}</p>`; });

    // My posts, newest first, 10 at a time.
    const box = app.querySelector('#my-posts');
    const moreBtn = app.querySelector('[data-more-posts]');
    let cursor = null;
    let shown = 0;
    const mine = [];
    const page = async () => {
        moreBtn.disabled = true;
        try {
            const r = await api('/users/' + u.id + '/posts?limit=10' + (cursor ? '&cursor=' + encodeURIComponent(cursor) : ''));
            if (!alive()) return;
            if (!shown) box.innerHTML = '';
            box.insertAdjacentHTML('beforeend', r.data.map((p) => postCard(p)).join(''));
            drawPostMaps(box, r.data);
            mine.push(...r.data);
            bindPosts(box, mine, { onGone: () => { if (alive()) show('profile'); } });
            shown += r.data.length;
            cursor = r.meta?.next_cursor || null;
            moreBtn.parentElement.hidden = !cursor;
            if (!shown) box.innerHTML = `<p class="muted">${tr('Δεν έχεις αναρτήσει ακόμη. Όταν μοιράζεσαι μια βόλτα, εμφανίζεται εδώ.')}</p>`;
        } catch (e) {
            if (alive()) box.insertAdjacentHTML('beforeend', `<p class="error">${esc(e.message)}</p>`);
        } finally {
            moreBtn.disabled = false;
        }
    };
    moreBtn.addEventListener('click', page);
    page();
}

// ------------------------------------------------------------------ the city, and its curated routes (Discover, the Feed, the map)

/** Makes sure there is a city to show: the person's own, unless they picked another. */
async function ensureCity() {
    cities ??= (await api('/cities')).data;
    mapState.city ??= await homeCity();
    return mapState.city;
}

/** The city as a button. Without an argument, its HTML; with one, fills it in and binds it (onChange: another was picked). */
function cityButton(onChange) {
    if (!onChange) return `<button type="button" class="city-button" data-city-button hidden aria-label="${tr('Άλλαξε πόλη')}"><span></span>${ICON.down}</button>`;
    const b = app.querySelector('[data-city-button]');
    if (!b) return null;
    b.addEventListener('click', () => citySheet(onChange));
    ensureCity().then(async () => {
        const at = cities.find((c) => c.slug === mapState.city)
            ?? (mapState.country ? await loadCitiesIn(mapState.country).catch(() => []) : []).find((c) => c.slug === mapState.city);
        if (!b.isConnected) return;
        b.querySelector('span').textContent = at ? cityName(at) : tr('Διάλεξε πόλη');
        b.hidden = false;
    }).catch(() => { /* offline: no city to change */ });
    return null;
}

/** Country, then city: a new country opens on its largest city. */
async function citySheet(onChange) {
    const el = sheet(`<h2>${tr('Διάλεξε πόλη')}</h2><form class="stack-form" data-city-form><p class="muted">${tr('Φόρτωση…')}</p></form>`);
    const form = el.querySelector('form');
    form.addEventListener('submit', (e) => {
        e.preventDefault();
        const slug = form.city?.value;
        if (!slug) return;
        Object.assign(mapState, { city: slug, country: form.country.value });
        el.remove();
        onChange();
    });
    try {
        await ensureCity();
        const code = mapState.country || cities.find((c) => c.slug === mapState.city)?.country_code;
        const [countries, inCountry] = await Promise.all([loadCountries(), code ? loadCitiesIn(code) : []]);
        const options = (list) => list.map((c) => `<option value="${esc(c.slug)}"${c.slug === mapState.city ? ' selected' : ''}>${esc(cityName(c))}</option>`).join('');
        form.innerHTML = `<label>${tr('Χώρα')} <select name="country">${countries.map((c) =>
            `<option value="${esc(c.code)}"${c.code === code ? ' selected' : ''}>${esc(c.name)}</option>`).join('')}</select></label>
            <label>${tr('Πόλη')} <select name="city">${options(inCountry)}</select></label>
            <div class="row"><button class="button button--route" type="submit">${tr('Δείξε την πόλη')}</button>
                <button class="button button--quiet" type="button" data-close>${tr('Κλείσιμο')}</button></div>`;
        form.country.addEventListener('change', async () => { form.city.innerHTML = options(await loadCitiesIn(form.country.value).catch(() => [])); });
    } catch (e) {
        form.innerHTML = `<p class="error">${esc(e.message)}</p>`;
    }
}

/** The curated routes of the city on show. */
async function curatedNearby() {
    const city = await ensureCity();
    return city ? (await api('/routes/curated?city=' + encodeURIComponent(city))).data : [];
}

function curatedList(list) {
    return `<ul class="curated">${list.map((c) => `
        <li><button type="button" data-route="${c.id}">
            <img src="${c.cover ? esc(mediaUrl(c.cover.url || c.cover.thumb_url)) : 'img/path.webp'}" alt="" loading="lazy">
            <span class="curated__text">
                <strong>${esc(c.title || tr('Διαδρομή'))}</strong>
                <span class="small">${km(c.distance_meters)} km${c.estimated_minutes ? ' · ~' + c.estimated_minutes + (' ' + tr('λεπ.')) : ''}${c.difficulty ? ' · ' + esc(DIFFICULTY[c.difficulty] || '') : ''}</span>
                <span class="small">${c.author ? (tr('από') + ' ') + esc(name(c.author)) : tr('Από την ομάδα CITYROVA')}</span>
            </span>
        </button></li>`).join('')}</ul>`;
}

const bindCurated = (box, list) => box.querySelectorAll('[data-route]').forEach((b) =>
    b.addEventListener('click', () => curatedDetail(list.find((c) => c.id === Number(b.dataset.route)))));

/** The Map tab on one of its sides. */
function openMap(seg) {
    mapState.seg = seg;
    show('map');
}

// ------------------------------------------------------------------ for social.js

export {
    app, api, esc, name, cityName, show, replace, goBack, km, ago, time, when, dateOnly, mediaUrl, leafletMap, onLeave, isCurrent,
    siteUrl, WORDMARK, fieldErrors, loadCityOptions, signOut, USERNAME, postCard, drawPostMaps, isShowing, askLocation, locationAllowed,
    decode, clock, drawLine, Share, Files, Recorder, own, store, walkDays, streakOf, lastWeek, renderLive, loadTags, loadAnnouncement,
    curatedNearby, curatedList, bindCurated, curatedDetail, cityButton, openMap, isReturning, leaveTo, showPassword, copyText, walking,
    AppPlugin, DEBUG, endSession,
};

// ------------------------------------------------------------------ Android's Back button

/**
 * Back closes what is on top (the chest opening, a sheet), else goes to the screen below, else to the Feed. Sign-up
 * screens go to sign-in. On the Feed and on sign-in, where there is nothing below, it asks before leaving the app.
 */
async function hardwareBack() {
    if (!current || document.getElementById('boot')) return; // still opening
    if (closeTop()) return;
    if (!(await mayLeave(app))) return;
    if (AUTH_VIEWS.has(current)) return current === 'login' || current === 'pendingDeletion' ? confirmExit() : show('login');
    if (back()) return;
    if (current !== 'home') return show('home');
    return confirmExit();
}

/** Closes what is on top of the screen; false when nothing is. */
function closeTop() {
    const chest = document.querySelector('.chest-takeover');
    if (chest) { chest.click(); return true; }
    const open = [...document.querySelectorAll('.sheet')].at(-1);
    if (open) { closeSheet(open); return true; }
    return introBack();
}

/** During a walk the app only steps aside, so the walk is there when it opens again; the recording never stops. */
async function confirmExit() {
    const text = { recording: tr('Η βόλτα συνεχίζει να καταγράφεται.'), paused: tr('Η βόλτα σου μένει σε παύση.') }[live.state] || '';
    if (!(await confirmSheet({ title: tr('Θέλεις να βγεις από την εφαρμογή;'), text, yes: tr('Έξοδος') }))) return;
    if (live.state === 'recording' || live.state === 'paused') AppPlugin.minimizeApp();
    else AppPlugin.exitApp();
}

// ------------------------------------------------------------------ boot

if (Recorder) {
    Recorder.addListener('walkUpdate', setLive);
    Recorder.addListener('authRequired', async () => {
        if ((await refresh()) === false) signOut();
    });
}

// ---- in the browser

const WANTED = 'crv.wanted';
/** What the page was opened on, to show once signed in. Kept in the tab over a trip to Google's page. */
let landing = null;

function openWanted() {
    if (!web) return false;
    let entry = landing && !AUTH_VIEWS.has(landing.view) ? landing : null;
    try { entry ??= JSON.parse(sessionStorage.getItem(WANTED)); } catch { /* none */ }
    landing = null;
    sessionStorage.removeItem(WANTED);
    if (!entry || !SCREENS[entry.view] || AUTH_VIEWS.has(entry.view)) return false;
    openEntry(entry);
    return true;
}

async function bootWeb() {
    document.documentElement.classList.add('web');
    titleFrom(app, () => (current === 'home' ? '' : current === 'profile' ? tr('Προφίλ') : null));
    startWide(app, () => current);
    startDesk();
    // On a computer the tabs stand on the left (app.css, html.web), under the name and over the way to the website.
    tabs.insertAdjacentHTML('afterbegin', `<a class="rail__brand brand" href="${esc(web.base)}app">${WORDMARK}</a>`);
    tabs.insertAdjacentHTML('beforeend', `<a class="rail__site" href="${esc(web.base)}">cityrova.gr ↗</a>`);
    const query = new URLSearchParams(location.search);
    landing = nav.first();
    if (query.get('open')) {
        queueLink(query.get('open'));
        landing = null;
    }
    if (localStorage.getItem(LEFT)) await endWebSession();
    const session = localStorage.getItem(LEFT) ? false : await refresh();
    if (session === null) { // the server could not be reached
        app.innerHTML = `<h1 style="margin-top:2rem">${tr('Χωρίς σύνδεση')}</h1>
            <p class="notice" style="margin-top:1rem">${tr('Δεν υπάρχει σύνδεση με τον διακομιστή.')}</p>
            <div class="row"><button type="button" class="button button--route" data-again>${tr('Δοκίμασε ξανά')}</button></div>`;
        app.querySelector('[data-again]').addEventListener('click', () => location.reload());
        return bootDone();
    }
    if (query.get('google')) return googleReturn(query.get('google'));
    if (!store.tokens) {
        const open = landing;
        landing = null;
        if (open && AUTH_VIEWS.has(open.view)) return openEntry({ view: open.view in { register: 1, forgot: 1 } ? open.view : 'login' });
        if (open && open.view !== 'home') sessionStorage.setItem(WANTED, JSON.stringify({ view: open.view, arg: open.arg }));
        return show('login');
    }
    if (!(await deletionPending())) openStart();
}

// ---- everywhere

(async () => {
    if (web) return bootWeb();
    // A shared link the app was opened with, later ones while it runs, and (first launch only) the
    // Play Install Referrer of an install that started from a shared link's store button.
    AppPlugin?.addListener('appUrlOpen', ({ url }) => queueLink(url));
    AppPlugin?.addListener('backButton', hardwareBack);
    await restoreSession();
    const firstRun = Links && !localStorage.getItem(REFERRER_CHECKED);
    const [config, launch, referrer] = await Promise.all([
        within(Links?.config(), 8000),
        within(AppPlugin?.getLaunchUrl(), 8000),
        firstRun ? within(Links.installReferrer(), 8000) : null,
    ]);
    if (config?.apiBase) Object.assign(build, { apiBase: config.apiBase, linkHost: config.linkHost, googleSignIn: config.googleSignIn === true });
    // Push only in builds made with the owner's Firebase file; listening now keeps a tap that started the app.
    if (config?.push === true) setUpPush(PushPlugin, { platform, signedIn: () => !!store.tokens });
    if (launch?.url) queueLink(launch.url);
    if (firstRun) {
        localStorage.setItem(REFERRER_CHECKED, '1');
        if (referrer?.referrer && !localStorage.getItem(PENDING)) queueLink(referrer.referrer);
    }
    if (!store.tokens) return show('login');
    await Recorder?.configure({ apiBase: store.api, token: store.tokens.access_token });
    const s = await Recorder?.status().catch(() => null);
    if (s && (s.state === 'recording' || s.state === 'paused')) {
        checkAnswers();
        return show('record');
    }
    if (!(await deletionPending())) openStart();
})();
