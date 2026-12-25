// What a post card says besides its text and photos: the people it mentions, its place, theme, question and the
// recap of a group walk; who reacted, the last comments, and sharing it. app.js postCard() puts these together and
// posts.js bindPosts() wires them. Shares app.js's helpers; only functions are used from it at run time.

import { tr, intl } from './i18n.js';
import { api, esc, name, cityName, show, own, Share } from './app.js';
import { sheet } from './social.js';
import { avatar } from './profile.js';
import { resultRow, bindRows } from './people.js';

const ICONS = { like: '👍', kudos: '🙌', fire: '🔥', heart: '❤️' };

/** "Eleni", "Eleni and Nikos", "Eleni, Nikos and 3 more". names: ready HTML; rest: how many are not named. */
export function listNames(names, rest = 0) {
    if (rest > 0) return names.length ? names.join(', ') + ' ' + tr('και {n} ακόμη', { n: rest }) : '';
    if (names.length < 2) return names[0] || '';
    return tr('{names} και {last}', { names: names.slice(0, -1).join(', '), last: names[names.length - 1] });
}

const person = (u) => `<button type="button" class="post__with" data-person="${u.id}">${esc(name(u))}</button>`;

/** A person's text as HTML, with the names it mentions as buttons to their profiles. */
export function textHtml(text, mentions) {
    const known = new Map((mentions || []).map((m) => [String(m.username).toLowerCase(), m.id]));
    if (!known.size) return esc(text);
    let out = '', done = 0;
    for (const m of String(text).matchAll(/(^|[^\p{L}\p{N}_@.])@([a-z0-9._]{3,30})/giu)) {
        // "@eleni." at the end of a sentence names eleni.
        const used = known.has(m[2].toLowerCase()) ? m[2] : m[2].replace(/\.+$/, '');
        const id = known.get(used.toLowerCase());
        if (!id) continue;
        const at = m.index + m[1].length;
        out += esc(text.slice(done, at)) + `<button type="button" class="mention" data-person="${id}">@${esc(used)}</button>`;
        done = at + 1 + used.length;
    }
    return out + esc(text.slice(done));
}

/** The theme and the place of a post, as chips above it. */
export function postTags(p) {
    const chips = [
        p.theme ? `<button type="button" class="post__chip" data-theme-of>📷 ${esc(p.theme.title)}</button>` : '',
        p.place ? `<button type="button" class="post__chip" data-place-of>📍 ${esc(p.place.name)}</button>` : '',
    ].join('');
    return chips ? `<div class="post__chips">${chips}</div>` : '';
}

/** A group walk's recap: which walk it was and who came, naming only those who said yes. */
export function recapBlock(p) {
    const r = p.recap;
    if (!r) return p.type === 'walk_recap' ? `<p class="muted small">${tr('Η ομαδική βόλτα δεν είναι πια διαθέσιμη.')}</p>` : '';
    const day = new Date(r.date).toLocaleDateString(intl, { day: 'numeric', month: 'long', year: 'numeric', ...(r.timezone ? { timeZone: r.timezone } : {}) });
    const facts = [day, r.city ? cityName(r.city) : '', r.distance_meters ? (r.distance_meters / 1000).toLocaleString(intl, { maximumFractionDigits: 1 }) + ' km' : ''].filter(Boolean);
    const shown = r.people.slice(0, 5);
    const rest = r.more === null ? 0 : r.more + r.people.length - shown.length;
    const title = `👟 ${esc(r.title)}`;
    return `<div class="post__recap">
        ${r.event_id ? `<button type="button" class="post__recap-title" data-recap-of>${title} ›</button>` : `<strong class="post__recap-title">${title}</strong>`}
        <span class="muted small">${esc(facts.join(' · '))}</span>
        ${shown.length ? `<span class="small">${tr('Περπάτησαν μαζί:')} ${listNames(shown.map(person), rest)}</span>` : ''}
        ${r.thanks ? `<span class="small">🙏 ${r.thanks === 1 ? tr('1 ευχαριστώ για τη διοργάνωση') : tr('{n} ευχαριστώ για τη διοργάνωση', { n: r.thanks })}</span>` : ''}
    </div>`;
}

/** A question: its answers as buttons, and once you have answered (or it is over) what everyone said. */
export function pollBlock(p) {
    const q = p.poll;
    if (!q) return '';
    const open = q.options.some((o) => o.votes !== null);
    const most = Math.max(...q.options.map((o) => o.votes || 0));
    const total = q.total === 1 ? tr('1 ψήφος') : tr('{n} ψήφοι', { n: q.total });
    return `<div class="poll" role="group" aria-label="${tr('Απαντήσεις')}">
        ${q.options.map((o) => {
            const pct = open && q.total ? Math.round(((o.votes || 0) * 100) / q.total) : 0;
            return `<button type="button" class="poll__option${open && most && o.votes === most ? ' poll__option--most' : ''}" data-vote="${o.id}" aria-pressed="${q.my_vote === o.id}" ${q.ended ? 'disabled' : ''}>
                ${open ? `<i style="width:${pct}%" aria-hidden="true"></i>` : ''}<span>${q.my_vote === o.id ? '✓ ' : ''}${esc(o.label)}</span>${open ? `<b>${pct}%</b>` : ''}</button>`;
        }).join('')}
        <p class="muted small">${total} · ${q.ended ? tr('Η ψηφοφορία έκλεισε') : tr('έως {when}', { when: esc(new Date(q.ends_at).toLocaleString(intl, { weekday: 'long', hour: '2-digit', minute: '2-digit' })) })}${q.ended || q.my_vote ? '' : ' · ' + tr('κανείς δεν βλέπει τι ψήφισες')}</p>
    </div>`;
}

/** "You, Eleni and 3 more": who reacted, people you follow first. */
export function reactedLine(p) {
    const total = Object.values(p.reactions || {}).reduce((a, n) => a + n, 0);
    if (!total) return '';
    const names = [...(p.my_reaction ? [tr('Εσύ')] : []), ...(p.reacted_by || []).map((u) => esc(name(u)))];
    const icons = Object.entries(ICONS).filter(([t]) => p.reactions[t]).map(([, i]) => i).join('');
    const said = names.length ? listNames(names, total - names.length) : total === 1 ? tr('1 αντίδραση') : tr('{n} αντιδράσεις', { n: total });
    return `<button type="button" class="post__likes" data-reactors><span aria-hidden="true">${icons}</span> ${said}</button>`;
}

/** The last two comments, under a card in a list. */
export function lastComments(p, full) {
    if (full || !p.last_comments?.length) return '';
    return `<div class="post__talk">${p.last_comments.map((c) => `<button type="button" class="post__say" data-comments><strong>${esc(name(c.author))}</strong> ${esc(c.body)}</button>`).join('')}</div>`;
}

/**
 * Wires these parts of a card. changed(post): the server answered with the post as it is now.
 * fail(message): something did not work.
 */
export function bindParts(card, p, { changed, fail }) {
    const on = (sel, fn) => card.querySelectorAll(sel).forEach((b) => b.addEventListener('click', (e) => { e.stopPropagation(); fn(b); }));
    on('[data-theme-of]', () => show('theme', p.theme.week));
    on('[data-place-of]', () => show('place', p.place));
    on('[data-recap-of]', () => show('event', p.recap.event_id));
    on('[data-reactors]', () => reactorsSheet(p));
    on('[data-vote]', async (b) => {
        const id = Number(b.dataset.vote);
        if (p.poll.my_vote === id) return;
        card.querySelectorAll('[data-vote]').forEach((x) => { x.disabled = true; });
        try {
            changed((await api('/posts/' + p.id + '/vote', { method: 'PUT', body: { option_id: id } })).data);
        } catch (e) {
            card.querySelectorAll('[data-vote]').forEach((x) => { x.disabled = false; });
            fail(Object.values(e.fields || {})[0] || e.message);
        }
    });
}

/** Said once per person, after their first reaction: from version 0.22 a reaction carries its name. */
export function namedNote(card) {
    if (own('seen.named') === '1' || !card.isConnected) return;
    own('seen.named', '1');
    card.insertAdjacentHTML('beforeend', `<p class="muted small" role="status">${tr('Όσοι βλέπουν την ανάρτηση βλέπουν και ποιος αντέδρασε.')}</p>`);
}

/** Who reacted, each with their reaction and a Follow button. */
async function reactorsSheet(p) {
    const el = sheet(`<h2>${tr('Αντιδράσεις')}</h2>
        <ul class="people people--list people--results" data-list><li class="muted">${tr('Φόρτωση…')}</li></ul>
        <p class="muted small" data-unnamed hidden></p>
        <div class="row"><button type="button" class="button button--quiet" data-older hidden>${tr('Περισσότερες')}</button>
            <button type="button" class="button button--quiet" data-close>${tr('Κλείσιμο')}</button></div>`);
    const list = el.querySelector('[data-list]'), more = el.querySelector('[data-older]');
    const rows = [];
    let cursor = null;
    const page = async () => {
        more.disabled = true;
        try {
            const r = await api('/posts/' + p.id + '/reactions?limit=30' + (cursor ? '&cursor=' + encodeURIComponent(cursor) : ''));
            if (!el.isConnected) return;
            if (!rows.length) list.innerHTML = '';
            rows.push(...r.data);
            const holder = document.createElement('ul');
            holder.innerHTML = r.data.map(resultRow).join('');
            r.data.forEach((u) => holder.querySelector(`[data-row="${u.id}"] .avatar, [data-row="${u.id}"] .mini-avatar`)
                ?.insertAdjacentHTML('afterend', `<i class="reacted-with" aria-hidden="true">${ICONS[u.reaction] || ''}</i>`));
            bindRows(holder, rows);
            holder.querySelectorAll('[data-user]').forEach((b) => b.addEventListener('click', () => el.remove()));
            list.append(...holder.children);
            cursor = r.meta?.next_cursor || null;
            more.hidden = !cursor;
            const n = r.meta?.unnamed || 0, note = el.querySelector('[data-unnamed]');
            note.hidden = !n || !!cursor;
            note.textContent = n === 1 ? tr('Και 1 ακόμη, από τότε που δεν φαίνονταν ονόματα.') : tr('Και {n} ακόμη, από τότε που δεν φαίνονταν ονόματα.', { n });
            if (!rows.length && !n) list.innerHTML = `<li class="muted">${tr('Καμία αντίδραση ακόμη.')}</li>`;
        } catch (e) {
            if (el.isConnected) list.insertAdjacentHTML('beforeend', `<li class="error">${esc(e.message)}</li>`);
        } finally {
            more.disabled = false;
        }
    };
    more.addEventListener('click', page);
    page();
}

/** Sends a public post's web page with the phone's share sheet, or copies its link. Answers what to say, or ''. */
export async function sharePost(p) {
    const url = p.web_url;
    try {
        if (Share) { await Share.share({ title: 'CITYROVA', url, dialogTitle: tr('Κοινοποίηση ανάρτησης') }); return ''; }
        if (navigator.share) { await navigator.share({ title: 'CITYROVA', url }); return ''; }
    } catch (e) {
        if (/cancel|abort/i.test(e?.message || e?.name || '')) return '';
        throw e;
    }
    await navigator.clipboard?.writeText(url);
    return tr('Το link της ανάρτησης αντιγράφηκε.');
}

/** The share button of a post's "⋯" sheet; nothing for a post without a web page. */
export const shareRow = (p) => (p.web_url ? `<button class="button" data-share-post>📤 ${tr('Κοινοποίηση')}</button>` : '');

export function bindShareRow(el, p) {
    el.querySelector('[data-share-post]')?.addEventListener('click', async (ev) => {
        const out = el.querySelector('[data-err]');
        ev.currentTarget.disabled = true;
        const btn = ev.currentTarget;
        try {
            const said = await sharePost(p);
            if (!said) return el.remove();
            out.className = 'small';
            out.textContent = said;
        } catch (e) {
            out.textContent = e.message;
        }
        btn.disabled = false;
    });
}

// ====================================================================== naming someone while writing

/**
 * Suggests people while "@" is typed in a text box: Walking Buddies, people of the same clubs, and those already in
 * the conversation under a post. Only for them does the name become a link and a notification.
 */
export function suggestPeople(area, postId = null) {
    const box = document.createElement('div');
    box.className = 'suggest';
    box.hidden = true;
    box.setAttribute('role', 'listbox');
    box.setAttribute('aria-label', tr('Ποιον αναφέρεις'));
    box.id = 'suggest-' + (area.id || area.name);
    area.setAttribute('aria-autocomplete', 'list');
    area.setAttribute('aria-controls', box.id);
    const heard = document.createElement('span');
    heard.className = 'visually-hidden';
    heard.setAttribute('role', 'status');
    area.after(box, heard);
    let timer = null, asked = null;
    const typed = () => area.value.slice(0, area.selectionStart).match(/(?:^|[^\w@.])@([\p{L}0-9._]{0,30})$/u);
    const close = () => { clearTimeout(timer); box.hidden = true; asked = null; heard.textContent = ''; };
    const look = async () => {
        const m = typed();
        if (!m) return close();
        const q = m[1];
        asked = q;
        let people = [];
        try {
            people = (await api('/mentions/suggest?q=' + encodeURIComponent(q) + (postId ? '&post_id=' + postId : ''))).data;
        } catch { /* writing goes on without suggestions */ }
        if (asked !== q || !area.isConnected) return;
        box.innerHTML = people.map((u) => `<button type="button" role="option" data-pick="${esc(u.username)}">${avatar(u, 'mini-avatar')}<span><strong>${esc(name(u))}</strong> <span class="muted small">@${esc(u.username)}</span></span></button>`).join('');
        box.hidden = !people.length;
        heard.textContent = !people.length ? '' : people.length === 1 ? tr('1 πρόταση') : tr('{n} προτάσεις', { n: people.length });
        box.querySelectorAll('[data-pick]').forEach((b) => b.addEventListener('click', () => {
            const m = typed();
            if (!m) return close();
            const at = area.selectionStart, from = at - m[1].length;
            area.value = area.value.slice(0, from) + b.dataset.pick + ' ' + area.value.slice(at).replace(/^ /, '');
            area.focus();
            area.selectionStart = area.selectionEnd = from + b.dataset.pick.length + 1;
            close();
            area.dispatchEvent(new Event('input', { bubbles: true }));
        }));
    };
    area.addEventListener('input', () => {
        clearTimeout(timer);
        if (typed()) timer = setTimeout(look, 200);
        else close();
    });
    // A tap on a name must not take the focus (and the keyboard) away from the text.
    box.addEventListener('mousedown', (e) => e.preventDefault());
    const left = () => setTimeout(() => { if (document.activeElement !== area && !box.contains(document.activeElement)) close(); }, 200);
    area.addEventListener('blur', left);
    box.addEventListener('focusout', left);
    // With a keyboard: ↓ goes into the names, Escape puts them away.
    const keys = (e) => {
        if (box.hidden) return;
        const all = [...box.querySelectorAll('[data-pick]')], i = all.indexOf(document.activeElement);
        if (e.key === 'ArrowDown') all[Math.min(i + 1, all.length - 1)].focus();
        else if (e.key === 'ArrowUp' && i >= 0) (all[i - 1] || area).focus();
        else if (e.key === 'Escape') { area.focus(); close(); }
        else return;
        e.preventDefault();
        e.stopPropagation();
    };
    area.addEventListener('keydown', keys);
    box.addEventListener('keydown', keys);
}

/** Opens a person's profile from any name in root; mine opens my Profile. */
export function bindPeople(root) {
    root.querySelectorAll('[data-person]').forEach((b) => b.addEventListener('click', (e) => {
        e.stopPropagation();
        show('user', Number(b.dataset.person));
    }));
}
