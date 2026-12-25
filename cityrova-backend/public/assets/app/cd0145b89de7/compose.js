// Writing a post, and changing one of mine. Besides text and photos a post can carry a place whose card I have
// unlocked, the week's photo theme, or a question; and it can go to everyone who says they live in my city.
// Shares app.js's helpers; only functions are used from it at run time, so the import cycle is safe.

import { tr } from './i18n.js';
import { app, api, esc, cityName, show, goBack, onLeave, isCurrent, fieldErrors, own } from './app.js';
import { sheet } from './social.js';
import { kindOf } from './places.js';
import { POST_VISIBILITY, CITY_AUDIENCE, uploadPhotos } from './posts.js';
import { suggestPeople } from './postparts.js';
import { forgetFeed } from './feed.js';

const MAX_OPTIONS = 5;
const DAYS = { 1: tr('1 μέρα'), 3: tr('3 μέρες'), 7: tr('1 εβδομάδα') };
/** Where the last audience chosen by hand is kept, per account. */
const LAST = 'audience';

/** Lower case without accents, so "κουλες" finds "Κούλες". */
const plain = (s) => s.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');

const options = (list) => Object.entries(list).map(([v, label]) => `<option value="${v}">${label}</option>`).join('');

/**
 * arg: { edit: post } to change one of mine; { club: { id, name, staff } } for a post in a club; otherwise a new
 * post, which may start with { text, audience, place, theme: { week, title } }.
 */
export async function viewCompose(arg = {}) {
    const edit = arg.edit || null;
    const club = edit ? edit.club : arg.club || null;
    const recap = edit?.type === 'walk_recap';
    // A walk's route never goes to the whole city: strangers nearby would see where someone walks.
    const cityAllowed = !club && !edit?.walk && !(edit && edit.walk_event) && !recap;
    app.innerHTML = `<button class="back" data-back>${tr('‹ Πίσω')}</button>
        <h1>${edit ? tr('Επεξεργασία ανάρτησης') : tr('Νέα ανάρτηση')}</h1>
        <form id="compose" class="stack-form" novalidate>
            <label>${tr('Κείμενο')} <textarea name="text" maxlength="2000" rows="5" placeholder="${tr('Πώς ήταν η βόλτα σου;')}">${esc(edit?.text || arg.text || '')}</textarea></label>
            <small class="field-hint" id="count"></small>
            ${edit ? (edit.media.length ? `<p class="muted small">${recap ? tr('Οι φωτογραφίες της ανάμνησης αλλάζουν από το άλμπουμ της βόλτας.') : tr('Οι φωτογραφίες μιας ανάρτησης δεν αλλάζουν. Για άλλες φωτογραφίες, κάνε νέα ανάρτηση.')}</p>` : '')
            : `<label class="photo-pick"><input type="file" name="photos" accept="image/*" multiple><span>${tr('📷 Φωτογραφίες (έως 10, προαιρετικά)')}</span></label>
               <div class="thumbs thumbs--pick" id="picked"></div>
               <p class="muted small">${tr('Αφαιρούμε την τοποθεσία και τα στοιχεία της κάμερας από κάθε φωτογραφία.')}</p>
               <div class="chips chips--wrap" id="extras" role="group" aria-label="${tr('Πρόσθεσε στην ανάρτηση')}">
                   <button type="button" data-add-place aria-pressed="false">📍 ${tr('Μέρος')}</button>
                   <button type="button" data-add-theme aria-pressed="false" hidden></button>
                   <button type="button" data-add-poll aria-pressed="false" hidden>📊 ${tr('Ερώτηση')}</button>
               </div>
               <fieldset class="poll-edit" id="poll" hidden></fieldset>`}
            ${club && !edit && arg.club.staff ? `<label class="switch"><input type="checkbox" name="announcement"> <span>${tr('Ανακοίνωση του club')}</span></label>` : ''}
            ${club ? `<p class="muted small">${tr('Ανάρτηση στο club {name}: τη βλέπουν τα μέλη του.', { name: esc(club.name) })}</p>`
            : `<label>${tr('Ποιος τη βλέπει')} <select name="visibility">${options(recap ? { ...POST_VISIBILITY, ...CITY_AUDIENCE, private: tr('Μόνο όσοι ήρθαν') } : edit?.visibility === 'city' ? { ...CITY_AUDIENCE, ...POST_VISIBILITY } : POST_VISIBILITY)}</select></label>
               <p class="muted small" id="audience" hidden></p>`}
            <p class="error" id="err" role="alert"></p>
            <div class="row"><button class="button button--route" type="submit">${edit ? tr('Αποθήκευση') : tr('Δημοσίευση')}</button></div>
        </form>`;
    app.querySelector('[data-back]').addEventListener('click', () => goBack(club ? 'discover' : 'home'));
    const form = app.querySelector('#compose');
    const err = app.querySelector('#err');
    const count = app.querySelector('#count');
    const counter = () => { count.textContent = tr('{n} από 2000', { n: form.text.value.length }); };
    form.text.addEventListener('input', () => { counter(); err.textContent = ''; });
    counter();
    suggestPeople(form.text);
    const picked = edit ? null : photoPicker(form, err);
    const extras = edit ? null : extraTools(form, { club, staff: !!arg.club?.staff, place: arg.place, theme: arg.theme });
    const audience = form.visibility ? audiencePicker(form, { edit, cityAllowed, preset: arg.audience }) : null;

    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        err.textContent = '';
        fieldErrors(form, {});
        const text = form.text.value.trim();
        const files = picked?.files || [];
        const poll = extras?.poll();
        if (poll && !text) { err.textContent = tr('Γράψε την ερώτησή σου στο κείμενο.'); return; }
        if (poll && poll.options.length < 2) { err.textContent = tr('Γράψε τουλάχιστον δύο απαντήσεις.'); return; }
        if (extras?.theme() && !files.length) { err.textContent = tr('Το θέμα της εβδομάδας θέλει μια φωτογραφία.'); return; }
        if (!text && !files.length && !edit?.media.length) {
            err.textContent = tr('Γράψε κάτι ή διάλεξε μια φωτογραφία.');
            return;
        }
        const btn = form.querySelector('[type=submit]');
        btn.disabled = true;
        try {
            await audience?.settled();
            const body = { text: text || null };
            if (form.visibility) body.visibility = form.visibility.value;
            if (edit) {
                await api('/posts/' + edit.id, { method: 'PATCH', body });
            } else {
                if (club) {
                    body.club_id = club.id;
                    if (form.announcement?.checked) body.post_type = 'club_announcement';
                }
                if (extras.place()) body.place_id = extras.place().id;
                if (extras.theme()) body.theme = extras.theme();
                if (poll) body.poll = poll;
                if (files.length) body.media_ids = await uploadPhotos(files, (i) => { btn.textContent = tr('Ανέβασμα {i} από {n}…', { i, n: files.length }); });
                btn.textContent = tr('Δημοσίευση…');
                await api('/posts', { method: 'POST', body });
                audience?.remember();
            }
            forgetFeed(); // the Feed shows it at once
            if (isCurrent('compose')) goBack('home');
        } catch (x) {
            btn.disabled = false;
            btn.textContent = edit ? tr('Αποθήκευση') : tr('Δημοσίευση');
            if (!fieldErrors(form, x.fields)) err.textContent = Object.values(x.fields || {})[0] || x.message;
        }
    });
}

/** Chosen photos, each with a preview and ×; the input can be used again to add more. */
function photoPicker(form, err) {
    const files = [];
    const urls = new Map();
    const box = app.querySelector('#picked');
    const draw = () => {
        box.innerHTML = files.map((f, i) => `<span class="pick"><img src="${esc(urls.get(f))}" alt="">
            <button type="button" data-drop="${i}" aria-label="${tr('Αφαίρεση φωτογραφίας')}">×</button></span>`).join('');
        box.querySelectorAll('[data-drop]').forEach((b) => b.addEventListener('click', () => {
            const [f] = files.splice(Number(b.dataset.drop), 1);
            URL.revokeObjectURL(urls.get(f));
            urls.delete(f);
            draw();
        }));
    };
    form.photos.addEventListener('change', () => {
        let dropped = 0;
        for (const f of form.photos.files) {
            if (files.length >= 10) { dropped += 1; continue; }
            files.push(f);
            urls.set(f, URL.createObjectURL(f));
        }
        form.photos.value = '';
        err.textContent = dropped ? tr('Έως 10 φωτογραφίες σε μια ανάρτηση.') : '';
        draw();
    });
    onLeave(() => urls.forEach((u) => URL.revokeObjectURL(u)));
    return { files };
}

/**
 * Who sees the post. A new one starts with what the caller asks (never kept), else with the audience last chosen by
 * hand on this phone, else with the account's own choice. "My city" is offered only to someone who has one.
 */
function audiencePicker(form, { edit, cityAllowed, preset }) {
    const select = form.visibility, note = app.querySelector('#audience');
    let byHand = false, city = null, known = false;
    const say = () => {
        const on = select.value === 'city';
        const ask = known && !city && cityAllowed && !edit;
        note.hidden = !on && !ask;
        note.innerHTML = on ? tr('Τη βλέπουν όσοι λένε ότι μένουν στην ίδια πόλη ({city}) και όσοι σε ακολουθούν. Δεν ελέγχουμε πού μένει κανείς: γράψε ό,τι θα έλεγες και σε μια πλατεία.', { city: esc(cityName(city)) })
            : ask ? `<button type="button" class="linkish" data-city>${tr('Διάλεξε την πόλη σου για να γράφεις και σε αυτήν')}</button>` : '';
        note.querySelector('[data-city]')?.addEventListener('click', () => show('editProfile', 'city'));
    };
    const pick = (v) => { if (v && [...select.options].some((o) => o.value === v)) select.value = v; };
    select.addEventListener('change', () => { byHand = true; say(); });
    if (edit) pick(edit.visibility);
    const load = () => api('/profile/me').then((r) => {
        if (!form.isConnected) return;
        city = r.data.profile?.city || null;
        known = true;
        const now = select.value;
        if (city && cityAllowed && !select.querySelector('[value="city"]')) select.insertAdjacentHTML('afterbegin', options(CITY_AUDIENCE));
        pick(edit ? edit.visibility : now);
        if (!edit && !byHand) {
            pick(r.data.privacy?.default_post_visibility || 'followers');
            pick(own(LAST));
            if (preset) pick(preset === 'city' && !city ? 'followers' : preset);
        }
        say();
    });
    let first = load().catch(() => {});
    return {
        remember: () => { if (byHand) own(LAST, select.value); },
        /** Before sending: the audience must be the one meant, not the first of the list because the answer was late. */
        settled: async () => {
            if (edit || byHand) return;
            await first.catch(() => {});
            if (!known) await (first = load());
        },
    };
}

/** The place, the week's theme and the question a new post may carry; each is offered only when it can be used. */
function extraTools(form, { club, staff, place, theme }) {
    const placeBtn = app.querySelector('[data-add-place]'), themeBtn = app.querySelector('[data-add-theme]'), pollBtn = app.querySelector('[data-add-poll]');
    const pollBox = app.querySelector('#poll');
    let where = place || null, week = theme?.week || null, themed = !!theme;
    const drawPlace = () => {
        placeBtn.setAttribute('aria-pressed', String(!!where));
        placeBtn.textContent = where ? '📍 ' + where.name + ' ×' : '📍 ' + tr('Μέρος');
    };
    drawPlace();
    placeBtn.addEventListener('click', async () => {
        if (where) { where = null; drawPlace(); return; }
        const got = await placeSheet();
        if (got) { where = got; drawPlace(); }
    });
    const drawTheme = (title) => {
        themeBtn.hidden = false;
        themeBtn.textContent = '📷 ' + title;
        themeBtn.setAttribute('aria-pressed', String(themed));
    };
    if (theme) drawTheme(theme.title);
    if (!club) {
        api('/themes/current').then(({ data: t }) => {
            if (!themeBtn.isConnected) return;
            if (t.my_post_id) { themed = false; themeBtn.hidden = true; return; } // one photo a week
            if (week !== t.week) themed = false;
            week = t.week;
            drawTheme(t.title);
        }).catch(() => {});
    }
    themeBtn.addEventListener('click', () => { themed = !themed; themeBtn.setAttribute('aria-pressed', String(themed)); });
    if (club ? staff : true) {
        (club ? Promise.resolve(true) : api('/me/can-poll').then((r) => r.data.can)).then((can) => { if (pollBtn.isConnected) pollBtn.hidden = !can; }).catch(() => {});
    }
    const optionRow = (n) => `<label class="visually-hidden" for="po-${n}">${tr('Απάντηση {n}', { n })}</label><input id="po-${n}" name="option" maxlength="80" placeholder="${tr('Απάντηση {n}', { n })}">`;
    pollBtn.addEventListener('click', () => {
        const on = pollBox.hidden;
        pollBox.hidden = !on;
        pollBtn.setAttribute('aria-pressed', String(on));
        if (!on) { pollBox.innerHTML = ''; return; }
        pollBox.innerHTML = `<legend>${tr('Ερώτηση')}</legend>
            <p class="muted small">${tr('Η ερώτηση είναι το κείμενο της ανάρτησης. Όλοι βλέπουν πόσοι ψήφισαν τι, κανείς όμως δεν βλέπει ποιος.')}</p>
            <div class="poll-edit__options">${optionRow(1)}${optionRow(2)}</div>
            <button type="button" class="linkish" data-more-options>＋ ${tr('Άλλη απάντηση')}</button>
            <label>${tr('Ανοιχτή για')} <select name="poll_days">${options(DAYS)}</select></label>`;
        form.poll_days.value = '3';
        const more = pollBox.querySelector('[data-more-options]');
        more.addEventListener('click', () => {
            const box = pollBox.querySelector('.poll-edit__options'), n = box.querySelectorAll('input').length + 1;
            box.insertAdjacentHTML('beforeend', optionRow(n));
            box.querySelector('input:last-of-type').focus();
            more.hidden = n >= MAX_OPTIONS;
        });
    });
    return {
        place: () => where,
        theme: () => (themed ? week : null),
        poll: () => (pollBox.hidden ? null : {
            options: [...pollBox.querySelectorAll('[name="option"]')].map((i) => i.value.trim()).filter(Boolean),
            days: Number(form.poll_days.value),
        }),
    };
}

/** Picks one of the places I have unlocked in my city. Answers { id, name, kind }, or null when it is closed. */
function placeSheet() {
    return new Promise((resolve) => {
        const el = sheet(`<h2>${tr('Ποιο μέρος;')}</h2>
            <p class="muted small">${tr('Μπορείς να βάλεις όσα μέρη έχεις ξεκλειδώσει περπατώντας.')}</p>
            <label class="search" hidden><span class="visually-hidden">${tr('Αναζήτηση μέρους')}</span><input type="search" placeholder="${tr('Αναζήτηση με όνομα')}" autocomplete="off"></label>
            <div class="stack-buttons" data-list><p class="muted">${tr('Φόρτωση…')}</p></div>
            <div class="row"><button type="button" class="button button--quiet" data-close>${tr('Άκυρο')}</button></div>`);
        let answer = null;
        const remove = el.remove;
        el.remove = () => { remove(); resolve(answer); };
        const list = el.querySelector('[data-list]'), search = el.querySelector('input');
        api('/places').then((r) => {
            const mine = (r.data.cards || []).filter((c) => c.unlocked);
            search.parentElement.hidden = mine.length < 8;
            const draw = () => {
                const q = plain(search.value.trim());
                const found = mine.filter((c) => plain(c.name).includes(q)).slice(0, 40);
                list.innerHTML = found.map((c) => `<button type="button" class="button button--quiet" data-pick="${esc(String(c.id))}">${kindOf(c.kind)[0]} ${esc(c.name)}</button>`).join('')
                    || `<p class="notice">${mine.length ? tr('Δεν βρέθηκε.') : tr('Δεν έχεις ξεκλειδώσει μέρη ακόμη. Περπάτησε κοντά σε ένα αξιοθέατο της πόλης σου και θα το βρεις εδώ.')}</p>`;
                list.querySelectorAll('[data-pick]').forEach((b) => b.addEventListener('click', () => {
                    const c = mine.find((x) => String(x.id) === b.dataset.pick);
                    answer = { id: Number(c.id), name: c.name, kind: c.kind };
                    el.remove();
                }));
            };
            search.addEventListener('input', draw);
            draw();
        }).catch((x) => { list.innerHTML = `<p class="error">${esc(x.message)}</p>`; });
    });
}
