// Group walks (Phase 9 step 6): the list, a walk's screen, creating and editing one, its people and invitations,
// the walk's chat and its after-walk album. A shared link to a walk reaches the same screen through "link".
// Shares app.js's helpers; only functions are used from it at run time, so the import cycle is safe.

import { tr, intl } from './i18n.js';
import {
    app, api, esc, name, cityName, show, goBack, isCurrent, onLeave, when, time, mediaUrl, leafletMap, fieldErrors, loadCityOptions,
    backgrounded, BG_RECHECK_MS, ICON,
} from './app.js';
import { web } from './web.js';
import { reportSheet, myId, sheet } from './social.js';
import { avatar, mediaReady } from './profile.js';
import { shareCard } from './sharecard.js';
import { topBar, mainButton, tiles, bindMore } from './actions.js';
import { confirmSheet } from './leave.js';
import { lightbox } from './posts.js';
import { renderGateCard } from './points.js';
import { afterWalk, asPerson, bindRecapToggles, recapToggle } from './recap.js';
import { resultRow, bindRows } from './people.js';

export const PACE = { relaxed: tr('Χαλαρός ρυθμός'), moderate: tr('Μέτριος ρυθμός'), brisk: tr('Γρήγορος ρυθμός') };
const WHO_SEES = {
    public: tr('Όλοι'),
    buddies: tr('Οι Walking Buddies μου'),
    private: tr('Μόνο όσοι προσκαλέσω'),
    club: tr('Τα μέλη ενός Walking Club'),
};
const backButton = `<button class="back" data-back>${tr('‹ Πίσω')}</button>`;
const back = (fallback = 'discover') => app.querySelector('[data-back]')?.addEventListener('click', () => goBack(fallback));
const firstError = (x) => Object.values(x.fields || {})[0] || x.message;

/** Where I stand with a walk, in a few words (null when I have nothing to do with it). */
function myState(e) {
    const p = e.my_participation;
    if (e.status === 'cancelled') return tr('Ακυρώθηκε');
    if (e.phase === 'ended') {
        if (p?.role === 'organizer') return tr('Την οργάνωσες');
        return p?.status === 'going' ? tr('Ήσουν εκεί') : null;
    }
    if (p?.role === 'organizer') return tr('Την οργανώνεις');
    if (p?.status === 'going') return tr('Είσαι μέσα');
    if (p?.status === 'pending') return tr('Περιμένει έγκριση');
    if (p?.status === 'waitlist') return tr('Στη λίστα αναμονής');
    if (p?.status === 'invited') return tr('Σε προσκάλεσαν');
    return null;
}

/** One walk in a list: title, time, meeting point, pace, how many go, my state and unread chat. */
export function eventCard(e) {
    const state = myState(e);
    const going = e.max_participants ? tr('{n} από {max}', { n: e.participant_count, max: e.max_participants })
        : e.participant_count === 1 ? tr('1 συμμετέχει') : tr('{n} συμμετέχουν', { n: e.participant_count ?? 0 });
    const d = new Date(e.starts_at);
    const full = e.max_participants ? Math.min(100, Math.round(((e.participant_count ?? 0) / e.max_participants) * 100)) : null;
    return `<li><button type="button" data-event="${e.id}" class="event-card${e.phase === 'live' ? ' event-card--live' : ''}">
        <span class="event-card__date" aria-hidden="true"><small>${esc(d.toLocaleDateString(intl, { weekday: 'short' }))}</small><b>${d.getDate()}</b><small>${esc(d.toLocaleDateString(intl, { month: 'short' }))}</small></span>
        <span class="event-card__body">
        <strong>${esc(e.title)}</strong>
        <span class="muted small">${esc(when(e.starts_at))}${e.phase === 'live' ? ' · ' + tr('τώρα') : ''}</span>
        <span class="muted small">📍 ${esc(e.meeting_point?.label ?? e.meeting_point_label ?? '')}${e.pace ? ' · ' + esc(PACE[e.pace] || '') : ''} · ${going}</span>
        ${full !== null ? `<span class="progress" aria-hidden="true"><i style="width:${full}%"></i></span>` : ''}
        ${state || e.chat?.unread_count ? `<span class="small">${state ? `<span class="tag">${esc(state)}</span>` : ''}${e.chat?.unread_count ? ` 💬 ${tr('{n} νέα', { n: e.chat.unread_count })}` : ''}</span>` : ''}
        </span>
    </button></li>`;
}

export function bindEventCards(root) {
    root.querySelectorAll('[data-event]').forEach((b) => b.addEventListener('click', () => show('event', Number(b.dataset.event))));
}

// ====================================================================== list

const listState = { scope: 'upcoming', city: '', cityName: '', when: '', pace: '', distance: '', near: '' };

/** Midnight of a day, from today plus some days, in the phone's time. */
const midnight = (days) => { const d = new Date(); d.setHours(0, 0, 0, 0); d.setDate(d.getDate() + days); return d; };

/** The start window for a "when" chip: today, the weekend (today if it is one) or the next 7 days. */
function window_(when) {
    if (when === 'today') return [midnight(0), midnight(1)];
    if (when === 'week') return [midnight(0), midnight(7)];
    if (when === 'weekend') {
        const dow = new Date().getDay(); // 0 Sunday … 6 Saturday
        if (dow === 0) return [midnight(0), midnight(1)];
        return [midnight(dow === 6 ? 0 : 6 - dow), midnight(dow === 6 ? 2 : 8 - dow)];
    }
    return null;
}

const DISTANCE = { short: tr('Έως 5 χλμ'), medium: tr('5–10 χλμ'), long: tr('Πάνω από 10 χλμ') };
const PACE_SHORT = { relaxed: tr('Χαλαρός'), moderate: tr('Μέτριος'), brisk: tr('Γρήγορος') };

/** "Σήμερα", "Αύριο", or the weekday and date, for a day heading in the list. */
function dayTitle(iso) {
    const d = new Date(iso);
    const days = Math.round((new Date(d).setHours(0, 0, 0, 0) - midnight(0)) / 86400000);
    if (days <= 0) return tr('Σήμερα');
    if (days === 1) return tr('Αύριο');
    return d.toLocaleDateString(intl, { weekday: 'long', day: 'numeric', month: 'long' });
}

/** Everything the list can be narrowed by, in one sheet. Changes listState, then calls done. */
function filterSheet(done) {
    const f = { ...listState };
    const group = (key, title, options) => `<fieldset class="pick-group"><legend>${title}</legend>
        <div class="chips chips--wrap">${options.map(([k, t]) =>
        `<button type="button" data-filter="${key}" data-value="${k}" aria-pressed="${k === f[key]}">${esc(t)}</button>`).join('')}</div></fieldset>`;
    const any = ['', tr('Όλα')];
    const el = sheet(`<h2>${tr('Φίλτρα')}</h2>
        <label style="margin-top:0.8rem">${tr('Πόλη')}
            <select id="city"><option value="">${tr('Όλες οι πόλεις')}</option></select></label>
        <label class="switch" style="margin-top:0.8rem"><input type="checkbox" data-near ${f.near ? 'checked' : ''}><span>${tr('Κοντά μου')}</span></label>
        <p class="muted small" data-out role="status"></p>
        ${group('when', tr('Πότε'), [['', tr('Όλες')], ['today', tr('Σήμερα')], ['weekend', tr('Σαββατοκύριακο')], ['week', tr('7 μέρες')]])}
        ${group('pace', tr('Ρυθμός'), [any, ...Object.entries(PACE_SHORT)])}
        ${group('distance', tr('Απόσταση'), [any, ...Object.entries(DISTANCE)])}
        <div class="row"><button type="button" class="button button--route" data-ok>${tr('Δείξε βόλτες')}</button>
            <button type="button" class="button button--quiet" data-close>${tr('Άκυρο')}</button></div>`);
    const city = el.querySelector('#city');
    loadCityOptions(city, f.city || null);
    el.querySelectorAll('[data-filter]').forEach((b) => b.addEventListener('click', () => {
        f[b.dataset.filter] = b.dataset.value;
        el.querySelectorAll(`[data-filter="${b.dataset.filter}"]`).forEach((x) => x.setAttribute('aria-pressed', String(x === b)));
    }));
    const out = el.querySelector('[data-out]');
    el.querySelector('[data-near]').addEventListener('change', async (ev) => {
        const box = ev.currentTarget;
        f.near = '';
        out.textContent = '';
        if (!box.checked) return;
        const ok = el.querySelector('[data-ok]');
        ok.disabled = true;
        out.textContent = tr('Βρίσκω τη θέση σου…');
        try {
            f.near = await roughPosition();
            out.textContent = '';
        } catch {
            box.checked = false;
            out.textContent = tr('Δεν βρέθηκε η θέση σου. Δοκίμασε ξανά έξω ή διάλεξε πόλη.');
        }
        ok.disabled = false;
    });
    el.querySelector('[data-ok]').addEventListener('click', () => {
        // Offline the list of cities stays empty: the city chosen before is kept.
        if (city.options.length > 1) {
            f.city = city.value;
            f.cityName = city.value ? city.selectedOptions[0].textContent : '';
        }
        Object.assign(listState, f);
        el.remove();
        done();
    });
}

/** The phone's position, rounded to about a kilometre: the list needs no more than that. */
function roughPosition() {
    return new Promise((ok, fail) => {
        if (!navigator.geolocation) return fail();
        navigator.geolocation.getCurrentPosition(
            (pos) => ok(pos.coords.latitude.toFixed(2) + ',' + pos.coords.longitude.toFixed(2)),
            fail, { timeout: 10000, maximumAge: 300000 });
    });
}

/**
 * Group walks: upcoming (filtered by when, near me, pace and distance, and grouped by day), mine (organised,
 * joined, asked or invited), and past ones. More load on their own as the end of the list comes into view.
 */
export async function viewEvents() {
    const up = listState.scope === 'upcoming';
    // What narrows the list now, each with its words; a tap takes it off.
    const on = up ? [
        listState.city && ['city', '📍 ' + (listState.cityName || tr('Πόλη'))],
        listState.near && ['near', '📍 ' + tr('Κοντά μου')],
        listState.when === 'week' && ['when', tr('7 μέρες')],
        listState.pace && ['pace', PACE_SHORT[listState.pace]],
        listState.distance && ['distance', DISTANCE[listState.distance]],
    ].filter(Boolean) : [];
    const filtered = on.length > 0 || (up && !!listState.when);
    app.innerHTML = `${backButton}
        <div class="title-row"><h1>${tr('Ομαδικές βόλτες')}</h1>
            <button class="button button--route button--small" type="button" data-new>＋ ${tr('Νέα')}</button></div>
        <div class="segments" role="tablist" style="margin-top:0.6rem">
            ${[['upcoming', tr('Προσεχείς')], ['mine', tr('Οι δικές μου')], ['past', tr('Περασμένες')]].map(([k, t]) =>
                `<button type="button" role="tab" data-scope="${k}" aria-selected="${k === listState.scope}">${t}</button>`).join('')}
        </div>
        ${up ? `<div class="chips chips--wrap" role="group" aria-label="${esc(tr('Φίλτρα'))}">
            <button type="button" class="chip-icon" data-filters>${ICON.gear}${tr('Φίλτρα')}</button>
            ${[['today', tr('Σήμερα')], ['weekend', tr('Σαββατοκύριακο')]].map(([k, t]) =>
                `<button type="button" data-when="${k}" aria-pressed="${k === listState.when}">${t}</button>`).join('')}
            ${on.map(([k, t]) => `<button type="button" data-off="${k}" aria-pressed="true" aria-label="${esc(tr('Αφαίρεση φίλτρου: {name}', { name: t }))}">${esc(t)} ✕</button>`).join('')}
        </div>` : ''}
        <ul class="cards cards--days" id="list" style="margin-top:0.6rem"></ul>
        <p class="error" id="err" role="alert"></p>
        <div class="row" hidden><button class="button button--quiet" type="button" data-more>${tr('Περισσότερες')}</button></div>`;
    back();
    app.querySelector('[data-new]').addEventListener('click', () => show('eventEdit', {}));
    app.querySelectorAll('[data-scope]').forEach((b) => b.addEventListener('click', () => {
        listState.scope = b.dataset.scope;
        viewEvents();
    }));
    app.querySelectorAll('[data-when]').forEach((b) => b.addEventListener('click', () => {
        listState.when = listState.when === b.dataset.when ? '' : b.dataset.when;
        viewEvents();
    }));
    app.querySelector('[data-filters]')?.addEventListener('click', () => filterSheet(() => { if (isCurrent('events')) viewEvents(); }));
    app.querySelectorAll('[data-off]').forEach((b) => b.addEventListener('click', () => { listState[b.dataset.off] = ''; viewEvents(); }));
    const list = app.querySelector('#list');
    const more = app.querySelector('[data-more]');
    let cursor = null, lastDay = '', busy = false;
    const empty = {
        upcoming: filtered ? tr('Καμία ομαδική βόλτα με αυτά τα φίλτρα.')
            : tr('Δεν υπάρχει ομαδική βόλτα στο πρόγραμμα που να μπορείς να δεις. Φτιάξε εσύ μία!'),
        mine: tr('Δεν έχεις κάποια ομαδική βόλτα μπροστά σου.'),
        past: tr('Δεν έχεις πάει ακόμη σε ομαδική βόλτα.'),
    }[listState.scope];
    const query = () => {
        const q = new URLSearchParams({ scope: listState.scope, limit: '20' });
        if (up) {
            if (listState.city) q.set('city_id', listState.city);
            const w = window_(listState.when);
            if (w) { q.set('from', w[0].toISOString()); q.set('to', w[1].toISOString()); }
            for (const k of ['pace', 'distance', 'near']) if (listState[k]) q.set(k, listState[k]);
        }
        if (cursor) q.set('cursor', cursor);
        return '/walk-events?' + q;
    };
    const page = async () => {
        if (busy) return;
        busy = more.disabled = true;
        try {
            const r = await api(query());
            if (!isCurrent('events')) return;
            const fresh = document.createElement('ul');
            // Upcoming walks come under a heading for each day; the others stay one list.
            fresh.innerHTML = r.data.map((e) => {
                const day = up ? dayTitle(e.starts_at) : '';
                const head = day && day !== lastDay ? `<li class="day-head">${esc(day)}</li>` : '';
                lastDay = day || lastDay;
                return head + eventCard(e);
            }).join('');
            bindEventCards(fresh);
            list.append(...fresh.children);
            cursor = r.meta?.next_cursor || null;
            more.parentElement.hidden = !cursor;
            if (!list.children.length) {
                list.outerHTML = `<p class="muted" style="margin-top:1rem">${empty}</p>
                    ${filtered ? `<div class="row"><button class="button button--quiet" type="button" data-clear>${tr('Καθάρισε τα φίλτρα')}</button></div>` : ''}`;
                app.querySelector('[data-clear]')?.addEventListener('click', () => {
                    Object.assign(listState, { city: '', when: '', pace: '', distance: '', near: '' });
                    viewEvents();
                });
            }
        } catch (e) {
            if (isCurrent('events')) app.querySelector('#err').textContent = e.message;
        } finally {
            busy = more.disabled = false;
        }
    };
    more.addEventListener('click', page);
    // The next page loads on its own as the button nears the screen; the button stays for anyone who wants it.
    if ('IntersectionObserver' in window) {
        const seen = new IntersectionObserver((entries) => {
            if (!isCurrent('events')) return seen.disconnect();
            if (entries.some((x) => x.isIntersecting) && cursor) page();
        }, { rootMargin: '400px' });
        seen.observe(more.parentElement);
        onLeave(() => seen.disconnect());
    }
    page();
}

// ====================================================================== a walk

let shown = 0; // which walk is being drawn, so a slow answer for an earlier one does not land on a later one

/**
 * A group walk: when and where, who organises it, how many go, my place in it and what I can do: join or ask,
 * take an invitation, leave, chat, see who goes, the album, thank the organizer; the organizer edits, cancels,
 * invites and answers requests. The exact meeting point (a map) is shown only to the people going.
 * view: "event" in the app, "link" for a shared link; web: the link's web page.
 */
export async function viewEvent(id, view = 'event', web = null) {
    const ticket = ++shown;
    const alive = () => ticket === shown && isCurrent(view);
    if (view === 'event') app.innerHTML = `${backButton}<p class="muted" style="margin-top:1rem">${tr('Φόρτωση…')}</p>`;
    back();
    let e;
    try {
        e = (await api('/walk-events/' + id)).data;
    } catch (x) {
        if (!alive()) return;
        app.innerHTML = `${backButton}<p class="notice" style="margin-top:1rem">${esc(x.status === 404 ? tr('Δεν βρέθηκε, ή δεν είναι πια διαθέσιμο σε σένα.') : x.message)}</p>`;
        back();
        return;
    }
    if (!alive()) return;
    web ??= e.web_url;
    const me = e.my_participation;
    const organizer = me?.role === 'organizer';
    const going = me?.status === 'going';
    const state = e.status === 'cancelled' ? tr('Η βόλτα ακυρώθηκε.')
        : organizer ? null
        : me?.status === 'going' ? (e.phase === 'ended' ? null : tr('Είσαι μέσα.')) : me?.status === 'pending' ? tr('Το αίτημά σου περιμένει την έγκριση του/της οργανωτή.')
        : me?.status === 'waitlist' ? tr('Είσαι στη λίστα αναμονής. Θα ειδοποιηθείς αν ανοίξει θέση.')
        : me?.status === 'invited' ? tr('Σε προσκάλεσαν σε αυτή τη βόλτα.') : null;
    const phase = e.status === 'cancelled' ? null : e.phase === 'live' ? tr('Η βόλτα γίνεται τώρα.') : e.phase === 'ended' ? tr('Η βόλτα έχει γίνει.') : null;
    const spots = e.max_participants ? tr('από {max} θέσεις', { max: e.max_participants }) : e.participant_count === 1 ? tr('συμμετέχει') : tr('συμμετέχουν');
    const dist = e.expected_distance_meters ? `<div><strong>${(e.expected_distance_meters / 1000).toLocaleString(intl, { maximumFractionDigits: 1 })} km</strong><span>${tr('απόσταση')}</span></div>` : '';
    // The album opens when the walk starts; before that there is nothing to show.
    const album = e.can?.album && (e.phase === 'live' || e.phase === 'ended');
    // Only a public walk that is still to come has a page anyone can open.
    const shareable = web && e.visibility === 'public' && e.status !== 'cancelled' && e.phase === 'upcoming';
    const leaveText = me?.status === 'pending' ? tr('Ακύρωση αιτήματος') : me?.status === 'waitlist' ? tr('Αποχώρηση από αναμονή') : me?.status === 'invited' ? tr('Δεν θα έρθω') : tr('Αποχώρηση');
    const upcoming = e.phase === 'upcoming' && e.status !== 'cancelled';
    const canLeave = e.can?.leave && (e.phase === 'upcoming' || e.phase === 'live');
    const at = e.meeting_point.lat !== null ? e.meeting_point : null;
    const people = organizer ? tr('Άτομα') : e.phase === 'ended' ? tr('Ποιοι ήρθαν') : tr('Ποιοι έρχονται');
    // The three tiles by who is looking; what does not fit goes in "⋯".
    const directions = at && upcoming;
    const more = [
        organizer && directions && { icon: 'route', label: tr('Οδηγίες για το σημείο συνάντησης'), run: openDirections },
        upcoming && going && { icon: 'calendar', label: tr('Προσθήκη στο ημερολόγιο Google'), run: () => { window.open(calendarLink(e, web), '_blank'); } },
        organizer && e.can?.repeat && { icon: 'repeat', label: tr('Επανάληψη την επόμενη εβδομάδα'), run: repeat },
        web && { icon: 'out', label: tr('Άνοιγμα σελίδας'), run: () => { window.open(web, '_blank'); } },
        !organizer && { icon: 'flag', label: tr('Αναφορά'), run: () => { reportSheet('event', e.id, { user: e.organizer, onBlocked: () => show('home') }); } },
        canLeave && { icon: 'leave', label: leaveText, danger: true, run: leave },
        organizer && e.can?.cancel && { icon: 'trash', label: tr('Ακύρωση βόλτας'), danger: true, run: cancel },
    ];
    app.innerHTML = `${topBar(more)}
        <h1>${esc(e.title)}</h1>
        <p class="muted small" style="margin-top:0.3rem">${esc(when(e.starts_at))}${e.city ? ' · ' + esc(cityName(e.city)) : ''}</p>
        <div class="stats">
            <div><strong>${e.participant_count}</strong><span>${spots}</span></div>
            <div><strong>~${e.expected_duration_minutes}′</strong><span>${tr('διάρκεια')}</span></div>
            ${dist || `<div><strong class="stats__word">${esc(PACE[e.pace] || '')}</strong><span>${tr('ρυθμός')}</span></div>`}
        </div>
        <p class="small" style="margin-top:0.8rem">📍 <strong>${esc(e.meeting_point.label)}</strong></p>
        ${e.meeting_point.lat !== null ? `<div class="lmap-wrap"><div id="lmap" class="lmap lmap--small"></div></div>`
            : `<p class="muted small">${tr('Το ακριβές σημείο συνάντησης φαίνεται σε όσους συμμετέχουν.')}</p>`}
        <p class="muted small" style="margin-top:0.8rem">${tr('Οργανώνει:')} <button type="button" class="linkish" data-organizer>${esc(name(e.organizer))}</button>
            ${e.club ? ` · <button type="button" class="linkish" data-club>${esc(e.club.name)}</button>` : ''}
            ${dist ? ' · ' + esc(PACE[e.pace] || '') : ''}${e.requires_approval ? ' · ' + tr('με έγκριση') : ''}</p>
        ${organizer ? `<p class="muted small">${tr('Τη βλέπουν:')} ${esc(WHO_SEES[e.visibility] || '')}</p>` : ''}
        ${e.description ? `<p style="margin-top:0.8rem;white-space:pre-line">${esc(e.description)}</p>` : ''}
        ${state ? `<p class="notice" style="margin-top:1rem">${state}</p>` : ''}
        ${phase ? `<p class="notice" style="margin-top:1rem">${phase}</p>` : ''}
        ${e.is_full && !going && !organizer && me?.status !== 'waitlist' && e.phase === 'upcoming' ? `<p class="notice" style="margin-top:1rem">${e.can?.waitlist ? tr('Η βόλτα γέμισε — μπες στη λίστα αναμονής αν ανοίξει θέση.') : tr('Η βόλτα γέμισε.')}</p>` : ''}
        <div id="requests"></div>
        <p class="error" id="err" role="alert"></p>
        ${(e.can?.join || e.can?.waitlist) ? `<form id="join" data-waitlist="${e.can?.waitlist ? '1' : '0'}" style="margin-top:1rem">
            ${e.safety_notice ? `<p class="muted small">${esc(e.safety_notice)}</p><label class="check" style="margin-top:0.5rem"><input type="checkbox" name="ack" required> ${tr('Το κατάλαβα')}</label>` : ''}
            <button class="button button--route main-act" type="submit">${e.can?.waitlist ? tr('Μπες στη λίστα αναμονής') : me?.status === 'invited' ? tr('Θα έρθω') : e.requires_approval ? tr('Αίτημα συμμετοχής') : tr('Συμμετέχω')}</button>
        </form>` : ''}
        ${e.can?.chat ? mainButton('data-chat', 'chat', tr('Συζήτηση') + (e.chat?.unread_count ? ` (${Number(e.chat.unread_count)})` : '')) : ''}
        ${tiles(going && ['data-people', 'group', people],
            !organizer && directions && ['data-directions', 'route', tr('Οδηγίες')],
            shareable && ['data-share', 'share', tr('Κάλεσε')],
            organizer && e.can?.edit && ['data-edit', 'pen', tr('Επεξεργασία βόλτας')])}
        ${organizer && e.can?.repeat && e.phase === 'ended' ? `<div class="row"><button class="button button--quiet" data-repeat>🔁 ${tr('Επανάληψη την επόμενη εβδομάδα')}</button>
            ${e.recap?.again.count ? `<span class="small">👟 ${e.recap.again.count === 1 ? tr('1 άτομο θα ξαναερχόταν: θα πάρει πρόσκληση') : tr('{n} άτομα θα ξαναέρχονταν: θα πάρουν πρόσκληση', { n: e.recap.again.count })}</span>` : ''}</div>` : ''}
        ${e.can?.thank ? `<div class="row"><button class="button button--quiet" data-thank>🙏 ${tr('Ευχαριστώ τον/την οργανωτή')}</button></div>` : ''}
        ${me?.thanked_organizer ? `<p class="muted small">${tr('Ευχαρίστησες τον/την οργανωτή.')}</p>` : ''}
        ${me?.status === 'invited' && canLeave ? `<div class="row"><button class="button button--quiet" data-leave>${leaveText}</button></div>` : ''}
        <div id="after"></div>
        ${album ? `<h2 class="section-title">${tr('Άλμπουμ της βόλτας')}</h2><div id="album"><p class="muted">${tr('Φόρτωση…')}</p></div>` : ''}`;
    back();
    const err = app.querySelector('#err');
    const redraw = () => { if (alive()) viewEvent(id, view, web); };
    const act = (sel, fn) => app.querySelector(sel)?.addEventListener('click', async (ev) => {
        const btn = ev.currentTarget;
        btn.disabled = true;
        try {
            if ((await fn()) !== false) redraw(); else btn.disabled = false;
        } catch (x) {
            err.textContent = firstError(x);
            btn.disabled = false;
        }
    });
    app.querySelector('[data-organizer]').addEventListener('click', () => show('user', e.organizer.id));
    app.querySelector('[data-club]')?.addEventListener('click', () => show('club', e.club.id));
    bindMore(more, (x) => { err.textContent = firstError(x); });
    app.querySelector('[data-directions]')?.addEventListener('click', openDirections);
    function openDirections() {
        window.open(`https://www.google.com/maps/dir/?api=1&travelmode=walking&destination=${at.lat},${at.lng}`, '_blank');
    }
    act('[data-share]', async () => { await shareCard({
        file: 'walk-' + e.id, dialogTitle: tr('Κάλεσε κόσμο στη βόλτα'),
        kicker: tr('Πάμε μια βόλτα μαζί;'), big: '🚶', title: e.title,
        lines: [when(e.starts_at), '📍 ' + (e.meeting_point?.label ?? e.meeting_point_label ?? ''),
            [e.pace ? PACE[e.pace] : null, e.expected_distance_meters ? (e.expected_distance_meters / 1000).toLocaleString(intl, { maximumFractionDigits: 1 }) + ' km' : null].filter(Boolean).join(' · ')],
        footer: e.max_participants ? tr('{n} από {max} θέσεις', { n: e.participant_count, max: e.max_participants }) : null,
        link: web,
    }); return false; });
    app.querySelector('[data-chat]')?.addEventListener('click', () => show('eventChat', e.id));
    app.querySelector('[data-people]')?.addEventListener('click', () => show('eventPeople', e.id));
    app.querySelector('[data-edit]')?.addEventListener('click', () => show('eventEdit', { id: e.id }));
    async function repeat() {
        err.textContent = '';
        const r = await api('/walk-events/' + e.id + '/repeat', { method: 'POST', body: {} });
        show('event', r.data.id);
        return false;
    }
    act('[data-repeat]', repeat);
    act('[data-thank]', () => api('/walk-events/' + e.id + '/thanks', { method: 'POST' }));
    async function leave() {
        const title = me?.status === 'pending' ? tr('Να ακυρωθεί το αίτημά σου;')
            : me?.status === 'waitlist' ? tr('Να βγεις από τη λίστα αναμονής;')
            : me?.status === 'invited' ? tr('Να απορριφθεί η πρόσκληση;') : tr('Να αποχωρήσεις από τη βόλτα;');
        if (!(await confirmSheet({ title, yes: leaveText, no: tr('Όχι'), danger: true }))) return false;
        await api('/walk-events/' + e.id + '/participation', { method: 'DELETE' });
        redraw();
        return false;
    }
    act('[data-leave]', leave);
    async function cancel() {
        if (!(await confirmSheet({
            title: tr('Να ακυρωθεί η βόλτα;'), text: tr('Όσοι συμμετέχουν θα ειδοποιηθούν. Δεν αναιρείται.'),
            yes: tr('Ακύρωση βόλτας'), no: tr('Όχι'), danger: true,
        }))) return;
        await api('/walk-events/' + e.id + '/cancel', { method: 'POST' });
        redraw();
    }
    app.querySelector('#join')?.addEventListener('submit', async (ev) => {
        ev.preventDefault();
        const btn = ev.target.querySelector('button');
        btn.disabled = true;
        err.textContent = '';
        try {
            const body = { safety_ack: !!ev.target.ack?.checked };
            if (ev.target.dataset.waitlist === '1') body.waitlist = true;
            await api('/walk-events/' + e.id + '/join-requests', { method: 'POST', body });
            redraw();
        } catch (x) {
            err.textContent = firstError(x);
            btn.disabled = false;
        }
    });

    if (organizer && e.phase === 'upcoming' && e.status !== 'cancelled') {
        api('/walk-events/' + e.id + '/join-requests?limit=100').then((r) => {
            if (!alive() || !r.data.length) return;
            const n = r.data.length + (r.meta?.next_cursor ? '+' : '');
            app.querySelector('#requests').innerHTML = `<button type="button" class="notice notice--button" data-go-people>
                ${r.data.length === 1 && !r.meta?.next_cursor ? tr('1 αίτημα συμμετοχής') : tr('{n} αιτήματα συμμετοχής', { n })} ›</button>`;
            app.querySelector('[data-go-people]').addEventListener('click', () => show('eventPeople', e.id));
        }).catch(() => {});
    }
    if (album) loadAlbum(e, alive);
    afterWalk(app.querySelector('#after'), e, { alive, redraw });
    if (e.meeting_point.lat !== null) {
        try {
            const map = await leafletMap(app.querySelector('#lmap'));
            if (!alive()) return;
            map.setView([e.meeting_point.lat, e.meeting_point.lng], 16);
            window.L.circleMarker([e.meeting_point.lat, e.meeting_point.lng], { radius: 9, className: 'meet-dot' }).addTo(map);
        } catch { /* the map is a help, not the point */ }
    }
}

/** A page of Google Calendar with the walk filled in: when, about how long, where to meet, and its page. */
function calendarLink(e, web) {
    const stamp = (d) => d.toISOString().replace(/[-:]|\.\d{3}/g, '');
    const from = new Date(e.starts_at);
    const to = new Date(from.getTime() + (e.expected_duration_minutes || 60) * 60000);
    return 'https://calendar.google.com/calendar/render?' + new URLSearchParams({
        action: 'TEMPLATE', text: e.title, dates: stamp(from) + '/' + stamp(to), location: e.meeting_point.label || '', details: web || '',
    });
}

/** The walk's shared album: everyone going sees it; while it is open they add photos; the uploader or organizer removes. */
async function loadAlbum(e, alive) {
    const box = app.querySelector('#album');
    let items = [];
    const draw = () => {
        box.innerHTML = `${items.length ? `<div class="thumbs">${items.map((a, i) => `<span class="thumb">
                ${a.media?.thumb_url ? `<img src="${esc(mediaUrl(a.media.thumb_url))}" alt="${esc(a.caption || tr('Φωτογραφία από {name}', { name: name(a.user) }))}" loading="lazy" data-full="${a.id}">`
                    : `<span class="muted small">${tr('Επεξεργασία…')}</span>`}
                ${a.can_delete ? `<button type="button" class="thumb__x" data-unphoto="${a.id}" aria-label="${tr('Αφαίρεση φωτογραφίας')}">×</button>` : ''}
                ${e.recap ? recapToggle(a, i + 1) : ''}
            </span>`).join('')}</div>` : `<p class="muted">${e.can.album_upload ? tr('Δεν έχει φωτογραφίες ακόμη. Πρόσθεσε τις δικές σου.') : tr('Δεν μπήκαν φωτογραφίες.')}</p>`}
            ${e.can.album_upload ? `<label class="photo-pick" style="margin-top:0.8rem"><input type="file" accept="image/*" multiple data-add><span>📷 ${tr('Πρόσθεσε φωτογραφίες')}</span></label>
                <p class="muted small">${tr('Τις βλέπουν μόνο όσοι ήρθαν στη βόλτα. Αφαιρούμε την τοποθεσία και τα στοιχεία της κάμερας.')}${e.recap ? ' ' + tr('Όσες βάλεις στην ανάμνηση τις βλέπει και όποιος βλέπει την ανάμνηση.') : ''}</p>` : ''}
            <p class="error" role="alert"></p>`;
        const err = box.querySelector('.error');
        bindRecapToggles(box, e, () => items, draw, (text) => { box.querySelector('.error').textContent = text; });
        box.querySelectorAll('[data-full]').forEach((img) => img.addEventListener('click', () => {
            const a = items.find((x) => x.id === Number(img.dataset.full));
            if (a?.media?.url || a?.media?.thumb_url) lightbox(a.media);
        }));
        box.querySelectorAll('[data-unphoto]').forEach((b) => b.addEventListener('click', async () => {
            if (!(await confirmSheet({ title: tr('Να αφαιρεθεί η φωτογραφία από το άλμπουμ;'), yes: tr('Αφαίρεση'), danger: true }))) return;
            b.disabled = true;
            try {
                await api('/walk-events/' + e.id + '/album/' + b.dataset.unphoto, { method: 'DELETE' });
                items = items.filter((a) => a.id !== Number(b.dataset.unphoto));
                draw();
            } catch (x) {
                err.textContent = firstError(x);
                b.disabled = false;
            }
        }));
        box.querySelector('[data-add]')?.addEventListener('change', async (ev) => {
            const files = [...ev.target.files].slice(0, 10);
            if (!files.length) return;
            const label = box.querySelector('.photo-pick span');
            ev.target.disabled = true;
            try {
                const ids = [];
                for (const [i, f] of files.entries()) {
                    label.textContent = tr('Ανέβασμα {i} από {n}…', { i: i + 1, n: files.length });
                    const up = new FormData();
                    up.append('purpose', 'event');
                    up.append('file', f);
                    ids.push((await api('/media', { method: 'POST', body: up })).data.id);
                }
                for (const mid of ids) await mediaReady(mid);
                const added = (await api('/walk-events/' + e.id + '/album', { method: 'POST', body: { media_ids: ids } })).data;
                if (!alive()) return;
                items = [...added, ...items];
                draw();
            } catch (x) {
                if (!alive()) return;
                err.textContent = firstError(x);
                label.textContent = '📷 ' + tr('Πρόσθεσε φωτογραφίες');
                ev.target.disabled = false;
            }
        });
    };
    try {
        let cursor = null;
        do {
            const r = await api('/walk-events/' + e.id + '/album?limit=50' + (cursor ? '&cursor=' + encodeURIComponent(cursor) : ''));
            items.push(...r.data);
            cursor = r.meta?.next_cursor || null;
        } while (cursor && items.length < 200);
        if (alive()) draw();
    } catch (x) {
        if (alive()) box.innerHTML = `<p class="error">${esc(x.message)}</p>`;
    }
}

// ====================================================================== people and invitations

/** Who goes; for the organizer also the requests (approve or decline), the invited, removing someone, and inviting. */
export async function viewEventPeople(id) {
    app.innerHTML = `${backButton}<p class="muted" style="margin-top:1rem">${tr('Φόρτωση…')}</p>`;
    back();
    let e;
    try {
        e = (await api('/walk-events/' + id)).data;
    } catch (x) {
        if (isCurrent('eventPeople')) app.insertAdjacentHTML('beforeend', `<p class="notice">${esc(x.message)}</p>`);
        return;
    }
    if (!isCurrent('eventPeople')) return;
    const organizer = e.my_participation?.role === 'organizer';
    const manage = organizer && e.can?.invite; // requests and invitations only before the walk
    app.innerHTML = `${backButton}
        <h1>${organizer ? tr('Συμμετέχοντες') : e.phase === 'ended' ? tr('Ποιοι ήρθαν') : tr('Ποιοι έρχονται')}</h1>
        <p class="muted small" style="margin-top:0.3rem">${esc(e.title)}</p>
        <p class="error" id="err" role="alert"></p>
        ${manage ? `<div class="row"><button class="button button--route" data-invite>＋ ${tr('Πρόσκληση')}</button></div><div id="picker"></div>` : ''}
        ${manage ? `<h2 class="section-title">${tr('Αιτήματα')}</h2><div id="pending"></div>
            <h2 class="section-title">${tr('Λίστα αναμονής')}</h2><div id="waitlist"></div>
            <h2 class="section-title">${tr('Προσκεκλημένοι')}</h2><div id="invited"></div>` : ''}
        ${e.phase === 'ended' ? '' : `<h2 class="section-title">${tr('Έρχονται')}</h2>`}<div id="going" style="margin-top:0.8rem"></div>`;
    back();
    const err = app.querySelector('#err');
    const me = await myId();
    const load = async (status, box, empty, actions) => {
        try {
            const rows = [];
            let cursor = null;
            do {
                const r = await api(`/walk-events/${id}/participants?status=${status}&limit=100` + (cursor ? '&cursor=' + encodeURIComponent(cursor) : ''));
                rows.push(...r.data);
                cursor = r.meta?.next_cursor || null;
            } while (cursor && rows.length < 300);
            if (!isCurrent('eventPeople')) return;
            if (e.phase === 'ended' && rows.length) {
                // After the walk: the people you met, each one tap from following them.
                const people = rows.map(asPerson);
                box.innerHTML = `<ul class="people people--list people--results">${people.map(resultRow).join('')}</ul>`;
                bindRows(box, people);
                return;
            }
            box.innerHTML = rows.length ? `<ul class="people people--list">${rows.map((p) => `<li data-row="${p.user.id}">
                <button type="button" class="person" data-user="${p.user.id}">${avatar(p.user, 'mini-avatar')}
                    <span><strong>${esc(name(p.user))}</strong><span class="muted small">${p.role === 'organizer' ? tr('Οργανώνει') : '@' + esc(p.user.username || '')}</span></span></button>
                ${p.user.id === me || p.role === 'organizer' ? '' : actions(p)}</li>`).join('')}</ul>` : `<p class="muted">${empty}</p>`;
            box.querySelectorAll('[data-user]').forEach((b) => b.addEventListener('click', () => show('user', Number(b.dataset.user))));
            box.querySelectorAll('[data-do]').forEach((b) => b.addEventListener('click', async () => {
                const [what, uid] = b.dataset.do.split(':');
                const who = rows.find((p) => p.user.id === Number(uid))?.user;
                if (what === 'remove' && !(await confirmSheet({ title: tr('Να αφαιρεθεί ο/η {name} από τη βόλτα;', { name: name(who) }), yes: tr('Αφαίρεση'), danger: true }))) return;
                b.disabled = true;
                err.textContent = '';
                try {
                    if (what === 'remove') await api(`/walk-events/${id}/participants/${uid}`, { method: 'DELETE' });
                    else await api(`/walk-events/${id}/join-requests/${uid}`, { method: 'POST', body: { decision: what } });
                    viewEventPeople(id);
                } catch (x) {
                    err.textContent = firstError(x);
                    b.disabled = false;
                }
            }));
        } catch (x) {
            if (isCurrent('eventPeople')) box.innerHTML = `<p class="error">${esc(x.message)}</p>`;
        }
    };
    const remove = (p) => `<button type="button" class="button button--quiet" data-do="remove:${p.user.id}">${tr('Αφαίρεση')}</button>`;
    if (manage) {
        load('pending', app.querySelector('#pending'), tr('Κανένα αίτημα.'), (p) => `<span class="row row--tight">
            <button type="button" class="button" data-do="approve:${p.user.id}">${tr('Έγκριση')}</button>
            <button type="button" class="button button--quiet" data-do="decline:${p.user.id}">${tr('Απόρριψη')}</button></span>`);
        load('invited', app.querySelector('#invited'), tr('Δεν έχεις προσκαλέσει κανέναν.'), remove);
        load('waitlist', app.querySelector('#waitlist'), tr('Κανείς σε αναμονή.'), remove);
    }
    load('going', app.querySelector('#going'), tr('Κανείς ακόμη.'), manage ? remove : () => '');
    app.querySelector('[data-invite]')?.addEventListener('click', (ev) => {
        ev.currentTarget.hidden = true;
        invitePicker(e, me);
    });
}

/** Ticks people I am connected with (I follow them or they follow me) and invites them; an invitation counts as approval. */
async function invitePicker(e, me) {
    const box = app.querySelector('#picker');
    box.innerHTML = `<p class="muted small">${tr('Φόρτωση…')}</p>`;
    const all = async (path) => {
        const out = [];
        let cursor = null;
        do {
            const r = await api(path + '?limit=100' + (cursor ? '&cursor=' + encodeURIComponent(cursor) : ''));
            out.push(...r.data);
            cursor = r.meta?.next_cursor || null;
        } while (cursor && out.length < 500);
        return out;
    };
    let people;
    try {
        const [followers, following, taken] = await Promise.all([
            all('/users/' + me + '/followers'), all('/users/' + me + '/following'),
            Promise.all(['going', 'pending', 'invited'].map((s) => api(`/walk-events/${e.id}/participants?status=${s}&limit=100`).then((r) => r.data))),
        ]);
        const skip = new Set(taken.flat().map((p) => p.user.id));
        const seen = new Map();
        for (const x of [...following, ...followers]) {
            const u = x.user || x;
            if (u.id !== me && !skip.has(u.id) && !seen.has(u.id)) seen.set(u.id, u);
        }
        people = [...seen.values()].sort((a, b) => name(a).localeCompare(name(b)));
    } catch (x) {
        box.innerHTML = `<p class="error">${esc(x.message)}</p>`;
        return;
    }
    if (!isCurrent('eventPeople')) return;
    if (!people.length) {
        box.innerHTML = `<p class="notice">${tr('Προσκαλείς όσους ακολουθείς ή σε ακολουθούν. Δεν υπάρχει κανείς ακόμη να προσκαλέσεις.')}</p>`;
        return;
    }
    box.innerHTML = `<form id="inviteform" class="picker">
        <p class="muted small">${tr('Όσους ακολουθείς ή σε ακολουθούν. Μια πρόσκληση μετρά ως έγκριση.')}</p>
        ${people.map((u) => `<label class="check"><input type="checkbox" name="u" value="${u.id}"><span>${esc(name(u))}</span></label>`).join('')}
        <p class="error" role="alert"></p>
        <div class="row"><button class="button button--route" type="submit">${tr('Αποστολή προσκλήσεων')}</button></div>
    </form>`;
    const form = box.querySelector('form');
    form.addEventListener('submit', async (ev) => {
        ev.preventDefault();
        const ids = [...form.querySelectorAll('input[name=u]:checked')].map((i) => Number(i.value));
        const err = form.querySelector('.error');
        if (!ids.length) { err.textContent = tr('Διάλεξε τουλάχιστον ένα άτομο.'); return; }
        if (ids.length > 50) { err.textContent = tr('Έως 50 άτομα κάθε φορά.'); return; }
        const btn = form.querySelector('[type=submit]');
        btn.disabled = true;
        try {
            const r = (await api(`/walk-events/${e.id}/invites`, { method: 'POST', body: { user_ids: ids } })).data;
            if (!isCurrent('eventPeople')) return;
            await viewEventPeople(e.id);
            app.querySelector('#err').insertAdjacentHTML('afterend', `<p class="notice" role="status">${r.invited === 1 ? tr('Στάλθηκε 1 πρόσκληση.') : tr('Στάλθηκαν {n} προσκλήσεις.', { n: r.invited })}${r.skipped?.length ? ' ' + tr('{n} δεν μπορούσαν να προσκληθούν.', { n: r.skipped.length }) : ''}</p>`);
        } catch (x) {
            err.textContent = firstError(x);
            btn.disabled = false;
        }
    });
}

// ====================================================================== chat

/**
 * The walk's chat, for the people going: polled every few seconds while open, photos, delete (own, or any as the
 * organizer), report. It turns read-only 48 hours after the walk (at once when it is cancelled).
 */
export async function viewEventChat(id) {
    app.innerHTML = `${backButton}<p class="muted" style="margin-top:1rem">${tr('Φόρτωση…')}</p>`;
    back();
    let e;
    try {
        e = (await api('/walk-events/' + id)).data;
    } catch (x) {
        if (isCurrent('eventChat')) app.insertAdjacentHTML('beforeend', `<p class="notice">${esc(x.message)}</p>`);
        return;
    }
    if (!isCurrent('eventChat')) return;
    app.innerHTML = `${backButton}
        <h1>${esc(e.title)}</h1>
        <p class="muted small" style="margin-top:0.3rem">${tr('Συζήτηση όσων έρχονται')} · ${esc(when(e.starts_at))}</p>
        <button type="button" class="button button--quiet wide" data-older hidden>${tr('Παλαιότερα μηνύματα')}</button>
        <ol class="thread thread--group" id="thread" aria-live="polite"></ol>
        <form id="send" class="composer" novalidate>
            <label class="composer__photo"><input type="file" name="file" accept="image/*"><span aria-label="${tr('Φωτογραφία')}">📷</span></label>
            <textarea name="body" rows="1" maxlength="1000" placeholder="${tr('Μήνυμα…')}" aria-label="${tr('Μήνυμα')}"></textarea>
            <button class="button button--route" type="submit">${tr('Αποστολή')}</button>
        </form>
        <p class="notice" id="closed" hidden>${tr('Η συζήτηση έκλεισε. Τα μηνύματα μένουν για να τα διαβάζεις.')}</p>
        <p class="error" id="err" role="alert"></p>`;
    back();
    const list = app.querySelector('#thread');
    const err = app.querySelector('#err');
    const form = app.querySelector('#send');
    const state = { lastId: null, firstId: null, timer: null };
    const item = (m) => `<li class="msg ${m.is_mine ? 'msg--mine' : ''}" data-msg="${m.id}">
        ${m.is_mine ? '' : `<button type="button" class="msg__who" data-user="${m.sender.id}">${esc(name(m.sender))}</button>`}
        <div class="msg__bubble">${m.deleted ? `<em class="muted">${tr('Το μήνυμα διαγράφηκε')}</em>`
            : `${m.media?.thumb_url ? `<img src="${esc(mediaUrl(m.media.thumb_url))}" alt="${tr('Φωτογραφία')}" loading="lazy">` : m.media ? `<span class="muted small">${tr('Επεξεργασία…')}</span>` : ''}${m.body ? `<p>${esc(m.body)}</p>` : ''}`}</div>
        <span class="msg__meta">${esc(time(m.created_at))}
            ${m.can_delete ? `<button type="button" class="link" data-del="${m.id}">${tr('Διαγραφή')}</button>` : ''}
            ${!m.is_mine && !m.deleted ? `<button type="button" class="link" data-report="${m.id}">${tr('Αναφορά')}</button>` : ''}</span>
    </li>`;
    const bind = (root, rows) => {
        root.querySelectorAll('[data-user]').forEach((b) => b.addEventListener('click', () => show('user', Number(b.dataset.user))));
        root.querySelectorAll('[data-del]').forEach((b) => b.addEventListener('click', async () => {
            if (!(await confirmSheet({ title: tr('Να διαγραφεί το μήνυμα για όλους;'), yes: tr('Διαγραφή'), danger: true }))) return;
            try {
                await api(`/walk-events/${id}/messages/${b.dataset.del}`, { method: 'DELETE' });
                const li = b.closest('[data-msg]');
                const m = rows.find((x) => x.id === Number(li.dataset.msg));
                li.outerHTML = item({ ...m, deleted: true, can_delete: false, media: null, body: null });
            } catch (x) { err.textContent = firstError(x); }
        }));
        root.querySelectorAll('[data-report]').forEach((b) => b.addEventListener('click', () => {
            const m = rows.find((x) => x.id === Number(b.dataset.report));
            reportSheet('event_message', b.dataset.report, {
                user: m?.sender,
                onSent: () => b.replaceWith(document.createTextNode(tr('Στάλθηκε'))),
                onBlocked: () => show('eventChat', id),
            });
        }));
    };
    const add = (rows, { prepend = false } = {}) => {
        const fresh = rows.filter((m) => !list.querySelector(`[data-msg="${m.id}"]`));
        if (!fresh.length) return;
        const tmp = document.createElement('ol');
        tmp.innerHTML = fresh.map(item).join('');
        bind(tmp, fresh);
        const nearBottom = window.innerHeight + window.scrollY >= document.body.scrollHeight - 80;
        if (prepend) list.prepend(...tmp.children); else list.append(...tmp.children);
        if (!prepend && nearBottom) window.scrollTo(0, document.body.scrollHeight);
    };
    const open = (yes) => {
        form.hidden = !yes;
        app.querySelector('#closed').hidden = yes;
    };
    const poll = async () => {
        if (backgrounded()) { state.timer = setTimeout(poll, BG_RECHECK_MS); return; }
        try {
            const r = await api(`/walk-events/${id}/messages` + (state.lastId ? '?after_id=' + state.lastId : ''));
            if (!isCurrent('eventChat')) return;
            if (state.lastId === null) {
                state.firstId = r.data[0]?.id ?? null;
                app.querySelector('[data-older]').hidden = !r.meta.has_more_before;
                if (!r.data.length) list.innerHTML = `<li class="muted small" data-empty>${tr('Κανένα μήνυμα ακόμη. Πες ένα γεια ή ρώτα κάτι για τη βόλτα.')}</li>`;
            }
            if (r.data.length) list.querySelector('[data-empty]')?.remove();
            add(r.data);
            state.lastId = r.meta.last_id ?? state.lastId ?? 0;
            open(!!r.meta.chat_open);
            if (r.meta.chat_open) state.timer = setTimeout(poll, r.meta.has_more_after ? 300 : r.meta.poll_after_ms || 5000);
        } catch (x) {
            if (!isCurrent('eventChat')) return;
            if (x.status === 403 || x.status === 404) { err.textContent = x.message; open(false); return; }
            state.timer = setTimeout(poll, 15000);
        }
    };
    onLeave(() => clearTimeout(state.timer));
    await poll();
    window.scrollTo(0, document.body.scrollHeight);

    app.querySelector('[data-older]').addEventListener('click', async (ev) => {
        if (!state.firstId) return;
        const r = await api(`/walk-events/${id}/messages?before_id=${state.firstId}`);
        add(r.data, { prepend: true });
        state.firstId = r.data[0]?.id ?? state.firstId;
        ev.target.hidden = !r.meta.has_more_before;
    });
    const file = form.elements.file;
    file.addEventListener('change', () => { form.querySelector('.composer__photo span').textContent = file.files[0] ? '✓' : '📷'; });
    form.addEventListener('submit', async (ev) => {
        ev.preventDefault();
        err.textContent = '';
        const body = form.elements.body.value.trim();
        if (!body && !file.files[0]) return;
        const btn = form.querySelector('[type=submit]');
        btn.disabled = true;
        try {
            const payload = { body: body || null };
            if (file.files[0]) {
                const up = new FormData();
                up.append('purpose', 'chat');
                up.append('file', file.files[0]);
                payload.media_id = (await api('/media', { method: 'POST', body: up })).data.id;
            }
            const m = (await api(`/walk-events/${id}/messages`, { method: 'POST', body: payload })).data;
            list.querySelector('[data-empty]')?.remove();
            add([m]);
            state.lastId = Math.max(state.lastId || 0, m.id);
            form.reset();
            form.querySelector('.composer__photo span').textContent = '📷';
            window.scrollTo(0, document.body.scrollHeight);
        } catch (x) {
            err.textContent = firstError(x);
            if (x.status === 409) open(false);
        } finally {
            btn.disabled = false;
        }
    });
}

// ====================================================================== create and edit

/** A datetime-local value ("2026-12-08T10:30") for a moment, in the phone's time zone. */
function localInput(date) {
    const d = new Date(date.getTime() - date.getTimezoneOffset() * 60000);
    return d.toISOString().slice(0, 16);
}

/**
 * New group walk, or editing one of mine before it starts. The meeting point is chosen by moving the map under a
 * pin, has a short name, and must be a public place (the organizer confirms it). Who sees it and its city are
 * fixed once it is made. arg: { id } to edit; { club } to start a walk for one of my clubs.
 */
export async function viewEventEdit(arg = {}) {
    const editing = !!arg.id;
    let e = null;
    let clubs = [];
    let myCity = null;
    let elig = null;
    try {
        if (editing) e = (await api('/walk-events/' + arg.id)).data;
        else {
            const me = await myId();
            [clubs, myCity, elig] = await Promise.all([
                api('/clubs?mine=1&limit=50').then((r) => r.data.filter((c) => c.membership?.status === 'active')).catch(() => []),
                api('/users/' + me).then((r) => r.data.city ?? null).catch(() => null),
                api('/profile/me/eligibility').then((r) => r.data).catch(() => null),
            ]);
        }
    } catch (x) {
        app.innerHTML = `${backButton}<p class="notice" style="margin-top:1rem">${esc(x.message)}</p>`;
        back();
        return;
    }
    if (!isCurrent('eventEdit')) return;
    if (elig && !elig.event_private.eligible && !elig.event_public.eligible) {
        // Nothing to fill in yet: what is missing, and how to get there.
        app.innerHTML = `${backButton}<h1>${tr('Νέα ομαδική βόλτα')}</h1>
            <div id="ev-gate">${renderGateCard(tr('Πώς ξεκλειδώνει η οργάνωση ομαδικής βόλτας'), elig.event_private)}</div>
            <div class="stack-buttons" style="margin-top:1rem">
                ${myCity ? '' : `<button type="button" class="button button--route" data-city>${tr('Διάλεξε την πόλη σου')}</button>`}
                <button type="button" class="button ${myCity ? 'button--route' : 'button--quiet'}" data-record>${web ? tr('Πώς καταγράφω βόλτα;') : tr('Ξεκίνα βόλτα')}</button>
                <button type="button" class="button button--quiet" data-events>${tr('Δες ομαδικές βόλτες')}</button></div>`;
        back('discover');
        app.querySelector('[data-city]')?.addEventListener('click', () => show('editProfile', 'city'));
        app.querySelector('[data-record]').addEventListener('click', () => show('record'));
        app.querySelector('[data-events]').addEventListener('click', () => show('events'));
        return;
    }
    const start = e ? new Date(e.starts_at) : (() => { const d = new Date(Date.now() + 86400000); d.setHours(10, 0, 0, 0); return d; })();
    const min = localInput(new Date(Date.now() + 20 * 60000));
    const max = localInput(new Date(Date.now() + 89 * 86400000));
    const clubFirst = arg.club && clubs.some((c) => c.id === arg.club);
    app.innerHTML = `${backButton}
        <h1>${editing ? tr('Επεξεργασία βόλτας') : tr('Νέα ομαδική βόλτα')}</h1>
        <div id="ev-gate"></div>
        <form id="ev" class="stack-form" novalidate>
            <label>${tr('Τίτλος')} <input name="title" maxlength="100" required value="${esc(e?.title || '')}" placeholder="${tr('π.χ. Κυριακάτικη βόλτα στο λιμάνι')}"></label>
            <label>${tr('Περιγραφή (προαιρετικά)')} <textarea name="description" maxlength="2000" rows="4" placeholder="${tr('Διαδρομή, τι να φέρουν, για ποιους είναι')}">${esc(e?.description || '')}</textarea></label>
            <label>${tr('Πότε')} <input type="datetime-local" name="starts_at" required min="${min}" max="${max}" value="${localInput(start)}"></label>
            <div class="row row--fields">
                <label>${tr('Διάρκεια (λεπτά)')} <input type="number" name="expected_duration_minutes" min="15" max="600" step="5" required value="${e?.expected_duration_minutes ?? 90}"></label>
                <label>${tr('Απόσταση σε km (προαιρετικά)')} <input type="number" name="distance_km" min="0.1" max="100" step="0.1" value="${e?.expected_distance_meters ? e.expected_distance_meters / 1000 : ''}"></label>
            </div>
            <label>${tr('Ρυθμός')} <select name="pace">${Object.entries(PACE).map(([k, t]) => `<option value="${k}" ${k === (e?.pace || 'moderate') ? 'selected' : ''}>${t}</option>`).join('')}</select></label>
            <label>${tr('Μέγιστος αριθμός ατόμων (προαιρετικά, μαζί με σένα)')} <input type="number" name="max_participants" min="2" max="200" value="${e?.max_participants ?? ''}"></label>
            <label class="switch"><input type="checkbox" name="requires_approval" ${e?.requires_approval ? 'checked' : ''}> <span>${tr('Εγκρίνω εγώ όποιον ζητά να έρθει')}</span></label>
            ${editing ? `<p class="muted small">${tr('Τη βλέπουν:')} ${esc(WHO_SEES[e.visibility] || '')}${e.city ? ' · ' + esc(cityName(e.city)) : ''}</p>` : `
            <label>${tr('Πόλη')} <select name="city_id" required></select></label>
            <fieldset class="vibes"><legend>${tr('Ποιοι τη βλέπουν')}</legend>
                ${Object.entries(WHO_SEES).filter(([k]) => k !== 'club' || clubs.length).map(([k, t]) =>
                    `<label><input type="radio" name="visibility" value="${k}" ${k === (clubFirst ? 'club' : 'public') ? 'checked' : ''}><span>${t}</span></label>`).join('')}
            </fieldset>
            ${clubs.length ? `<label id="club-pick" ${clubFirst ? '' : 'hidden'}>${tr('Walking Club')} <select name="club_id">${clubs.map((c) =>
                `<option value="${c.id}" ${c.id === arg.club ? 'selected' : ''}>${esc(c.name)}</option>`).join('')}</select></label>` : ''}
            <label class="switch" id="share"><input type="checkbox" name="share_to_feed" checked> <span>${tr('Ανάρτηση πρόσκλησης στη ροή')}</span></label>`}
            <h2 class="section-title">${tr('Σημείο συνάντησης')}</h2>
            <p class="muted small">${tr('Μετακίνησε τον χάρτη ώστε η καρφίτσα να είναι στο σημείο. Το ακριβές σημείο το βλέπουν μόνο όσοι συμμετέχουν.')}</p>
            <div class="lmap-wrap"><div id="lmap" class="lmap lmap--zone"></div><span class="zone-pin" aria-hidden="true"></span></div>
            <div class="row"><button class="button button--quiet" type="button" data-here>${tr('📍 Η θέση μου')}</button></div>
            <p class="small" id="here-out" role="status"></p>
            <label>${tr('Όνομα σημείου')} <input name="meeting_point_label" maxlength="120" required value="${esc(e?.meeting_point.label || '')}" placeholder="${tr('π.χ. Λιοντάρια, πλατεία Βενιζέλου')}"></label>
            ${editing ? '' : `<label class="check"><input type="checkbox" name="public_place_confirmed" required> <span>${tr('Είναι δημόσιος χώρος (πλατεία, πάρκο, είσοδος μουσείου), όχι σπίτι ή άλλο ιδιωτικό σημείο.')}</span></label>`}
            <p class="error" id="err" role="alert"></p>
            <p class="notice" id="ev-locked" hidden>${tr('Έτσι είναι ακόμη κλειδωμένη: δες επάνω τι λείπει. Με το «Μόνο όσοι προσκαλέσω» μπορείς να τη φτιάξεις και τώρα.')}</p>
            <div class="row"><button class="button button--route" type="submit">${editing ? tr('Αποθήκευση') : tr('Δημιουργία βόλτας')}</button></div>
        </form>`;
    back(editing ? 'events' : 'discover');
    const form = app.querySelector('#ev');
    const err = app.querySelector('#err');
    if (!editing) {
        await loadCityOptions(form.city_id, myCity);
        const gateBox = app.querySelector('#ev-gate');
        const subBtn = form.querySelector('button[type=submit]');
        const sync = () => {
            const vis = form.querySelector('input[name=visibility]:checked')?.value;
            app.querySelector('#club-pick')?.toggleAttribute('hidden', vis !== 'club');
            app.querySelector('#share').hidden = vis === 'private';
            if (elig && gateBox) {
                const gate = vis === 'private' ? elig.event_private : elig.event_public;
                gateBox.innerHTML = gate.eligible ? '' : renderGateCard(tr('Πώς ξεκλειδώνει η οργάνωση ομαδικής βόλτας'), gate);
                if (subBtn) subBtn.disabled = !gate.eligible;
                app.querySelector('#ev-locked').hidden = gate.eligible;
            }
        };
        form.querySelectorAll('input[name=visibility]').forEach((r) => r.addEventListener('change', sync));
        sync();
    }
    let map = null;
    try {
        map = await leafletMap(app.querySelector('#lmap'));
        if (!isCurrent('eventEdit')) return;
        if (e?.meeting_point.lat != null) map.setView([e.meeting_point.lat, e.meeting_point.lng], 16);
        else map.setView(map.home, 15);
    } catch (x) {
        err.textContent = x.message;
    }
    const out = app.querySelector('#here-out');
    const locate = (quiet) => {
        if (!navigator.geolocation || !map) return;
        if (!quiet) out.textContent = tr('Βρίσκω τη θέση σου…');
        navigator.geolocation.getCurrentPosition((pos) => {
            if (!isCurrent('eventEdit')) return;
            map.setView([pos.coords.latitude, pos.coords.longitude], 16);
            out.textContent = '';
        }, () => {
            if (!quiet && isCurrent('eventEdit')) out.textContent = tr('Δεν βρέθηκε η θέση σου. Μετακίνησε τον χάρτη με το χέρι.');
        }, { enableHighAccuracy: true, timeout: 10000, maximumAge: 60000 });
    };
    app.querySelector('[data-here]').addEventListener('click', () => locate(false));
    if (!editing) locate(true);

    form.addEventListener('submit', async (ev) => {
        ev.preventDefault();
        err.textContent = '';
        const f = new FormData(form);
        const local = String(f.get('starts_at') || '');
        const startsAt = local ? new Date(local) : null;
        const km = String(f.get('distance_km') || '').trim();
        const maxP = String(f.get('max_participants') || '').trim();
        const body = {
            title: String(f.get('title') || '').trim(),
            description: String(f.get('description') || '').trim() || null,
            starts_at: startsAt && !Number.isNaN(startsAt.getTime()) ? startsAt.toISOString() : '',
            expected_duration_minutes: Number(f.get('expected_duration_minutes')),
            expected_distance_meters: km ? Math.round(Number(km) * 1000) : null,
            pace: f.get('pace'),
            max_participants: maxP ? Number(maxP) : null,
            requires_approval: !!f.get('requires_approval'),
            meeting_point_label: String(f.get('meeting_point_label') || '').trim(),
        };
        if (map) {
            const c = map.getCenter();
            const moved = !e || Math.abs(c.lat - e.meeting_point.lat) > 1e-6 || Math.abs(c.lng - e.meeting_point.lng) > 1e-6;
            if (moved) Object.assign(body, { meeting_lat: Number(c.lat.toFixed(6)), meeting_lng: Number(c.lng.toFixed(6)) });
        }
        if (!editing) {
            const vis = f.get('visibility');
            Object.assign(body, {
                city_id: Number(f.get('city_id')),
                visibility: vis,
                club_id: vis === 'club' ? Number(f.get('club_id')) : null,
                share_to_feed: vis !== 'private' && !!f.get('share_to_feed'),
                public_place_confirmed: !!f.get('public_place_confirmed'),
            });
            if (!body.public_place_confirmed) {
                fieldErrors(form, { public_place_confirmed: tr('Επιβεβαίωσε ότι το σημείο είναι δημόσιος χώρος.') });
                return;
            }
        }
        const btn = form.querySelector('[type=submit]');
        btn.disabled = true;
        try {
            const saved = (await api(editing ? '/walk-events/' + e.id : '/walk-events', { method: editing ? 'PATCH' : 'POST', body })).data;
            if (!isCurrent('eventEdit')) return;
            goBack('discover');
            if (!editing) show('event', saved.id);
        } catch (x) {
            const fields = { ...(x.fields || {}) };
            if (fields.distance_km === undefined && fields.expected_distance_meters) fields.distance_km = fields.expected_distance_meters;
            if (fields.meeting_lat || fields.meeting_lng) fields.meeting_point_label = fields.meeting_lat || fields.meeting_lng;
            if (!fieldErrors(form, fields)) err.textContent = x.message;
            btn.disabled = false;
        }
    });
}
