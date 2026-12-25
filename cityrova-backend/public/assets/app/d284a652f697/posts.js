// Phase 9 step 4: posts. Reactions, save and the "⋯" menu on every post card; the post screen with all photos,
// the shared co-walk album and comments (threads.js); deleting your own posts; the Saved list. Writing: compose.js.
// Shares app.js's helpers; only functions are used from it at run time, so the import cycle is safe.

import { tr } from './i18n.js';
import { mouse } from './web.js';
import { app, api, esc, show, goBack, isCurrent, postCard, drawPostMaps, mediaUrl } from './app.js';
import { postMenu, myId, sheet } from './social.js';
import { mediaReady } from './profile.js';
import { bindParts, bindPeople, bindShareRow, namedNote, shareRow } from './postparts.js';
import { loadThreads } from './threads.js';
import { forgetFeed } from './feed.js';
import { confirmSheet } from './leave.js';

const backButton = `<button class="back" data-back>${tr('‹ Πίσω')}</button>`;
const back = (fallback) => app.querySelector('[data-back]')?.addEventListener('click', () => goBack(fallback));

export const POST_VISIBILITY = {
    public: tr('Όλοι'),
    followers: tr('Όσοι με ακολουθούν'),
    buddies: tr('Μόνο οι Walking Buddies μου'),
    private: tr('Μόνο εγώ'),
};

/** Offered by the composer only: never for a route, nor as an account's own choice. */
export const CITY_AUDIENCE = { city: tr('Η πόλη μου') };

/** Every photo of a post, in the order shown: moments of the walk, then the post's own photos. */
export function postPhotos(p) {
    return [...(p.walk?.moments || []).map((m) => m.photo).filter(Boolean), ...p.media].filter((m) => m?.thumb_url);
}

export function lightbox(photo) {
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
    // The people who walked together (a co-walk post, a recap) or are mentioned: my own name opens my Profile.
    bindPeople(card);
    bindParts(card, p, { fail: err, changed: (post) => { Object.assign(p, post); redraw(card, p, opts); } });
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
            // named: this app shows who reacted, so the reaction may carry the name.
            const r = await api('/posts/' + p.id + '/reaction', p.my_reaction === type ? { method: 'DELETE' } : { method: 'PUT', body: { type, named: true } });
            Object.assign(p, r.data);
            const next = redraw(card, p, opts);
            if (p.my_reaction) namedNote(next);
        } catch (e) {
            card.querySelectorAll('[data-react]').forEach((x) => { x.disabled = false; });
            err(e.message);
        }
    }));
    card.querySelectorAll('[data-comments]').forEach((b) => b.addEventListener('click', () => {
        if (opts.full) document.querySelector('#comment-body')?.focus();
        else show('post', p.id);
    }));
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
        if (!(await confirmSheet({ title: tr('Να αφαιρεθεί η φωτογραφία;'), text: tr('Διαγράφεται οριστικά.'), yes: tr('Αφαίρεση'), danger: true }))) return;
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
            ${shareRow(p)}
            <button class="button" data-edit>${tr('Επεξεργασία ανάρτησης')}</button>
            <button class="button button--danger" data-delete>${tr('Διαγραφή ανάρτησης')}</button>
            <button class="button button--quiet" data-close>${tr('Άκυρο')}</button>
        </div>`);
    bindShareRow(el, p);
    el.querySelector('[data-edit]').addEventListener('click', () => { el.remove(); show('compose', { edit: p }); });
    el.querySelector('[data-delete]').addEventListener('click', async (ev) => {
        if (!(await confirmSheet({ title: tr('Να διαγραφεί η ανάρτηση;'), text: tr('Χάνονται και οι φωτογραφίες, οι αντιδράσεις και τα σχόλιά της.'), yes: tr('Διαγραφή'), danger: true }))) return;
        ev.target.disabled = true;
        try {
            await api('/posts/' + p.id, { method: 'DELETE' });
            forgetFeed();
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
    const opts = { full: true, me, onGone: () => { forgetFeed(); goBack('home'); } };
    app.innerHTML = `${backButton}
        <div id="post" style="margin-top:0.5rem">${postCard(p, opts)}</div>
        <div id="album"></div>
        <h2 class="section-title" id="comments-title">${tr('Σχόλια')}</h2>
        <div class="row" hidden><button class="button button--quiet" type="button" data-older>${tr('Παλαιότερα σχόλια')}</button></div>
        <ul class="comments" id="comments"><li class="muted">${tr('Φόρτωση…')}</li></ul>
        <form id="comment-form" class="comment-form" novalidate>
            <label class="visually-hidden" for="comment-body">${tr('Γράψε ένα σχόλιο')}</label>
            <div><textarea id="comment-body" name="body" maxlength="1000" rows="2" placeholder="${tr('Γράψε ένα σχόλιο…')}"></textarea></div>
            <button class="button button--route" type="submit">${tr('Αποστολή')}</button>
        </form>
        <p class="error" id="comment-err" role="alert"></p>`;
    back('home');
    const box = app.querySelector('#post');
    drawPostMaps(box, [p]);
    bindPosts(box, [p], opts);
    renderAlbumTools(p, opts);
    // The card's comment count follows what happens below it.
    loadThreads(p, me, () => redraw(app.querySelector('#post article'), p, opts));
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

// ====================================================================== photos

/** Uploads photos one after another (purpose "post") and waits for them to be processed; returns their ids. */
export async function uploadPhotos(files, onEach) {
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
            if (!posts.length) box.innerHTML = `<p class="notice">${mouse ? tr('Δεν έχεις αποθηκεύσει τίποτα. Κάνε κλικ στο «Αποθήκευση» κάτω από μια ανάρτηση για να τη βρίσκεις εδώ.')
                : tr('Δεν έχεις αποθηκεύσει τίποτα. Πάτα «Αποθήκευση» κάτω από μια ανάρτηση για να τη βρίσκεις εδώ.')}</p>`;
        } catch (e) {
            box.insertAdjacentHTML('beforeend', `<p class="error">${esc(e.message)}</p>`);
        } finally {
            more.disabled = false;
        }
    };
    more.addEventListener('click', page);
    page();
}
