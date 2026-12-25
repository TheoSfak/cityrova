// After a group walk: who came, with a way to follow them; "I'd come again" for the organizer to plan the next one;
// and the walk's recap, one post its people make together. Nobody is named in it without saying yes, and only the
// one who took a photo can put it in. Shares app.js's helpers; only functions are used from it at run time.

import { tr, intl } from './i18n.js';
import { api, esc, show } from './app.js';
import { sheet } from './social.js';
import { resultRow, bindRows } from './people.js';
import { forgetFeed } from './feed.js';

const FEW = 6;
const firstError = (x) => Object.values(x.fields || {})[0] || x.message;

/** A participant as a row with a Follow button; the server says beside the name how I stand with them. */
export const asPerson = (p) => p.user;

const AUDIENCE = {
    private: tr('Μόνο όσοι ήρθαν'), club: tr('Το club'), buddies: tr('Μόνο οι Walking Buddies μου'), followers: tr('Όσοι με ακολουθούν'),
    city: tr('Η πόλη μου'), public: tr('Όλοι'),
};

/** Fills box for someone who went to e (e.recap is there only for them, once the walk is over). redraw(): draws the walk again. */
export function afterWalk(box, e, { alive, redraw }) {
    const r = e.recap;
    if (!r) return;
    box.innerHTML = `<h2 class="section-title">${tr('Ποιοι ήρθαν')}</h2>
        <ul class="people people--list people--results" id="came"><li class="muted">${tr('Φόρτωση…')}</li></ul>
        <button type="button" class="linkish" data-all hidden>${tr('Δες τους όλους')} ›</button>
        ${r.again.can ? `<div class="row"><button type="button" class="button ${r.again.mine ? 'button--quiet' : 'button--route'}" data-again aria-pressed="${r.again.mine}">${r.again.mine ? '✓ ' + tr('Θα ξαναερχόσουν') : '👟 ' + tr('Θα ξαναερχόμουν')}</button></div>
            <p class="muted small">${r.again.mine ? tr('Μόλις ξαναγίνει αυτή η βόλτα, θα πάρεις πρόσκληση.') : tr('Το μαθαίνει μόνο όποιος την οργάνωσε. Αν την ξανακάνει, θα πάρεις πρόσκληση.')}</p>` : ''}
        ${recapPart(e, r)}
        <p class="error" role="alert" data-err></p>`;
    const err = box.querySelector('[data-err]');
    const act = (sel, fn) => box.querySelectorAll(sel).forEach((b) => b.addEventListener('click', async () => {
        const lock = (on) => box.querySelectorAll(sel).forEach((x) => { x.disabled = on; });
        lock(true);
        err.textContent = '';
        try {
            await fn(b);
            if (alive()) redraw();
        } catch (x) {
            err.textContent = firstError(x);
            lock(false);
        }
    }));
    act('[data-again]', () => api('/walk-events/' + e.id + '/again', { method: r.again.mine ? 'DELETE' : 'PUT' }));
    act('[data-name]', (b) => api('/walk-events/' + e.id + '/recap/name', { method: 'PUT', body: { show: b.dataset.name === '1' } }));
    box.querySelector('[data-recap]')?.addEventListener('click', () => show('post', r.post_id));
    box.querySelector('[data-make]')?.addEventListener('click', () => recapSheet(e, r));
    box.querySelector('[data-all]').addEventListener('click', () => show('eventPeople', e.id));
    api('/walk-events/' + e.id + '/participants?status=going&limit=' + (FEW + 1)).then(({ data, meta }) => {
        if (!alive()) return;
        const list = box.querySelector('#came'), people = data.map(asPerson).filter((p) => !p.is_self).slice(0, FEW);
        list.innerHTML = people.map(resultRow).join('') || `<li class="muted">${tr('Κανείς άλλος.')}</li>`;
        bindRows(list, people);
        box.querySelector('[data-all]').hidden = data.length <= FEW && !meta?.next_cursor;
    }).catch((x) => { if (alive()) box.querySelector('#came').innerHTML = `<li class="error">${esc(x.message)}</li>`; });
}

function recapPart(e, r) {
    const waits = r.organizer_first_until;
    if (!r.post_id && !r.can_create && !waits) return '';
    const asked = r.show_my_name === null;
    return `<h2 class="section-title">${tr('Η ανάμνηση της βόλτας')}</h2>
        <p class="muted small">${tr('Μια κοινή ανάρτηση: ποια βόλτα ήταν, ποιοι ήρθαν και οι φωτογραφίες που διαλέξατε. Ποτέ το σημείο συνάντησης.')} ${tr('Όποιος τη φτιάχνει διαλέγει ποιος τη βλέπει: μόνο όσοι ήρθατε ή και περισσότεροι, μέχρι και όλοι.')}</p>
        <div class="${asked ? 'notice' : ''}"><p class="${asked ? '' : 'small'}">${asked ? tr('Να φαίνεται το όνομά σου σε αυτήν;') : r.show_my_name ? tr('Το όνομά σου φαίνεται.') : tr('Το όνομά σου δεν φαίνεται.')}
            ${asked ? '' : `<button type="button" class="linkish" data-name="${r.show_my_name ? 0 : 1}">${tr('Αλλαγή')}</button>`}</p>
            ${asked ? `<div class="row"><button type="button" class="button" data-name="1">${tr('Ναι')}</button><button type="button" class="button button--quiet" data-name="0">${tr('Όχι')}</button></div>` : ''}</div>
        ${e.can?.album ? `<p class="muted small recap__hint">${tr('Από το άλμπουμ πιο κάτω διαλέγεις ποιες δικές σου φωτογραφίες μπαίνουν.')}</p>` : ''}
        ${r.post_id ? `<div class="row"><button type="button" class="button button--route" data-recap>${tr('Δες την ανάμνηση')}</button></div>`
        : r.can_create ? `<div class="row"><button type="button" class="button button--route" data-make>✨ ${tr('Φτιάξε την ανάμνηση')}</button></div>`
            : `<p class="muted small">${tr('Την πρώτη μέρα τη φτιάχνει όποιος οργάνωσε τη βόλτα. Μετά ({time}) μπορείς κι εσύ.', { time: esc(new Date(waits).toLocaleString(intl, { weekday: 'long', hour: '2-digit', minute: '2-digit' })) })}</p>`}`;
}

/** Making the recap: a few words, and who sees it. */
function recapSheet(e, r) {
    const el = sheet(`<h2>${tr('Η ανάμνηση της βόλτας')}</h2>
        <form class="stack-form" novalidate>
            <label>${tr('Δυο λόγια (προαιρετικά)')} <textarea name="text" maxlength="2000" rows="3" placeholder="${tr('Πώς ήταν;')}"></textarea></label>
            <label>${tr('Ποιος τη βλέπει')} <select name="visibility">${r.audiences.map((a) => `<option value="${a}">${AUDIENCE[a]}</option>`).join('')}</select></label>
            <p class="muted small">${tr('Όσοι ήρθαν τη βλέπουν πάντα και μαθαίνουν ότι έγινε. Το δικό σου όνομα φαίνεται, αφού τη δημοσιεύεις εσύ. Οι άλλοι φαίνονται μόνο αν πουν ναι.')}</p>
            <p class="error" role="alert" data-err></p>
            <div class="row"><button type="submit" class="button button--route">${tr('Δημοσίευση')}</button>
                <button type="button" class="button button--quiet" data-close>${tr('Άκυρο')}</button></div>
        </form>`);
    const form = el.querySelector('form');
    form.addEventListener('submit', async (ev) => {
        ev.preventDefault();
        const btn = form.querySelector('[type=submit]');
        btn.disabled = true;
        try {
            const p = (await api('/walk-events/' + e.id + '/recap', { method: 'POST', body: { text: form.text.value.trim() || null, visibility: form.visibility.value } })).data;
            forgetFeed();
            el.remove();
            show('post', p.id);
        } catch (x) {
            el.querySelector('[data-err]').textContent = firstError(x);
            btn.disabled = false;
        }
    });
}

/** On my own photo in the walk's album: whether the recap shows it. n: which photo it is, for a screen reader. */
export const recapToggle = (a, n) => (a.is_mine && a.media?.thumb_url
    ? `<button type="button" class="thumb__recap" data-in-recap="${a.id}" aria-pressed="${!!a.in_recap}" aria-label="${tr('Φωτογραφία {n}', { n })}: ${tr('στην ανάμνηση')}" ${a.saving ? 'disabled' : ''}>${a.in_recap ? '✓ ' + tr('στην ανάμνηση') : '＋ ' + tr('στην ανάμνηση')}</button>` : '');

/** Wires them. items: the album; draw(): draws it again; fail(text). */
export function bindRecapToggles(box, e, items, draw, fail) {
    box.querySelectorAll('[data-in-recap]').forEach((b) => b.addEventListener('click', async () => {
        const a = items().find((x) => x.id === Number(b.dataset.inRecap));
        b.disabled = a.saving = true; // drawn again meanwhile, for another photo, it stays off
        try {
            a.in_recap = (await api('/walk-events/' + e.id + '/album/' + a.id, { method: 'PATCH', body: { in_recap: !a.in_recap } })).data.in_recap;
            a.saving = false;
            if (box.isConnected) draw();
        } catch (x) {
            a.saving = false;
            if (!box.isConnected) return;
            draw();
            fail(firstError(x));
        }
    }));
}
