// Phase 8 screens: direct messages, live location ("walk me home") and challenges.
// Shares app.js's helpers; only functions are used from it, so the import cycle is safe.

import { tr } from './i18n.js';
import { api, esc, name, cityName, show, goBack, leaveTo, km, ago, time, when, mediaUrl, leafletMap, onLeave, isCurrent, app, backgrounded, BG_RECHECK_MS } from './app.js';
import { closeSheet, confirmSheet, tellSheet } from './leave.js';
import { topBar, bindMore } from './actions.js';
import { avatar } from './profile.js';
import { bindShareRow, shareRow } from './postparts.js';

/** "‹ Back": the screen below, else the given screen. */
function bindBack(view) {
    app.querySelector('[data-back]')?.addEventListener('click', () => goBack(view));
}

/** A sheet over the screen. It takes the place of an open one, or with over goes on top of it (a question about it). */
export function sheet(html, { over = false } = {}) {
    if (!over) document.querySelectorAll('.sheet').forEach((s) => s.remove());
    const el = document.createElement('div');
    el.className = 'sheet';
    el.innerHTML = `<div class="sheet__body" role="dialog" aria-modal="true">${html}</div>`;
    const body = el.querySelector('.sheet__body');
    // Most sheets open with an <h2>; name the dialog by it when there is one, rather than asking every
    // caller to pass a label for content a screen reader would read anyway once it's inside.
    const heading = body.querySelector('h1, h2, h3');
    if (heading) {
        heading.id ||= 'sheet-title-' + Math.random().toString(36).slice(2);
        body.setAttribute('aria-labelledby', heading.id);
    }
    document.body.append(el);
    el.addEventListener('click', (e) => {
        if (e.target === el) closeSheet(el);
        else if (e.target.closest('[data-close]')) el.remove();
    });

    // Focus goes in on open, is trapped inside while the sheet is up (so Tab can't reach the screen behind
    // it), and comes back to whatever had it once the sheet closes, however it closes: a tap outside, Escape,
    // a [data-close] button, the hardware back button (closeSheet in leave.js), or leaving the
    // screen underneath. Wrapping el.remove() itself, instead of each of those call sites, catches all of them.
    const returnTo = document.activeElement;
    const focusable = () => [...body.querySelectorAll(
        'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])',
    )].filter((n) => n.offsetParent);
    if (!focusable().length) body.tabIndex = -1;
    (focusable()[0] || body).focus({ preventScroll: true });
    const onKey = (e) => {
        if ([...document.querySelectorAll('.sheet')].at(-1) !== el) return; // a question is open over this one
        if (e.key === 'Escape') { e.stopImmediatePropagation(); return closeSheet(el); }
        if (e.key !== 'Tab') return;
        const items = focusable();
        if (!items.length) return e.preventDefault();
        const first = items[0], last = items[items.length - 1];
        if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
        else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    };
    document.addEventListener('keydown', onKey);
    const remove = el.remove.bind(el);
    el.remove = () => { document.removeEventListener('keydown', onKey); remove(); returnTo?.focus?.({ preventScroll: true }); };

    onLeave(() => el.remove());
    return el;
}

export async function buddies() {
    return (await api('/me/buddies?limit=100')).data.map((b) => b.user || b);
}

// ====================================================================== home extras

/** Unread direct messages on the home chip. */
export async function loadBadge() {
    try {
        const n = (await api('/conversations/unread-count')).data.unread_count;
        const badge = app.querySelector('#dm-badge');
        if (badge && isCurrent('home')) {
            badge.textContent = n > 99 ? '99+' : String(n);
            badge.hidden = !n;
        }
    } catch { /* the chip still works */ }
}

/** Walks shared with me right now, above the feed. */
export function renderFollowing(list) {
    const box = app.querySelector('#following');
    if (!box) return;
    box.innerHTML = list.map((s) => `
        <button type="button" class="follow-card" data-follow="${s.session_id}">
            <i class="dot ${s.walk_state === 'paused' ? 'dot--paused' : ''}" aria-hidden="true"></i>
            <span><strong>${esc(name(s.walker))}</strong> ${tr('σου δείχνει πού περπατάει')}</span>
            <span class="follow-card__go">${tr('Χάρτης')} ›</span>
        </button>`).join('');
    box.querySelectorAll('[data-follow]').forEach((b) => b.addEventListener('click', () => show('follow', Number(b.dataset.follow))));
}

// ====================================================================== direct messages

export async function viewMessages() {
    app.innerHTML = `<button class="back" data-back>${tr('‹ Πίσω')}</button><h1>${tr('Μηνύματα')}</h1>
        <div id="inbox"><p class="muted" style="margin-top:1rem">${tr('Φόρτωση…')}</p></div>`;
    bindBack('home');
    let r;
    try {
        r = await api('/conversations?limit=50');
    } catch (e) {
        if (isCurrent('messages')) app.querySelector('#inbox').innerHTML = `<p class="error">${esc(e.message)}</p>`;
        return;
    }
    if (!isCurrent('messages')) return;
    const box = app.querySelector('#inbox');
    if (!r.data.length) {
        box.innerHTML = `<p class="notice" style="margin-top:1rem">${tr('Δεν έχεις μηνύματα ακόμη. Γράψε σε έναν Walking Buddy από το προφίλ του.')}</p>
            <div class="row"><button type="button" class="button button--route" data-find>${tr('Βρες περιπατητές')}</button>
                <button type="button" class="button button--quiet" data-buddies>Walking Buddies</button></div>`;
        box.querySelector('[data-find]').addEventListener('click', () => show('walkers'));
        box.querySelector('[data-buddies]').addEventListener('click', () => show('buddies'));
        return;
    }
    box.innerHTML = `<ul class="inbox">${r.data.map((c) => {
        const m = c.last_message;
        const preview = !m ? '' : m.deleted ? tr('Το μήνυμα διαγράφηκε') : m.has_photo && !m.preview ? '📷 ' + tr('Φωτογραφία') : esc(m.preview);
        return `<li><button type="button" data-conv="${c.id}" class="${c.unread_count ? 'inbox--unread' : ''}">
            <span class="inbox__who"><strong>${esc(name(c.with))}</strong>${c.muted ? ' <span aria-label="' + tr('Σίγαση') + '">🔕</span>' : ''}</span>
            <span class="inbox__preview">${m?.is_mine ? tr('Εσύ:') + ' ' : ''}${preview}</span>
            <span class="inbox__meta">${m ? esc(ago(m.created_at)) : ''}${c.unread_count ? `<b class="badge">${c.unread_count}</b>` : ''}</span>
        </button></li>`;
    }).join('')}</ul>`;
    box.querySelectorAll('[data-conv]').forEach((b) => b.addEventListener('click', () => show('thread', Number(b.dataset.conv))));
}

/** From a profile: the conversation with that person (created on first use). */
export async function openConversation(userId) {
    const c = (await api('/conversations', { method: 'POST', body: { user_id: userId } })).data;
    show('thread', c.id);
}

export async function viewThread(id) {
    app.innerHTML = `<button class="back" data-back>${tr('‹ Πίσω')}</button><p class="muted" style="margin-top:1rem">${tr('Φόρτωση…')}</p>`;
    bindBack('messages');
    let conv;
    try {
        conv = (await api('/conversations/' + id)).data;
    } catch (e) {
        if (!isCurrent('thread')) return;
        app.innerHTML = `<button class="back" data-back>${tr('‹ Πίσω')}</button><p class="notice" style="margin-top:1rem">${esc(e.message)}</p>`;
        bindBack('messages');
        return;
    }
    if (!isCurrent('thread')) return;
    const more = [
        { icon: 'person', label: tr('Προφίλ'), run: () => { show('user', conv.with.id); } },
        { icon: conv.muted ? 'bell' : 'mute', label: conv.muted ? tr('Ενεργοποίηση ειδοποιήσεων') : tr('Σίγαση'), run: async () => {
            await api('/conversations/' + id, { method: 'PATCH', body: { muted: !conv.muted } });
            show('thread', id);
        } },
        { icon: 'trash', label: tr('Διαγραφή συνομιλίας'), danger: true, run: clear },
        { icon: 'block', label: tr('Αποκλεισμός'), danger: true, run: async () => { if (await blockUser(conv.with)) leaveTo('messages', undefined, ['thread', 'user']); } },
    ];
    app.innerHTML = `${topBar(more)}
        <h1 class="thread-who"><button type="button" data-profile>${avatar(conv.with, 'mini-avatar')}<span>${esc(name(conv.with))}</span></button></h1>
        <button type="button" class="button button--quiet wide" data-older hidden>${tr('Παλαιότερα μηνύματα')}</button>
        <ol class="thread" id="thread" aria-live="polite"></ol>
        <p class="muted small thread__seen" id="seen"></p>
        <form id="send" class="composer" novalidate>
            <label class="composer__photo"><input type="file" name="file" accept="image/*"><span aria-label="${tr('Φωτογραφία')}">📷</span></label>
            <textarea name="body" rows="1" maxlength="2000" placeholder="${tr('Μήνυμα…')}" aria-label="${tr('Μήνυμα')}"></textarea>
            <button class="button button--route" type="submit">${tr('Αποστολή')}</button>
        </form>
        <p class="notice" id="cannot" hidden>${tr('Δεν μπορείς να στείλεις μήνυμα σε αυτό το άτομο τώρα (το επιτρέπει μόνο σε όσους έχει επιλέξει).')}</p>
        <p class="error" id="err" role="alert"></p>`;
    bindBack('messages');
    app.querySelector('[data-profile]').addEventListener('click', () => show('user', conv.with.id));
    const list = app.querySelector('#thread');
    const err = app.querySelector('#err');
    const form = app.querySelector('#send');
    const state = { lastId: null, firstId: null, readThrough: 0, timer: null };

    const item = (m) => `<li class="msg ${m.is_mine ? 'msg--mine' : ''}" data-msg="${m.id}">
        <div class="msg__bubble">${m.deleted ? `<em class="muted">${tr('Το μήνυμα διαγράφηκε')}</em>`
            : `${m.media?.thumb_url ? `<img src="${esc(mediaUrl(m.media.thumb_url))}" alt="${tr('Φωτογραφία')}" loading="lazy">` : m.media ? `<span class="muted small">${tr('Επεξεργασία…')}</span>` : ''}${m.body ? `<p>${esc(m.body)}</p>` : ''}`}</div>
        <span class="msg__meta">${esc(time(m.created_at))}
            ${m.can_delete ? `<button type="button" class="link" data-del="${m.id}">${tr('Διαγραφή')}</button>` : ''}
            ${!m.is_mine && !m.deleted ? `<button type="button" class="link" data-report="${m.id}">${tr('Αναφορά')}</button>` : ''}</span>
    </li>`;
    const seen = () => {
        const mine = [...list.querySelectorAll('.msg--mine')].map((li) => Number(li.dataset.msg));
        const last = mine[mine.length - 1];
        app.querySelector('#seen').textContent = last && last <= state.readThrough ? tr('Το είδε') : '';
    };
    const bind = (root) => {
        root.querySelectorAll('[data-del]').forEach((b) => b.addEventListener('click', async () => {
            if (!(await confirmSheet({ title: tr('Να διαγραφεί το μήνυμα και για τους δύο;'), yes: tr('Διαγραφή'), danger: true }))) return;
            try {
                await api('/conversations/' + id + '/messages/' + b.dataset.del, { method: 'DELETE' });
                const li = b.closest('[data-msg]');
                li.outerHTML = item({ id: Number(li.dataset.msg), is_mine: true, deleted: true, created_at: new Date().toISOString() });
            } catch (e) { err.textContent = e.message; }
        }));
        root.querySelectorAll('[data-report]').forEach((b) => b.addEventListener('click', () => {
            reportSheet('dm_message', b.dataset.report, {
                user: conv.with,
                onSent: () => b.replaceWith(document.createTextNode(tr('Στάλθηκε'))),
                onBlocked: () => show('messages'),
            });
        }));
    };
    const add = (rows, { prepend = false } = {}) => {
        const fresh = rows.filter((m) => !list.querySelector(`[data-msg="${m.id}"]`));
        if (!fresh.length) return;
        const tmp = document.createElement('ol');
        tmp.innerHTML = fresh.map(item).join('');
        bind(tmp);
        const nearBottom = window.innerHeight + window.scrollY >= document.body.scrollHeight - 80;
        if (prepend) list.prepend(...tmp.children); else list.append(...tmp.children);
        if (!prepend && nearBottom) window.scrollTo(0, document.body.scrollHeight);
    };
    const meta = (m) => {
        state.readThrough = m.other_read_through_id;
        form.hidden = !m.can_send;
        app.querySelector('#cannot').hidden = m.can_send;
        seen();
    };
    const poll = async () => {
        if (backgrounded()) { state.timer = setTimeout(poll, BG_RECHECK_MS); return; }
        try {
            const r = await api('/conversations/' + id + '/messages' + (state.lastId ? '?after_id=' + state.lastId : ''));
            if (!isCurrent('thread')) return;
            if (state.lastId === null) {
                state.firstId = r.data[0]?.id ?? null;
                app.querySelector('[data-older]').hidden = !r.meta.has_more_before;
            }
            add(r.data);
            state.lastId = r.meta.last_id ?? state.lastId ?? 0;
            meta(r.meta);
            state.timer = setTimeout(poll, r.meta.has_more_after ? 300 : r.meta.poll_after_ms || 5000);
        } catch (e) {
            if (!isCurrent('thread')) return;
            if (e.status === 404) { err.textContent = e.message; form.hidden = true; return; }
            state.timer = setTimeout(poll, 15000);
        }
    };
    onLeave(() => clearTimeout(state.timer));
    bindMore(more);
    await poll();
    if (!isCurrent('thread')) return;
    window.scrollTo(0, document.body.scrollHeight);

    app.querySelector('[data-older]').addEventListener('click', async (e) => {
        if (!state.firstId) return;
        const r = await api('/conversations/' + id + '/messages?before_id=' + state.firstId);
        add(r.data, { prepend: true });
        state.firstId = r.data[0]?.id ?? state.firstId;
        e.target.hidden = !r.meta.has_more_before;
    });
    async function clear() {
        if (!(await confirmSheet({
            title: tr('Να διαγραφεί η συνομιλία;'), text: tr('Θα φύγει μόνο από τη δική σου λίστα· ο άλλος κρατά τα μηνύματά του.'),
            yes: tr('Διαγραφή'), danger: true,
        }))) return;
        await api('/conversations/' + id, { method: 'DELETE' });
        leaveTo('messages', undefined, ['thread']);
    }
    const file = form.elements.file;
    file.addEventListener('change', () => { form.querySelector('.composer__photo span').textContent = file.files[0] ? '✓' : '📷'; });
    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        err.textContent = '';
        const body = form.elements.body.value.trim();
        if (!body && !file.files[0]) return;
        const btn = form.querySelector('[type=submit]');
        btn.disabled = true;
        try {
            const payload = { body: body || null };
            if (file.files[0]) {
                const up = new FormData();
                up.append('purpose', 'dm');
                up.append('file', file.files[0]);
                payload.media_id = (await api('/media', { method: 'POST', body: up })).data.id;
            }
            const m = (await api('/conversations/' + id + '/messages', { method: 'POST', body: payload })).data;
            add([m]);
            state.lastId = Math.max(state.lastId || 0, m.id);
            form.reset();
            form.querySelector('.composer__photo span').textContent = '📷';
            window.scrollTo(0, document.body.scrollHeight);
            seen();
        } catch (x) {
            err.textContent = Object.values(x.fields || {})[0] || x.message;
        } finally {
            btn.disabled = false;
        }
    });
}

// ====================================================================== live location

/** Who sees the current walk; the recorder's button reads it. */
const liveShare = { sessionId: null, names: [] };

/** Remembers who sees a walk, from the server's list of viewers. */
export function seenBy(sessionId, viewers) {
    Object.assign(liveShare, { sessionId, names: viewers.map((v) => name(v.user)) });
}

export function liveShareLabel(sessionId) {
    const names = liveShare.sessionId === sessionId ? liveShare.names : [];
    if (!names.length) return tr('📍 Δείξε πού περπατάς');
    return names.length <= 2 ? tr('📍 Βλέπουν πού είσαι: {names}', { names: names.join(', ') })
        : tr('📍 Σε βλέπουν {n} Walking Buddies', { n: names.length });
}

export async function liveShareSheet(sessionId, onChange) {
    if (!sessionId) {
        tellSheet(tr('Η βόλτα δεν έχει φτάσει ακόμη στον διακομιστή'), tr('Δοκίμασε σε λίγο.'));
        return;
    }
    const el = sheet(`<h2>${tr('Δείξε πού περπατάς')}</h2>
        <p class="muted small">${tr('Οι Walking Buddies που διαλέγεις βλέπουν σε χάρτη το σημείο σου, στρογγυλεμένο, κάθε 20 δευτερόλεπτα και μόνο σε αυτή τη βόλτα. Μέσα στις ζώνες απορρήτου σου δεν βλέπουν θέση. Σταματά μόλις τελειώσει η βόλτα.')}</p>
        <div id="who"><p class="muted small">${tr('Φόρτωση…')}</p></div>
        <p class="error" role="alert"></p>
        <div class="row"><button class="button button--route" data-save>${tr('Αποθήκευση')}</button>
            <button class="button button--quiet" data-stop>${tr('Σταμάτα την κοινοποίηση')}</button>
            <button class="button button--quiet" data-close>${tr('Άκυρο')}</button></div>`);
    const out = el.querySelector('.error');
    let people, current;
    try {
        [people, current] = await Promise.all([buddies(), api('/walk-sessions/' + sessionId + '/live-location').then((r) => r.data)]);
    } catch (e) {
        out.textContent = e.message;
        return;
    }
    const on = new Set(current.viewers.map((v) => v.user.id));
    el.querySelector('#who').innerHTML = people.length
        ? `<div class="picker">${people.map((u) => `<label class="check"><input type="checkbox" name="v" value="${u.id}" ${on.has(u.id) ? 'checked' : ''}><span>${esc(name(u))}</span></label>`).join('')}</div>`
        : `<p class="notice">${tr('Μόνο Walking Buddies (ακολουθείτε ο ένας τον άλλον) μπορούν να δουν πού περπατάς.')}</p>`;
    const save = async (ids) => {
        out.textContent = '';
        try {
            const r = (await api('/walk-sessions/' + sessionId + '/live-location', { method: 'PUT', body: { viewer_ids: ids } })).data;
            seenBy(sessionId, r.viewers);
            el.remove();
            onChange?.();
        } catch (e) {
            out.textContent = Object.values(e.fields || {})[0] || e.message;
        }
    };
    el.querySelector('[data-save]').addEventListener('click', () => save([...el.querySelectorAll('input[name=v]:checked')].map((i) => Number(i.value))));
    el.querySelector('[data-stop]').addEventListener('click', () => save([]));
}

/** A buddy's walk on the map, refreshed every 20 s while the screen is open. */
export async function viewFollow(sessionId) {
    app.innerHTML = `<button class="back" data-back>${tr('‹ Πίσω')}</button>
        <h1 id="who">${tr('Φόρτωση…')}</h1>
        <p class="muted small" id="facts"></p>
        <div class="lmap-wrap"><div id="lmap" class="lmap"></div></div>
        <p class="notice" id="state" hidden></p>
        <p class="muted small" style="margin-top:1rem">${tr('Βλέπεις μόνο το τελευταίο σημείο, στρογγυλεμένο, όσο κρατά η βόλτα. Τη διαδρομή δεν τη βλέπει κανείς.')}</p>
        <div class="row"><button class="button button--quiet" data-stop>${tr('Σταμάτα να παρακολουθείς')}</button></div>`;
    bindBack('home');
    const map = await leafletMap(app.querySelector('#lmap'));
    map.setView(map.home, 15);
    let marker = null, centred = false, timer = null;
    onLeave(() => clearTimeout(timer));
    const later = (ms) => { timer = setTimeout(() => { if (isCurrent('follow')) poll(); }, ms); };
    const stateBox = app.querySelector('#state');
    const ended = (text) => {
        stateBox.hidden = false;
        stateBox.textContent = text;
        marker?.remove();
        app.querySelector('[data-stop]').hidden = true;
    };
    const poll = async () => {
        if (backgrounded()) return later(BG_RECHECK_MS);
        let s;
        try {
            s = (await api('/live-locations/' + sessionId)).data;
        } catch (e) {
            if (!isCurrent('follow')) return;
            if (e.status === 404) return ended(tr('Η κοινοποίηση τελείωσε: η βόλτα ολοκληρώθηκε ή σταμάτησε να τη μοιράζεται.'));
            return later(30000);
        }
        if (!isCurrent('follow')) return;
        app.querySelector('#who').textContent = name(s.walker);
        app.querySelector('#facts').textContent = [
            s.walk_state === 'paused' ? tr('Έκανε μια στάση') : tr('Περπατάει'),
            tr('από τις') + ' ' + time(s.started_at),
            s.distance_meters ? km(s.distance_meters) + ' km' : null,
        ].filter(Boolean).join(' · ');
        const text = {
            hidden: tr('Είναι μέσα σε μια ζώνη απορρήτου του, οπότε η θέση δεν φαίνεται.'),
            waiting: tr('Περιμένουμε το πρώτο σημείο της βόλτας…'),
            stale: s.position ? tr('Τελευταία θέση στις {time}. Μπορεί να μην έχει σήμα.', { time: time(s.position.recorded_at) }) : '',
        }[s.state];
        stateBox.hidden = !text;
        stateBox.textContent = text || '';
        if (s.position) {
            const at = [s.position.lat, s.position.lng];
            marker ??= window.L.circleMarker(at, { radius: 11, className: 'live-dot' }).addTo(map);
            marker.setLatLng(at);
            marker.getElement()?.classList.toggle('live-dot--stale', s.state === 'stale');
            if (!centred) { map.setView(at, 16); centred = true; } else if (!map.getBounds().pad(-0.2).contains(at)) map.panTo(at);
        } else {
            marker?.remove();
            marker = null;
        }
        later(s.poll_after_ms || 20000);
    };
    app.querySelector('[data-stop]').addEventListener('click', async () => {
        await api('/live-locations/' + sessionId, { method: 'DELETE' }).catch(() => {});
        show('home');
    });
    poll();
}

// ====================================================================== challenges

const METRICS = {
    distance: tr('Απόσταση'),
    walks: tr('Βόλτες'),
    active_minutes: tr('Λεπτά περπατήματος'),
    active_days: tr('Ημέρες με βόλτα'),
    streak_days: tr('Συνεχόμενες ημέρες'),
};
const KINDS = { official: tr('Επίσημη'), club: 'Club', buddies: 'Walking Buddies' };
const STATES = { upcoming: tr('Ξεκινά σύντομα'), running: tr('Σε εξέλιξη'), ended: tr('Έληξε'), cancelled: tr('Ακυρώθηκε') };
let challengeFilter = 'mine';

/** "12,50 km", "8 βόλτες", … */
function amount(metric, value) {
    if (metric === 'distance') return km(value) + ' km';
    const unit = { walks: tr('βόλτες'), active_minutes: tr('λεπτά'), active_days: tr('ημέρες'), streak_days: tr('ημέρες στη σειρά') }[metric];
    return value.toLocaleString() + ' ' + unit;
}

const bar = (pct) => `<span class="progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="${pct}"><i style="width:${pct}%"></i></span>`;

export async function viewChallenges() {
    app.innerHTML = `<button class="back" data-back>${tr('‹ Πίσω')}</button><h1>${tr('Προκλήσεις')}</h1>
        <div class="segments" role="tablist">
            ${[['mine', tr('Οι δικές μου')], ['available', tr('Διαθέσιμες')], ['finished', tr('Ολοκληρωμένες')]].map(([k, label]) =>
                `<button type="button" role="tab" data-filter="${k}" aria-selected="${k === challengeFilter}">${label}</button>`).join('')}
        </div>
        <div id="list"><p class="muted" style="margin-top:1rem">${tr('Φόρτωση…')}</p></div>
        <div class="row"><button class="button button--route" data-new>${tr('＋ Πρόκληση με Walking Buddies')}</button></div>
        <p class="muted small" style="margin-top:1rem">${tr('Μετρούν μόνο ολοκληρωμένες βόλτες που πέρασαν τον έλεγχο. Η κατάταξη φαίνεται μόνο σε όσους συμμετέχουν, με όνομα και πρόοδο, ποτέ διαδρομές.')}</p>`;
    bindBack('profile');
    app.querySelectorAll('[data-filter]').forEach((b) => b.addEventListener('click', () => { challengeFilter = b.dataset.filter; show('challenges'); }));
    app.querySelector('[data-new]').addEventListener('click', () => createChallengeSheet());
    const box = app.querySelector('#list');
    try {
        const r = await api('/challenges?filter=' + challengeFilter);
        if (!isCurrent('challenges')) return;
        if (!r.data.length) {
            box.innerHTML = `<p class="notice" style="margin-top:1rem">${{
                mine: tr('Δεν συμμετέχεις σε καμία πρόκληση. Δες τις διαθέσιμες ή φτιάξε μία με τους Walking Buddies σου.'),
                available: tr('Δεν υπάρχουν διαθέσιμες προκλήσεις αυτή τη στιγμή.'),
                finished: tr('Δεν έχεις ολοκληρωμένες προκλήσεις ακόμη.'),
            }[challengeFilter]}</p>`;
            return;
        }
        box.innerHTML = `<ul class="challenges">${r.data.map((c) => `<li><button type="button" data-ch="${c.id}">
            <span class="challenges__top"><strong>${esc(c.title)}</strong>${c.me.status === 'invited' ? `<span class="tag tag--invited">${tr('Πρόσκληση')}</span>` : ''}</span>
            <span class="muted small">${esc(c.club?.name || KINDS[c.kind])} · ${esc(METRICS[c.metric])}: ${esc(amount(c.metric, c.goal_value))} · ${esc(STATES[c.state])}</span>
            ${c.me.status === 'joined' ? `${bar(c.me.percent)}<span class="small">${c.me.completed ? '🏅 ' + tr('Ολοκληρώθηκε') : esc(amount(c.metric, c.me.progress_value)) + ' · ' + c.me.percent + '%'}</span>` : ''}
        </button></li>`).join('')}</ul>`;
        box.querySelectorAll('[data-ch]').forEach((b) => b.addEventListener('click', () => show('challenge', Number(b.dataset.ch))));
    } catch (e) {
        if (isCurrent('challenges')) box.innerHTML = `<p class="error">${esc(e.message)}</p>`;
    }
}

export async function viewChallenge(id) {
    app.innerHTML = `<button class="back" data-back>${tr('‹ Πίσω')}</button><p class="muted" style="margin-top:1rem">${tr('Φόρτωση…')}</p>`;
    bindBack('challenges');
    let c;
    try {
        c = (await api('/challenges/' + id)).data;
    } catch (e) {
        if (!isCurrent('challenge')) return;
        app.innerHTML = `<button class="back" data-back>${tr('‹ Πίσω')}</button><p class="notice" style="margin-top:1rem">${esc(e.message)}</p>`;
        bindBack('challenges');
        return;
    }
    if (!isCurrent('challenge')) return;
    const me = c.me;
    const board = c.leaderboard;
    const manages = c.can_manage && c.state !== 'cancelled' && c.state !== 'ended';
    const more = [
        manages && { icon: 'pen', label: tr('Επεξεργασία πρόκλησης'), run: () => { editChallengeSheet(c); } },
        !c.can_manage && c.kind !== 'official' && { icon: 'flag', label: tr('Αναφορά'), run: () => { reportSheet('challenge', id, { user: c.creator, onBlocked: () => show('challenges') }); } },
        me.status === 'joined' && { icon: 'leave', label: tr('Αποχώρηση'), danger: true, run: leave },
        manages && { icon: 'trash', label: tr('Ακύρωση πρόκλησης'), danger: true, run: cancel },
    ];
    app.innerHTML = `${topBar(more)}
        <h1>${esc(c.title)}</h1>
        <p class="muted small">${esc(c.club?.name || KINDS[c.kind])}${c.creator ? ' · ' + tr('από') + ' ' + esc(name(c.creator)) : ''}${c.city ? ' · ' + esc(cityName(c.city)) : ''} · ${esc(STATES[c.state])}</p>
        <p class="muted small">${esc(when(c.starts_at))} – ${esc(when(c.ends_at))}</p>
        ${c.description ? `<p style="margin-top:0.8rem;white-space:pre-line">${esc(c.description)}</p>` : ''}
        <div class="stats">
            <div><strong>${esc(amount(c.metric, c.goal_value))}</strong><span>${esc(METRICS[c.metric])}</span></div>
            <div><strong>${c.participant_count}</strong><span>${tr('συμμετέχουν')}</span></div>
            <div><strong>${me.status === 'joined' ? me.percent + '%' : '—'}</strong><span>${tr('η πρόοδός σου')}</span></div>
        </div>
        ${me.status === 'joined' ? `<section class="block">${bar(me.percent)}
            <p>${me.completed ? '🏅 ' + tr('Τα κατάφερες!') : esc(tr('{done} από {goal}', { done: amount(c.metric, me.progress_value), goal: amount(c.metric, c.goal_value) }))}</p>
            <label class="switch"><input type="checkbox" data-shown ${me.show_on_leaderboard ? 'checked' : ''}><span>${tr('Να φαίνομαι στην κατάταξη')}</span></label></section>` : ''}
        ${c.can_join ? `<section class="block">
            ${me.status === 'invited' ? `<p>${tr('Σε προσκάλεσαν σε αυτή την πρόκληση.')}</p>` : ''}
            <label class="switch"><input type="checkbox" data-join-shown ${c.kind === 'official' ? '' : 'checked'}><span>${tr('Να φαίνομαι στην κατάταξη (όνομα και πρόοδος, όχι διαδρομές)')}</span></label>
            <div class="row"><button class="button button--route" data-join>${tr('Συμμετέχω')}</button>
            ${me.status === 'invited' ? `<button class="button button--quiet" data-leave>${tr('Όχι, ευχαριστώ')}</button>` : ''}</div></section>` : ''}
        ${board ? `<section class="block"><h2>${tr('Κατάταξη')}</h2>
            ${board.entries.length ? `<ol class="board">${board.entries.map((e) => `<li class="${e.is_me ? 'board--me' : ''}">
                <span class="board__rank">${e.rank}</span>${e.is_me || !e.user?.id ? `<span class="board__who">${esc(name(e.user))}${e.completed ? ' 🏅' : ''}</span>` : `<button type="button" class="board__who" data-user="${e.user.id}">${esc(name(e.user))}${e.completed ? ' 🏅' : ''}</button>`}
                <span class="board__value">${esc(amount(c.metric, e.progress_value))}</span>${bar(e.percent)}</li>`).join('')}</ol>` : `<p class="muted small">${tr('Κανείς δεν έχει επιλέξει να φαίνεται ακόμη.')}</p>`}
            <p class="muted small">${board.shown === 1 ? tr('1 άτομο φαίνεται στην κατάταξη.') : tr('{n} άτομα φαίνονται στην κατάταξη.', { n: board.shown })}</p></section>` : ''}
        ${c.can_invite ? `<section class="block"><h2>${tr('Πρόσκληση')}</h2><div id="invite"></div>
            <div class="row"><button class="button button--quiet" data-invite>${tr('＋ Προσκάλεσε Walking Buddies')}</button></div></section>` : ''}
        <p class="error" id="err" role="alert"></p>`;
    bindBack('challenges');
    app.querySelectorAll('.board [data-user]').forEach((b) => b.addEventListener('click', () => show('user', Number(b.dataset.user))));
    const err = (e) => { app.querySelector('#err').textContent = Object.values(e.fields || {})[0] || e.message; };
    const reload = () => show('challenge', id);
    app.querySelector('[data-join]')?.addEventListener('click', () => api('/challenges/' + id + '/join', { method: 'POST', body: { show_on_leaderboard: !!app.querySelector('[data-join-shown]')?.checked } }).then(reload, err));
    app.querySelector('[data-shown]')?.addEventListener('change', (e) => api('/challenges/' + id + '/participation', { method: 'PATCH', body: { show_on_leaderboard: e.target.checked } }).then(reload, err));
    bindMore(more, err);
    app.querySelector('[data-leave]')?.addEventListener('click', leave);
    async function leave() {
        const ask = me.status === 'invited' ? { title: tr('Να απορριφθεί η πρόσκληση;'), yes: tr('Όχι, ευχαριστώ') }
            : { title: tr('Να αποχωρήσεις από την πρόκληση;'), yes: tr('Αποχώρηση') };
        if (!(await confirmSheet({ ...ask, danger: true }))) return;
        api('/challenges/' + id + '/participation', { method: 'DELETE' }).then(() => leaveTo('challenges', undefined, ['challenge']), err);
    }
    async function cancel() {
        if (await confirmSheet({ title: tr('Να ακυρωθεί η πρόκληση για όλους;'), yes: tr('Ακύρωση πρόκλησης'), no: tr('Όχι'), danger: true })) api('/challenges/' + id + '/cancel', { method: 'POST' }).then(reload, err);
    }
    app.querySelector('[data-invite]')?.addEventListener('click', async (e) => {
        e.target.hidden = true;
        const box = app.querySelector('#invite');
        const taken = new Set((board?.entries || []).map((x) => x.user.id));
        const people = (await buddies().catch(() => [])).filter((u) => !taken.has(u.id));
        box.innerHTML = people.length ? `<form class="picker">${people.map((u) => `<label class="check"><input type="checkbox" name="u" value="${u.id}"><span>${esc(name(u))}</span></label>`).join('')}
            <button class="button" type="submit">${tr('Αποστολή πρόσκλησης')}</button></form>` : `<p class="muted small">${tr('Δεν υπάρχουν άλλοι Walking Buddies να προσκαλέσεις.')}</p>`;
        box.querySelector('form')?.addEventListener('submit', (ev) => {
            ev.preventDefault();
            const ids = new FormData(ev.target).getAll('u').map(Number);
            if (ids.length) api('/challenges/' + id + '/invites', { method: 'POST', body: { user_ids: ids } }).then(reload, err);
        });
    });
}

/** The creator's changes: the title and a few words. What it counts, the goal and the dates stay as people joined them. */
function editChallengeSheet(c) {
    const el = sheet(`<form novalidate>
        <h2>${tr('Επεξεργασία πρόκλησης')}</h2>
        <label>${tr('Τίτλος')} <input name="title" minlength="3" maxlength="120" required value="${esc(c.title)}"></label>
        <label>${tr('Περιγραφή')} <textarea name="description" maxlength="1000" rows="3">${esc(c.description || '')}</textarea></label>
        <p class="muted small">${tr('Ο στόχος και οι ημερομηνίες δεν αλλάζουν, γιατί με αυτά μπήκαν οι άλλοι.')}</p>
        <p class="error" role="alert"></p>
        <div class="row"><button class="button button--route" type="submit">${tr('Αποθήκευση')}</button><button class="button button--quiet" type="button" data-close>${tr('Άκυρο')}</button></div>
    </form>`);
    const form = el.querySelector('form');
    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const btn = form.querySelector('[type=submit]');
        btn.disabled = true;
        try {
            await api('/challenges/' + c.id, { method: 'PATCH', body: { title: form.title.value.trim(), description: form.description.value.trim() } });
            el.remove();
            show('challenge', c.id);
        } catch (x) {
            el.querySelector('.error').textContent = Object.values(x.fields || {})[0] || x.message;
            btn.disabled = false;
        }
    });
}

// The local calendar day (toISOString would give the UTC one, a day off around midnight).
const isoDay = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;

function createChallengeSheet() {
    const today = new Date();
    const week = new Date(Date.now() + 7 * 86400000);
    const el = sheet(`<form novalidate>
        <h2>${tr('Νέα πρόκληση')}</h2>
        <label>${tr('Τίτλος')} <input name="title" maxlength="120" required placeholder="${tr('π.χ. 30 km τον Μάιο')}"></label>
        <label>${tr('Τι μετράει')} <select name="metric">${Object.entries(METRICS).map(([k, l]) => `<option value="${k}">${l}</option>`).join('')}</select></label>
        <label>${tr('Στόχος')} <span class="muted small" id="unit">km</span><input name="goal" type="number" min="1" step="any" required inputmode="decimal"></label>
        <div class="row">
            <label>${tr('Από')} <input name="from" type="date" value="${isoDay(today)}" required></label>
            <label>${tr('Έως')} <input name="to" type="date" value="${isoDay(week)}" required></label>
        </div>
        <fieldset><legend>${tr('Προσκάλεσε Walking Buddies')}</legend><div id="people"><p class="muted small">${tr('Φόρτωση…')}</p></div></fieldset>
        <p class="error" role="alert"></p>
        <div class="row"><button class="button button--route" type="submit">${tr('Δημιουργία')}</button><button class="button button--quiet" type="button" data-close>${tr('Άκυρο')}</button></div>
    </form>`);
    const form = el.querySelector('form'), out = el.querySelector('.error');
    const units = { distance: 'km', walks: tr('βόλτες'), active_minutes: tr('λεπτά'), active_days: tr('ημέρες'), streak_days: tr('ημέρες στη σειρά') };
    form.elements.metric.addEventListener('change', () => { el.querySelector('#unit').textContent = units[form.elements.metric.value]; });
    buddies().then((people) => {
        el.querySelector('#people').innerHTML = people.length
            ? `<div class="picker">${people.map((u) => `<label class="check"><input type="checkbox" name="u" value="${u.id}"><span>${esc(name(u))}</span></label>`).join('')}</div>`
            : `<p class="muted small">${tr('Δεν έχεις Walking Buddies ακόμη· η πρόκληση θα είναι μόνο για σένα.')}</p>`;
    }).catch(() => {});
    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        out.textContent = '';
        const f = new FormData(form);
        const metric = f.get('metric');
        const goal = Number(String(f.get('goal')).replace(',', '.'));
        const body = {
            kind: 'buddies',
            title: String(f.get('title')).trim(),
            metric,
            goal_value: metric === 'distance' ? Math.round(goal * 1000) : Math.round(goal),
            starts_at: new Date(f.get('from') + 'T00:00').toISOString(),
            ends_at: new Date(f.get('to') + 'T23:59:59').toISOString(),
            invite_ids: f.getAll('u').map(Number),
        };
        const btn = form.querySelector('[type=submit]');
        btn.disabled = true;
        try {
            const c = (await api('/challenges', { method: 'POST', body })).data;
            el.remove();
            show('challenge', c.id);
        } catch (x) {
            out.textContent = Object.values(x.fields || {})[0] || x.message;
            btn.disabled = false;
        }
    });
}

// ====================================================================== report & block
// Both app stores require that people can report what others post and block abusive users
// inside the app (Apple 1.2, Google Play UGC). The server has supported both since Phase 5.

const REASONS = {
    spam: tr('Spam ή διαφήμιση'),
    harassment: tr('Παρενόχληση ή εκφοβισμός'),
    hate: tr('Ρητορική μίσους'),
    violence: tr('Βία ή απειλές'),
    nudity: tr('Γυμνό ή σεξουαλικό περιεχόμενο'),
    unsafe_location: tr('Δείχνει επικίνδυνο ή ιδιωτικό σημείο'),
    impersonation: tr('Παριστάνει κάποιον άλλο'),
    underage: tr('Αφορά ανήλικο'),
    other: tr('Κάτι άλλο'),
};
const REPORT_TITLES = {
    post: tr('Αναφορά ανάρτησης'),
    comment: tr('Αναφορά σχολίου'),
    user: tr('Αναφορά προφίλ'),
    club: tr('Αναφορά club'),
    event: tr('Αναφορά ομαδικής βόλτας'),
    route: tr('Αναφορά διαδρομής'),
    challenge: tr('Αναφορά πρόκλησης'),
    dm_message: tr('Αναφορά μηνύματος'),
    event_message: tr('Αναφορά μηνύματος'),
    tour: tr('Αναφορά ξενάγησης'),
    ping: tr('Αναφορά πρόσκλησης'),
    ping_message: tr('Αναφορά μηνύματος'),
};

/** How long a copy of the profile is good for: the level and the guide's badge change without the app knowing. */
const ME_MS = 5 * 60000;
let mePromise = null, meAt = 0;
/** The signed-in person's own profile (id, name), kept for a while; null when it cannot be had now. */
export function myProfile(maxAge = ME_MS) {
    if (mePromise && Date.now() - meAt <= maxAge) return mePromise;
    const old = mePromise; // still better than nothing when offline
    meAt = Date.now();
    const asked = api('/profile/me').then((r) => r.data, () => {
        if (!old && mePromise === asked) mePromise = null;
        return old;
    });
    mePromise = asked;
    return asked;
}

/** The signed-in person's id (to hide Report and Block on their own things). */
export function myId() {
    return myProfile().then((me) => me?.id ?? null);
}

/** Forgets the cached profile (signing out, into another account, or after editing it). */
export function forgetMe() {
    mePromise = null;
}

/**
 * Asks why, then sends the report to the CITYROVA team.
 * With `user`, the thank-you also offers to block that person. `onSent` runs once it is sent.
 */
export function reportSheet(type, id, { user = null, onSent = null, onBlocked = null } = {}) {
    const el = sheet(`<h2>${esc(REPORT_TITLES[type])}</h2>
        <p class="muted small" style="margin-top:0.3rem">${tr('Η αναφορά πηγαίνει μόνο στην ομάδα CITYROVA. Δεν λέμε σε κανέναν ποιος την έκανε.')}</p>
        <form class="stack-form" data-report-form>
            <fieldset class="reasons"><legend>${tr('Τι συμβαίνει;')}</legend>
                ${Object.entries(REASONS).map(([k, label]) => `<label class="check"><input type="radio" name="reason" value="${k}"> ${esc(label)}</label>`).join('')}
            </fieldset>
            <label>${tr('Λεπτομέρειες (προαιρετικά)')} <textarea name="details" rows="2" maxlength="1000"></textarea></label>
            <p class="error" role="alert" data-err></p>
            <div class="row"><button class="button button--danger" type="submit">${tr('Αποστολή αναφοράς')}</button>
                <button class="button button--quiet" type="button" data-close>${tr('Άκυρο')}</button></div>
        </form>`);
    const form = el.querySelector('[data-report-form]');
    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const err = el.querySelector('[data-err]');
        const reason = form.elements.reason.value;
        if (!reason) { err.textContent = tr('Διάλεξε τι συμβαίνει.'); return; }
        const btn = form.querySelector('[type=submit]');
        btn.disabled = true;
        err.textContent = '';
        try {
            const details = form.elements.details.value.trim();
            await api('/reports', { method: 'POST', body: { target_type: type, target_id: Number(id), reason, ...(details ? { details } : {}) } });
        } catch (x) {
            err.textContent = Object.values(x.fields || {})[0] || x.message;
            btn.disabled = false;
            return;
        }
        onSent?.();
        el.querySelector('.sheet__body').innerHTML = `<h2>${tr('Ευχαριστούμε')}</h2>
            <p style="margin-top:0.5rem">${tr('Η ομάδα CITYROVA θα το εξετάσει. Αν παραβιάζει τους όρους, θα αφαιρεθεί.')}</p>
            ${user ? `<p class="muted small" style="margin-top:0.8rem">${esc(tr('Δεν θέλεις να βλέπεις πια τίποτα από {name};', { name: name(user) }))}</p>` : ''}
            <p class="error" role="alert" data-err></p>
            <div class="row">${user ? `<button class="button button--danger" data-block>${tr('Αποκλεισμός')}</button>` : ''}
                <button class="button button--quiet" data-close>${tr('Κλείσιμο')}</button></div>`;
        el.querySelector('[data-block]')?.addEventListener('click', async (ev) => {
            ev.target.disabled = true;
            try {
                if (await blockUser(user)) { el.remove(); onBlocked?.(); } else ev.target.disabled = false;
            } catch (x) {
                el.querySelector('[data-err]').textContent = x.message;
                ev.target.disabled = false;
            }
        });
    });
    return el;
}

/** Asks, then blocks. Resolves true once blocked, false if the person changed their mind. */
export async function blockUser(user) {
    if (!(await confirmSheet({
        title: tr('Αποκλεισμός: {name};', { name: name(user) }), yes: tr('Αποκλεισμός'), danger: true,
        text: tr('Δεν θα βλέπετε ο ένας το προφίλ, τις αναρτήσεις και τα μηνύματα του άλλου, και σταματάτε να ακολουθείτε ο ένας τον άλλον. Το άτομο δεν ειδοποιείται.'),
    }))) return false;
    await api('/users/' + user.id + '/block', { method: 'POST' });
    return true;
}

/** "⋯" on someone else's post: report it or block its author. */
export function postMenu(post, onBlocked) {
    const el = sheet(`<h2>${esc(name(post.author))}</h2>
        <p class="error" role="alert" data-err></p>
        <div class="stack-buttons">
            ${shareRow(post)}
            <button class="button" data-report>${tr('Αναφορά ανάρτησης')}</button>
            <button class="button button--danger" data-block>${tr('Αποκλεισμός')}</button>
            <button class="button button--quiet" data-close>${tr('Άκυρο')}</button>
        </div>`);
    bindShareRow(el, post);
    el.querySelector('[data-report]').addEventListener('click', () => reportSheet('post', post.id, { user: post.author, onBlocked }));
    el.querySelector('[data-block]').addEventListener('click', async (ev) => {
        ev.target.disabled = true;
        try {
            if (await blockUser(post.author)) { el.remove(); onBlocked?.(); } else ev.target.disabled = false;
        } catch (x) {
            el.querySelector('[data-err]').textContent = x.message;
            ev.target.disabled = false;
        }
    });
}

/** Settings → the people I blocked, each with "Unblock". */
export async function renderBlocked(box) {
    try {
        const people = (await api('/me/blocked?limit=100')).data.map((b) => b.user || b);
        if (!box.isConnected) return;
        box.innerHTML = people.length
            ? `<ul class="people">${people.map((u) => `<li><span>${esc(name(u))}${u.username ? ` <span class="muted small">@${esc(u.username)}</span>` : ''}</span>
                <button type="button" class="button button--quiet" data-unblock="${u.id}">${tr('Άρση αποκλεισμού')}</button></li>`).join('')}</ul>`
            : `<p class="muted small">${tr('Δεν έχεις αποκλείσει κανέναν.')}</p>`;
        box.querySelectorAll('[data-unblock]').forEach((b) => b.addEventListener('click', async () => {
            b.disabled = true;
            try {
                await api('/users/' + b.dataset.unblock + '/block', { method: 'DELETE' });
                renderBlocked(box);
            } catch (x) {
                b.disabled = false;
                box.insertAdjacentHTML('beforeend', `<p class="error" role="alert">${esc(x.message)}</p>`);
            }
        }));
    } catch (x) {
        if (box.isConnected) box.innerHTML = `<p class="error">${esc(x.message)}</p>`;
    }
}
