// Walking Buddies: people who follow each other. This screen puts every way to add one in one place, fastest first:
// send your invite link (cityrova.gr/b/{code}: the friend taps once and you are buddies, no requests), follow back
// people who already follow you, or find someone by name. The Profile tab shows a card that opens it, and a shared
// invite link opens viewInvite (from the "link" screen).
// Shares app.js's helpers; only functions are used from it at run time, so the import cycle is safe.

import { tr } from './i18n.js';
import { mouse } from './web.js';
import { app, api, esc, name, show, goBack, isCurrent, onLeave, copyText, Share } from './app.js';
import { confirmSheet } from './leave.js';
import { avatar } from './profile.js';
import { bindPeopleSearch, resultRow, bindRows } from './people.js';

const backButton = `<button class="back" data-back>${tr('‹ Πίσω')}</button>`;

let invite = null; // my link, once fetched: { code, url }

async function myInvite(fresh = false) {
    if (!invite || fresh) invite = (await api(fresh ? '/me/buddy-invite/reset' : '/me/buddy-invite', fresh ? { method: 'POST' } : {})).data;
    return invite;
}

/**
 * Opens the phone's share sheet with my invite link (WhatsApp, Viber, SMS…); without one, copies the link.
 * Answers what to tell the person, or '' when the sheet did it.
 */
export async function shareInvite() {
    const { url } = await myInvite();
    const text = tr('Έλα να γίνουμε Walking Buddies στο CITYROVA! Πάτα το link και είμαστε:');
    try {
        if (Share) { await Share.share({ title: 'CITYROVA', text, url, dialogTitle: tr('Στείλε την πρόσκληση') }); return ''; }
        if (navigator.share) { await navigator.share({ title: 'CITYROVA', text, url }); return ''; }
    } catch (e) {
        if (/cancel|abort/i.test(e?.message || e?.name || '')) return '';
        throw e;
    }
    return copyText(url);
}

// ====================================================================== the Profile card

/** The Profile tab's card: how many Walking Buddies, a few faces, and the way to add one. */
export async function buddiesCard(box) {
    let buddies, back;
    try {
        [buddies, back] = await Promise.all([
            api('/me/buddies?limit=100').then((r) => r.data),
            api('/me/buddies/follow-back?limit=20').then((r) => r.data).catch(() => []),
        ]);
    } catch {
        buddies = []; back = [];
    }
    if (!box.isConnected) return;
    const n = buddies.length >= 100 ? '100+' : String(buddies.length);
    const faces = buddies.slice(0, 4).map((u) => avatar(u, 'mini-avatar')).join('');
    box.innerHTML = `<button type="button" class="buddies-card" data-go-buddies>
        <span class="buddies-card__faces" aria-hidden="true">${faces || '<span class="mini-avatar">👟</span>'}</span>
        <span class="buddies-card__text"><strong>Walking Buddies · ${esc(n)}</strong>
            <span class="muted small">${back.length
                ? esc(back.length === 1 ? tr('1 άτομο σε ακολουθεί: ακολούθησέ το πίσω') : tr('{n} άτομα σε ακολουθούν: ακολούθησέ τα πίσω', { n: back.length }))
                : esc(buddies.length ? tr('Πρόσθεσε κι άλλους με ένα link') : tr('Στείλε ένα link σε έναν φίλο και γίνεστε buddies'))}</span></span>
        <span class="buddies-card__add">＋</span></button>`;
    box.querySelector('[data-go-buddies]').addEventListener('click', () => show('buddies'));
}

// ====================================================================== the screen

export async function viewBuddies() {
    app.innerHTML = `${backButton}
        <h1>Walking Buddies</h1>
        <p class="muted" style="margin-top:0.4rem">${tr('Walking Buddies είστε όταν ακολουθείτε ο ένας τον άλλον. Βλέπετε πότε περπατάτε, στέλνετε «Πάμε βόλτα;» και παίρνετε πόντους όταν περπατάτε μαζί.')}</p>
        <section class="invite-card">
            <h2>📨 ${tr('Κάλεσε έναν φίλο')}</h2>
            <p>${tr('Στείλε του το link σου. Μόλις το ανοίξει και πατήσει ένα κουμπί, γίνεστε Walking Buddies, χωρίς αιτήματα και εγκρίσεις. Αν δεν έχει την εφαρμογή, το link τον πάει να την κατεβάσει.')}</p>
            <button type="button" class="button button--route wide" data-share>${tr('Στείλε το link πρόσκλησης')}</button>
            <div class="invite-card__link"><code id="invite-url">…</code><button type="button" class="linkish" data-copy>${tr('Αντιγραφή')}</button></div>
            <p class="small" id="invite-msg" role="status"></p>
        </section>
        <button type="button" class="notice notice--button" data-go-walkers>👟 ${tr('Βρες περιπατητές να περπατήσετε μαζί')} ›</button>
        <section id="back-box" hidden>
            <h2 class="section-title">${mouse ? tr('Σε ακολουθούν: ένα κλικ και γίνεστε buddies') : tr('Σε ακολουθούν: ένα πάτημα και γίνεστε buddies')}</h2>
            <ul class="people people--list people--results" id="back"></ul>
        </section>
        <h2 class="section-title">${tr('Είναι ήδη στο CITYROVA;')}</h2>
        <label class="search"><span class="visually-hidden">${tr('Βρες ανθρώπους')}</span>
            <input type="search" id="people-q" placeholder="${tr('Βρες ανθρώπους με όνομα ή @username')}" autocomplete="off" autocapitalize="none" spellcheck="false"></label>
        <ul class="people people--list people--results" id="people" aria-live="polite"></ul>
        <p class="muted small">${tr('Ακολούθησέ τον και, μόλις σε ακολουθήσει κι εκείνος, γίνεστε Walking Buddies.')}</p>
        <h2 class="section-title" id="mine-title">${tr('Οι Walking Buddies μου')}</h2>
        <ul class="people people--list" id="mine"><li class="muted">${tr('Φόρτωση…')}</li></ul>
        <p style="margin-top:1.5rem"><button type="button" class="linkish small muted" data-reset>${tr('Νέο link πρόσκλησης (το παλιό σταματά να ισχύει)')}</button></p>`;
    app.querySelector('[data-back]').addEventListener('click', () => goBack('profile'));
    app.querySelector('[data-go-walkers]').addEventListener('click', () => show('walkers'));
    const msg = app.querySelector('#invite-msg');
    const urlBox = app.querySelector('#invite-url');
    const say = (text, error = false) => { msg.textContent = text; msg.className = 'small ' + (error ? 'error' : 'muted'); };

    myInvite().then((i) => { if (isCurrent('buddies')) urlBox.textContent = i.url; })
        .catch((e) => { if (isCurrent('buddies')) { urlBox.textContent = ''; say(e.message, true); } });
    app.querySelector('[data-share]').addEventListener('click', async (ev) => {
        ev.target.disabled = true;
        try { say(await shareInvite()); } catch (e) { say(e.message, true); }
        ev.target.disabled = false;
    });
    app.querySelector('[data-copy]').addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText((await myInvite()).url);
            say(tr('Το link αντιγράφηκε. Στείλ\' το σε έναν φίλο.'));
        } catch (e) { 
            // (the browser's own words for a refused copy are in English, and help nobody)
            say(!(e instanceof DOMException) ? e.message : mouse ? tr('Δεν αντιγράφηκε. Διάλεξε το link και αντίγραψέ το με Ctrl+C.')
                : tr('Δεν αντιγράφηκε. Κράτα πατημένο το link για να το αντιγράψεις.'), true);
        }
    });
    app.querySelector('[data-reset]').addEventListener('click', async (ev) => {
        if (!(await confirmSheet({ title: tr('Να φτιαχτεί νέο link;'), text: tr('Όποιος έχει το παλιό δεν θα μπορεί πια να το χρησιμοποιήσει. Οι Walking Buddies σου μένουν όπως είναι.'), yes: tr('Νέο link') }))) return;
        ev.target.disabled = true;
        try {
            urlBox.textContent = (await myInvite(true)).url;
            say(tr('Έτοιμο το νέο link.'));
        } catch (e) { say(e.message, true); }
        ev.target.disabled = false;
    });

    const loadMine = async () => {
        const list = app.querySelector('#mine');
        try {
            const r = await api('/me/buddies?limit=100');
            if (!isCurrent('buddies')) return;
            app.querySelector('#mine-title').textContent = tr('Οι Walking Buddies μου') + (r.data.length ? ` (${r.data.length}${r.meta?.next_cursor ? '+' : ''})` : '');
            list.innerHTML = r.data.length
                ? r.data.map((u) => `<li data-row="${u.id}"><button type="button" class="person" data-user="${u.id}">${avatar(u, 'mini-avatar')}
                    <span><strong>${esc(name(u))}</strong><span class="muted small">@${esc(u.username)}</span></span></button>
                    <button type="button" class="button button--quiet" data-walk="${u.id}">🚶 ${tr('Βόλτα;')}</button></li>`).join('')
                : `<li class="muted">${tr('Κανείς ακόμη. Στείλε το link σου σε έναν φίλο: είναι ο πιο γρήγορος τρόπος.')}</li>`;
            list.querySelectorAll('[data-user]').forEach((b) => b.addEventListener('click', () => show('user', Number(b.dataset.user))));
            list.querySelectorAll('[data-walk]').forEach((b) => b.addEventListener('click', () => {
                const u = r.data.find((x) => x.id === Number(b.dataset.walk));
                show('pingNew', { to: { id: u.id, username: u.username, display_name: u.display_name, avatar: u.avatar_url } });
            }));
        } catch (e) {
            if (isCurrent('buddies')) list.innerHTML = `<li class="error">${esc(e.message)}</li>`;
        }
    };
    // A follow back makes a buddy at once: the list below updates.
    const changed = (p) => { if (p.following === 'accepted' && p.follows_you) loadMine(); };

    api('/me/buddies/follow-back?limit=20').then((r) => {
        if (!isCurrent('buddies') || !r.data.length) return;
        const box = app.querySelector('#back');
        box.innerHTML = r.data.map(resultRow).join('');
        bindRows(box, r.data, changed);
        app.querySelector('#back-box').hidden = false;
    }).catch(() => {});
    onLeave(bindPeopleSearch(app.querySelector('#people-q'), app.querySelector('#people'), false, changed));
    loadMine();
}

// ====================================================================== an invite link, opened in the app

/** cityrova.gr/b/{code} opened in the app: who invites, and the one button. Drawn on the "link" screen. */
export async function viewInvite(link) {
    const alive = () => isCurrent('link');
    let p;
    try {
        p = (await api('/buddy-invites/' + encodeURIComponent(link.code))).data;
    } catch (e) {
        if (alive()) inviteMessage(e.status === 404 ? tr('Αυτή η πρόσκληση δεν ισχύει πια. Ζήτα από τον φίλο σου να σου στείλει νέο link.') : e.message);
        return;
    }
    if (!alive()) return;
    const who = p.inviter;
    if (p.is_self) {
        app.innerHTML = `${backButton}<h1>${tr('Αυτό είναι το δικό σου link')}</h1>
            <p class="notice">${tr('Στείλ\' το σε έναν φίλο: μόλις το ανοίξει και πατήσει ένα κουμπί, γίνεστε Walking Buddies.')}</p>
            <div class="row"><button type="button" class="button button--route" data-go-buddies>${tr('Στείλε το link πρόσκλησης')}</button></div>`;
        app.querySelector('[data-back]').addEventListener('click', () => goBack('home'));
        app.querySelector('[data-go-buddies]').addEventListener('click', () => show('buddies'));
        return;
    }
    if (p.is_buddy) return inviteDone(who, true);
    app.innerHTML = `${backButton}
        <section class="invite-open">
            ${avatar(who)}
            <h1>${tr('{name} σε καλεί', { name: esc(name(who)) })}</h1>
            <p class="muted small">@${esc(who.username)}</p>
            <p>${tr('Γίνετε Walking Buddies: βλέπετε πότε περπατάει ο άλλος, στέλνετε «Πάμε βόλτα;» και παίρνετε πόντους όταν περπατάτε μαζί.')}</p>
            <button type="button" class="button button--route wide" data-accept>👟 ${tr('Γίνετε Walking Buddies')}</button>
            <p class="error" id="err" role="alert"></p>
            <button type="button" class="linkish" data-later>${tr('Όχι τώρα')}</button>
        </section>`;
    app.querySelector('[data-back]').addEventListener('click', () => goBack('home'));
    app.querySelector('[data-later]').addEventListener('click', () => show('home'));
    app.querySelector('[data-accept]').addEventListener('click', async (ev) => {
        ev.target.disabled = true;
        try {
            await api('/buddy-invites/' + encodeURIComponent(link.code) + '/accept', { method: 'POST' });
            if (alive()) inviteDone(who, false);
        } catch (e) {
            if (!alive()) return;
            app.querySelector('#err').textContent = e.message;
            ev.target.disabled = false;
        }
    });
}

function inviteDone(who, already) {
    app.innerHTML = `${backButton}
        <section class="invite-open">
            ${avatar(who)}
            <h1>${already ? tr('Είστε ήδη Walking Buddies') : tr('Είστε Walking Buddies! 🎉')}</h1>
            <p>${tr('Εσύ και {name} βλέπετε πότε περπατάει ο άλλος. Πάτε μια βόλτα;', { name: `<strong>${esc(name(who))}</strong>` })}</p>
            <button type="button" class="button button--route wide" data-walk>🚶 ${tr('Πάμε βόλτα;')}</button>
            <button type="button" class="button button--quiet wide" data-profile>${tr('Δες το προφίλ')}</button>
        </section>`;
    app.querySelector('[data-back]').addEventListener('click', () => goBack('home'));
    app.querySelector('[data-walk]').addEventListener('click', () => show('pingNew', { to: { id: who.id, username: who.username, display_name: who.display_name, avatar: who.avatar_url } }));
    app.querySelector('[data-profile]').addEventListener('click', () => show('user', who.id));
}

function inviteMessage(text) {
    app.innerHTML = `${backButton}<h1>${tr('Η πρόσκληση δεν ανοίγει')}</h1><p class="notice">${esc(text)}</p>
        <div class="row"><button class="button button--route" data-home>${tr('Στην αρχική')}</button></div>`;
    app.querySelector('[data-back]').addEventListener('click', () => goBack('home'));
    app.querySelector('[data-home]').addEventListener('click', () => show('home'));
}
