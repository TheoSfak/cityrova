// The Feed tab. On top, one big card answers "what do I do now?": it is chosen from what is going on (a buddy who
// shows where they walk, a walk invitation, tonight's group walk…). A pink route line runs from it through the
// person's stops (the first steps of a newcomer, later the days of the week) to what is happening and the feed.
// Shares app.js's helpers; only functions are used from it at run time, so the import cycle is safe.

import { tr, intl } from './i18n.js';
import { web } from './web.js';
import {
    app, api, esc, name, show, km, time, mediaUrl, isCurrent, onLeave, own, store, ICON, backgrounded, BG_RECHECK_MS,
    walkDays, streakOf, lastWeek, renderLive, loadTags, loadAnnouncement, curatedNearby, curatedDetail,
} from './app.js';
import { loadFeed } from './feed.js';
import { myProfile, buddies, loadBadge, renderFollowing, sheet } from './social.js';
import { avatar } from './profile.js';
import { loadPings, answerPing } from './pings.js';
import { loadNoteBadge } from './notifications.js';
import { renderOut } from './whereabouts.js';
import { weekBox } from './squads.js';
import { celebrate } from './points.js';
import { introOnce, news } from './walkthrough.js';

/** How long the card waits for the server before it settles for "go for a walk". */
const WAIT_MS = 2500;
const soft = (promise, fallback) => promise.catch(() => fallback);

export function viewHome() {
    const hour = new Date().getHours();
    app.innerHTML = `
        <div class="route" id="route">
            <svg class="route__line" aria-hidden="true"><path pathLength="1"/></svg>
            <section class="now">
                <img class="now__photo" id="now-photo" src="${PHOTO.sea}" alt="">
                <header class="now__bar">
                    <p class="now__hello"><span>${hour >= 4 && hour < 12 ? tr('Καλημέρα') : tr('Καλησπέρα')}</span><span id="hello-name"></span></p>
                    <button type="button" class="round" data-new aria-label="${tr('Νέο')}">${ICON.plus}</button>
                    <button type="button" class="round" data-go="messages" aria-label="${tr('Μηνύματα')}">${ICON.chat}<b class="badge" id="dm-badge" hidden></b></button>
                    <button type="button" class="round" data-go="notifications" aria-label="${tr('Ειδοποιήσεις')}">${ICON.bell}<b class="badge" id="note-badge" hidden></b></button>
                </header>
                <div class="now__body" id="now"></div>
            </section>
            <div class="now__acts" id="now-acts"></div>
            <p class="error now__err" id="now-err" role="alert"></p>
            <section id="stops" class="stops" hidden></section>
            <div id="happening" class="happening">
                <div id="ann"></div>
                <section id="pings" class="pings"></section>
                <section id="out" class="following" aria-label="${tr('Σου δείχνουν πού είναι')}"></section>
                <section id="following" class="following" aria-label="${tr('Σου δείχνουν πού περπατούν')}"></section>
                <section id="live" class="live" aria-label="${tr('Περπατούν τώρα')}"></section>
                <section id="tags" aria-label="${tr('Προσκλήσεις συνοδοιπόρου')}"></section>
            </div>
            <div id="peek" class="peek"></div>
        </div>
        <h2 class="visually-hidden">${tr('Ροή')}</h2>
        <div id="news"></div>
        <div id="feeds">
            <div id="feed-top" class="feed"></div>
            <div id="memory"></div>
            <section id="week-box" class="week-box" aria-label="${tr('Αυτή την εβδομάδα')}"></section>
            <div id="feed"></div>
            <div id="feed-end" aria-hidden="true"></div>
        </div>
        <p class="error" id="err" role="alert"></p>`;
    app.querySelectorAll('[data-go]').forEach((b) => b.addEventListener('click', () => show(b.dataset.go)));
    app.querySelector('[data-new]').addEventListener('click', newSheet);
    routeLine(app.querySelector('#route'));

    myProfile().then((me) => {
        const h = app.querySelector('#hello-name');
        if (me && h && isCurrent('home')) h.textContent = ', ' + name(me.profile).split(' ')[0];
    });

    // ---- the card: drawn once everything it chooses from has answered (or WAIT_MS passed), then kept up to date
    const d = { live: [], following: [], pings: [], events: [], friends: null, days: null, routes: [] };
    let ready = false, shown = null;
    const draw = () => {
        if (!ready || !isCurrent('home')) return;
        const c = choose(d);
        if (c.key !== shown) {
            shown = c.key;
            drawNow(c);
        }
        hidePromoted(c);
    };
    let timer = null;
    const pollLive = async () => {
        if (backgrounded()) { timer = setTimeout(pollLive, BG_RECHECK_MS); return; }
        try {
            const [r, shared, out] = await Promise.all([api('/live-walks'), soft(api('/live-locations'), null), soft(api('/shared-locations'), null)]);
            if (!isCurrent('home')) return;
            d.live = r.data;
            renderLive(r.data);
            if (shared) { d.following = shared.data; renderFollowing(shared.data); }
            if (out) renderOut(out.data);
            draw();
            loadNoteBadge();
            timer = setTimeout(pollLive, r.meta?.poll_after_ms || 30000);
        } catch { if (isCurrent('home')) timer = setTimeout(pollLive, 60000); }
    };
    const friends = soft(buddies(), null);
    const days = soft(walkDays(), null);
    const routes = soft(curatedNearby(), []);
    const pings = (list) => { d.pings = list; draw(); };
    const settle = () => { ready = true; draw(); };
    Promise.all([
        pollLive(),
        loadPings(app.querySelector('#pings'), pings),
        soft(api('/walk-events?scope=upcoming&limit=10').then((r) => { d.events = r.data; }), null),
        friends.then((x) => { d.friends = x; }),
        days.then((x) => { d.days = x; }),
        routes.then((x) => { d.routes = x; }),
    ]).then(settle);
    const late = setTimeout(settle, WAIT_MS);

    days.then((x) => drawStops(x));
    loadBadge();
    // A new account's introduction goes first; the announcement and new badges come once it is over.
    const intro = introOnce();
    intro.then((on) => {
        if (on || !isCurrent('home')) return;
        loadAnnouncement();
        app.querySelector('#news').innerHTML = news();
    });
    weekBox(app.querySelector('#week-box'));
    loadTags();
    Promise.all([loadFeed(), routes]).then(([any, list]) => { if (!any) peekRoutes(list); });
    // New badges unlocked since the app last looked (a confirmed co-walk, older walks counted now…).
    setTimeout(async () => { if (!(await intro) && isCurrent('home')) celebrate(); }, 1200);
    onLeave(() => { clearTimeout(timer); clearTimeout(late); });
}

/** Nothing in the feed yet, not even from the city: two ready routes take its place under the line. */
function peekRoutes(list) {
    const box = app.querySelector('#peek');
    if (!box || !isCurrent('home') || box.childElementCount || list.length < 2) return;
    const two = list.slice(0, 2);
    box.innerHTML = two.map((r, i) => `<button type="button" class="peek__tile" data-route="${r.id}">
        <img src="${r.cover ? esc(mediaUrl(r.cover.url || r.cover.thumb_url)) : [PHOTO.path, PHOTO.hill][i]}" alt=""><span>${esc(r.title || tr('Διαδρομή'))}, ${km(r.distance_meters)} km</span></button>`).join('');
    box.querySelectorAll('[data-route]').forEach((b, i) => b.addEventListener('click', () => curatedDetail(two[i])));
}

/** The ＋ button: everything a person can start for others. */
function newSheet() {
    const item = (go, icon, title, sub) => `<button type="button" data-go="${go}"><span class="menu__main"><i class="menu__ico" aria-hidden="true">${icon}</i>
        <span>${title}<span class="menu__sub muted small">${sub}</span></span></span><span aria-hidden="true">›</span></button>`;
    const el = sheet(`<h2>${tr('Τι θέλεις να ξεκινήσεις;')}</h2>
        <nav class="menu">
            ${item('pingNew', '👋', tr('Πάμε βόλτα;'), tr('Ρώτα τους Walking Buddies σου ποιος έρχεται'))}
            ${item('compose', '📸', tr('Ανάρτηση'), tr('Γράψε στην πόλη σου ή σε όσους σε ακολουθούν'))}
            ${item('eventEdit', '📅', tr('Νέα ομαδική βόλτα'), tr('Διάλεξε μέρα, ώρα και σημείο συνάντησης'))}
            ${item('planner', '🗺️', tr('Σχεδίασε διαδρομή'), tr('Βάλε σημεία στον χάρτη, δες χιλιόμετρα και ώρα'))}
        </nav>
        <div class="row"><button type="button" class="button button--quiet" data-close>${tr('Κλείσιμο')}</button></div>`);
    el.querySelectorAll('[data-go]').forEach((b) => b.addEventListener('click', () => {
        el.remove();
        show(b.dataset.go, b.dataset.go === 'eventEdit' ? {} : undefined);
    }));
}

// ====================================================================== what now?

const PHOTO = { sea: 'img/sea.webp', street: 'img/street.webp', laugh: 'img/laugh.webp', dusk: 'img/dusk.webp', path: 'img/path.webp', hill: 'img/hill.webp', group: 'img/group.webp' };

const sameDay = (a, b) => a.toDateString() === b.toDateString();
const DAY = 86400000;

/** When a group walk starts, as the card's label: "Απόψε 19:30", "Αύριο 10:00", "Σάββατο 18:00". */
function whenPill(iso) {
    const t = new Date(iso), now = new Date(), at = time(iso);
    if (sameDay(t, now)) return t.getHours() >= 18 ? tr('Απόψε {time}', { time: at }) : tr('Σήμερα {time}', { time: at });
    if (sameDay(t, new Date(Date.now() + DAY))) return tr('Αύριο {time}', { time: at });
    return t.toLocaleDateString(intl, { weekday: 'long' }) + ' ' + at;
}

/** The one thing to suggest now, the most pressing first. Always something: at the least, a walk. */
function choose(d) {
    const s = d.following[0];
    if (s) {
        return {
            key: 'follow' + s.session_id, photo: PHOTO.dusk, pill: tr('Τώρα'), title: tr('{name} περπατάει', { name: name(s.walker) }),
            faces: [s.walker], line: tr('Σου δείχνει πού είναι'), hide: `[data-follow="${s.session_id}"]`,
            go: [tr('Δες στον χάρτη'), () => show('follow', s.session_id)],
            more: [tr('Έρχομαι κι εγώ'), () => show('pingNew', { to: s.walker })],
        };
    }
    const w = d.live.find((x) => x.can_cheer) || d.live[0];
    if (w) {
        return {
            key: 'live' + w.session_id, photo: PHOTO.dusk, pill: tr('Τώρα'), title: tr('{name} περπατάει', { name: name(w.walker) }),
            faces: [w.walker], line: tr('Από τις {time}', { time: esc(time(w.started_at)) }),
            go: [tr('Έρχομαι κι εγώ'), () => show('pingNew', { to: w.walker })],
            more: [tr('Στείλε cheer'), () => app.querySelector(`#live [data-session="${w.session_id}"]`)?.scrollIntoView({ behavior: 'smooth', block: 'center' })],
        };
    }
    const p = d.pings.find((x) => !x.is_mine && !x.my_response && x.status === 'active' && new Date(x.expires_at) > new Date());
    if (p) {
        return {
            key: 'ping' + p.id, photo: PHOTO.street, pill: tr('Έως {time}', { time: esc(time(p.expires_at)) }),
            title: p.message.length <= 44 ? p.message : tr('Πάμε μια βόλτα;'),
            faces: [p.author], line: esc([name(p.author), p.area_label].filter(Boolean).join(', ')), hide: `[data-ping="${p.id}"]`,
            go: [tr('Μέσα!'), async () => { await answerPing(p, 'in'); show('ping', p.id); }],
            more: [tr('Δες την'), () => show('ping', p.id)],
        };
    }
    const soon = d.events.filter((e) => e.status !== 'cancelled' && e.phase !== 'ended' && (e.my_participation || e.can?.join))
        .sort((a, b) => new Date(a.starts_at) - new Date(b.starts_at));
    const today = soon.find((e) => sameDay(new Date(e.starts_at), new Date()));
    if (today) return eventCard(today);
    if (d.friends && !d.friends.length) {
        return {
            key: 'buddy', photo: PHOTO.laugh, title: tr('Βρες παρέα για βόλτα'), line: tr('Δες ποιοι περπατούν στην πόλη σου'),
            go: [tr('Βρες παρέα'), () => show('walkers')],
            more: web ? [tr('Σχεδίασε διαδρομή'), () => show('planner')] : [tr('Ξεκίνα βόλτα'), () => show('record')],
        };
    }
    const week = soon.find((e) => new Date(e.starts_at) - Date.now() < 7 * DAY);
    if (week) return eventCard(week);
    if (d.routes.length) {
        const r = d.routes[Math.floor(Date.now() / DAY) % d.routes.length]; // another one each day
        return {
            key: 'route' + r.id, photo: r.cover ? mediaUrl(r.cover.url || r.cover.thumb_url) : PHOTO.path,
            pill: `${km(r.distance_meters)} km${r.estimated_minutes ? ' · ~' + r.estimated_minutes + ' ' + tr('λεπ.') : ''}`,
            title: r.title || tr('Διαδρομή'), line: tr('Έτοιμη διαδρομή στην πόλη σου'),
            go: [tr('Δες τη διαδρομή'), () => curatedDetail(r)],
            more: [tr('Πάμε βόλτα;'), () => show('pingNew')],
        };
    }
    return {
        key: 'walk', photo: [PHOTO.sea, PHOTO.street, PHOTO.path][new Date().getDate() % 3], title: tr('Πάμε βόλτα;'),
        line: d.days && !d.days.size ? tr('Η πρώτη σου διαδρομή σε περιμένει') : tr('Η πόλη σε περιμένει'),
        go: web ? [tr('Σχεδίασε διαδρομή'), () => show('planner')] : [tr('Ξεκίνα'), () => show('record')], // walks are recorded only in the app
        more: [tr('Ρώτα φίλους'), () => show('pingNew')],
    };
}

/** A group walk on the card. "Έρχομαι" joins at once when there is nothing to accept or approve first. */
function eventCard(e) {
    const joinable = e.can?.join, n = e.participant_count ?? 0;
    const plain = joinable && !e.requires_approval && !e.safety_notice;
    const place = esc(e.meeting_point?.label ?? '');
    return {
        key: 'event' + e.id + (joinable ? 'j' : ''), photo: PHOTO.group, pill: e.phase === 'live' ? tr('Τώρα') : esc(whenPill(e.starts_at)), title: e.title,
        faces: e.organizer ? [e.organizer] : [],
        line: !joinable ? tr('Είσαι μέσα. Συνάντηση: {place}', { place }) : n > 1 ? tr('Πάνε {n}, χωράς κι εσύ', { n }) : tr('Συνάντηση: {place}', { place }),
        go: !joinable ? [tr('Δες τη βόλτα'), () => show('event', e.id)] : plain
            ? [tr('Έρχομαι'), async () => { await api('/walk-events/' + e.id + '/join-requests', { method: 'POST', body: { safety_ack: false } }); show('event', e.id); }]
            : [tr('Θέλω να έρθω'), () => show('event', e.id)],
        more: [tr('Δες κι άλλες'), () => show('events')],
    };
}

function drawNow(c) {
    const box = app.querySelector('#now'), acts = app.querySelector('#now-acts'), photo = app.querySelector('#now-photo');
    if (!box) return;
    if (photo.getAttribute('src') !== c.photo) {
        photo.onerror = () => { photo.onerror = null; photo.src = PHOTO.path; };
        photo.src = c.photo;
    }
    const size = c.title.length <= 13 ? 'xl' : c.title.length <= 26 ? 'l' : 'm';
    box.innerHTML = `${c.pill ? `<span class="now__pill">${c.pill}</span>` : ''}
        <h1 class="now__title now__title--${size}">${esc(c.title)}</h1>
        <p class="now__line">${(c.faces || []).map((u) => avatar(u, 'mini-avatar')).join('')}<span>${c.line}</span><i class="now__pin" data-pin></i></p>`;
    acts.innerHTML = `<button type="button" class="now__go" data-now-go>${c.go[0]}</button>
        <button type="button" class="now__more" data-now-more>${c.more[0]}</button>`;
    acts.querySelector('[data-now-more]').addEventListener('click', c.more[1]);
    acts.querySelector('[data-now-go]').addEventListener('click', async (e) => {
        const b = e.currentTarget, err = app.querySelector('#now-err');
        err.textContent = '';
        b.disabled = true;
        try {
            await c.go[1]();
        } catch (x) {
            err.textContent = Object.values(x.fields || {})[0] || x.message;
        }
        b.disabled = false;
    });
}

/** What the card already says is not said again in the list below it. */
function hidePromoted(c) {
    app.querySelectorAll('#following [data-follow], #pings [data-ping]').forEach((x) => { x.hidden = Boolean(c.hide && x.matches(c.hide)); });
    const pings = app.querySelector('#pings');
    pings?.querySelector('.section-title')?.toggleAttribute('hidden', !pings.querySelector('[data-ping]:not([hidden])'));
}

// ====================================================================== the stops on the line

/** A newcomer's three first steps, until they are done or closed; for everyone else, the last seven days. */
async function drawStops(days) {
    const box = app.querySelector('#stops');
    if (!box) return;
    const week = () => {
        if (!days) { box.hidden = true; return; }
        const n = streakOf(days), last = lastWeek(days);
        box.innerHTML = `<div class="stops__head"><h2>${n >= 2 ? tr('{n} μέρες στη σειρά', { n }) : tr('Η εβδομάδα σου')}</h2>
                <button type="button" class="linkish" data-month>${tr('Ο μήνας μου')}</button></div>
            <ol class="stops__row stops__row--week">${last.map((x) => `<li class="${x.walked ? 'is-done' : ''}${x.today ? ' is-today' : ''}">
                <i data-stop>${x.walked ? ICON.check : ''}</i><span aria-hidden="true">${esc(x.label)}</span>
                <span class="visually-hidden">${esc(x.full)}: ${x.walked ? tr('βόλτα') : tr('χωρίς βόλτα')}</span></li>`).join('')}</ol>`;
        box.querySelector('[data-month]').addEventListener('click', () => show('month'));
        box.hidden = false;
    };
    if (store.welcomeDone || !days) return week();
    const me = await soft(myProfile(), null);
    if (!me || !isCurrent('home') || !box.isConnected) return week();
    // For newcomers: not for someone who already walked before ever seeing it, nor after a few days of walks.
    if ((days.size > 0 && own('welcomeSeen') !== '1') || days.size >= 3) return week();
    const steps = [
        { done: Boolean(me.profile?.city_id || me.profile?.city), icon: ICON.pin, label: tr('Πόλη'), go: ['editProfile', 'city'] },
        { done: own('safetySeen') === '1' || Boolean(store.safetyPreset && store.safetyBuddies.length), icon: ICON.shield, label: tr('Ασφάλεια'), go: ['safety'] },
        { done: days.size > 0, icon: ICON.flag, label: tr('1η βόλτα'), go: ['record'] },
    ];
    own('welcomeSeen', '1');
    const left = steps.filter((x) => !x.done).length;
    if (!left) store.welcomeDone = true; // said once; from the next visit, the week
    box.innerHTML = `<div class="stops__head"><h2>${left === 0 ? tr('Έφτασες! Όλα έτοιμα') : left === 1 ? tr('Μία στάση ακόμα') : left === 2 ? tr('Δύο στάσεις ακόμα') : tr('Τρεις στάσεις για αρχή')}</h2>
            <button type="button" class="stops__off" data-stops-off aria-label="${tr('Κλείσιμο')}">✕</button></div>
        <ol class="stops__row">${steps.map((x, i) => `<li class="${x.done ? 'is-done' : ''}">
            <button type="button" data-step="${i}"><i data-stop>${x.done ? ICON.check : x.icon}</i><span>${esc(x.label)}</span>${x.done ? `<span class="visually-hidden">${tr('έγινε')}</span>` : ''}</button></li>`).join('')}</ol>`;
    box.querySelectorAll('[data-step]').forEach((b) => b.addEventListener('click', () => show(...steps[Number(b.dataset.step)].go)));
    box.querySelector('[data-stops-off]').addEventListener('click', () => { store.welcomeDone = true; week(); });
    box.hidden = false;
}

// ====================================================================== the line

/**
 * Draws the pink line over the screen, measured from what is there: from the card's pin, around its buttons,
 * through every stop, and down the middle to what is happening now, or to the feed's first post. Again whenever something above changes its size; it draws itself in only the first time.
 */
function routeLine(root) {
    const svg = root.querySelector('.route__line'), path = svg.querySelector('path');
    let queued = 0, drawn = false;
    const draw = () => {
        queued = 0;
        const box = root.getBoundingClientRect();
        const pin = root.querySelector('[data-pin]'), acts = root.querySelector('#now-acts');
        // (on a computer the stops and what is happening stand in the second column, wide.js, and there is no line)
        if (!pin || !box.width || !root.querySelector('#happening')) return;
        const mid = (el) => { const r = el.getBoundingClientRect(); return [r.left - box.left + r.width / 2, r.top - box.top + r.height / 2]; };
        const edge = (el) => { const r = el.getBoundingClientRect(); return { top: r.top - box.top, bottom: r.bottom - box.top, h: r.height }; };
        const w = box.width, right = w - 16, cx = w / 2;
        const [px, py] = mid(pin);
        const under = edge(acts).bottom + 14;
        const stops = [...root.querySelectorAll('#stops:not([hidden]) [data-stop]')].map(mid);
        const lively = edge(root.querySelector('#happening')), peek = edge(root.querySelector('#peek'));
        let d = `M${px} ${py}C${(px + right) / 2 + 20} ${py - 10} ${right} ${py + 14} ${right} ${(py + under) / 2 + 4}S${right - 30} ${under} ${right - 78} ${under}`;
        let y = under;
        if (stops.length) {
            const [x0, ys] = stops[0], xl = stops[stops.length - 1][0], back = ys + 58;
            // Wide enough to pass the newcomer's labels, which are words and not a letter.
            const bend = Math.min(xl + (root.querySelector('.stops__row--week') ? 40 : 62), w - 5);
            d += `H${x0 + 50}C${x0 + 10} ${under} ${x0} ${under + 26} ${x0} ${ys}H${xl}C${bend} ${ys} ${bend} ${back} ${xl - 8} ${back}H${cx + 30}C${cx + 8} ${back} ${cx} ${back + 10} ${cx} ${back + 30}`;
            y = back + 30;
        } else {
            d += `H${cx + 30}C${cx + 8} ${under} ${cx} ${under + 10} ${cx} ${under + 28}`;
            y = under + 28;
        }
        const end = lively.h > 4 ? lively.top - 8 : peek.h > 4 ? peek.bottom : box.height;
        d += `V${Math.max(y, end)}`;
        svg.setAttribute('viewBox', `0 0 ${w} ${box.height}`);
        svg.setAttribute('width', w);
        svg.setAttribute('height', box.height);
        path.setAttribute('d', d);
        if (!drawn) { drawn = true; svg.classList.add('route__line--in'); }
    };
    const again = () => { queued ||= requestAnimationFrame(draw); };
    const sizes = new ResizeObserver(again);
    sizes.observe(root);
    const changes = new MutationObserver(again);
    changes.observe(root, { childList: true, subtree: true, attributes: true, attributeFilter: ['hidden'] });
    onLeave(() => { sizes.disconnect(); changes.disconnect(); cancelAnimationFrame(queued); });
}
