// Phase 9 step 3: editing my profile, follower and following lists, follow requests, and the Safety Center
// (privacy zones, muted and blocked people, data export, account deletion).
// Shares app.js's helpers; only functions are used from it at run time, so the import cycle is safe.

import { tr } from './i18n.js';
import {
    app, api, esc, name, show, goBack, onLeave, isCurrent, mediaUrl, leafletMap,
    siteUrl, WORDMARK, fieldErrors, loadCityOptions, signOut, USERNAME, dateOnly, showPassword, own,
} from './app.js';
import { renderBlocked, forgetMe } from './social.js';
import { PACE, TIMES } from './people.js';
import { hint } from './walkthrough.js';
import { confirmSheet, tellSheet } from './leave.js';

const back = (fallback) => app.querySelector('[data-back]')?.addEventListener('click', () => goBack(fallback));
const backButton = `<button class="back" data-back>${tr('‹ Πίσω')}</button>`;
const initialOf = (u) => ((u.display_name || u.username || '').match(/[\p{L}\p{N}]/u)?.[0] || '?').toUpperCase();

/** A person's photo, or their initial on a coloured circle. */
export function avatar(u, cls = 'me__avatar') {
    return u.avatar_url
        ? `<img class="${cls}" src="${esc(mediaUrl(u.avatar_url))}" alt="">`
        : `<span class="${cls}" aria-hidden="true">${esc(initialOf(u))}</span>`;
}

/** One row of a people list: the person (opens the profile) and optional buttons. */
function personRow(u, actions = '') {
    return `<li data-row="${u.id}">
        <button type="button" class="person" data-user="${u.id}">${avatar(u, 'mini-avatar')}
            <span><strong>${esc(name(u))}</strong>${u.username ? `<span class="muted small">@${esc(u.username)}</span>` : ''}</span></button>
        ${actions}</li>`;
}

function bindPeople(box) {
    box.querySelectorAll('[data-user]').forEach((b) => b.addEventListener('click', () => show('user', Number(b.dataset.user))));
}

/**
 * A paged list into box: load(cursor) gives { data, meta }, row(u) the <li>. "More" fetches the next page.
 * after(list) binds the buttons of the rows just added.
 */
async function pagedList(box, { load, row, empty, after }) {
    let cursor = null;
    box.innerHTML = `<ul class="people people--list"></ul><p class="error" role="alert"></p>
        <div class="row" hidden><button class="button button--quiet" type="button" data-more>${tr('Περισσότερα')}</button></div>`;
    const list = box.querySelector('ul'), err = box.querySelector('.error'), more = box.querySelector('[data-more]');
    const page = async () => {
        more.disabled = true;
        try {
            const r = await load(cursor);
            if (!box.isConnected) return;
            const fresh = document.createElement('ul');
            fresh.innerHTML = r.data.map(row).join('');
            bindPeople(fresh);
            after?.(fresh);
            list.append(...fresh.children);
            cursor = r.meta?.next_cursor || null;
            more.parentElement.hidden = !cursor;
            if (!list.children.length) box.innerHTML = `<p class="muted">${empty}</p>`;
        } catch (e) {
            err.textContent = e.message;
        } finally {
            more.disabled = false;
        }
    };
    more.addEventListener('click', page);
    await page();
}

const withCursor = (path, cursor) => path + (cursor ? '&cursor=' + encodeURIComponent(cursor) : '');

// ====================================================================== followers, following, requests

/** arg: { kind: 'followers' | 'following', id, mine } */
export async function viewPeople(arg) {
    const { kind, id, mine, who } = arg;
    app.innerHTML = `${backButton}
        <h1>${kind === 'followers' ? tr('Ακόλουθοι') : tr('Ακολουθεί')}</h1>
        ${!mine && who ? `<p class="muted small">${esc(who)}</p>` : ''}
        ${mine && kind === 'followers' ? `<p class="muted small">${tr('Αν αφαιρέσεις κάποιον, δεν ειδοποιείται· μπορεί να ζητήσει ξανά να σε ακολουθήσει.')}</p>` : ''}
        <div id="list" style="margin-top:1rem"><p class="muted">${tr('Φόρτωση…')}</p></div>`;
    back(mine ? 'profile' : 'home');
    const action = !mine ? ''
        : kind === 'followers' ? `<button type="button" class="button button--quiet" data-act>${tr('Αφαίρεση')}</button>`
        : `<button type="button" class="button button--quiet" data-act>${tr('Διακοπή')}</button>`;
    await pagedList(app.querySelector('#list'), {
        load: (c) => api(withCursor(`/users/${id}/${kind}?limit=50`, c)),
        row: (u) => personRow(u, action),
        empty: mine ? (kind === 'followers' ? tr('Δεν σε ακολουθεί κανείς ακόμη.') : tr('Δεν ακολουθείς κανέναν ακόμη.'))
            : (kind === 'followers' ? tr('Δεν τον/την ακολουθεί κανείς ακόμη.') : tr('Δεν ακολουθεί κανέναν ακόμη.')),
        after: (ul) => ul.querySelectorAll('[data-act]').forEach((b) => b.addEventListener('click', async () => {
            const li = b.closest('[data-row]');
            const who = li.querySelector('strong').textContent;
            const ask = kind === 'followers'
                ? tr('Να αφαιρεθεί ο/η {name} από τους ακολούθους σου;', { name: who })
                : tr('Να σταματήσεις να ακολουθείς τον/την {name};', { name: who });
            if (!(await confirmSheet({ title: ask, yes: kind === 'followers' ? tr('Αφαίρεση') : tr('Διακοπή'), danger: true }))) return;
            b.disabled = true;
            try {
                await api(kind === 'followers' ? `/me/followers/${li.dataset.row}` : `/users/${li.dataset.row}/follow`, { method: 'DELETE' });
                li.remove();
            } catch (e) {
                b.disabled = false;
                li.insertAdjacentHTML('beforeend', `<span class="error small">${esc(e.message)}</span>`);
            }
        })),
    });
}

export async function viewRequests() {
    app.innerHTML = `${backButton}
        <h1>${tr('Αιτήματα παρακολούθησης')}</h1>
        <p class="muted small">${tr('Το προφίλ σου είναι ιδιωτικό: βλέπουν τις αναρτήσεις σου μόνο όσοι εγκρίνεις. Αν απορρίψεις, δεν ειδοποιούνται.')}</p>
        <div id="list" style="margin-top:1rem"><p class="muted">${tr('Φόρτωση…')}</p></div>`;
    back('profile');
    await pagedList(app.querySelector('#list'), {
        load: (c) => api(withCursor('/me/follow-requests?limit=50', c)),
        row: (u) => personRow(u, `<span class="pair">
            <button type="button" class="button" data-accept>${tr('Αποδοχή')}</button>
            <button type="button" class="button button--quiet" data-decline>${tr('Απόρριψη')}</button></span>`),
        empty: tr('Δεν περιμένει κανένα αίτημα.'),
        after: (ul) => ul.querySelectorAll('[data-accept], [data-decline]').forEach((b) => b.addEventListener('click', async () => {
            const li = b.closest('[data-row]');
            li.querySelectorAll('button.button').forEach((x) => { x.disabled = true; });
            try {
                if (!b.hasAttribute('data-accept')) {
                    await api(`/me/follow-requests/${li.dataset.row}`, { method: 'DELETE' });
                    li.querySelector('.pair').outerHTML = `<span class="muted small">${tr('Απορρίφθηκε')}</span>`;
                    return;
                }
                const rel = (await api(`/me/follow-requests/${li.dataset.row}/accept`, { method: 'POST' })).data.relationship || {};
                // One more tap makes them a Walking Buddy: follow back right here.
                li.querySelector('.pair').outerHTML = rel.is_buddy || rel.following === 'accepted'
                    ? `<span class="muted small">✓ Walking Buddies</span>`
                    : rel.following === 'pending' ? `<span class="muted small">${tr('Σε ακολουθεί')}</span>`
                    : `<button type="button" class="button button--route" data-follow-back>${tr('Ακολούθησε πίσω')}</button>`;
                li.querySelector('[data-follow-back]')?.addEventListener('click', async (ev) => {
                    ev.target.disabled = true;
                    try {
                        const r = await api(`/users/${li.dataset.row}/follow`, { method: 'POST' });
                        ev.target.outerHTML = `<span class="muted small">${r.data.status === 'accepted' ? '✓ Walking Buddies' : tr('Ζητήθηκε')}</span>`;
                    } catch (e) {
                        ev.target.disabled = false;
                        li.insertAdjacentHTML('beforeend', `<span class="error small">${esc(e.message)}</span>`);
                    }
                });
            } catch (e) {
                li.querySelectorAll('button.button').forEach((x) => { x.disabled = false; });
                li.insertAdjacentHTML('beforeend', `<span class="error small">${esc(e.message)}</span>`);
            }
        })),
    });
}

// ====================================================================== edit profile

/** Waits (up to ~20 s) for an uploaded photo to be processed; true when it is ready. */
export async function mediaReady(id) {
    for (let i = 0; i < 14; i++) {
        const m = (await api('/media/' + id)).data;
        if (m.status === 'ready') return true;
        if (m.status === 'failed') throw new Error(tr('Η φωτογραφία δεν έγινε δεκτή. Δοκίμασε μια άλλη.'));
        await new Promise((r) => setTimeout(r, 1500));
    }
    return false;
}

/** go: 'city' to open it at the city, for someone who came to choose one. */
export async function viewEditProfile(go = null) {
    app.innerHTML = `${backButton}<h1>${tr('Επεξεργασία προφίλ')}</h1><p class="muted" style="margin-top:1rem">${tr('Φόρτωση…')}</p>`;
    back('profile');
    let me;
    try {
        me = (await api('/profile/me')).data;
    } catch (e) {
        if (isCurrent('editProfile')) app.querySelector('p').outerHTML = `<p class="error">${esc(e.message)}</p>`;
        return;
    }
    if (!isCurrent('editProfile')) return;
    const p = me.profile;
    const walker = p.walker || {};
    const pic = { url: p.avatar_url, remove: false };
    app.innerHTML = `${backButton}
        <h1>${tr('Επεξεργασία προφίλ')}</h1>
        <form id="edit" class="stack-form" novalidate>
            <div class="avatar-edit">
                <span id="pic">${avatar({ ...p, avatar_url: pic.url })}</span>
                <div class="avatar-edit__tools">
                    <label class="button button--quiet"><input type="file" name="photo" accept="image/*" class="visually-hidden">${tr('Αλλαγή φωτογραφίας')}</label>
                    <button type="button" class="linkish" data-remove ${p.avatar_media_id ? '' : 'hidden'}>${tr('Αφαίρεση φωτογραφίας')}</button>
                </div>
            </div>
            <p class="muted small">${tr('Η φωτογραφία του προφίλ φαίνεται σε όλους, ακόμη και με ιδιωτικό προφίλ. Αφαιρούμε την τοποθεσία και τα στοιχεία της κάμερας.')}</p>
            <label>${tr('Όνομα')} <input name="display_name" maxlength="60" value="${esc(p.display_name)}" required autocomplete="name"></label>
            <label>${tr('Όνομα χρήστη')}
                <span class="handle">@<input name="username" maxlength="30" value="${esc(p.username)}" autocapitalize="none" autocomplete="off" spellcheck="false" required></span></label>
            <small class="field-hint" id="u-hint"></small>
            <label>${tr('Λίγα λόγια για σένα')} <textarea name="bio" maxlength="300" rows="3">${esc(p.bio || '')}</textarea></label>
            <small class="field-hint" id="bio-count"></small>
            <label>${tr('Πόλη')} <select name="city_id"><option value="">${tr('Καμία')}</option></select>
                <small class="muted">${tr('Η πόλη αλλάζει έως 3 φορές σε 30 μέρες. Η πρώτη επιλογή δεν μετράει.')}</small></label>
            <fieldset class="choices">
                <legend>${tr('Ποιος βλέπει το προφίλ σου')}</legend>
                <label class="check"><input type="radio" name="profile_visibility" value="public" ${p.profile_visibility === 'public' ? 'checked' : ''}>
                    <span><strong>${tr('Δημόσιο')}</strong><br><span class="muted small">${tr('Ο καθένας βλέπει τις αναρτήσεις σου και μπορεί να σε ακολουθήσει. Το προφίλ σου φαίνεται και στο cityrova.gr και στο «Βρες περιπατητές».')}</span></span></label>
                <label class="check"><input type="radio" name="profile_visibility" value="private" ${p.profile_visibility === 'private' ? 'checked' : ''}>
                    <span><strong>${tr('Ιδιωτικό')}</strong><br><span class="muted small">${tr('Εγκρίνεις εσύ ποιος σε ακολουθεί· μόνο αυτοί βλέπουν τις αναρτήσεις σου. Το όνομα, η φωτογραφία και τα λίγα λόγια φαίνονται σε όλους.')}</span></span></label>
            </fieldset>
            <label>${tr('Ηλικία')} <select name="age_visibility">
                <option value="hidden">${tr('Να μη φαίνεται')}</option>
                <option value="age_range">${tr('Να φαίνεται η ηλικιακή ομάδα (π.χ. 25-34)')}</option>
            </select></label>
            <small class="field-hint">${tr('Αν φαίνεται, σε βρίσκουν όσοι ψάχνουν περιπατητές της ηλικίας σου. Η ημερομηνία γέννησης δεν φαίνεται ποτέ.')}</small>
            <fieldset class="choices">
                <legend>${tr('Πώς περπατάς')}</legend>
                <p class="muted small">${tr('Προαιρετικά. Σε βοηθά να βρεις Walking Buddies που σου ταιριάζουν, και φαίνεται στο προφίλ σου.')}</p>
                <label>${tr('Ρυθμός')} <select name="walk_pace">
                    <option value="">${tr('Δεν θέλω να το πω')}</option>
                    ${Object.entries(PACE).map(([k, v]) => `<option value="${k}">${esc(v)}</option>`).join('')}
                </select></label>
                <p class="small" style="margin:0.6rem 0 0.2rem">${tr('Πότε περπατάς συνήθως')}</p>
                ${Object.entries(TIMES).map(([k, v]) => `<label class="check"><input type="checkbox" name="walk_times" value="${k}" ${walker.times?.includes(k) ? 'checked' : ''}> <span>${esc(v)}</span></label>`).join('')}
                <label class="check" style="margin-top:0.6rem"><input type="checkbox" name="open_to_walk" ${walker.open_to_walk ? 'checked' : ''}>
                    <span><strong>👋 ${tr('Ψάχνω Walking Buddies')}</strong><br><span class="muted small">${tr('Σε βρίσκουν στο «Βρες περιπατητές», ακόμη και με ιδιωτικό προφίλ. Φαίνονται μόνο το όνομα, η φωτογραφία, τα λίγα λόγια και όσα γράφεις εδώ.')}</span></span></label>
            </fieldset>
            <p class="error" id="err" role="alert"></p>
            <div class="row"><button class="button button--route" type="submit">${tr('Αποθήκευση')}</button></div>
        </form>`;
    back('profile');
    const form = app.querySelector('#edit');
    const err = app.querySelector('#err');
    form.age_visibility.value = p.age_visibility || 'hidden';
    form.walk_pace.value = walker.pace || '';
    loadCityOptions(form.city_id, p.city ?? null).then(() => {
        if (go === 'city' && form.isConnected) form.city_id.closest('label').scrollIntoView({ block: 'center' });
    });

    // Photo: previewed at once, uploaded on save.
    const file = form.photo;
    const removeBtn = form.querySelector('[data-remove]');
    let previewUrl = null;
    const preview = (url) => {
        form.querySelector('#pic').innerHTML = url ? `<img class="me__avatar" src="${esc(url)}" alt="">` : avatar({ ...p, avatar_url: null });
    };
    file.addEventListener('change', () => {
        if (!file.files[0]) return;
        if (previewUrl) URL.revokeObjectURL(previewUrl);
        previewUrl = URL.createObjectURL(file.files[0]);
        pic.remove = false;
        preview(previewUrl);
        removeBtn.hidden = false;
    });
    removeBtn.addEventListener('click', () => {
        file.value = '';
        pic.remove = true;
        preview(null);
        removeBtn.hidden = true;
    });
    onLeave(() => { if (previewUrl) URL.revokeObjectURL(previewUrl); });

    // Username: kept lowercase, checked after a short pause when it differs from the current one.
    const hint = app.querySelector('#u-hint');
    let timer = null;
    form.username.addEventListener('input', () => {
        const v = form.username.value.toLowerCase();
        if (v !== form.username.value) form.username.value = v;
        clearTimeout(timer);
        hint.textContent = '';
        hint.className = 'field-hint';
        if (v === p.username) return;
        if (!USERNAME.test(v)) {
            hint.textContent = tr('3 έως 30 χαρακτήρες: λατινικά γράμματα, αριθμοί, τελεία ή κάτω παύλα, όχι στην αρχή ή στο τέλος.');
            return;
        }
        timer = setTimeout(async () => {
            try {
                const r = await api('/auth/username-available?username=' + encodeURIComponent(v), { auth: false });
                if (form.username.value !== v) return;
                hint.textContent = r.data.available ? tr('Είναι διαθέσιμο.') : tr('Το έχει ήδη κάποιος άλλος.');
                hint.className = 'field-hint ' + (r.data.available ? 'field-hint--good' : 'field-hint--bad');
            } catch { /* checked again on save */ }
        }, 450);
    });
    onLeave(() => clearTimeout(timer));

    const count = app.querySelector('#bio-count');
    const counter = () => { count.textContent = tr('{n} από 300', { n: form.bio.value.length }); };
    form.bio.addEventListener('input', counter);
    counter();

    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        err.textContent = '';
        fieldErrors(form, {});
        const f = new FormData(form);
        const body = {
            display_name: String(f.get('display_name')).trim(),
            username: String(f.get('username')).trim(),
            bio: String(f.get('bio')).trim() || null,
            city_id: f.get('city_id') ? Number(f.get('city_id')) : null,
            profile_visibility: f.get('profile_visibility'),
            age_visibility: f.get('age_visibility'),
            walk_pace: f.get('walk_pace') || null,
            walk_times: f.getAll('walk_times'),
            open_to_walk: form.open_to_walk.checked,
        };
        const local = {};
        if (body.display_name.length < 2) local.display_name = tr('Γράψε τουλάχιστον 2 χαρακτήρες.');
        if (!USERNAME.test(body.username)) local.username = tr('3 έως 30 χαρακτήρες: λατινικά γράμματα, αριθμοί, τελεία ή κάτω παύλα, όχι στην αρχή ή στο τέλος.');
        if (fieldErrors(form, local)) return;
        if (p.profile_visibility === 'private' && body.profile_visibility === 'public') {
            const pending = await api('/me/follow-requests?limit=1').then((r) => r.data.length).catch(() => 0);
            if (pending && !(await confirmSheet({ title: tr('Να γίνει δημόσιο το προφίλ σου;'), text: tr('Όσα αιτήματα παρακολούθησης περιμένουν εγκρίνονται όλα.'), yes: tr('Συνέχεια') }))) return;
        }
        const btn = form.querySelector('[type=submit]');
        btn.disabled = true;
        let slow = false;
        try {
            if (file.files[0]) {
                btn.textContent = tr('Ανέβασμα φωτογραφίας…');
                const up = new FormData();
                up.append('purpose', 'avatar');
                up.append('file', file.files[0]);
                body.avatar_media_id = (await api('/media', { method: 'POST', body: up })).data.id;
                slow = !(await mediaReady(body.avatar_media_id));
            } else if (pic.remove) {
                body.avatar_media_id = null;
            }
            btn.textContent = tr('Αποθήκευση…');
            await api('/profile/me', { method: 'PATCH', body });
            forgetMe(); // the Feed's greeting uses the name
            if (!isCurrent('editProfile')) return;
            goBack('profile');
            if (slow) setTimeout(() => tellSheet(tr('Η νέα φωτογραφία ετοιμάζεται'), tr('Θα φανεί σε λίγο.')), 50);
        } catch (x) {
            btn.disabled = false;
            btn.textContent = tr('Αποθήκευση');
            if (!fieldErrors(form, x.fields)) err.textContent = Object.values(x.fields || {})[0] || x.message;
        }
    });
}

// ====================================================================== safety center

const ZONE = { home: ['🏠', tr('Σπίτι')], work: ['💼', tr('Εργασία')], other: ['📍', tr('Άλλο μέρος')] };
const MAX_ZONES = 5;

export async function viewSafety() {
    own('safetySeen', '1'); // a newcomer's stop on the Feed is done
    app.innerHTML = `${backButton}
        <h1>${tr('Κέντρο Ασφάλειας')}</h1>
        <p class="muted">${tr('Εδώ αποφασίζεις τι βλέπουν οι άλλοι και ποιος σε βρίσκει.')}</p>
        ${hint('safety')}

        <h2 class="section-title">${tr('Ζώνες απορρήτου')}</h2>
        <p class="muted small">${tr('Κύκλοι γύρω από το σπίτι ή τη δουλειά σου. Ό,τι καταγράφεται μέσα τους δεν εμφανίζεται ποτέ σε διαδρομή που μοιράζεσαι· η διαδρομή φαίνεται να ξεκινά και να τελειώνει έξω από τον κύκλο. Τις ζώνες τις βλέπεις μόνο εσύ.')}</p>
        <div id="zones"><p class="muted small">${tr('Φόρτωση…')}</p></div>

        <h2 class="section-title">${tr('Σε σίγαση')}</h2>
        <p class="muted small">${tr('Οι αναρτήσεις και οι προσκλήσεις τους για βόλτα δεν εμφανίζονται στη ροή σου. Δεν ειδοποιούνται και σε βλέπουν κανονικά.')}</p>
        <div id="muted" style="margin-top:0.6rem"><p class="muted small">${tr('Φόρτωση…')}</p></div>

        <h2 class="section-title">${tr('Αποκλεισμένα άτομα')}</h2>
        <p class="muted small">${tr('Εσύ και αυτά τα άτομα δεν βλέπετε ο ένας το προφίλ, τις αναρτήσεις και τα μηνύματα του άλλου.')}</p>
        <div id="blocked" style="margin-top:0.6rem"><p class="muted small">${tr('Φόρτωση…')}</p></div>
        <p class="muted small" style="margin-top:0.6rem">${tr('Για να αποκλείσεις ή να βάλεις σε σίγαση κάποιον, άνοιξε το προφίλ του. Από εκεί κάνεις και αναφορά.')}</p>

        <h2 class="section-title">${tr('Όταν συναντάς ανθρώπους')}</h2>
        <ul class="tips">
            <li>${tr('Για πρώτη φορά, συναντηθείτε σε δημόσιο μέρος με κόσμο.')}</li>
            <li>${tr('Πες σε κάποιον δικό σου πού πας. Με το «Δείξε πού περπατάς» βλέπει τη θέση σου όσο περπατάς.')}</li>
            <li>${tr('Μη μοιράζεσαι τη διεύθυνσή σου σε μηνύματα.')}</li>
            <li>${tr('Αν κάτι δεν σου φαίνεται σωστό, φύγε και κάνε αναφορά. Σε κίνδυνο, κάλεσε το 112.')}</li>
        </ul>
        <div class="row"><button class="button button--quiet" type="button" data-guide>${tr('Ο οδηγός ασφάλειας')}</button></div>

        <h2 class="section-title">${tr('Τα δεδομένα σου')}</h2>
        <p class="muted small">${tr('Φτιάχνουμε ένα αρχείο με ό,τι έχεις στο CITYROVA (προφίλ, βόλτες, αναρτήσεις, μηνύματα) και σου στέλνουμε σύνδεσμο στο email σου, που ισχύει 7 ημέρες. Μία φορά την ημέρα.')}</p>
        <div class="row"><button class="button button--quiet" type="button" data-export>${tr('Ζήτησε τα δεδομένα μου')}</button></div>
        <p class="small" id="export-out" role="status"></p>

        <h2 class="section-title">${tr('Διαγραφή λογαριασμού')}</h2>
        <p class="muted small">${tr('Ο λογαριασμός σου κλείνει αμέσως και διαγράφεται οριστικά μαζί με τα δεδομένα σου μετά από μια περίοδο χάριτος. Μέχρι τότε, αν συνδεθείς ξανά, μπορείς να ακυρώσεις τη διαγραφή.')}</p>
        <div class="row"><button class="button button--danger" type="button" data-delete>${tr('Διαγραφή λογαριασμού')}</button></div>`;
    back('profile');
    loadZones();
    loadMuted(app.querySelector('#muted'));
    renderBlocked(app.querySelector('#blocked'));
    app.querySelector('[data-guide]').addEventListener('click', () => window.open(siteUrl('/safety'), '_blank'));
    app.querySelector('[data-export]').addEventListener('click', async (e) => {
        const out = app.querySelector('#export-out');
        e.target.disabled = true;
        try {
            const r = await api('/account/export-request', { method: 'POST' });
            out.className = 'small notice';
            out.textContent = r.data.message || tr('Θα λάβεις email με τον σύνδεσμο.');
        } catch (x) {
            out.className = 'small error';
            out.textContent = x.status === 429 ? tr('Έχεις ήδη ζητήσει τα δεδομένα σου σήμερα. Δες το email σου, ή δοκίμασε ξανά αύριο.') : x.message;
            e.target.disabled = false;
        }
    });
    app.querySelector('[data-delete]').addEventListener('click', deleteSheet);
}

async function loadZones() {
    const box = app.querySelector('#zones');
    try {
        const zones = (await api('/safety/privacy-zones')).data;
        if (!box.isConnected) return;
        box.innerHTML = `${zones.length ? `<ul class="people">${zones.map((z) => `<li data-row="${z.id}">
                <span>${ZONE[z.zone_type]?.[0] || '📍'} <strong>${esc(z.label || ZONE[z.zone_type]?.[1] || '')}</strong>
                    <span class="muted small">${tr('ακτίνα {n} μ.', { n: z.radius_meters })}</span></span>
                <button type="button" class="button button--quiet" data-del>${tr('Διαγραφή')}</button></li>`).join('')}</ul>`
            : `<p class="notice">${tr('Δεν έχεις ζώνη απορρήτου. Αν ξεκινάς βόλτες από το σπίτι σου, φτιάξε μία πριν μοιραστείς διαδρομή.')}</p>`}
            ${zones.length < MAX_ZONES ? `<div class="row"><button class="button" type="button" data-add>${tr('+ Νέα ζώνη')}</button></div>`
                : `<p class="muted small">${tr('Έχεις τον μέγιστο αριθμό ζωνών ({n}).', { n: MAX_ZONES })}</p>`}`;
        box.querySelector('[data-add]')?.addEventListener('click', () => show('zone', { zones }));
        box.querySelectorAll('[data-del]').forEach((b) => b.addEventListener('click', async () => {
            if (!(await confirmSheet({ title: tr('Να διαγραφεί η ζώνη;'), text: tr('Οι διαδρομές που μοιράστηκες θα υπολογιστούν ξανά χωρίς αυτήν.'), yes: tr('Διαγραφή'), danger: true }))) return;
            b.disabled = true;
            try {
                await api('/safety/privacy-zones/' + b.closest('[data-row]').dataset.row, { method: 'DELETE' });
                loadZones();
            } catch (x) {
                b.disabled = false;
                box.insertAdjacentHTML('beforeend', `<p class="error">${esc(x.message)}</p>`);
            }
        }));
    } catch (x) {
        if (box.isConnected) box.innerHTML = `<p class="error">${esc(x.message)}</p>`;
    }
}

async function loadMuted(box) {
    try {
        const people = (await api('/me/muted?limit=100')).data;
        if (!box.isConnected) return;
        box.innerHTML = people.length
            ? `<ul class="people people--list">${people.map((u) => personRow(u, `<button type="button" class="button button--quiet" data-unmute>${tr('Άρση σίγασης')}</button>`)).join('')}</ul>`
            : `<p class="muted small">${tr('Δεν έχεις κανέναν σε σίγαση.')}</p>`;
        bindPeople(box);
        box.querySelectorAll('[data-unmute]').forEach((b) => b.addEventListener('click', async () => {
            b.disabled = true;
            try {
                await api('/users/' + b.closest('[data-row]').dataset.row + '/mute', { method: 'DELETE' });
                loadMuted(box);
            } catch (x) {
                b.disabled = false;
                box.insertAdjacentHTML('beforeend', `<p class="error">${esc(x.message)}</p>`);
            }
        }));
    } catch (x) {
        if (box.isConnected) box.innerHTML = `<p class="error">${esc(x.message)}</p>`;
    }
}

/** New privacy zone: the map's centre is the zone's centre. arg: { zones } (the existing ones, drawn faintly). */
export async function viewZone(arg = {}) {
    app.innerHTML = `${backButton}
        <h1>${tr('Νέα ζώνη απορρήτου')}</h1>
        <p class="muted small">${tr('Μετακίνησε τον χάρτη ώστε η καρφίτσα να είναι πάνω στο σπίτι ή στη δουλειά σου.')}</p>
        <div class="lmap-wrap"><div id="lmap" class="lmap lmap--zone"></div><span class="zone-pin" aria-hidden="true"></span></div>
        <div class="row"><button class="button button--quiet" type="button" data-here>${tr('📍 Η θέση μου')}</button></div>
        <p class="small" id="here-out" role="status"></p>
        <form id="zone" class="stack-form" novalidate>
            <fieldset class="vibes"><legend>${tr('Τι είναι')}</legend>${Object.entries(ZONE).map(([v, [icon, label]], i) =>
                `<label><input type="radio" name="zone_type" value="${v}" ${i === 0 ? 'checked' : ''}><span>${icon} ${label}</span></label>`).join('')}</fieldset>
            <label>${tr('Όνομα (προαιρετικά)')} <input name="label" maxlength="60" placeholder="${tr('π.χ. Γονείς')}"></label>
            <label>${tr('Ακτίνα')}: <strong id="r-out">200</strong> ${tr('μ.')}
                <input type="range" name="radius_meters" min="100" max="1000" step="50" value="200"></label>
            <p class="muted small">${tr('Μεγαλύτερη ακτίνα κρύβει καλύτερα το ακριβές σημείο, αλλά κόβει περισσότερο από τις διαδρομές σου.')}</p>
            <p class="error" id="err" role="alert"></p>
            <div class="row"><button class="button button--route" type="submit">${tr('Αποθήκευση ζώνης')}</button></div>
        </form>`;
    back('safety');
    const form = app.querySelector('#zone');
    const err = app.querySelector('#err');
    const out = app.querySelector('#here-out');
    let map, circle;
    try {
        map = await leafletMap(app.querySelector('#lmap'));
    } catch (e) {
        err.textContent = e.message;
        return;
    }
    if (!isCurrent('zone')) return;
    const L = window.L;
    const bounds = L.latLngBounds([]);
    for (const z of arg.zones || []) {
        const c = L.circle([z.center.lat, z.center.lng], { radius: z.radius_meters, className: 'zone zone--old', interactive: false }).addTo(map);
        bounds.extend(c.getBounds());
    }
    if (bounds.isValid()) map.fitBounds(bounds, { padding: [30, 30], maxZoom: 16 });
    else map.setView(map.home, 14);
    circle = L.circle(map.getCenter(), { radius: 200, className: 'zone', interactive: false }).addTo(map);
    map.on('move', () => circle.setLatLng(map.getCenter()));
    form.radius_meters.addEventListener('input', () => {
        app.querySelector('#r-out').textContent = form.radius_meters.value;
        circle.setRadius(Number(form.radius_meters.value));
    });

    const locate = (quiet) => {
        if (!navigator.geolocation) return;
        if (!quiet) out.textContent = tr('Βρίσκω τη θέση σου…');
        navigator.geolocation.getCurrentPosition((pos) => {
            if (!isCurrent('zone')) return;
            map.setView([pos.coords.latitude, pos.coords.longitude], 16);
            out.textContent = '';
        }, () => {
            if (!quiet && isCurrent('zone')) out.textContent = tr('Δεν βρέθηκε η θέση σου. Μετακίνησε τον χάρτη με το χέρι.');
        }, { enableHighAccuracy: true, timeout: 10000, maximumAge: 60000 });
    };
    app.querySelector('[data-here]').addEventListener('click', () => locate(false));
    if (!bounds.isValid()) locate(true);

    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        err.textContent = '';
        const c = map.getCenter();
        const f = new FormData(form);
        const btn = form.querySelector('[type=submit]');
        btn.disabled = true;
        try {
            await api('/safety/privacy-zones', { method: 'POST', body: {
                zone_type: f.get('zone_type'),
                label: String(f.get('label') || '').trim() || null,
                radius_meters: Number(f.get('radius_meters')),
                center: { lat: Number(c.lat.toFixed(6)), lng: Number(c.lng.toFixed(6)) },
            } });
            if (isCurrent('zone')) goBack('safety');
        } catch (x) {
            err.textContent = Object.values(x.fields || {})[0] || x.message;
            btn.disabled = false;
        }
    });
}

/** In-app account deletion: confirmed with the password, or by typing DELETE for a Google-only account. */
async function deleteSheet() {
    let me;
    try {
        me = (await api('/profile/me')).data;
    } catch (x) {
        tellSheet(x.message);
        return;
    }
    document.querySelector('.sheet')?.remove();
    const el = document.createElement('div');
    el.className = 'sheet';
    el.innerHTML = `<form class="sheet__body" role="dialog" novalidate>
        <h2>${tr('Διαγραφή λογαριασμού')}</h2>
        <p class="small">${tr('Θα αποσυνδεθείς από όλες τις συσκευές. Το προφίλ, οι βόλτες, οι αναρτήσεις και τα μηνύματά σου θα διαγραφούν οριστικά σε {days} ημέρες, στις {date}. Αν συνδεθείς ξανά πριν από τότε, μπορείς να ακυρώσεις τη διαγραφή.', {
            days: Number(me.deletion_grace_days) || 0, date: `<strong>${esc(dateOnly(me.deletion_date_if_requested + 'T12:00:00Z'))}</strong>` })}</p>
        ${me.has_password
            ? `<label>${tr('Ο κωδικός σου')} <input name="password" type="password" autocomplete="current-password" required></label>`
            : `<label>${tr('Γράψε DELETE για να επιβεβαιώσεις')} <input name="confirm" autocapitalize="characters" autocomplete="off" required></label>`}
        <p class="error" role="alert"></p>
        <div class="row"><button class="button button--danger" type="submit">${tr('Διαγραφή λογαριασμού')}</button>
            <button class="button button--quiet" type="button" data-close>${tr('Άκυρο')}</button></div>
    </form>`;
    document.body.append(el);
    onLeave(() => el.remove());
    el.querySelector('[data-close]').addEventListener('click', () => el.remove());
    const form = el.querySelector('form');
    showPassword(form);
    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const btn = form.querySelector('[type=submit]');
        btn.disabled = true;
        const body = me.has_password ? { password: form.password.value } : { confirm: form.confirm.value.trim() };
        try {
            const r = await api('/account/deletion-request', { method: 'POST', body, retry: false });
            el.remove();
            signOut({ notice: tr('Ο λογαριασμός σου θα διαγραφεί στις {date}. Μέχρι τότε, αν συνδεθείς ξανά, μπορείς να ακυρώσεις τη διαγραφή.', { date: dateOnly(r.data.scheduled_for) }) });
        } catch (x) {
            form.querySelector('.error').textContent = Object.values(x.fields || {})[0] || x.message;
            btn.disabled = false;
        }
    });
}

/** After signing in to an account that is waiting to be deleted: cancel, or sign out again. */
export function viewPendingDeletion(arg = {}) {
    app.innerHTML = `
        <div class="brand">${WORDMARK}<span>Walk. Discover. Connect.</span></div>
        <h1 style="margin-top:2.5rem">${tr('Ο λογαριασμός σου διαγράφεται')}</h1>
        <p style="margin-top:1rem">${tr('Ζήτησες τη διαγραφή του λογαριασμού σου. Θα διαγραφεί οριστικά στις {date}.', { date: dateOnly(arg.date) })}</p>
        <p class="muted">${tr('Αν άλλαξες γνώμη, ακύρωσε τη διαγραφή· ο λογαριασμός σου θα είναι ξανά όπως ήταν.')}</p>
        <p class="error" id="err" role="alert"></p>
        <div class="row"><button class="button button--route" type="button" data-cancel>${tr('Ακύρωση διαγραφής')}</button>
            <button class="button button--quiet" type="button" data-out>${tr('Αποσύνδεση')}</button></div>`;
    app.querySelector('[data-out]').addEventListener('click', () => {
        api('/auth/logout', { method: 'POST', body: { refresh_token: arg.refresh }, retry: false }).catch(() => {});
        signOut();
    });
    app.querySelector('[data-cancel]').addEventListener('click', async (e) => {
        e.target.disabled = true;
        try {
            await api('/account/deletion-request', { method: 'DELETE' });
            arg.done?.();
        } catch (x) {
            app.querySelector('#err').textContent = x.message;
            e.target.disabled = false;
        }
    });
}
