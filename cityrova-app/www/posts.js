// Phase 9 step 4: posts. Reactions, save and the "⋯" menu on every post card; the post screen with all photos,
// the shared co-walk album and comments; writing, editing and deleting your own posts; the Saved list.
// Shares app.js's helpers; only functions are used from it at run time, so the import cycle is safe.

import { tr } from './i18n.js';
import { app, api, esc, name, ago, show, goBack, onLeave, isCurrent, postCard, drawPostMaps, fieldErrors, mediaUrl } from './app.js';
import { postMenu, reportSheet, myId } from './social.js';
import { mediaReady } from './profile.js';

const backButton = `<button class="back" data-back>${tr('‹ Πίσω')}</button>`;
const back = (fallback) => app.querySelector('[data-back]')?.addEventListener('click', () => goBack(fallback));

export const POST_VISIBILITY = {
    public: tr('Όλοι'),
    followers: tr('Όσοι με ακολουθούν'),
    buddies: tr('Μόνο οι Walking Buddies μου'),
    private: tr('Μόνο εγώ'),
};

/** A sheet over the screen; returns it. Closed by a tap outside or on [data-close]. */
function sheet(html) {
    document.querySelector('.sheet')?.remove();
    const el = document.createElement('div');
    el.className = 'sheet';
    el.innerHTML = `<div class="sheet__body" role="dialog">${html}</div>`;
    document.body.append(el);
    el.addEventListener('click', (e) => { if (e.target === el || e.target.closest('[data-close]')) el.remove(); });
    onLeave(() => el.remove());
    return el;
}

/** Every photo of a post, in the order shown: moments of the walk, then the post's own photos. */
export function postPhotos(p) {
    return [...(p.walk?.moments || []).map((m) => m.photo).filter(Boolean), ...p.media].filter((m) => m?.thumb_url);
}

function lightbox(photo) {
    const el = sheet(`<img class="lightbox" src="${esc(mediaUrl(photo.url || photo.thumb_url))}" alt="">
        <div class="row"><button class="button button--quiet" type="button" data-close>${tr('Κλείσιμο')}</button></div>`);
    el.classList.add('sheet--photo');
}

/**
 * Wires the post cards in box: author, photos, reactions, comments, save and "⋯".
 * posts: the posts shown. opts.onGone(post) runs when a post leaves the list (deleted, or its author blocked).
 * opts.full: the card is the post screen's (all photos, no "open" taps).
 */
export function bindPosts(box, posts, opts = {}) {
    box.querySelectorAll('article[data-post-id]:not([data-bound])').forEach((card) => {
        const p = posts.find((x) => x.id === Number(card.dataset.postId));
        if (p) bindCard(card, p, opts);
    });
}

function redraw(card, p, opts) {
    const fresh = document.createElement('div');
    fresh.innerHTML = postCard(p, opts);
    const next = fresh.firstElementChild;
    card.replaceWith(next);
    drawPostMaps(next.parentElement, [p]);
    bindCard(next, p, opts);
    return next;
}

function bindCard(card, p, opts) {
    card.dataset.bound = '1';
    const err = (message) => {
        card.querySelector('.post__err')?.remove();
        card.insertAdjacentHTML('beforeend', `<p class="error small post__err" role="alert">${esc(message)}</p>`);
    };
    card.querySelector('[data-author]')?.addEventListener('click', () => {
        if (!p.is_mine) show('user', p.author.id);
    });
    // The people who walked together (a co-walk post): my own name opens my Profile.
    card.querySelectorAll('[data-person]').forEach((b) => b.addEventListener('click', () => show('user', Number(b.dataset.person))));
    // An invitation post opens its group walk; a club post's club name opens the club.
    card.querySelector('[data-event-of]')?.addEventListener('click', () => show('event', p.walk_event.id));
    card.querySelector('[data-club-of]')?.addEventListener('click', () => show('club', p.club.id));
    if (!opts.full) {
        card.querySelectorAll('[data-open]').forEach((el) => el.addEventListener('click', () => show('post', p.id)));
    }
    const photos = postPhotos(p);
    card.querySelectorAll('[data-photo]').forEach((img) => img.addEventListener('click', () => {
        if (opts.full) lightbox(photos[Number(img.dataset.photo)]);
        else show('post', p.id);
    }));
    card.querySelectorAll('[data-react]').forEach((b) => b.addEventListener('click', async () => {
        const type = b.dataset.react;
        card.querySelectorAll('[data-react]').forEach((x) => { x.disabled = true; });
        try {
            const r = await api('/posts/' + p.id + '/reaction', p.my_reaction === type ? { method: 'DELETE' } : { method: 'PUT', body: { type } });
            Object.assign(p, r.data);
            redraw(card, p, opts);
        } catch (e) {
            card.querySelectorAll('[data-react]').forEach((x) => { x.disabled = false; });
            err(e.message);
        }
    }));
    card.querySelector('[data-comments]')?.addEventListener('click', () => {
        if (opts.full) document.querySelector('#comment-body')?.focus();
        else show('post', p.id);
    });
    card.querySelector('[data-save]')?.addEventListener('click', async (e) => {
        e.currentTarget.disabled = true;
        try {
            await api('/posts/' + p.id + '/save', { method: p.saved ? 'DELETE' : 'POST' });
            p.saved = !p.saved;
            redraw(card, p, opts);
        } catch (x) {
            e.currentTarget.disabled = false;
            err(x.message);
        }
    });
    card.querySelector('[data-more]')?.addEventListener('click', () => {
        if (p.is_mine) ownPostMenu(p, opts);
        else postMenu(p, () => opts.onGone?.(p));
    });
    // The shared album: the person who added a photo, or the post's owner, can take it out (post screen only).
    card.querySelectorAll('[data-unphoto]').forEach((b) => b.addEventListener('click', async () => {
        if (!confirm(tr('Να αφαιρεθεί η φωτογραφία; Διαγράφεται οριστικά.'))) return;
        b.disabled = true;
        try {
            await api('/posts/' + p.id + '/album/' + b.dataset.unphoto, { method: 'DELETE' });
            p.media = p.media.filter((m) => m.id !== Number(b.dataset.unphoto));
            redraw(card, p, opts);
            if (opts.full) renderAlbumTools(p, opts);
        } catch (x) {
            b.disabled = false;
            err(x.message);
        }
    }));
}

/** "⋯" on my own post: edit or delete. */
function ownPostMenu(p, opts) {
    const el = sheet(`<h2>${tr('Η ανάρτησή σου')}</h2>
        <p class="error" role="alert" data-err></p>
        <div class="stack-buttons">
            <button class="button" data-edit>${tr('Επεξεργασία ανάρτησης')}</button>
            <button class="button button--danger" data-delete>${tr('Διαγραφή ανάρτησης')}</button>
            <button class="button button--quiet" data-close>${tr('Άκυρο')}</button>
        </div>`);
    el.querySelector('[data-edit]').addEventListener('click', () => { el.remove(); show('compose', { edit: p }); });
    el.querySelector('[data-delete]').addEventListener('click', async (ev) => {
        if (!confirm(tr('Να διαγραφεί η ανάρτηση; Χάνονται και οι φωτογραφίες, οι αντιδράσεις και τα σχόλιά της.'))) return;
        ev.target.disabled = true;
        try {
            await api('/posts/' + p.id, { method: 'DELETE' });
            el.remove();
            opts.onGone?.(p);
        } catch (x) {
            el.querySelector('[data-err]').textContent = x.message;
            ev.target.disabled = false;
        }
    });
}

// ====================================================================== post screen

export async function viewPost(id) {
    app.innerHTML = `${backButton}<p class="muted" style="margin-top:1rem">${tr('Φόρτωση…')}</p>`;
    back('home');
    let p, me;
    try {
        [p, me] = await Promise.all([api('/posts/' + id).then((r) => r.data), myId()]);
    } catch (e) {
        if (isCurrent('post')) app.innerHTML = `${backButton}<p class="error" style="margin-top:1rem">${esc(e.message)}</p>`;
        back('home');
        return;
    }
    if (!isCurrent('post')) return;
    const opts = { full: true, me, onGone: () => goBack('home') };
    app.innerHTML = `${backButton}
        <div id="post" style="margin-top:0.5rem">${postCard(p, opts)}</div>
        <div id="album"></div>
        <h2 class="section-title" id="comments-title">${tr('Σχόλια')}</h2>
        <div class="row" hidden><button class="button button--quiet" type="button" data-older>${tr('Παλαιότερα σχόλια')}</button></div>
        <ul class="comments" id="comments"><li class="muted">${tr('Φόρτωση…')}</li></ul>
        <form id="comment-form" class="comment-form" novalidate>
            <label class="visually-hidden" for="comment-body">${tr('Γράψε ένα σχόλιο')}</label>
            <textarea id="comment-body" name="body" maxlength="1000" rows="2" placeholder="${tr('Γράψε ένα σχόλιο…')}"></textarea>
            <button class="button button--route" type="submit">${tr('Αποστολή')}</button>
        </form>
        <p class="error" id="comment-err" role="alert"></p>`;
    back('home');
    const box = app.querySelector('#post');
    drawPostMaps(box, [p]);
    bindPosts(box, [p], opts);
    renderAlbumTools(p, opts);
    // The card's comment count follows what happens below it.
    loadComments(p, me, () => redraw(app.querySelector('#post article'), p, opts));
}

/** Owner and confirmed companions of a co-walk add their own photos to its album. */
function renderAlbumTools(p, opts) {
    const box = app.querySelector('#album');
    if (!p.walk?.can_add_photos) return;
    const mine = p.media.filter((m) => (m.added_by ?? p.author.id) === opts.me).length;
    box.innerHTML = `<div class="album-add">
        <p class="small"><strong>${tr('Κοινό άλμπουμ')}</strong> · ${tr('Όσοι περπάτησαν μαζί προσθέτουν τις δικές τους φωτογραφίες. Τις βλέπουν όσοι βλέπουν την ανάρτηση.')}</p>
        <label class="button button--quiet"><input type="file" accept="image/*" multiple class="visually-hidden" data-album>${tr('📷 Πρόσθεσε φωτογραφίες')}</label>
        <p class="muted small">${tr('{n} από {max} δικές σου φωτογραφίες.', { n: mine, max: p.walk.album_limit })}</p>
        <p class="small" role="status" data-album-out></p>
    </div>`;
    const input = box.querySelector('[data-album]');
    const out = box.querySelector('[data-album-out]');
    input.addEventListener('change', async () => {
        const files = [...input.files].slice(0, 10);
        if (!files.length) return;
        input.disabled = true;
        out.className = 'small';
        try {
            const ids = await uploadPhotos(files, (i) => { out.textContent = tr('Ανέβασμα {i} από {n}…', { i, n: files.length }); });
            const r = await api('/posts/' + p.id + '/album', { method: 'POST', body: { media_ids: ids } });
            if (!isCurrent('post')) return;
            Object.assign(p, r.data);
            const card = app.querySelector('#post article');
            redraw(card, p, opts);
            renderAlbumTools(p, opts);
        } catch (e) {
            out.className = 'small error';
            out.textContent = Object.values(e.fields || {})[0] || e.message;
            input.disabled = false;
        }
    });
}

function commentItem(c, me) {
    return `<li data-comment="${c.id}">
        <div class="comment__head"><button type="button" class="linkish" data-author="${c.author.id}">${esc(name(c.author))}</button>
            <span class="muted small">${esc(ago(c.created_at))}${c.edited_at ? ' · ' + tr('επεξεργάστηκε') : ''}</span></div>
        <p class="comment__body">${esc(c.body)}</p>
        <div class="comment__tools">
            ${c.can_edit ? `<button type="button" class="linkish small" data-edit>${tr('Αλλαγή')}</button>` : ''}
            ${c.can_delete ? `<button type="button" class="linkish small" data-del>${tr('Διαγραφή')}</button>` : ''}
            ${c.author.id !== me ? `<button type="button" class="linkish small" data-report>${tr('Αναφορά')}</button>` : ''}
        </div>
    </li>`;
}

async function loadComments(p, me, onCount) {
    const list = app.querySelector('#comments');
    const olderRow = app.querySelector('[data-older]').parentElement;
    const title = app.querySelector('#comments-title');
    const err = app.querySelector('#comment-err');
    let cursor = null;
    let count = p.comment_count;
    const setTitle = () => { title.textContent = count ? tr('Σχόλια ({n})', { n: count }) : tr('Σχόλια'); };
    const counted = () => { p.comment_count = count; setTitle(); onCount?.(); };
    const empty = () => { if (!list.querySelector('[data-comment]')) list.innerHTML = `<li class="muted" data-empty>${tr('Κανένα σχόλιο ακόμη. Γράψε το πρώτο.')}</li>`; };
    const bind = (root) => {
        root.querySelectorAll('[data-author]').forEach((b) => b.addEventListener('click', () => {
            if (Number(b.dataset.author) !== me) show('user', Number(b.dataset.author));
        }));
        root.querySelectorAll('[data-del]').forEach((b) => b.addEventListener('click', async () => {
            if (!confirm(tr('Να διαγραφεί το σχόλιο;'))) return;
            const li = b.closest('[data-comment]');
            b.disabled = true;
            try {
                await api('/comments/' + li.dataset.comment, { method: 'DELETE' });
                li.remove();
                count = Math.max(0, count - 1);
                counted();
                empty();
            } catch (x) {
                b.disabled = false;
                err.textContent = x.message;
            }
        }));
        root.querySelectorAll('[data-edit]').forEach((b) => b.addEventListener('click', () => {
            const li = b.closest('[data-comment]');
            if (li.querySelector('form')) return;
            const body = li.querySelector('.comment__body');
            const tools = li.querySelector('.comment__tools');
            const f = document.createElement('form');
            f.className = 'comment-form comment-form--edit';
            f.noValidate = true;
            f.innerHTML = `<label class="visually-hidden" for="ce-${li.dataset.comment}">${tr('Αλλαγή σχολίου')}</label>
                <textarea id="ce-${li.dataset.comment}" name="body" maxlength="1000" rows="2"></textarea>
                <div class="comment-form__actions"><button type="submit" class="button button--route">${tr('Αποθήκευση')}</button>
                <button type="button" class="linkish small" data-cancel>${tr('Άκυρο')}</button></div>`;
            f.body.value = body.textContent;
            body.hidden = true;
            tools.hidden = true;
            body.after(f);
            f.body.focus();
            const close = () => { f.remove(); body.hidden = false; tools.hidden = false; };
            f.querySelector('[data-cancel]').addEventListener('click', close);
            f.addEventListener('submit', async (e) => {
                e.preventDefault();
                const text = f.body.value.trim();
                if (!text) { err.textContent = tr('Γράψε ένα σχόλιο'); return; }
                const save = f.querySelector('[type=submit]');
                save.disabled = true;
                err.textContent = '';
                try {
                    const r = await api('/comments/' + li.dataset.comment, { method: 'PATCH', body: { body: text } });
                    const holder = document.createElement('ul');
                    holder.innerHTML = commentItem(r.data, me);
                    bind(holder);
                    li.replaceWith(...holder.children);
                } catch (x) {
                    save.disabled = false;
                    err.textContent = Object.values(x.fields || {})[0] || x.message;
                }
            });
        }));
        root.querySelectorAll('[data-report]').forEach((b) => b.addEventListener('click', () => {
            const li = b.closest('[data-comment]');
            const author = { id: Number(li.querySelector('[data-author]').dataset.author), display_name: li.querySelector('[data-author]').textContent };
            reportSheet('comment', Number(li.dataset.comment), { user: author, onBlocked: () => goBack('home') });
        }));
    };
    // The server gives newest first; each page is shown oldest to newest, older pages above.
    const page = async () => {
        try {
            const r = await api('/posts/' + p.id + '/comments?limit=30' + (cursor ? '&cursor=' + encodeURIComponent(cursor) : ''));
            if (!list.isConnected) return;
            list.querySelector('.muted:not([data-comment])')?.remove();
            const holder = document.createElement('ul');
            holder.innerHTML = r.data.slice().reverse().map((c) => commentItem(c, me)).join('');
            bind(holder);
            list.prepend(...holder.children);
            cursor = r.meta?.next_cursor || null;
            olderRow.hidden = !cursor;
            empty();
        } catch (x) {
            err.textContent = x.message;
        }
    };
    app.querySelector('[data-older]').addEventListener('click', page);
    setTitle();
    await page();

    const form = app.querySelector('#comment-form');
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
            const holder = document.createElement('ul');
            holder.innerHTML = commentItem(r.data, me);
            bind(holder);
            list.append(...holder.children);
            form.body.value = '';
            count += 1;
            counted();
        } catch (x) {
            err.textContent = Object.values(x.fields || {})[0] || x.message;
        } finally {
            btn.disabled = false;
        }
    });
}

// ====================================================================== write and edit

/** Uploads photos one after another (purpose "post") and waits for them to be processed; returns their ids. */
async function uploadPhotos(files, onEach) {
    const ids = [];
    for (const [i, f] of files.entries()) {
        onEach?.(i + 1);
        const up = new FormData();
        up.append('purpose', 'post');
        up.append('file', f);
        ids.push((await api('/media', { method: 'POST', body: up })).data.id);
    }
    for (const id of ids) await mediaReady(id);
    return ids;
}

/** arg: { edit: post } to edit one of mine; { club: { id, name, staff } } for a post in a club; otherwise a new post. */
export async function viewCompose(arg = {}) {
    const edit = arg.edit || null;
    const club = edit ? edit.club : arg.club || null;
    const title = edit ? tr('Επεξεργασία ανάρτησης') : tr('Νέα ανάρτηση');
    app.innerHTML = `${backButton}
        <h1>${title}</h1>
        <form id="compose" class="stack-form" novalidate>
            <label>${tr('Κείμενο')} <textarea name="text" maxlength="2000" rows="5" placeholder="${tr('Πώς ήταν η βόλτα σου;')}">${esc(edit?.text || '')}</textarea></label>
            <small class="field-hint" id="count"></small>
            ${edit ? (edit.media.length ? `<p class="muted small">${tr('Οι φωτογραφίες μιας ανάρτησης δεν αλλάζουν. Για άλλες φωτογραφίες, κάνε νέα ανάρτηση.')}</p>` : '')
            : `<label class="photo-pick"><input type="file" name="photos" accept="image/*" multiple><span>${tr('📷 Φωτογραφίες (έως 10, προαιρετικά)')}</span></label>
               <div class="thumbs thumbs--pick" id="picked"></div>
               <p class="muted small">${tr('Αφαιρούμε την τοποθεσία και τα στοιχεία της κάμερας από κάθε φωτογραφία.')}</p>`}
            ${club && !edit && arg.club.staff ? `<label class="switch"><input type="checkbox" name="announcement"> <span>${tr('Ανακοίνωση του club')}</span></label>` : ''}
            ${club ? `<p class="muted small">${tr('Ανάρτηση στο club {name}: τη βλέπουν τα μέλη του.', { name: esc(club.name) })}</p>`
            : `<label>${tr('Ποιος τη βλέπει')} <select name="visibility">${Object.entries(POST_VISIBILITY).map(([v, t]) => `<option value="${v}">${t}</option>`).join('')}</select></label>`}
            <p class="error" id="err" role="alert"></p>
            <div class="row"><button class="button button--route" type="submit">${edit ? tr('Αποθήκευση') : tr('Δημοσίευση')}</button></div>
        </form>`;
    back(club ? 'discover' : 'home');
    const form = app.querySelector('#compose');
    const err = app.querySelector('#err');
    const count = app.querySelector('#count');
    const counter = () => { count.textContent = tr('{n} από 2000', { n: form.text.value.length }); };
    form.text.addEventListener('input', () => { counter(); err.textContent = ''; });
    counter();
    if (form.visibility) {
        if (edit) form.visibility.value = edit.visibility;
        else api('/profile/me').then((r) => { if (form.isConnected) form.visibility.value = r.data.privacy?.default_post_visibility || 'followers'; }).catch(() => {});
    }

    // Chosen photos, each with a preview and ×; the input can be used again to add more.
    const files = [];
    const urls = new Map();
    const picked = app.querySelector('#picked');
    const drawPicked = () => {
        picked.innerHTML = files.map((f, i) => `<span class="pick"><img src="${esc(urls.get(f))}" alt="">
            <button type="button" data-drop="${i}" aria-label="${tr('Αφαίρεση φωτογραφίας')}">×</button></span>`).join('');
        picked.querySelectorAll('[data-drop]').forEach((b) => b.addEventListener('click', () => {
            const [f] = files.splice(Number(b.dataset.drop), 1);
            URL.revokeObjectURL(urls.get(f));
            urls.delete(f);
            drawPicked();
        }));
    };
    form.photos?.addEventListener('change', () => {
        let dropped = 0;
        for (const f of form.photos.files) {
            if (files.length >= 10) { dropped += 1; continue; }
            files.push(f);
            urls.set(f, URL.createObjectURL(f));
        }
        form.photos.value = '';
        err.textContent = dropped ? tr('Έως 10 φωτογραφίες σε μια ανάρτηση.') : '';
        drawPicked();
    });
    onLeave(() => urls.forEach((u) => URL.revokeObjectURL(u)));

    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        err.textContent = '';
        fieldErrors(form, {});
        const text = form.text.value.trim();
        if (!text && !files.length && !edit?.media.length) {
            err.textContent = tr('Γράψε κάτι ή διάλεξε μια φωτογραφία.');
            return;
        }
        const btn = form.querySelector('[type=submit]');
        btn.disabled = true;
        try {
            const body = { text: text || null };
            if (form.visibility) body.visibility = form.visibility.value;
            if (club && !edit) {
                body.club_id = club.id;
                if (form.announcement?.checked) body.post_type = 'club_announcement';
            }
            if (edit) {
                await api('/posts/' + edit.id, { method: 'PATCH', body });
            } else {
                if (files.length) body.media_ids = await uploadPhotos(files, (i) => { btn.textContent = tr('Ανέβασμα {i} από {n}…', { i, n: files.length }); });
                btn.textContent = tr('Δημοσίευση…');
                await api('/posts', { method: 'POST', body });
            }
            if (isCurrent('compose')) goBack('home');
        } catch (x) {
            btn.disabled = false;
            btn.textContent = edit ? tr('Αποθήκευση') : tr('Δημοσίευση');
            if (!fieldErrors(form, x.fields)) err.textContent = Object.values(x.fields || {})[0] || x.message;
        }
    });
}

// ====================================================================== saved

export async function viewSaved() {
    app.innerHTML = `${backButton}
        <h1>${tr('Αποθηκευμένα')}</h1>
        <p class="muted small">${tr('Αναρτήσεις που κράτησες για αργότερα. Μόνο εσύ βλέπεις τι αποθήκευσες.')}</p>
        <div id="saved" class="feed" style="margin-top:1rem"><p class="muted">${tr('Φόρτωση…')}</p></div>
        <div class="row" hidden><button class="button button--quiet" type="button" data-more-posts>${tr('Περισσότερες')}</button></div>`;
    back('profile');
    const box = app.querySelector('#saved');
    const more = app.querySelector('[data-more-posts]');
    const posts = [];
    let cursor = null;
    const opts = { onGone: () => show('saved') };
    const page = async () => {
        more.disabled = true;
        try {
            const r = await api('/me/saved-posts?limit=10' + (cursor ? '&cursor=' + encodeURIComponent(cursor) : ''));
            if (!isCurrent('saved')) return;
            if (!posts.length) box.innerHTML = '';
            posts.push(...r.data);
            box.insertAdjacentHTML('beforeend', r.data.map((p) => postCard(p)).join(''));
            drawPostMaps(box, r.data);
            bindPosts(box, posts, opts);
            cursor = r.meta?.next_cursor || null;
            more.parentElement.hidden = !cursor;
            if (!posts.length) box.innerHTML = `<p class="notice">${tr('Δεν έχεις αποθηκεύσει τίποτα. Πάτα «Αποθήκευση» κάτω από μια ανάρτηση για να τη βρίσκεις εδώ.')}</p>`;
        } catch (e) {
            box.insertAdjacentHTML('beforeend', `<p class="error">${esc(e.message)}</p>`);
        } finally {
            more.disabled = false;
        }
    };
    more.addEventListener('click', page);
    page();
}
