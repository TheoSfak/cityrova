// The comments under a post: threads of one level. A reply to a reply joins the same thread and names who it
// answers; a thread's replies open on a tap. A heart on a comment is the only reaction to it.
// Shares app.js's helpers; only functions are used from it at run time, so the import cycle is safe.

import { tr } from './i18n.js';
import { app, api, esc, name, ago, show, goBack } from './app.js';
import { confirmSheet } from './leave.js';
import { reportSheet } from './social.js';
import { textHtml, bindPeople, suggestPeople } from './postparts.js';

const repliesLabel = (n) => (n === 1 ? tr('Δες 1 απάντηση') : tr('Δες {n} απαντήσεις', { n }));

const hearts = (c) => `<button type="button" class="linkish small comment__heart" data-heart aria-pressed="${!!c.my_heart}" aria-label="${c.my_heart ? tr('Πάρε πίσω την καρδιά') : tr('Δώσε καρδιά')}${c.heart_count ? ', ' + c.heart_count : ''}">${c.my_heart ? '♥' : '♡'}${c.heart_count ? ' ' + c.heart_count : ''}</button>`;

/** One comment, without its replies. */
function commentHtml(c, me) {
    if (c.gone) return `<p class="muted small comment__gone">${tr('Αυτό το σχόλιο δεν είναι πια διαθέσιμο.')}</p>`;
    return `<div class="comment__head"><button type="button" class="linkish" data-author="${c.author.id}">${esc(name(c.author))}</button>
            <span class="muted small">${esc(ago(c.created_at))}${c.edited_at ? ' · ' + tr('επεξεργάστηκε') : ''}</span></div>
        <p class="comment__body">${textHtml(c.body, c.mentions)}</p>
        <div class="comment__tools">
            ${hearts(c)}
            <button type="button" class="linkish small" data-reply>${tr('Απάντηση')}</button>
            ${c.can_edit ? `<button type="button" class="linkish small" data-edit>${tr('Αλλαγή')}</button>` : ''}
            ${c.can_delete ? `<button type="button" class="linkish small" data-del>${tr('Διαγραφή')}</button>` : ''}
            ${c.author.id !== me ? `<button type="button" class="linkish small" data-report>${tr('Αναφορά')}</button>` : ''}
        </div>`;
}

/** Fills #comments of the post screen and wires its form. onCount() runs when the number of comments changed. */
export async function loadThreads(p, me, onCount) {
    const list = app.querySelector('#comments');
    const olderRow = app.querySelector('[data-older]').parentElement;
    const title = app.querySelector('#comments-title');
    const err = app.querySelector('#comment-err');
    let cursor = null;
    let count = p.comment_count;
    const setTitle = () => { title.textContent = count ? tr('Σχόλια ({n})', { n: count }) : tr('Σχόλια'); };
    const counted = (by) => { count = Math.max(0, count + by); p.comment_count = count; setTitle(); onCount?.(); };
    const empty = () => { if (!list.querySelector('[data-comment]')) list.innerHTML = `<li class="muted" data-empty>${tr('Κανένα σχόλιο ακόμη. Γράψε το πρώτο.')}</li>`; };
    const said = (x) => { err.textContent = Object.values(x.fields || {})[0] || x.message; };

    /** A comment as a row. root: the thread it belongs to when it is a reply, else null (then it has its own). */
    const row = (c, root = null) => {
        const li = document.createElement('li');
        li.dataset.comment = c.id;
        li.innerHTML = `<div data-body>${commentHtml(c, me)}</div>${root ? '' : `<button type="button" class="linkish small comment__more" data-replies ${c.reply_count ? '' : 'hidden'}>${repliesLabel(c.reply_count || 0)}</button>
            <ul class="comments comments--replies" data-thread hidden></ul>`}`;
        const body = li.querySelector('[data-body]');
        const thread = root || { c, li, opened: false };
        const redraw = () => { body.innerHTML = commentHtml(c, me); wire(); };
        const wire = () => {
            bindPeople(body);
            body.querySelector('[data-author]')?.addEventListener('click', () => { if (c.author.id !== me) show('user', c.author.id); });
            body.querySelector('[data-heart]')?.addEventListener('click', async (e) => {
                e.currentTarget.disabled = true;
                try {
                    const r = (await api('/comments/' + c.id + '/heart', { method: c.my_heart ? 'DELETE' : 'PUT' })).data;
                    Object.assign(c, { my_heart: r.my_heart, heart_count: r.heart_count });
                } catch (x) { said(x); }
                redraw();
            });
            body.querySelector('[data-reply]')?.addEventListener('click', () => replyForm(thread, c, root !== null));
            body.querySelector('[data-edit]')?.addEventListener('click', () => editForm(c, body, redraw));
            body.querySelector('[data-report]')?.addEventListener('click', () => reportSheet('comment', c.id, { user: c.author, onBlocked: () => goBack('home') }));
            body.querySelector('[data-del]')?.addEventListener('click', async (e) => {
                const btn = e.currentTarget;
                if (!(await confirmSheet({ title: tr('Να διαγραφεί το σχόλιο;'), yes: tr('Διαγραφή'), danger: true }))) return;
                btn.disabled = true;
                try {
                    await api('/comments/' + c.id, { method: 'DELETE' });
                } catch (x) { btn.disabled = false; said(x); return; }
                if (root) root.c.reply_count = Math.max(0, root.c.reply_count - 1);
                if (!root && c.reply_count) {
                    // The answers stay, below an empty place.
                    c.gone = true;
                    redraw();
                } else {
                    li.remove();
                    if (root?.c.gone && !root.c.reply_count) root.li.remove();
                }
                counted(-1);
                empty();
            });
        };
        wire();
        li.querySelector('[data-replies]')?.addEventListener('click', () => openThread(thread));
        return li;
    };

    /** Shows a thread's replies, all of them (50 a call). Answers whether they are there. */
    const openThread = (t) => (t.opened ? Promise.resolve(true) : (t.loading ??= fillThread(t).finally(() => { t.loading = null; })));
    const fillThread = async (t) => {
        const btn = t.li.querySelector('[data-replies]'), ul = t.li.querySelector('[data-thread]');
        btn.disabled = true;
        try {
            const all = [];
            let next = null;
            do {
                const r = await api('/comments/' + t.c.id + '/replies' + (next ? '?cursor=' + encodeURIComponent(next) : ''));
                all.push(...r.data);
                next = r.meta?.next_cursor || null;
            } while (next && all.length < 500);
            if (!list.isConnected) return false;
            ul.replaceChildren(...all.map((c) => row(c, t)));
            ul.hidden = false;
            btn.hidden = true;
            t.opened = true;
        } catch (x) {
            said(x);
        }
        btn.disabled = false;
        return t.opened;
    };

    /** A small form at the end of a thread. A reply to a reply starts with the name it answers. */
    const replyForm = async (t, to, toReply) => {
        if (t.c.reply_count && !(await openThread(t))) return;
        list.querySelector('.comment-form--reply')?.remove();
        const f = document.createElement('form');
        f.className = 'comment-form comment-form--edit comment-form--reply';
        f.noValidate = true;
        f.innerHTML = `<label class="visually-hidden" for="reply-body">${tr('Απάντηση')}</label>
            <div><textarea id="reply-body" name="body" maxlength="1000" rows="2" placeholder="${tr('Απάντηση στον/στην {name}…', { name: esc(name(to.author)) })}"></textarea></div>
            <div class="comment-form__actions"><button type="submit" class="button button--route">${tr('Αποστολή')}</button>
            <button type="button" class="linkish small" data-cancel>${tr('Άκυρο')}</button></div>`;
        if (toReply && to.author.id !== me && to.author.username) f.body.value = '@' + to.author.username + ' ';
        t.li.append(f);
        suggestPeople(f.body, p.id);
        f.body.focus();
        f.scrollIntoView({ block: 'nearest' });
        f.querySelector('[data-cancel]').addEventListener('click', () => f.remove());
        f.addEventListener('submit', async (e) => {
            e.preventDefault();
            const body = f.body.value.trim();
            if (!body) return;
            const send = f.querySelector('[type=submit]');
            send.disabled = true;
            err.textContent = '';
            try {
                const c = (await api('/posts/' + p.id + '/comments', { method: 'POST', body: { body, parent_comment_id: to.id } })).data;
                const ul = t.li.querySelector('[data-thread]');
                t.opened = true;
                t.c.reply_count = (t.c.reply_count || 0) + 1;
                ul.hidden = false;
                ul.append(row(c, t));
                f.remove();
                counted(1);
            } catch (x) {
                send.disabled = false;
                said(x);
            }
        });
    };

    const editForm = (c, body, redraw) => {
        const f = document.createElement('form');
        f.className = 'comment-form comment-form--edit';
        f.noValidate = true;
        f.innerHTML = `<label class="visually-hidden" for="ce-${c.id}">${tr('Αλλαγή σχολίου')}</label>
            <div><textarea id="ce-${c.id}" name="body" maxlength="1000" rows="2"></textarea></div>
            <div class="comment-form__actions"><button type="submit" class="button button--route">${tr('Αποθήκευση')}</button>
            <button type="button" class="linkish small" data-cancel>${tr('Άκυρο')}</button></div>`;
        f.body.value = c.body;
        body.replaceChildren(f);
        suggestPeople(f.body, p.id);
        f.body.focus();
        f.querySelector('[data-cancel]').addEventListener('click', redraw);
        f.addEventListener('submit', async (e) => {
            e.preventDefault();
            const text = f.body.value.trim();
            if (!text) { err.textContent = tr('Γράψε ένα σχόλιο'); return; }
            const save = f.querySelector('[type=submit]');
            save.disabled = true;
            err.textContent = '';
            try {
                const { reply_count: replies } = c;
                Object.assign(c, (await api('/comments/' + c.id, { method: 'PATCH', body: { body: text } })).data, { reply_count: replies });
                redraw();
            } catch (x) {
                save.disabled = false;
                said(x);
            }
        });
    };

    // The server gives newest first; each page is shown oldest to newest, older pages above.
    const older = app.querySelector('[data-older]');
    const page = async () => {
        older.disabled = true;
        try {
            const r = await api('/posts/' + p.id + '/comments?threads=1&limit=20' + (cursor ? '&cursor=' + encodeURIComponent(cursor) : ''));
            if (!list.isConnected) return;
            list.querySelector(':scope > .muted:not([data-comment])')?.remove();
            list.prepend(...r.data.slice().reverse().map((c) => row(c)));
            cursor = r.meta?.next_cursor || null;
            olderRow.hidden = !cursor;
            empty();
        } catch (x) {
            if (!list.isConnected) return;
            list.querySelector(':scope > .muted:not([data-comment])')?.remove();
            olderRow.hidden = false; // tapping it asks again
            err.textContent = x.message;
        } finally {
            older.disabled = false;
        }
    };
    older.addEventListener('click', page);
    setTitle();

    const form = app.querySelector('#comment-form');
    suggestPeople(form.body, p.id);
    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const body = form.body.value.trim();
        if (!body) return;
        const btn = form.querySelector('[type=submit]');
        btn.disabled = true;
        err.textContent = '';
        try {
            const r = await api('/posts/' + p.id + '/comments', { method: 'POST', body: { body } });
            list.querySelector('[data-empty]')?.remove();
            list.append(row({ reply_count: 0, ...r.data }));
            form.body.value = '';
            counted(1);
        } catch (x) {
            said(x);
        } finally {
            btn.disabled = false;
        }
    });
    await page();
}
