// The posts on the Feed tab, in three parts that load as you scroll: first the people you follow, your clubs and
// you; then your city, with this week's photo theme and what is on there; then everything older. Always newest first.
// Also the pages of one theme and of one place. Going back to the Feed brings it as it was left.
// Shares app.js's helpers; only functions are used from it at run time, so the import cycle is safe.

import { tr, intl } from './i18n.js';
import { app, api, esc, name, cityName, show, goBack, isCurrent, isReturning, onLeave, own, mediaUrl, postCard, drawPostMaps, km } from './app.js';
import { bindPosts } from './posts.js';
import { bindPeople, listNames } from './postparts.js';
import { eventCard, bindEventCards } from './groupwalks.js';
import { clubCard, bindClubCards } from './clubs.js';
import { kindOf } from './places.js';

const DAY = 86400000;
/** Posts of your own people come before the city's while they are this fresh, or until there are this many. */
const FRESH_DAYS = 14;
const AT_LEAST = 5;
/** How many posts come before what is not a post (a memory, this week's bingo and squads). */
const ABOVE = 2;
/** Coming back within this time finds the same posts at the same place. */
const KEEP_MS = 10 * 60000;

/** What the Feed has loaded so far. parts: what is drawn, in order. */
let feed = null;
const fresh = () => ({ at: Date.now(), stage: 'mine', parts: [], posts: [], seen: new Set(), later: [], mine: null, city: null, done: false, anchor: null });

/** The next visit loads the Feed anew (after writing, changing or deleting a post). */
export function forgetFeed() { feed = null; }

/** Someone was blocked or muted, or my city changed: what is on the screen stays, but Back loads the Feed anew. */
export function staleFeed() { if (feed) feed.stale = true; }

/** Loads (or brings back) the Feed's posts. Resolves true when there is at least one post or something of the city. */
export async function loadFeed() {
    const box = app.querySelector('#feed');
    if (!box) return false;
    const back = isReturning() && feed && !feed.stale && feed.parts.length && Date.now() - feed.at < KEEP_MS;
    if (!back) feed = fresh();
    const f = feed;
    const alive = () => box.isConnected && feed === f && isCurrent('home');
    app.querySelector('#feed-top').innerHTML = '';
    box.innerHTML = back ? '' : `<p class="muted" data-wait>${tr('Φόρτωση…')}</p>`;
    if (back) {
        f.parts.forEach((part, i) => draw(f, part, i));
        restore(f);
    }
    // Remembers which post was opened and where the screen stood.
    const root = app.querySelector('#feeds');
    root.addEventListener('click', (e) => { const c = e.target.closest('[data-post-id]'); if (c) f.opened = Number(c.dataset.postId); }, true);
    onLeave(() => {
        const cards = [...root.querySelectorAll('article[data-post-id]')];
        const at = cards.find((c) => c.getBoundingClientRect().bottom > 80);
        f.at = Date.now();
        f.anchor = at && window.scrollY > 0 ? { id: Number(at.dataset.postId), top: at.getBoundingClientRect().top } : null;
    });
    memory(alive);
    let busy = false;
    const more = async () => {
        if (busy || f.done || !alive()) return;
        busy = true;
        try {
            do {
                const from = f.parts.length;
                await load(f);
                if (!alive()) return;
                box.querySelector('[data-wait]')?.remove();
                f.parts.slice(from).forEach((part, i) => draw(f, part, from + i));
                // A part without a single thing to show brings the next one at once.
                if (f.parts.length > from) break;
            } while (!f.done);
            if (f.done) finish(f, box);
        } catch (e) {
            if (!alive()) return;
            box.querySelector('[data-wait], [data-failed]')?.remove();
            box.insertAdjacentHTML('beforeend', `<div data-failed><p class="error">${esc(e.message)}</p>
                <div class="row"><button type="button" class="button button--quiet">${tr('Ξαναδοκίμασε')}</button></div></div>`);
            const failed = box.querySelector('[data-failed]');
            failed.querySelector('button').addEventListener('click', () => { failed.remove(); more(); });
            return;
        } finally {
            busy = false;
        }
        watch();
    };
    const end = app.querySelector('#feed-end');
    const eye = new IntersectionObserver((seen) => { if (seen.some((x) => x.isIntersecting)) more(); }, { rootMargin: '900px 0px' });
    // Observing again reports at once when the end is still in reach, so short parts keep coming.
    const watch = () => { eye.unobserve(end); if (!f.done && alive()) eye.observe(end); };
    onLeave(() => eye.disconnect());
    if (back) {
        if (f.done) finish(f, box); else watch();
        return true;
    }
    await more();
    return f.parts.some((p) => p.type === 'post' || p.type === 'walks' || p.type === 'clubs');
}

// ------------------------------------------------------------------ what comes next

/** Loads one page of the part we are in and adds what it shows to f.parts. */
async function load(f) {
    if (f.stage === 'mine') {
        const r = await api('/feed?limit=15' + (f.mine ? '&cursor=' + encodeURIComponent(f.mine) : ''));
        f.mine = r.meta?.next_cursor || null;
        for (const p of r.data) {
            const counts = !f.later.length && (f.posts.length < AT_LEAST || Date.now() - new Date(p.created_at) < FRESH_DAYS * DAY);
            if (counts) add(f, p); else f.later.push(p);
        }
        if (f.later.length || !f.mine) f.stage = 'city';
        return;
    }
    if (f.stage === 'city') {
        const first = f.city === null;
        const [r, theme] = await Promise.all([
            api('/feed/city?limit=10' + (first ? '' : '&cursor=' + encodeURIComponent(f.city))),
            first ? api('/themes/current').then((x) => x.data).catch(() => null) : null,
        ]);
        f.city = r.meta?.next_cursor || null;
        if (first) {
            const { city, extras } = r.meta || {};
            if (!city) {
                f.parts.push({ type: 'nocity' });
            } else {
                f.parts.push({ type: 'head', text: tr('Από την πόλη σου: {city}', { city: cityName(city) }) });
                if (theme) f.parts.push({ type: 'theme', theme });
                if (extras?.walks?.length) f.parts.push({ type: 'walks', walks: extras.walks });
                if (extras?.clubs?.length) f.parts.push({ type: 'clubs', clubs: extras.clubs });
                if (!r.data.length) f.parts.push({ type: 'quiet' });
            }
        }
        r.data.forEach((p) => add(f, p));
        if (!f.city) f.stage = 'older';
        if (f.stage === 'older' && !f.later.length && !f.mine) f.done = true;
        return;
    }
    let next = f.later.splice(0);
    if (!next.length && f.mine) {
        const r = await api('/feed?limit=15&cursor=' + encodeURIComponent(f.mine));
        f.mine = r.meta?.next_cursor || null;
        next = r.data;
    }
    next = next.filter((p) => !f.seen.has(p.id));
    if (next.length && !f.olderSaid) {
        f.olderSaid = true;
        f.parts.push({ type: 'head', text: tr('Παλιότερα από τους δικούς σου') });
    }
    next.forEach((p) => add(f, p));
    if (!f.mine) f.done = true;
}

function add(f, p) {
    if (f.seen.has(p.id)) return;
    f.seen.add(p.id);
    f.posts.push(p);
    f.parts.push({ type: 'post', post: p });
}

// ------------------------------------------------------------------ drawing

/** Draws one part. The first two posts go right under the big card, before this week's things. */
function draw(f, part, i) {
    const top = app.querySelector('#feed-top');
    const above = f.parts.slice(0, i).filter((x) => x.type === 'post').length < ABOVE;
    const box = above && !app.querySelector('#feed').querySelector('.post, .section-title') ? top : app.querySelector('#feed');
    const el = document.createElement('div');
    if (part.type === 'post') {
        el.innerHTML = postCard(part.post);
        const card = el.firstElementChild;
        box.append(card);
        drawPostMaps(card.parentElement, [part.post]);
        bindPosts(card.parentElement, [part.post], { onGone: gone });
        return;
    }
    el.className = 'feed__part';
    if (part.type === 'head') el.innerHTML = `<h2 class="section-title">${esc(part.text)}</h2>`;
    if (part.type === 'theme') themeCard(el, part.theme);
    if (part.type === 'walks') {
        el.innerHTML = `<h3 class="feed__small">${tr('Βόλτες που γίνονται')}</h3><ul class="cards">${part.walks.map(eventCard).join('')}</ul>`;
        bindEventCards(el);
    }
    if (part.type === 'clubs') {
        el.innerHTML = `<h3 class="feed__small">${tr('Νέα Walking Clubs')}</h3><ul class="cards">${part.clubs.map(clubCard).join('')}</ul>`;
        bindClubCards(el);
    }
    if (part.type === 'quiet') {
        el.innerHTML = `<div class="notice"><p>${tr('Κανείς άλλος δεν έγραψε κάτι στην πόλη σου τον τελευταίο καιρό. Κάνε εσύ την αρχή!')}</p>
            <div class="row"><button type="button" class="button button--route" data-write>${tr('Γράψε στην πόλη σου')}</button>
                <button type="button" class="button button--quiet" data-people>${tr('Βρες παρέα')}</button></div></div>`;
        el.querySelector('[data-write]').addEventListener('click', () => show('compose', { audience: 'city' }));
        el.querySelector('[data-people]').addEventListener('click', () => show('walkers'));
    }
    if (part.type === 'nocity') {
        el.innerHTML = `<div class="notice"><p>${tr('Πες μας την πόλη σου και θα βλέπεις εδώ τι γράφει ο κόσμος της, ποιες βόλτες γίνονται και τα νέα Walking Clubs.')}</p>
            <div class="row"><button type="button" class="button button--route" data-city>${tr('Διάλεξε πόλη')}</button></div></div>`;
        el.querySelector('[data-city]').addEventListener('click', () => show('editProfile', 'city'));
    }
    box.append(el);
}

function finish(f, box) {
    if (!f.posts.length || box.querySelector('[data-end]')) return;
    box.insertAdjacentHTML('beforeend', `<p class="muted small feed__end" data-end>${tr('Αυτά ήταν όλα. Καλή βόλτα!')}</p>`);
}

/** A post was deleted, or its author blocked: it leaves the list, with everything else of theirs. */
function gone(p) {
    if (!feed) return;
    const out = feed.posts.filter((x) => x.id === p.id || (!p.is_mine && x.author.id === p.author.id));
    out.forEach((x) => app.querySelector(`#feeds [data-post-id="${x.id}"]`)?.remove());
    feed.posts = feed.posts.filter((x) => !out.includes(x));
    feed.parts = feed.parts.filter((x) => !out.includes(x.post));
}

/** Back on the Feed: the screen stands where it was, and the post that was opened shows what happened to it. */
function restore(f) {
    if (f.anchor) {
        const { id, top } = f.anchor;
        requestAnimationFrame(() => {
            const card = app.querySelector(`#feeds [data-post-id="${id}"]`);
            if (card) window.scrollBy(0, card.getBoundingClientRect().top - top);
        });
    }
    const p = f.posts.find((x) => x.id === f.opened);
    if (!p) return;
    f.opened = null;
    const card = () => app.querySelector(`#feeds article[data-post-id="${p.id}"]`);
    api('/posts/' + p.id).then((r) => {
        Object.assign(p, r.data);
        const old = card();
        if (!old) return;
        const el = document.createElement('div');
        el.innerHTML = postCard(p);
        const next = el.firstElementChild;
        old.replaceWith(next);
        drawPostMaps(next.parentElement, [p]);
        bindPosts(next.parentElement, [p], { onGone: gone });
    }).catch((x) => {
        if (x.status !== 404 && x.status !== 403) return;
        card()?.remove();
        f.posts = f.posts.filter((y) => y !== p);
        f.parts = f.parts.filter((y) => y.post !== p);
    });
}

// ------------------------------------------------------------------ the week's photo theme

function themeCard(el, t) {
    el.innerHTML = `<section class="theme"><button type="button" class="theme__open" data-open-theme>
            <span class="small">📷 ${tr('Το θέμα της εβδομάδας')}</span><strong>${esc(t.title)}</strong></button>
        ${t.photos.length ? `<div class="theme__photos">${t.photos.map((x) => `<button type="button" data-theme-photo="${x.post_id}" aria-label="${tr('Δες τη φωτογραφία')}"><img src="${esc(mediaUrl(x.thumb_url))}" alt="" loading="lazy"></button>`).join('')}</div>` : ''}
        ${t.my_post_id ? '' : `<button type="button" class="button button--route" data-join-theme>${tr('Βάλε τη δική σου')}</button>`}</section>`;
    el.querySelector('[data-open-theme]').addEventListener('click', () => show('theme', t.week));
    el.querySelectorAll('[data-theme-photo]').forEach((b) => b.addEventListener('click', () => show('post', Number(b.dataset.themePhoto))));
    el.querySelector('[data-join-theme]')?.addEventListener('click', () => show('compose', { theme: { week: t.week, title: t.title }, audience: 'city' }));
}

/** Posts of one list, newest first, 10 at a time, with a "More" button. empty: what to say when there are none. */
function pager(view, path, empty) {
    const box = app.querySelector('#posts'), more = app.querySelector('[data-more-posts]');
    const posts = [];
    let cursor = null;
    const page = async () => {
        more.disabled = true;
        box.querySelector('[data-failed]')?.remove();
        try {
            const r = await api(path + '?limit=10' + (cursor ? '&cursor=' + encodeURIComponent(cursor) : ''));
            if (!isCurrent(view) || !box.isConnected) return null;
            if (!posts.length) box.innerHTML = '';
            posts.push(...r.data);
            box.insertAdjacentHTML('beforeend', r.data.map((p) => postCard(p)).join(''));
            drawPostMaps(box, r.data);
            bindPosts(box, posts, { onGone: (p) => box.querySelector(`[data-post-id="${p.id}"]`)?.remove() });
            cursor = r.meta?.next_cursor || null;
            more.parentElement.hidden = !cursor;
            if (!posts.length) box.innerHTML = `<p class="notice">${empty}</p>`;
            return r;
        } catch (e) {
            if (!box.isConnected) return null;
            if (!posts.length) box.innerHTML = '';
            box.insertAdjacentHTML('beforeend', `<p class="error" role="alert" data-failed>${esc(e.message)}</p>`);
            more.parentElement.hidden = false; // tapping it asks again
            return null;
        } finally {
            more.disabled = false;
        }
    };
    more.addEventListener('click', page);
    return page();
}

const listShell = (top) => `<button class="back" data-back>${tr('‹ Πίσω')}</button>${top}
    <div id="posts" class="feed" style="margin-top:1rem"><p class="muted">${tr('Φόρτωση…')}</p></div>
    <div class="row" hidden><button class="button button--quiet" type="button" data-more-posts>${tr('Περισσότερες')}</button></div>`;

/** One week's theme: everyone's photos for it, from my city and the people I follow. */
export async function viewTheme(week) {
    app.innerHTML = listShell(`<p class="muted small">📷 ${tr('Το θέμα της εβδομάδας')}</p><h1 id="theme-title">&nbsp;</h1>
        <p class="muted small">${tr('Μια μικρή ιδέα για φωτογραφία στη βόλτα σου, καινούργια κάθε Δευτέρα. Χωρίς ψήφους και βραβεία.')}</p>
        <div class="row" id="theme-join" hidden><button type="button" class="button button--route">${tr('Βάλε τη δική σου')}</button></div>`);
    app.querySelector('[data-back]').addEventListener('click', () => goBack('home'));
    api('/themes/current').then(({ data: t }) => {
        const join = app.querySelector('#theme-join');
        if (!isCurrent('theme') || !join || t.week !== week || t.my_post_id) return;
        join.hidden = false;
        join.querySelector('button').addEventListener('click', () => show('compose', { theme: { week: t.week, title: t.title }, audience: 'city' }));
    }).catch(() => {});
    const r = await pager('theme', '/themes/' + encodeURIComponent(week) + '/posts', tr('Καμία φωτογραφία ακόμη. Βγες μια βόλτα και βάλε την πρώτη.'));
    if (r && isCurrent('theme')) app.querySelector('#theme-title').textContent = r.meta?.title || '';
}

/** What people wrote about a place. place: { id, name, kind }, from a post or from my own card. */
export function viewPlacePosts(place) {
    app.innerHTML = listShell(`<h1>${kindOf(place.kind)[0]} ${esc(place.name)}</h1><p class="muted small">${kindOf(place.kind)[1]}</p>`);
    app.querySelector('[data-back]').addEventListener('click', () => goBack('home'));
    return pager('place', '/places/' + encodeURIComponent(place.id) + '/posts', tr('Κανείς δεν έγραψε ακόμη για αυτό το μέρος.'));
}

// ------------------------------------------------------------------ a walk to remember

const AGO = {
    year: (n) => (n === 1 ? tr('Πριν από έναν χρόνο') : tr('Πριν από {n} χρόνια', { n })),
    half_year: () => tr('Πριν από έξι μήνες'),
    month: () => tr('Πριν από έναν μήνα'),
};

/** "A year ago you walked with Maria", under the first posts. Only I see it; ✕ puts it away for good. */
async function memory(alive) {
    const box = app.querySelector('#memory');
    let m;
    try { m = (await api('/me/memories')).data[0]; } catch { return; }
    if (!m || !alive() || !box || own('memory.off') === m.key || !m.people.length) return;
    const names = listNames(m.people.map((u) => esc(name(u))));
    const plain = listNames(m.people.map(name));
    const line = m.kind === 'third' ? tr('Τρίτη βόλτα μαζί με {names}!', { names }) : tr('{ago} περπάτησες με {names}', { ago: AGO[m.kind](m.n), names });
    const text = m.kind === 'third' ? tr('Τρίτη βόλτα μαζί με {names}!', { names: plain }) : tr('{ago} περπάτησα με {names}.', { ago: AGO[m.kind](m.n), names: plain });
    const facts = [m.title, new Date(m.date).toLocaleDateString(intl, { day: 'numeric', month: 'long', year: 'numeric' }), m.distance_meters ? km(m.distance_meters) + ' km' : ''].filter(Boolean).join(' · ');
    box.innerHTML = `<section class="memory">
        ${m.photo?.thumb_url ? `<img src="${esc(mediaUrl(m.photo.thumb_url))}" alt="">` : ''}
        <div><strong>${line}</strong><span class="muted small">${esc(facts)}</span>
            <span class="memory__acts"><button type="button" class="linkish" data-write>${tr('Μοιράσου το')}</button>
            <button type="button" class="linkish" data-walk>${tr('Δες τη βόλτα')}</button></span>
            <span class="muted small">${tr('Το βλέπεις μόνο εσύ.')}</span></div>
        <button type="button" class="stops__off" data-off aria-label="${tr('Κλείσιμο')}">✕</button></section>`;
    bindPeople(box);
    box.querySelector('[data-write]').addEventListener('click', () => show('compose', { text }));
    box.querySelector('[data-walk]').addEventListener('click', () => (m.session_id ? show('walk', m.session_id) : show('event', m.event_id)));
    box.querySelector('[data-off]').addEventListener('click', () => { own('memory.off', m.key); box.innerHTML = ''; });
}
