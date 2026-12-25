// People (Phase 9 step 5): finding people, and anyone's profile with their posts.
// Profiles open as the "user" screen from anywhere in the app; shared links reach the same screen through "link".

import { tr } from './i18n.js';
import { achievementBadges, levelBadge } from './points.js';
import { app, api, esc, name, cityName, show, goBack, isCurrent, postCard, drawPostMaps } from './app.js';
import { reportSheet, blockUser, openConversation, myId } from './social.js';
import { avatar } from './profile.js';
import { bindPosts } from './posts.js';
import { bindPeople, listNames } from './postparts.js';
import { profileTours } from './tours.js';

/**
 * What the follow button says: following (Walking Buddies when they follow back), asked and waiting, or not yet
 * (a private profile is asked). Someone who already follows you is one tap from being a Walking Buddy: "Follow back".
 */
function followLabel(state, isPrivate, followsYou = false) {
    if (state === 'accepted') return followsYou ? '✓ Walking Buddies' : tr('Ακολουθείς');
    if (state === 'pending') return tr('Ζητήθηκε');
    if (followsYou) return tr('Ακολούθησε πίσω');
    return isPrivate ? tr('Αίτημα παρακολούθησης') : tr('Ακολούθησε');
}

/**
 * Follows, or (after asking) unfollows or takes back a request. Returns the new state, or the old one when
 * the person changed their mind. who: the person, for the question.
 */
async function changeFollow(who, state) {
    if (state === 'none') return (await api('/users/' + who.id + '/follow', { method: 'POST' })).data.status;
    const ask = state === 'pending'
        ? tr('Να ακυρωθεί το αίτημα να ακολουθήσεις τον/την {name};', { name: name(who) })
        : tr('Να σταματήσεις να ακολουθείς τον/την {name};', { name: name(who) });
    if (!confirm(ask)) return state;
    await api('/users/' + who.id + '/follow', { method: 'DELETE' });
    return 'none';
}

/** On a profile that is not a Walking Buddy yet: what one more step makes you Walking Buddies. */
function buddyHint(rel, who) {
    if (rel.following === 'accepted') return tr('Μόλις σε ακολουθήσει κι εκείνος/η, γίνεστε Walking Buddies.');
    if (rel.following === 'pending') return tr('Μόλις εγκρίνει το αίτημα και σε ακολουθήσει, γίνεστε Walking Buddies.');
    if (rel.follows_you) return tr('{name} σε ακολουθεί. Ακολούθησέ τον/την πίσω και γίνεστε αμέσως Walking Buddies.', { name: who });
    return tr('Ακολουθήστε ο ένας τον άλλον και γίνεστε Walking Buddies: βλέπετε πότε περπατάτε και βγαίνετε βόλτα μαζί.');
}

// ====================================================================== how someone walks

/** Pace and times of day, as a profile says them (Find walkers, migration 0037). */
export const PACE = { relaxed: tr('Χαλαρή βόλτα'), moderate: tr('Μέτριος ρυθμός'), brisk: tr('Γρήγορο περπάτημα') };
export const TIMES = { morning: tr('Πρωί'), midday: tr('Μεσημέρι'), evening: tr('Απόγευμα'), weekend: tr('Σαββατοκύριακο') };

/** "Moderate pace · Morning, Weekend · Looking for Walking Buddies", or '' when they said nothing. */
export function walkerLine(w) {
    if (!w) return '';
    const parts = [];
    if (w.pace) parts.push(PACE[w.pace]);
    if (w.times?.length) parts.push(w.times.map((t) => TIMES[t]).join(', '));
    if (w.open_to_walk) parts.push('👋 ' + tr('Ψάχνει Walking Buddies'));
    return parts.join(' · ');
}

// ====================================================================== search

/** Why someone is suggested, in a few words. */
function reason(p) {
    if (p.reason === 'walked_together') return tr('Περπατήσατε μαζί');
    if (p.reason === 'mutual') return p.mutual_count === 1 ? tr('Τον/την ακολουθεί κάποιος που ακολουθείς') : tr('Τον/την ακολουθούν {n} που ακολουθείς', { n: p.mutual_count });
    return p.follows_you ? tr('Σε ακολουθεί') : '';
}

const MATCH = { pace: tr('Ίδιος ρυθμός'), age: tr('Κοντινή ηλικία'), times: tr('Ίδιες ώρες') };

/** Find walkers' extra lines: how they walk, age range, km this month, and what matches you. */
function walkerRows(p) {
    const w = p.walker;
    if (!w) return '';
    const facts = [walkerLine(w), w.age_range, w.km_30d ? tr('{n} km τον τελευταίο μήνα', { n: w.km_30d }) : ''].filter(Boolean);
    const match = (p.match || []).map((m) => `<span class="tag tag--match">✓ ${MATCH[m]}</span>`).join(' ');
    return (facts.length ? `<span class="small walker-facts">${esc(facts.join(' · '))}</span>` : '')
        + (match ? `<span class="walker-match">${match}</span>` : '');
}

export function resultRow(p) {
    const why = p.reason ? reason(p) : p.follows_you ? tr('Σε ακολουθεί') : '';
    return `<li data-row="${p.id}">
        <button type="button" class="person" data-user="${p.id}">${avatar(p, 'mini-avatar')}
            <span><strong>${esc(name(p))}</strong><span class="muted small">@${esc(p.username)}${why ? ' · ' + why : ''}</span>${walkerRows(p)}</span></button>
        ${p.is_self ? '' : `<button type="button" class="button${p.following === 'none' ? (p.follows_you ? ' button--route' : '') : ' button--quiet'}" data-follow>${followLabel(p.following, p.profile_visibility === 'private', p.follows_you)}</button>`}
    </li>`;
}

/**
 * Finding people by name or @username: searched as typed, after a short pause, from 2 characters.
 * Each result opens the profile; its button follows, asks to follow, unfollows or takes the request back.
 * Returns a function that stops a pending search (for when the screen closes).
 */
/**
 * A list's rows: the person opens their profile; the button follows, asks, unfollows or takes the request back.
 * onChange(person) runs after the button changed someone's state (the Walking Buddies screen redraws its list).
 */
export function bindRows(out, rows, onChange) {
    out.querySelectorAll('[data-user]').forEach((b) => b.addEventListener('click', () => show('user', Number(b.dataset.user))));
    out.querySelectorAll('[data-follow]').forEach((b) => b.addEventListener('click', async () => {
        const li = b.closest('[data-row]');
        const p = rows.find((x) => x.id === Number(li.dataset.row));
        b.disabled = true;
        li.querySelector('.error')?.remove();
        try {
            const before = p.following;
            p.following = await changeFollow(p, p.following);
            b.textContent = followLabel(p.following, p.profile_visibility === 'private', p.follows_you);
            b.classList.toggle('button--quiet', p.following !== 'none');
            b.classList.toggle('button--route', p.following === 'none' && p.follows_you);
            if (p.following !== before) onChange?.(p);
        } catch (e) {
            li.insertAdjacentHTML('beforeend', `<span class="error small">${esc(e.message)}</span>`);
        } finally {
            b.disabled = false;
        }
    }));
}

/**
 * People you may know, for Discover: who follows you, who walked with you, and who people you follow follow.
 * Fills `box` (a list); hides `section` when there is nobody to suggest.
 */
export async function peopleSuggestions(box, section) {
    try {
        const r = await api('/users/suggested?limit=5');
        if (!box.isConnected) return;
        section.hidden = !r.data.length;
        box.innerHTML = r.data.map(resultRow).join('');
        bindRows(box, r.data);
    } catch {
        if (box.isConnected) section.hidden = true;
    }
}

let lastQuery = ''; // kept so that Back from a person's profile finds the results still there

/** Searches people as they type. With `again`, the screen was reopened by Back and the last search comes back. */
export function bindPeopleSearch(input, out, again = false, onChange) {
    let timer = null;
    let asked = '';
    const run = async (q) => {
        asked = q;
        try {
            const r = await api('/users/search?q=' + encodeURIComponent(q.replace(/^@/, '')));
            if (!out.isConnected || asked !== input.value.trim()) return;
            out.innerHTML = r.data.length ? r.data.map(resultRow).join('') : `<li class="muted small">${tr('Δεν βρέθηκε κανείς.')}</li>`;
            bindRows(out, r.data, onChange);
        } catch (e) {
            if (out.isConnected) out.innerHTML = `<li class="error">${esc(e.message)}</li>`;
        }
    };
    input.addEventListener('input', () => {
        clearTimeout(timer);
        const q = input.value.trim();
        lastQuery = q;
        if (q.replace(/^@/, '').length < 2) { out.innerHTML = ''; asked = ''; return; }
        timer = setTimeout(() => run(q), 350);
    });
    if (again && lastQuery.replace(/^@/, '').length >= 2) {
        input.value = lastQuery;
        run(lastQuery);
    } else {
        lastQuery = '';
    }
    return () => clearTimeout(timer);
}

// ====================================================================== profile

let shown = 0; // which profile is being drawn, so a slow answer for an earlier one does not land on a later one

/**
 * Someone's profile: photo, name, city, bio, counts (followers and following open their lists), follow,
 * message, mute, report, block, and their posts when the viewer may see them. My own id opens the Profile tab.
 * view: the screen it is drawn on ("user" in the app, "link" for a shared link); web: the link's web page.
 */
export async function viewUser(id, view = 'user', web = null) {
    const ticket = ++shown;
    const alive = () => ticket === shown && isCurrent(view);
    if (view === 'user') app.innerHTML = `<button class="back" data-back>${tr('‹ Πίσω')}</button><p class="muted" style="margin-top:1rem">${tr('Φόρτωση…')}</p>`;
    app.querySelector('[data-back]')?.addEventListener('click', () => goBack('home'));
    let u, me;
    try {
        [u, me] = await Promise.all([api('/users/' + id).then((r) => r.data), myId()]);
    } catch (e) {
        if (!alive()) return;
        app.innerHTML = `<button class="back" data-back>${tr('‹ Πίσω')}</button>
            <p class="notice" style="margin-top:1rem">${esc(e.status === 404 ? tr('Δεν βρέθηκε, ή δεν είναι πια διαθέσιμο σε σένα.') : e.message)}</p>`;
        app.querySelector('[data-back]').addEventListener('click', () => goBack('home'));
        return;
    }
    if (!alive()) return;
    const rel = u.relationship || {};
    if (rel.is_self || u.id === me) return show('profile');
    const isPrivate = u.profile_visibility === 'private';
    const can = !!u.can_view_content;
    const count = (n) => (n === null || n === undefined ? '–' : n);
    app.innerHTML = `<button class="back" data-back>${tr('‹ Πίσω')}</button>
        <header class="me" style="margin-top:0.5rem">
            ${avatar(u)}
            <div><h1>${esc(name(u))}</h1>${u.guide ? `<p class="guide-chip">🎧 ${tr('Πιστοποιημένος ξεναγός')}</p>` : ''}
                ${levelBadge(u.level)}
                <p class="muted small">@${esc(u.username)}${u.city ? ' · ' + esc(cityName(u.city)) : ''}${u.age_range ? ' · ' + esc(u.age_range) : ''}</p>
                ${rel.follows_you ? `<span class="tag">${tr('Σε ακολουθεί')}</span>` : ''}</div>
        </header>
        ${u.bio ? `<p style="margin-top:1rem;white-space:pre-line">${esc(u.bio)}</p>` : ''}
        ${walkerLine(u.walker) ? `<p class="walker-facts" style="margin-top:0.6rem">🚶 ${esc(walkerLine(u.walker))}</p>` : ''}
        <div class="stats stats--links">
            <button type="button" data-jump ${can ? '' : 'disabled'}><strong>${count(u.counts?.posts)}</strong><span>${u.counts?.posts === 1 ? tr('ανάρτηση') : tr('αναρτήσεις')}</span></button>
            <button type="button" data-people="followers" ${can ? '' : 'disabled'}><strong>${count(u.counts?.followers)}</strong><span>${u.counts?.followers === 1 ? tr('ακόλουθος') : tr('ακόλουθοι')}</span></button>
            <button type="button" data-people="following" ${can ? '' : 'disabled'}><strong>${count(u.counts?.following)}</strong><span>${tr('ακολουθεί')}</span></button>
        </div>
        ${u.followed_by?.people?.length ? `<p class="small followed-by">👥 ${tr('Ακολουθούν επίσης: {names}', { names: listNames(u.followed_by.people.map((x) => `<button type="button" class="post__with" data-person="${x.id}">${esc(name(x))}</button>`), u.followed_by.count - u.followed_by.people.length) })}</p>` : ''}
        ${rel.is_buddy ? `<p class="notice" style="margin-top:1rem">${tr('Είστε Walking Buddies.')}</p>`
            : `<p class="muted small" style="margin-top:1rem">${esc(buddyHint(rel, name(u)))}</p>`}
        <p class="error" id="err" role="alert"></p>
        <div class="row">
            <button class="button${rel.following === 'accepted' || rel.following === 'pending' ? ' button--quiet' : ' button--route'}" data-follow>${followLabel(rel.following || 'none', isPrivate, rel.follows_you)}</button>
            ${rel.is_buddy ? `<button class="button button--route" data-walk>🚶 ${tr('Πάμε βόλτα;')}</button>` : ''}
            ${u.can_message ? `<button class="button" data-message>💬 ${tr('Μήνυμα')}</button>` : ''}
            ${web ? `<button class="button button--quiet" data-web>${tr('Άνοιγμα σελίδας')}</button>` : ''}
        </div>
        <div class="row row--tools">
            <button class="button button--quiet" data-mute>${rel.muted ? tr('Άρση σίγασης') : tr('Σίγαση')}</button>
            <button class="button button--quiet" data-report>${tr('Αναφορά')}</button>
            <button class="button button--quiet" data-block>${tr('Αποκλεισμός')}</button>
        </div>
        ${rel.muted ? `<p class="muted small">${tr('Σε σίγαση: οι αναρτήσεις του/της δεν εμφανίζονται στη ροή σου.')}</p>` : ''}
        ${u.achievements?.length ? `<h2 class="section-title">${tr('Επιτεύγματα')}</h2>${achievementBadges(u.achievements)}` : ''}
        <section id="user-tours" hidden></section>
        <h2 class="section-title" id="user-posts-title">${tr('Αναρτήσεις')}</h2>
        ${can ? `<div id="user-posts" class="feed"><p class="muted">${tr('Φόρτωση…')}</p></div>
            <div class="row" hidden><button class="button button--quiet" type="button" data-more-posts>${tr('Περισσότερες')}</button></div>`
        : `<p class="notice">${rel.following === 'pending'
            ? tr('Ιδιωτικό προφίλ. Θα βλέπεις τις αναρτήσεις όταν εγκριθεί το αίτημά σου.')
            : tr('Ιδιωτικό προφίλ. Τις αναρτήσεις τις βλέπουν όσοι εγκρίνει να τον/την ακολουθούν.')}</p>`}`;

    const err = app.querySelector('#err');
    if (u.guide) profileTours(app.querySelector('#user-tours'), u.id);
    app.querySelectorAll('.followed-by').forEach(bindPeople);
    const redraw = () => { if (alive()) viewUser(id, view, web); };
    app.querySelector('[data-back]').addEventListener('click', () => goBack('home'));
    app.querySelector('[data-web]')?.addEventListener('click', () => window.open(web, '_blank'));
    app.querySelectorAll('[data-people]').forEach((b) => b.addEventListener('click', () => show('people', { kind: b.dataset.people, id: u.id, who: name(u) })));
    app.querySelector('[data-jump]').addEventListener('click', () => app.querySelector('#user-posts-title').scrollIntoView({ behavior: 'smooth' }));
    app.querySelector('[data-follow]').addEventListener('click', async (ev) => {
        ev.target.disabled = true;
        try {
            const before = rel.following || 'none';
            if ((await changeFollow(u, before)) !== before) return redraw();
        } catch (e) {
            err.textContent = e.message;
        }
        ev.target.disabled = false;
    });
    app.querySelector('[data-walk]')?.addEventListener('click', () => show('pingNew', {
        to: { id: u.id, username: u.username, display_name: u.display_name, avatar: u.avatar },
    }));
    app.querySelector('[data-message]')?.addEventListener('click', (ev) => {
        ev.target.disabled = true;
        openConversation(u.id).catch((e) => { err.textContent = e.message; ev.target.disabled = false; });
    });
    app.querySelector('[data-mute]').addEventListener('click', async (ev) => {
        if (!rel.muted && !confirm(tr('Σίγαση: {name}. Οι αναρτήσεις και οι προσκλήσεις για βόλτα του/της δεν θα εμφανίζονται στη ροή σου. Δεν ειδοποιείται, και μπορείς να το αναιρέσεις όποτε θες.', { name: name(u) }))) return;
        ev.target.disabled = true;
        try {
            await api('/users/' + u.id + '/mute', { method: rel.muted ? 'DELETE' : 'POST' });
            redraw();
        } catch (e) {
            err.textContent = e.message;
            ev.target.disabled = false;
        }
    });
    app.querySelector('[data-report]').addEventListener('click', () => reportSheet('user', u.id, { user: u, onBlocked: () => show('home') }));
    app.querySelector('[data-block]').addEventListener('click', async (ev) => {
        ev.target.disabled = true;
        try {
            if (await blockUser(u)) show('home'); else ev.target.disabled = false;
        } catch (e) {
            err.textContent = e.message;
            ev.target.disabled = false;
        }
    });
    if (can) loadPosts(u, me, alive);
}

/** Their posts, newest first, 10 at a time. */
function loadPosts(u, me, alive) {
    const box = app.querySelector('#user-posts');
    const moreBtn = app.querySelector('[data-more-posts]');
    const posts = [];
    let cursor = null;
    const page = async () => {
        moreBtn.disabled = true;
        try {
            const r = await api('/users/' + u.id + '/posts?limit=10' + (cursor ? '&cursor=' + encodeURIComponent(cursor) : ''));
            if (!alive()) return;
            if (!posts.length) box.innerHTML = '';
            box.insertAdjacentHTML('beforeend', r.data.map((p) => postCard(p)).join(''));
            drawPostMaps(box, r.data);
            posts.push(...r.data);
            // Blocking them from a post's menu leaves nothing of theirs to show.
            bindPosts(box, posts, { me, onGone: () => show('home') });
            cursor = r.meta?.next_cursor || null;
            moreBtn.parentElement.hidden = !cursor;
            if (!posts.length) box.innerHTML = `<p class="muted">${tr('Δεν έχει αναρτήσει τίποτα ακόμη.')}</p>`;
        } catch (e) {
            if (alive()) box.insertAdjacentHTML('beforeend', `<p class="error">${esc(e.message)}</p>`);
        } finally {
            moreBtn.disabled = false;
        }
    };
    moreBtn.addEventListener('click', page);
    page();
}
