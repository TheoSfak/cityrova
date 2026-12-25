// The app in a browser, at cityrova.gr/app: the settings its page carries, and an address for every screen, with the
// browser's Back and Forward. The server puts <meta name="cityrova-web"> in the page (WebAppController.php). Without
// it, in the phone app and in the plain preview of these files, web is null and nothing here runs.

/** { base, version, app, google, play, lang } or null. */
export const web = (() => {
    try { return JSON.parse(document.querySelector('meta[name="cityrova-web"]').content); } catch { return null; }
})();

/** In a browser with a mouse: texts say click, and Enter sends. */
export const mouse = !!web && !!globalThis.matchMedia?.('(hover: hover) and (pointer: fine)').matches;

const root = web ? web.base + 'app' : '';

// ---------------------------------------------------------------- a screen's address

const ID = /^[1-9]\d{0,17}$/;
const SLUG = /^[a-z0-9-]{1,90}$/;
/** Screens about one thing, by its id. */
const BY_ID = new Set(['walk', 'plan', 'post', 'user', 'club', 'clubMembers', 'event', 'eventChat', 'eventPeople', 'thread', 'follow',
    'ping', 'challenge', 'squad', 'tour', 'coupon']);
/** Forms: with { id } to change something there is, with {} for a new one. */
const FORMS = new Set(['clubEdit', 'eventEdit', 'tourEdit']);
/** Screens that open on their own, and what else they take. */
const ALONE = {
    login: null, register: null, forgot: null,
    home: null, discover: null, record: null, map: null, profile: /^play$/,
    walks: null, settings: null, features: null, editProfile: /^city$/, requests: null, buddies: null, safety: null, saved: null,
    achievements: null, month: null, tours: null, guideApply: null, squads: null, bingo: null, fog: SLUG, places: SLUG, coupons: null,
    explore: null, friends: null, plans: null, planner: ID, messages: null, notifications: null, walkers: null, challenges: null,
    events: null, clubs: null, compose: null, theme: SLUG,
};
const kebab = (s) => s.replace(/[A-Z]/g, (c) => '-' + c.toLowerCase());
const camel = (s) => s.replace(/-([a-z])/g, (m, c) => c.toUpperCase());

/** The address of a screen. One that needs more than an id to open (a draft, a list of people) has only its name. */
export function address(view, arg) {
    if (view === 'home') return root;
    const part = FORMS.has(view) ? arg?.id : arg;
    const takes = BY_ID.has(view) || FORMS.has(view) ? ID : ALONE[view];
    return root + '/' + kebab(view) + (part !== undefined && part !== null && takes?.test(String(part)) ? '/' + part : '');
}

/** The screen an address names, as { view, arg }; null when it names none, or one that cannot open from its address. */
export function screenAt(pathname) {
    if (pathname !== root && !pathname.startsWith(root + '/')) return null;
    const [name, part, more] = pathname.slice(root.length + 1).replace(/\/$/, '').split('/');
    if (!name) return { view: 'home' };
    const view = camel(name);
    if (more !== undefined) return null;
    if (BY_ID.has(view)) return ID.test(part ?? '') ? { view, arg: Number(part) } : null;
    if (FORMS.has(view)) return part === undefined ? (view === 'tourEdit' ? null : { view, arg: {} }) : ID.test(part) ? { view, arg: { id: Number(part) } } : null;
    if (!Object.hasOwn(ALONE, view)) return null;
    if (part === undefined) return { view };
    return ALONE[view]?.test(part) ? { view, arg: ALONE[view] === ID ? Number(part) : part } : null;
}

// ---------------------------------------------------------------- the browser's history

/** What can be kept in the browser's history: functions and the like fall away. */
const plain = (v) => JSON.parse(JSON.stringify(v ?? null));

/**
 * Keeps the browser's history in step with the app's screens. Every entry holds its screen and the ones below it, so
 * the browser's Back, Forward and Reload bring back exactly what was there.
 * hooks: screen() what is on show, as { view, arg, tab, trail }; apply(entry) shows an entry the person went to;
 * blocked() whether something stops them (a sheet, something unsaved); unblock() closes it or asks, and resolves to
 * whether to go on after all; unsaved() whether closing the page would lose something.
 */
export function startHistory(hooks) {
    history.scrollRestoration = 'manual';
    let here = Number.isInteger(history.state?.i) ? history.state.i : 0;
    let travelling = false;     // our own history.go() is on its way; its popstate is not the person's
    const waiting = [];         // what to write once it has arrived
    const gone = new Set();     // entries about something that no longer exists

    const run = (step) => { if (travelling) waiting.push(step); else step(); };
    const arrived = () => {
        clearTimeout(late);
        travelling = false;
        while (waiting.length && !travelling) waiting.shift()();
    };
    let late = 0;
    const travel = (by) => run(() => {
        travelling = true;
        history.go(by);
        late = setTimeout(arrived, 1500); // there was no such entry: nothing will arrive
    });
    const write = (how) => {
        const s = hooks.screen();
        const state = { crv: 1, i: here, view: s.view, arg: plain(s.arg) ?? undefined, tab: s.tab, trail: plain(s.trail) };
        const url = address(s.view, s.arg);
        run(() => history[how](state, '', url));
    };

    window.addEventListener('popstate', async ({ state }) => {
        if (travelling) return arrived();
        if (!state?.crv || state.i === here) return;
        const by = state.i - here;
        if (hooks.blocked()) {
            travel(-by); // the browser has moved already: back to where the app still is, then close or ask
            if (await hooks.unblock()) run(() => history.go(by));
            return;
        }
        here = state.i;
        if (gone.has(here) && !(here === 0 && by < 0)) return history.go(by < 0 ? -1 : 1);
        hooks.apply(gone.has(here) ? null : state);
    });
    window.addEventListener('beforeunload', (e) => { if (hooks.unsaved()) e.preventDefault(); });

    return {
        /** The number of the entry on show, kept with each screen below so that Back finds it. */
        here: () => here,
        push() {
            here++;
            for (const i of gone) if (i >= here) gone.delete(i);
            write('pushState');
        },
        replace: () => write('replaceState'),
        /** The app went back to a screen below by itself: the browser goes to that screen's entry too. */
        backTo(i) {
            if (!Number.isInteger(i) || i >= here) return write('replaceState');
            const by = i - here;
            here = i;
            travel(by);
        },
        forget: (i) => { if (Number.isInteger(i)) gone.add(i); },
        /** What the page was opened on: the same screen again after a reload, else the one its address names. */
        first: () => (history.state?.crv ? plain(history.state) : screenAt(location.pathname)),
    };
}

/** The tab's title follows the screen's own heading, or what fixed() gives where the heading is something else. */
export function titleFrom(app, fixed) {
    let due = 0;
    const set = () => {
        due = 0;
        const h = fixed() ?? app.querySelector('h1')?.textContent.trim();
        document.title = h && h !== 'CITYROVA' ? h + ' | CITYROVA' : 'CITYROVA';
    };
    new MutationObserver(() => { due ||= setTimeout(set, 150); }).observe(app, { childList: true, subtree: true, characterData: true });
}
