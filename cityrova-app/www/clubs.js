// Walking Clubs (Phase 9 step 6): finding clubs, a club's screen with its walks and posts, joining and leaving,
// creating and editing a club, and the members list with the admins' tools (requests, roles, removing).
// A shared link to a club reaches the same screen through "link".
// Shares app.js's helpers; only functions are used from it at run time, so the import cycle is safe.

import { tr } from './i18n.js';
import { app, api, esc, name, cityName, show, goBack, isCurrent, onLeave, mediaUrl, fieldErrors, loadCityOptions, postCard, drawPostMaps } from './app.js';
import { reportSheet, myId, sheet } from './social.js';
import { avatar, mediaReady } from './profile.js';
import { bindPosts } from './posts.js';
import { eventCard, bindEventCards } from './groupwalks.js';
import { shareButton } from './sharecard.js';
import { topBar, mainButton, tiles, bindMore } from './actions.js';
import { confirmSheet, tellSheet } from './leave.js';
import { renderGateCard } from './points.js';
import { hint } from './walkthrough.js';

const backButton = `<button class="back" data-back>${tr('‹ Πίσω')}</button>`;
const back = (fallback = 'discover') => app.querySelector('[data-back]')?.addEventListener('click', () => goBack(fallback));
const firstError = (x) => Object.values(x.fields || {})[0] || x.message;
const ROLE = { admin: tr('Διαχειριστής'), moderator: tr('Συντονιστής'), member: tr('Μέλος') };
const members = (n) => (n === 1 ? tr('1 μέλος') : tr('{n} μέλη', { n }));

/** A club's picture, or its initial. */
function clubAvatar(c, cls = 'mini-avatar') {
    return c.avatar_url ? `<img class="${cls}" src="${esc(mediaUrl(c.avatar_url))}" alt="">` : avatar({ display_name: c.name }, cls);
}

/** One club in a list. */
export function clubCard(c) {
    const mine = c.membership?.status === 'active' ? tr('Είσαι μέλος') : c.membership?.status === 'pending' ? tr('Ζητήθηκε') : '';
    return `<li><button type="button" data-club="${c.id}" class="card-row">${clubAvatar(c)}
        <span><strong>${esc(c.name)}</strong>
        <span class="muted small">${c.city ? esc(cityName(c.city)) + ' · ' : ''}${members(c.member_count)}${c.visibility === 'private' ? ' · ' + tr('ιδιωτικό') : ''}${mine ? ' · ' + mine : ''}</span></span>
    </button></li>`;
}

export function bindClubCards(root) {
    root.querySelectorAll('[data-club]').forEach((b) => b.addEventListener('click', () => show('club', Number(b.dataset.club))));
}

// ====================================================================== list

const listState = { mine: false, city: '', q: '', sort: 'popular' };
/** Said once at the top of the list, after deleting a club. */
let listNotice = '';

/** Walking Clubs: all of them (the most members or the newest first) or mine, by city, or searched by name. */
export async function viewClubs() {
    app.innerHTML = `${backButton}
        <h1>Walking Clubs</h1>
        ${listNotice ? `<p class="notice" role="status" style="margin-top:0.8rem">${esc(listNotice)}</p>` : ''}
        <div class="row"><button class="button button--route" type="button" data-new>＋ ${tr('Νέο Walking Club')}</button></div>
        <div class="segments" role="tablist" style="margin-top:1rem">
            <button type="button" role="tab" data-mine="0" aria-selected="${!listState.mine}">${tr('Όλα')}</button>
            <button type="button" role="tab" data-mine="1" aria-selected="${listState.mine}">${tr('Τα δικά μου')}</button>
        </div>
        ${listState.mine ? '' : `<label class="search" style="margin-top:0.8rem"><span class="visually-hidden">${tr('Αναζήτηση club')}</span>
            <input type="search" id="q" placeholder="${tr('Αναζήτηση με όνομα')}" autocomplete="off" value="${esc(listState.q)}"></label>
        <label style="margin-top:0.6rem">${tr('Πόλη')} <select id="city"><option value="">${tr('Όλες οι πόλεις')}</option></select></label>
        <div class="chips" role="group" aria-label="${esc(tr('Σειρά'))}">
            ${[['popular', tr('Δημοφιλή')], ['new', tr('Νέα')]].map(([k, t]) =>
                `<button type="button" data-sort="${k}" aria-pressed="${k === listState.sort}">${t}</button>`).join('')}
        </div>`}
        <ul class="cards" id="list" style="margin-top:1rem"></ul>
        <p class="error" id="err" role="alert"></p>
        <div class="row" hidden><button class="button button--quiet" type="button" data-more>${tr('Περισσότερα')}</button></div>`;
    listNotice = '';
    back();
    app.querySelector('[data-new]').addEventListener('click', () => show('clubEdit', {}));
    app.querySelectorAll('[data-mine]').forEach((b) => b.addEventListener('click', () => { listState.mine = b.dataset.mine === '1'; viewClubs(); }));
    const list = app.querySelector('#list');
    const more = app.querySelector('[data-more]');
    let cursor = null;
    let run = 0;
    let busy = false;
    const page = async (fresh) => {
        const ticket = fresh ? ++run : run;
        if (fresh) { cursor = null; list.innerHTML = ''; } else if (busy) return;
        busy = more.disabled = true;
        try {
            const q = listState.mine ? '/clubs?mine=1&limit=20'
                : `/clubs?limit=20&sort=${listState.sort}${listState.city ? '&city_id=' + listState.city : ''}${listState.q.length >= 2 ? '&q=' + encodeURIComponent(listState.q) : ''}`;
            const r = await api(q + (cursor ? '&cursor=' + encodeURIComponent(cursor) : ''));
            if (!isCurrent('clubs') || ticket !== run) return;
            const ul = document.createElement('ul');
            ul.innerHTML = r.data.map(clubCard).join('');
            bindClubCards(ul);
            list.append(...ul.children);
            cursor = r.meta?.next_cursor || null;
            more.parentElement.hidden = !cursor;
            if (!list.children.length) list.innerHTML = `<li class="muted">${listState.mine ? tr('Δεν είσαι μέλος σε κανένα Walking Club.')
                : listState.q.length >= 2 ? tr('Δεν βρέθηκε club με αυτό το όνομα.') : tr('Δεν υπάρχει ακόμη Walking Club. Φτιάξε το πρώτο!')}</li>`;
        } catch (e) {
            if (isCurrent('clubs')) app.querySelector('#err').textContent = e.message;
        } finally {
            if (ticket === run) busy = more.disabled = false;
        }
    };
    more.addEventListener('click', () => page(false));
    app.querySelectorAll('[data-sort]').forEach((b) => b.addEventListener('click', () => {
        if (listState.sort === b.dataset.sort) return;
        listState.sort = b.dataset.sort;
        app.querySelectorAll('[data-sort]').forEach((x) => x.setAttribute('aria-pressed', String(x === b)));
        page(true);
    }));
    // The next page loads on its own as the end of the list comes near.
    if ('IntersectionObserver' in window) {
        const seen = new IntersectionObserver((entries) => {
            if (!isCurrent('clubs')) return seen.disconnect();
            if (entries.some((x) => x.isIntersecting) && cursor) page(false);
        }, { rootMargin: '400px' });
        seen.observe(more.parentElement);
        onLeave(() => seen.disconnect());
    }
    const city = app.querySelector('#city');
    if (city) {
        await loadCityOptions(city, listState.city || null);
        if (!isCurrent('clubs')) return;
        city.addEventListener('change', () => { listState.city = city.value; page(true); });
        let timer = null;
        const q = app.querySelector('#q');
        q.addEventListener('input', () => {
            clearTimeout(timer);
            timer = setTimeout(() => {
                const v = q.value.trim();
                if (v === listState.q || (v.length < 2 && listState.q.length < 2)) { listState.q = v; return; }
                listState.q = v;
                page(true);
            }, 350);
        });
        onLeave(() => clearTimeout(timer));
    }
    page(true);
}

// ====================================================================== a club

let shown = 0;

/**
 * A club: picture, name, city, members, description; join (or ask, for a private club), leave; its upcoming walks
 * and its posts (a private club's only for members); members post and start walks for the club; its admins and
 * moderators answer requests and edit it. view: "club" in the app, "link" for a shared link; web: the link's page.
 */
export async function viewClub(id, view = 'club', web = null) {
    const ticket = ++shown;
    const alive = () => ticket === shown && isCurrent(view);
    if (view === 'club') app.innerHTML = `${backButton}<p class="muted" style="margin-top:1rem">${tr('Φόρτωση…')}</p>`;
    back();
    let c;
    try {
        c = (await api('/clubs/' + id)).data;
    } catch (x) {
        if (!alive()) return;
        app.innerHTML = `${backButton}<p class="notice" style="margin-top:1rem">${esc(x.status === 404 ? tr('Δεν βρέθηκε, ή δεν είναι πια διαθέσιμο σε σένα.') : x.message)}</p>`;
        back();
        return;
    }
    if (!alive()) return;
    web ??= c.web_url;
    const status = c.membership?.status;
    const role = c.membership?.role;
    const member = status === 'active';
    const staff = member && (role === 'admin' || role === 'moderator');
    const canSee = c.visibility === 'public' || member;
    const share = web && ['data-share', 'share', tr('Κάλεσε')];
    const more = [
        web && { icon: 'out', label: tr('Άνοιγμα σελίδας'), run: () => { window.open(web, '_blank'); } },
        !(role === 'admin' && member) && { icon: 'flag', label: tr('Αναφορά'), run: () => { reportSheet('club', c.id); } },
        status && { icon: 'leave', label: status === 'pending' ? tr('Ακύρωση αιτήματος') : tr('Αποχώρηση από το club'), danger: true, run: leave },
    ];
    app.innerHTML = `${topBar(more)}
        <header class="me">
            ${clubAvatar(c, 'me__avatar')}
            <div><h1>${esc(c.name)}</h1>
                <p class="muted small">Walking Club${c.city ? ' · ' + esc(cityName(c.city)) : ''}${c.visibility === 'private' ? ' · ' + tr('ιδιωτικό') : ''}</p>
                ${member ? `<span class="tag">${esc(ROLE[role] || '')}</span>` : ''}</div>
        </header>
        ${c.description ? `<p style="margin-top:1rem;white-space:pre-line">${esc(c.description)}</p>` : ''}
        <div class="stats stats--links">
            <button type="button" data-members ${canSee ? '' : 'disabled'}><strong>${c.member_count}</strong><span>${c.member_count === 1 ? tr('μέλος') : tr('μέλη')}</span></button>
        </div>
        ${status === 'pending' ? `<p class="notice" style="margin-top:1rem">${tr('Το αίτημά σου περιμένει έγκριση.')}</p>` : ''}
        <div id="requests"></div>
        ${status ? '' : hint('club')}
        <p class="error" id="err" role="alert"></p>
        ${!status ? mainButton('data-join', 'group', c.visibility === 'private' ? tr('Αίτημα συμμετοχής') : tr('Γίνε μέλος')) + tiles(share)
            : staff ? mainButton('data-walk', 'plus', tr('Βόλτα του club'))
                + tiles(['data-post', 'pen', tr('Ανάρτηση')], share, role === 'admin' ? ['data-edit', 'gear', tr('Επεξεργασία club')] : ['data-members', 'group', tr('Μέλη')])
            : member ? mainButton('data-post', 'pen', tr('Ανάρτηση στο club'))
                + tiles(['data-walk', 'walk', tr('Νέα βόλτα')], share, ['data-members', 'group', tr('Μέλη')])
            : tiles(share)}
        <h2 class="section-title">${tr('Προσεχείς βόλτες')}</h2>
        <div id="walks"><p class="muted">${tr('Φόρτωση…')}</p></div>
        <h2 class="section-title">${tr('Αναρτήσεις')}</h2>
        ${canSee ? `<div id="club-posts" class="feed"><p class="muted">${tr('Φόρτωση…')}</p></div>
            <div class="row" hidden><button class="button button--quiet" type="button" data-more-posts>${tr('Περισσότερες')}</button></div>`
            : `<p class="notice">${status === 'pending' ? tr('Ιδιωτικό club. Θα βλέπεις τις αναρτήσεις όταν εγκριθεί το αίτημά σου.')
                : tr('Ιδιωτικό club. Τις αναρτήσεις τις βλέπουν μόνο τα μέλη του.')}</p>`}`;
    back();
    const err = app.querySelector('#err');
    const redraw = () => { if (alive()) viewClub(id, view, web); };
    bindMore(more, (x) => { err.textContent = firstError(x); });
    shareButton(app.querySelector('[data-share]'), err, {
        file: 'club-' + c.id, dialogTitle: tr('Κάλεσε κόσμο στο club'),
        kicker: tr('Έλα στο Walking Club μας'), big: '👟', title: c.name,
        lines: [[c.city ? cityName(c.city) : null, c.member_count === 1 ? tr('1 μέλος') : tr('{n} μέλη', { n: c.member_count })].filter(Boolean).join(' · ')],
        footer: c.visibility === 'private' ? tr('Ιδιωτικό club: στείλε αίτημα από την εφαρμογή') : tr('Γίνε μέλος από την εφαρμογή'),
        link: web,
    });
    app.querySelectorAll('[data-members]').forEach((b) => b.addEventListener('click', () => show('clubMembers', c.id)));
    app.querySelector('[data-edit]')?.addEventListener('click', () => show('clubEdit', { id: c.id }));
    app.querySelector('[data-post]')?.addEventListener('click', () => show('compose', { club: { id: c.id, name: c.name, staff } }));
    app.querySelector('[data-walk]')?.addEventListener('click', () => show('eventEdit', { club: c.id }));
    app.querySelector('[data-join]')?.addEventListener('click', async (ev) => {
        ev.currentTarget.disabled = true;
        const btn = ev.currentTarget;
        try {
            await api('/clubs/' + c.id + '/join', { method: 'POST' });
            redraw();
        } catch (x) {
            err.textContent = firstError(x);
            btn.disabled = false;
        }
    });
    async function leave() {
        const last = status !== 'pending' && c.member_count === 1;
        if (!(await confirmSheet({
            title: status === 'pending' ? tr('Να ακυρωθεί το αίτημά σου;') : tr('Να αποχωρήσεις από το {name};', { name: c.name }),
            text: last ? tr('Είσαι το μόνο μέλος. Αν αποχωρήσεις, το club κλείνει.') : '',
            yes: status === 'pending' ? tr('Ακύρωση αιτήματος') : tr('Αποχώρηση'), no: tr('Όχι'), danger: true,
        }))) return;
        await api('/clubs/' + c.id + '/membership', { method: 'DELETE' });
        if (last && status === 'active') goBack('discover'); else redraw();
    }

    if (staff) {
        api('/clubs/' + c.id + '/members?status=pending&limit=100').then((r) => {
            if (!alive() || !r.data.length) return;
            const n = r.data.length + (r.meta?.next_cursor ? '+' : '');
            app.querySelector('#requests').innerHTML = `<button type="button" class="notice notice--button" data-go-members>
                ${r.data.length === 1 && !r.meta?.next_cursor ? tr('1 αίτημα συμμετοχής') : tr('{n} αιτήματα συμμετοχής', { n })} ›</button>`;
            app.querySelector('[data-go-members]').addEventListener('click', () => show('clubMembers', c.id));
        }).catch(() => {});
    }
    api('/walk-events?scope=upcoming&limit=10&club_id=' + c.id).then((r) => {
        if (!alive()) return;
        const box = app.querySelector('#walks');
        box.innerHTML = r.data.length ? `<ul class="cards">${r.data.map(eventCard).join('')}</ul>`
            : `<p class="muted">${member ? tr('Καμία βόλτα στο πρόγραμμα. Οργάνωσε εσύ την επόμενη.') : tr('Καμία βόλτα στο πρόγραμμα που να μπορείς να δεις.')}</p>`;
        bindEventCards(box);
    }).catch((x) => { if (alive()) app.querySelector('#walks').innerHTML = `<p class="error">${esc(x.message)}</p>`; });
    if (canSee) loadClubPosts(c, alive);
}

/** The club's posts, newest first, 10 at a time. */
async function loadClubPosts(c, alive) {
    const box = app.querySelector('#club-posts');
    const moreBtn = app.querySelector('[data-more-posts]');
    const me = await myId();
    const posts = [];
    let cursor = null;
    const page = async () => {
        moreBtn.disabled = true;
        try {
            const r = await api('/clubs/' + c.id + '/posts?limit=10' + (cursor ? '&cursor=' + encodeURIComponent(cursor) : ''));
            if (!alive()) return;
            if (!posts.length) box.innerHTML = '';
            box.insertAdjacentHTML('beforeend', r.data.map((p) => postCard(p)).join(''));
            drawPostMaps(box, r.data);
            posts.push(...r.data);
            bindPosts(box, posts, { me, onGone: () => show('club', c.id) });
            cursor = r.meta?.next_cursor || null;
            moreBtn.parentElement.hidden = !cursor;
            if (!posts.length) box.innerHTML = `<p class="muted">${tr('Δεν υπάρχουν αναρτήσεις ακόμη.')}</p>`;
        } catch (x) {
            if (alive()) box.insertAdjacentHTML('beforeend', `<p class="error">${esc(x.message)}</p>`);
        } finally {
            moreBtn.disabled = false;
        }
    };
    moreBtn.addEventListener('click', page);
    page();
}

// ====================================================================== members

/**
 * The members, admins first. Admins and moderators see the requests (approve or decline) and remove members
 * (or remove and ban); admins also change roles. Moderators cannot touch admins or other moderators.
 */
export async function viewClubMembers(id) {
    app.innerHTML = `${backButton}<p class="muted" style="margin-top:1rem">${tr('Φόρτωση…')}</p>`;
    back();
    let c, me;
    try {
        [c, me] = await Promise.all([api('/clubs/' + id).then((r) => r.data), myId()]);
    } catch (x) {
        if (isCurrent('clubMembers')) app.insertAdjacentHTML('beforeend', `<p class="notice">${esc(x.message)}</p>`);
        return;
    }
    if (!isCurrent('clubMembers')) return;
    const myRole = c.membership?.status === 'active' ? c.membership.role : null;
    const staff = myRole === 'admin' || myRole === 'moderator';
    app.innerHTML = `${backButton}
        <h1>${tr('Μέλη')}</h1>
        <p class="muted small" style="margin-top:0.3rem">${esc(c.name)}</p>
        <p class="error" id="err" role="alert"></p>
        ${staff ? `<h2 class="section-title">${tr('Αιτήματα')}</h2><div id="pending"></div>` : ''}
        <h2 class="section-title">${tr('Μέλη')}</h2><div id="active"></div>`;
    back();
    const err = app.querySelector('#err');
    const fetchAll = async (status) => {
        const out = [];
        let cursor = null;
        do {
            const r = await api(`/clubs/${id}/members?status=${status}&limit=100` + (cursor ? '&cursor=' + encodeURIComponent(cursor) : ''));
            out.push(...r.data);
            cursor = r.meta?.next_cursor || null;
        } while (cursor && out.length < 500);
        return out;
    };
    const order = { admin: 0, moderator: 1, member: 2 };
    const draw = (box, rows, empty, tools) => {
        box.innerHTML = rows.length ? `<ul class="people people--list">${rows.map((m) => `<li data-row="${m.user.id}">
            <button type="button" class="person" data-user="${m.user.id}">${avatar(m.user, 'mini-avatar')}
                <span><strong>${esc(name(m.user))}</strong><span class="muted small">${esc(ROLE[m.role] || '')}</span></span></button>
            ${m.user.id === me ? '' : tools(m)}</li>`).join('')}</ul>` : `<p class="muted">${empty}</p>`;
        box.querySelectorAll('[data-user]').forEach((b) => b.addEventListener('click', () => show('user', Number(b.dataset.user))));
    };
    const act = async (b, fn) => {
        b.disabled = true;
        err.textContent = '';
        try {
            await fn();
            viewClubMembers(id);
        } catch (x) {
            err.textContent = firstError(x);
            b.disabled = false;
        }
    };
    try {
        const [active, pending] = await Promise.all([fetchAll('active'), staff ? fetchAll('pending') : []]);
        if (!isCurrent('clubMembers')) return;
        active.sort((a, b) => order[a.role] - order[b.role] || name(a.user).localeCompare(name(b.user)));
        const whoOf = (uid) => [...active, ...pending].find((m) => m.user.id === Number(uid))?.user;
        if (staff) {
            draw(app.querySelector('#pending'), pending, tr('Κανένα αίτημα.'), (m) => `<span class="row row--tight">
                <button type="button" class="button" data-approve="${m.user.id}">${tr('Έγκριση')}</button>
                <button type="button" class="button button--quiet" data-decline="${m.user.id}">${tr('Απόρριψη')}</button></span>`);
        }
        draw(app.querySelector('#active'), active, tr('Κανένα μέλος.'), (m) => {
            const canTouch = myRole === 'admin' || (myRole === 'moderator' && m.role === 'member');
            if (!canTouch) return '';
            return `<span class="row row--tight">
                ${myRole === 'admin' ? `<select data-role="${m.user.id}" aria-label="${tr('Ρόλος')}">${Object.entries(ROLE).map(([k, t]) =>
                    `<option value="${k}" ${k === m.role ? 'selected' : ''}>${t}</option>`).join('')}</select>` : ''}
                <button type="button" class="button button--quiet" data-remove="${m.user.id}">${tr('Αφαίρεση')}</button></span>`;
        });
        app.querySelectorAll('[data-approve]').forEach((b) => b.addEventListener('click', () => act(b, () => api(`/clubs/${id}/members/${b.dataset.approve}/approve`, { method: 'POST' }))));
        app.querySelectorAll('[data-decline]').forEach((b) => b.addEventListener('click', () => act(b, () => api(`/clubs/${id}/members/${b.dataset.decline}`, { method: 'DELETE' }))));
        app.querySelectorAll('[data-role]').forEach((s) => s.addEventListener('change', async () => {
            const who = whoOf(s.dataset.role);
            if (!(await confirmSheet({ title: tr('Ο/Η {name} θα γίνει: {role}', { name: name(who), role: ROLE[s.value] }), yes: tr('Συνέχεια') }))) {
                s.value = active.find((m) => m.user.id === Number(s.dataset.role)).role;
                return;
            }
            act(s, () => api(`/clubs/${id}/members/${s.dataset.role}`, { method: 'PATCH', body: { role: s.value } }));
        }));
        app.querySelectorAll('[data-remove]').forEach((b) => b.addEventListener('click', async () => {
            const who = whoOf(b.dataset.remove);
            const answer = await confirmSheet({
                title: tr('Να αφαιρεθεί ο/η {name} από το club;', { name: name(who) }),
                text: tr('Με τον αποκλεισμό δεν μπορεί και να ξαναζητήσει να γίνει μέλος.'),
                yes: tr('Αφαίρεση'), other: tr('Αφαίρεση και αποκλεισμός'), danger: true,
            });
            if (!answer) return;
            const ban = answer === 'other';
            act(b, () => api(`/clubs/${id}/members/${b.dataset.remove}`, { method: 'DELETE', body: { ban } }));
        }));
    } catch (x) {
        if (isCurrent('clubMembers')) err.textContent = x.message;
    }
}

// ====================================================================== create and edit

/** New club (I become its admin), or editing one I am an admin of. The city is fixed once it is made. arg: { id } to edit. */
export async function viewClubEdit(arg = {}) {
    const editing = !!arg.id;
    let c = null;
    let myCity = null;
    let elig = null;
    try {
        if (editing) c = (await api('/clubs/' + arg.id)).data;
        else [myCity, elig] = await Promise.all([
            api('/users/' + (await myId())).then((r) => r.data.city ?? null).catch(() => null),
            api('/profile/me/eligibility').then((r) => r.data).catch(() => null),
        ]);
    } catch (x) {
        app.innerHTML = `${backButton}<p class="notice" style="margin-top:1rem">${esc(x.message)}</p>`;
        back();
        return;
    }
    if (!isCurrent('clubEdit')) return;
    const locked = !editing && elig && !elig.club.eligible;
    app.innerHTML = `${backButton}
        <h1>${editing ? tr('Επεξεργασία club') : tr('Νέο Walking Club')}</h1>
        ${locked ? renderGateCard(tr('Πώς ξεκλειδώνει η δημιουργία Walking Club'), elig.club) : ''}
        <form id="club" class="stack-form" novalidate>
            <div class="avatar-pick">${c ? clubAvatar(c, 'me__avatar') : '<span class="me__avatar" aria-hidden="true">🚶</span>'}
                <label class="photo-pick"><input type="file" name="photo" accept="image/*"><span>${tr('Εικόνα του club')}</span></label></div>
            <label>${tr('Όνομα')} <input name="name" maxlength="80" required value="${esc(c?.name || '')}" placeholder="${tr('π.χ. Πρωινοί Περιπατητές Ηρακλείου')}"></label>
            <label>${tr('Περιγραφή (προαιρετικά)')} <textarea name="description" maxlength="1000" rows="4" placeholder="${tr('Πότε περπατάτε, πού, για ποιους είναι')}">${esc(c?.description || '')}</textarea></label>
            ${editing ? `<p class="muted small">${c.city ? esc(cityName(c.city)) : ''}</p>` : `<label>${tr('Πόλη')} <select name="city_id" required></select></label>`}
            <fieldset class="vibes"><legend>${tr('Ποιοι μπαίνουν')}</legend>
                <label><input type="radio" name="visibility" value="public" ${c?.visibility !== 'private' ? 'checked' : ''}><span>${tr('Ανοιχτό: όποιος θέλει, και οι αναρτήσεις φαίνονται σε όλους')}</span></label>
                <label><input type="radio" name="visibility" value="private" ${c?.visibility === 'private' ? 'checked' : ''}><span>${tr('Ιδιωτικό: εγκρίνετε όποιον ζητά, και οι αναρτήσεις φαίνονται μόνο στα μέλη')}</span></label>
            </fieldset>
            <p class="error" id="err" role="alert"></p>
            <div class="row"><button class="button button--route" type="submit" ${locked ? 'disabled' : ''}>${editing ? tr('Αποθήκευση') : tr('Δημιουργία club')}</button></div>
        </form>
        ${c?.can_delete ? `<h2 class="section-title">${tr('Διαγραφή club')}</h2>
            <p class="muted small">${tr('Η διαγραφή είναι οριστική. Πριν γίνει, θα δεις τι ακριβώς χάνεται.')}</p>
            <div class="row"><button class="button button--danger" type="button" data-delete>${tr('Διαγραφή club')}</button></div>` : ''}`;
    back();
    app.querySelector('[data-delete]')?.addEventListener('click', () => deleteClubSheet(c));
    const form = app.querySelector('#club');
    const err = app.querySelector('#err');
    if (!editing) {
        await loadCityOptions(form.city_id, myCity);
    }
    let preview = null;
    form.photo.addEventListener('change', () => {
        const f = form.photo.files[0];
        if (!f) return;
        if (preview) URL.revokeObjectURL(preview);
        preview = URL.createObjectURL(f);
        form.querySelector('.me__avatar').outerHTML = `<img class="me__avatar" src="${esc(preview)}" alt="">`;
    });
    onLeave(() => { if (preview) URL.revokeObjectURL(preview); });
    form.addEventListener('submit', async (ev) => {
        ev.preventDefault();
        err.textContent = '';
        fieldErrors(form, {});
        const f = new FormData(form);
        const body = {
            name: String(f.get('name') || '').trim(),
            description: String(f.get('description') || '').trim() || null,
            visibility: f.get('visibility'),
        };
        if (!editing) body.city_id = Number(f.get('city_id'));
        if (editing && c.visibility === 'public' && body.visibility === 'private'
            && !(await confirmSheet({ title: tr('Το club θα γίνει ιδιωτικό'), text: tr('Οι αναρτήσεις του θα φαίνονται μόνο στα μέλη.'), yes: tr('Συνέχεια') }))) return;
        const btn = form.querySelector('[type=submit]');
        btn.disabled = true;
        try {
            const photo = form.photo.files[0];
            if (photo) {
                btn.textContent = tr('Ανέβασμα εικόνας…');
                const up = new FormData();
                up.append('purpose', 'club');
                up.append('file', photo);
                const mid = (await api('/media', { method: 'POST', body: up })).data.id;
                await mediaReady(mid);
                body.avatar_media_id = mid;
            }
            const saved = (await api(editing ? '/clubs/' + c.id : '/clubs', { method: editing ? 'PATCH' : 'POST', body })).data;
            if (!isCurrent('clubEdit')) return;
            goBack('discover');
            if (!editing) show('club', saved.id);
        } catch (x) {
            btn.disabled = false;
            btn.textContent = editing ? tr('Αποθήκευση') : tr('Δημιουργία club');
            if (!fieldErrors(form, x.fields)) err.textContent = firstError(x);
        }
    });
}

// ====================================================================== deleting a club

/**
 * The creator deletes the club: first what goes with it (counted by the server), that it cannot be undone,
 * how many members are told, and what happens to its walks; then the club's name typed to confirm.
 */
async function deleteClubSheet(c) {
    let d;
    try {
        d = (await api('/clubs/' + c.id + '/deletion')).data;
    } catch (x) {
        tellSheet(firstError(x));
        return;
    }
    if (!isCurrent('clubEdit')) return;
    const n = (k, one, many) => (k === 1 ? one : many);
    const lost = [
        n(d.members, tr('1 μέλος χάνει το club'), tr('{n} μέλη χάνουν το club', { n: d.members })),
        d.pending ? n(d.pending, tr('1 αίτημα συμμετοχής'), tr('{n} αιτήματα συμμετοχής', { n: d.pending })) : null,
        n(d.posts, tr('1 ανάρτηση'), tr('{n} αναρτήσεις', { n: d.posts })) + ', ' + n(d.comments, tr('1 σχόλιο'), tr('{n} σχόλια', { n: d.comments })) + ', ' + n(d.photos, tr('1 φωτογραφία'), tr('{n} φωτογραφίες', { n: d.photos })),
        d.challenges ? n(d.challenges, tr('1 πρόκληση του club'), tr('{n} προκλήσεις του club', { n: d.challenges })) : null,
        tr('η εικόνα, η περιγραφή και η σελίδα του club'),
    ].filter(Boolean);
    const el = sheet(`<form novalidate>
        <h2>${tr('Διαγραφή του «{name}»', { name: esc(c.name) })}</h2>
        <p class="notice"><strong>${tr('Η διαγραφή δεν αναιρείται.')}</strong> ${tr('Ούτε εσύ ούτε η ομάδα του CITYROVA μπορεί να φέρει πίσω το club.')}</p>
        <p class="small" style="margin-top:0.8rem"><strong>${tr('Διαγράφονται οριστικά:')}</strong></p>
        <ul class="small">${lost.map((x) => `<li>${esc(x)}</li>`).join('')}</ul>
        <p class="small">${d.walks ? n(d.walks, tr('Η 1 προσεχής βόλτα του club δεν ακυρώνεται: μένει σε όσους δήλωσαν συμμετοχή, με τη συζήτησή της, αλλά δεν θα ανήκει πια στο club.'), tr('Οι {n} προσεχείς βόλτες του club δεν ακυρώνονται: μένουν σε όσους δήλωσαν συμμετοχή, με τις συζητήσεις τους, αλλά δεν θα ανήκουν πια στο club.', { n: d.walks }))
            : tr('Όσες βόλτες έγιναν με το club μένουν σε όσους συμμετείχαν, χωρίς το club.')}</p>
        <p class="small">${d.notify ? n(d.notify, tr('Το άλλο 1 μέλος θα πάρει ειδοποίηση ότι το club διαγράφηκε.'), tr('Τα άλλα {n} μέλη θα πάρουν ειδοποίηση ότι το club διαγράφηκε.', { n: d.notify }))
            : tr('Δεν υπάρχουν άλλα μέλη να ειδοποιηθούν.')}</p>
        <label>${tr('Γράψε το όνομα του club για να επιβεβαιώσεις:')} <strong>${esc(c.name)}</strong>
            <input name="confirm_name" autocomplete="off" autocapitalize="off" spellcheck="false" required></label>
        <p class="error" role="alert"></p>
        <div class="row"><button class="button button--danger" type="submit" disabled>${tr('Οριστική διαγραφή')}</button>
            <button class="button button--quiet" type="button" data-close>${tr('Άκυρο')}</button></div>
    </form>`);
    const form = el.querySelector('form');
    const btn = form.querySelector('[type=submit]');
    const fold = (x) => x.trim().replace(/\s+/g, ' ').toLocaleLowerCase();
    form.confirm_name.addEventListener('input', () => { btn.disabled = fold(form.confirm_name.value) !== fold(c.name); });
    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        if (btn.disabled) return;
        btn.disabled = true;
        try {
            const r = await api('/clubs/' + c.id, { method: 'DELETE', body: { confirm_name: form.confirm_name.value }, retry: false });
            el.remove();
            listNotice = r.data.notified
                ? n(r.data.notified, tr('Το «{name}» διαγράφηκε. Ειδοποιήθηκε 1 μέλος.', { name: c.name }), tr('Το «{name}» διαγράφηκε. Ειδοποιήθηκαν {n} μέλη.', { n: r.data.notified, name: c.name }))
                : tr('Το «{name}» διαγράφηκε.', { name: c.name });
            listState.mine = false;
            show('discover');
            show('clubs');
        } catch (x) {
            form.querySelector('.error').textContent = firstError(x);
            btn.disabled = false;
        }
    });
}
