// Points and achievements (Phase 9 step 9). Points are the person's own: nobody else ever sees them. Achievements
// show on the profile to others only when the person turns that on, and each can be shared once as a post.
// Shares app.js's helpers; only functions are used from it at run time, so the import cycle is safe.

import { tr } from './i18n.js';
import { app, api, esc, show, goBack, isCurrent, km, dateOnly, onLeave } from './app.js';
import { POST_VISIBILITY } from './posts.js';

/** code => [icon, name, what it takes]. The order and goals match the server's list. */
export const ACHIEVEMENTS = {
    first_walk: ['👟', tr('Πρώτη βόλτα'), tr('Κατέγραψε μια βόλτα.')],
    walks_10: ['🥾', tr('10 βόλτες'), tr('Κατέγραψε 10 βόλτες.')],
    walks_50: ['🗺️', tr('50 βόλτες'), tr('Κατέγραψε 50 βόλτες.')],
    km_10: ['🛣️', tr('10 χιλιόμετρα'), tr('Περπάτησε συνολικά 10 χιλιόμετρα.')],
    km_50: ['🏞️', tr('50 χιλιόμετρα'), tr('Περπάτησε συνολικά 50 χιλιόμετρα.')],
    km_100: ['💯', tr('100 χιλιόμετρα'), tr('Περπάτησε συνολικά 100 χιλιόμετρα.')],
    streak_7: ['🔥', tr('7 μέρες στη σειρά'), tr('Περπάτησε 7 μέρες στη σειρά.')],
    first_co_walk: ['👣', tr('Πρώτη βόλτα με παρέα'), tr('Περπάτησε με έναν Walking Buddy που επιβεβαίωσε ότι ήσασταν μαζί.')],
    first_group_walk: ['👥', tr('Πρώτη ομαδική βόλτα'), tr('Πήγαινε σε μια ομαδική βόλτα και κατέγραψέ τη.')],
    first_hosted: ['📣', tr('Πρώτη διοργάνωση βόλτας'), tr('Οργάνωσε μια ομαδική βόλτα που περπάτησε κι άλλος μαζί σου.')],
    first_challenge: ['🏁', tr('Πρώτη πρόκληση'), tr('Ολοκλήρωσε μια πρόκληση.')],
};

const REASONS = {
    walk_completed: tr('Βόλτα'),
    co_walk: tr('Βόλτα με παρέα'),
    group_walk: tr('Ομαδική βόλτα'),
    group_walk_host: tr('Οργάνωσες ομαδική βόλτα'),
    challenge_completed: tr('Ολοκληρωμένη πρόκληση'),
};

const backButton = `<button class="back" data-back>${tr('‹ Πίσω')}</button>`;
const bar = (pct) => `<span class="progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="${pct}"><i style="width:${pct}%"></i></span>`;
const pointsText = (n) => (n === 1 ? tr('1 πόντος') : tr('{n} πόντοι', { n }));

/** "3 / 10", "4,20 / 10,00 km" or "2 / 7 μέρες". */
function amount(a) {
    if (a.metric === 'distance') return tr('{done} από {goal} km', { done: km(a.progress), goal: km(a.goal) });
    if (a.metric === 'streak_days') return tr('{done} από {goal} μέρες', { done: a.progress, goal: a.goal });
    return tr('{done} από {goal}', { done: a.progress, goal: a.goal });
}

/** Unlocked achievements as small badges (a profile). */
export function achievementBadges(list) {
    return `<ul class="achips">${list.filter((a) => ACHIEVEMENTS[a.code]).map((a) => {
        const [icon, title] = ACHIEVEMENTS[a.code];
        return `<li><span aria-hidden="true">${icon}</span> ${esc(title)}</li>`;
    }).join('')}</ul>`;
}

/** An Achievement post's badge (the feed card). */
export function achievementBlock(code) {
    const a = ACHIEVEMENTS[code];
    if (!a) return '';
    return `<div class="post__ach"><span class="post__ach-icon" aria-hidden="true">${a[0]}</span>
        <span><strong>${esc(a[1])}</strong><span class="muted small">${tr('Νέο επίτευγμα')}</span></span></div>`;
}

/** The Profile menu line: "3 από 11 · 120 πόντοι". */
export async function achievementSummary(el) {
    try {
        const [a, p] = await Promise.all([api('/achievements'), api('/points?limit=1')]);
        if (!el.isConnected) return;
        const done = a.data.items.filter((i) => i.unlocked_at).length;
        el.textContent = `${tr('{done} από {all}', { done, all: a.data.items.length })} · ${pointsText(p.data.total)}`;
    } catch { /* the line still opens the screen */ }
}

export async function viewAchievements() {
    app.innerHTML = `${backButton}<h1>${tr('Επιτεύγματα και πόντοι')}</h1><p class="muted" style="margin-top:1rem">${tr('Φόρτωση…')}</p>`;
    app.querySelector('[data-back]').addEventListener('click', () => goBack('profile'));
    let list, points;
    try {
        [list, points] = await Promise.all([api('/achievements').then((r) => r.data), api('/points?limit=20')]);
    } catch (e) {
        if (!isCurrent('achievements')) return;
        app.innerHTML = `${backButton}<h1>${tr('Επιτεύγματα και πόντοι')}</h1><p class="error" style="margin-top:1rem">${esc(e.message)}</p>`;
        app.querySelector('[data-back]').addEventListener('click', () => goBack('profile'));
        return;
    }
    if (!isCurrent('achievements')) return;
    const items = list.items.filter((a) => ACHIEVEMENTS[a.code]);
    const done = items.filter((a) => a.unlocked_at).length;
    app.innerHTML = `${backButton}
        <h1>${tr('Επιτεύγματα και πόντοι')}</h1>
        <section class="points" aria-label="${tr('Οι πόντοι σου')}">
            <p class="points__total"><strong>${points.data.total}</strong> <span>${points.data.total === 1 ? tr('πόντος') : tr('πόντοι')}</span></p>
            <p class="muted small">${points.data.today ? tr('Σήμερα: +{n}', { n: points.data.today }) + ' · ' : ''}${tr('Τους πόντους σου τους βλέπεις μόνο εσύ.')}</p>
            <details class="points__how"><summary>${tr('Πώς κερδίζεις πόντους')}</summary>
                <ul>
                    <li>${tr('Βόλτα: 10, και 2 για κάθε χιλιόμετρο (έως 40 τη βόλτα, 80 τη μέρα).')}</li>
                    <li>${tr('Βόλτα με Walking Buddy που την επιβεβαίωσε: 10 στον καθένα (έως 20 τη μέρα).')}</li>
                    <li>${tr('Ομαδική βόλτα που περπάτησες και κατέγραψες: 20 (έως 40 τη μέρα).')}</li>
                    <li>${tr('Οργάνωσες ομαδική βόλτα και περπάτησε κι άλλος: 15 (έως 30 τη μέρα).')}</li>
                    <li>${tr('Ολοκληρωμένη πρόκληση: 25 (έως 50 τη μέρα).')}</li>
                </ul>
                <p class="muted small">${tr('Μετράνε μόνο οι βόλτες που πέρασαν τον έλεγχο της καταγραφής. Ό,τι κέρδισες δεν χάνεται, ούτε αν διαγράψεις μια βόλτα.')}</p>
            </details>
        </section>
        <h2 class="section-title">${tr('Επιτεύγματα: {done} από {all}', { done, all: items.length })}</h2>
        <label class="switch" style="margin-top:0.5rem"><input type="checkbox" id="show-ach" ${list.show_on_profile ? 'checked' : ''}> <span>${tr('Να φαίνονται στο προφίλ μου')}</span></label>
        <p class="muted small">${tr('Τα βλέπουν όσοι μπορούν να δουν το προφίλ σου. Τους πόντους δεν τους βλέπει κανείς άλλος.')}</p>
        <p class="error" id="ach-err" role="alert"></p>
        <ul class="achs">${items.map((a) => {
            const [icon, title, how] = ACHIEVEMENTS[a.code];
            const pct = Math.round((a.progress / a.goal) * 100);
            return `<li class="ach${a.unlocked_at ? '' : ' ach--locked'}">
                <span class="ach__icon" aria-hidden="true">${icon}</span>
                <div class="ach__body">
                    <strong>${esc(title)}</strong>
                    <span class="muted small">${esc(how)}</span>
                    ${a.unlocked_at
                        ? `<span class="small">✓ ${esc(dateOnly(a.unlocked_at))}</span>
                           ${a.post_id ? `<button type="button" class="linkish" data-post="${a.post_id}">${tr('Δες την ανάρτηση')}</button>`
                                : `<button type="button" class="linkish" data-share="${a.code}">${tr('Κοινοποίηση σε ανάρτηση')}</button>`}`
                        : `${bar(pct)}<span class="small">${esc(amount(a))}</span>`}
                </div></li>`;
        }).join('')}</ul>
        <h2 class="section-title">${tr('Ιστορικό πόντων')}</h2>
        <ul class="ledger" id="ledger"></ul>
        <div class="row" hidden><button class="button button--quiet" type="button" data-more>${tr('Περισσότερα')}</button></div>`;
    app.querySelector('[data-back]').addEventListener('click', () => goBack('profile'));
    app.querySelectorAll('[data-post]').forEach((b) => b.addEventListener('click', () => show('post', Number(b.dataset.post))));
    app.querySelectorAll('[data-share]').forEach((b) => b.addEventListener('click', () => shareSheet(b.dataset.share)));

    const toggle = app.querySelector('#show-ach');
    toggle.addEventListener('change', async () => {
        toggle.disabled = true;
        app.querySelector('#ach-err').textContent = '';
        try {
            const r = await api('/profile/me/privacy', { method: 'PATCH', body: { show_achievements: toggle.checked } });
            toggle.checked = !!r.data.privacy?.show_achievements;
        } catch (e) {
            toggle.checked = !toggle.checked;
            app.querySelector('#ach-err').textContent = e.message;
        } finally {
            toggle.disabled = false;
        }
    });

    const box = app.querySelector('#ledger');
    const moreBtn = app.querySelector('[data-more]');
    const addRows = (rows) => {
        box.insertAdjacentHTML('beforeend', rows.map((r) => {
            const target = r.source_type === 'walk_session' ? 'walk' : r.source_type === 'walk_event' ? 'event' : r.source_type === 'challenge' ? 'challenge' : null;
            return `<li><button type="button" ${target && r.source_id ? `data-open="${target}:${r.source_id}"` : 'disabled'}>
                <span>${esc(REASONS[r.reason] || tr('Πόντοι'))}<span class="muted small"> · ${esc(dateOnly(r.created_at))}</span></span>
                <span class="ledger__pts">${r.points > 0 ? '+' + r.points : `<span class="muted small">${tr('+0, όριο ημέρας')}</span>`}</span>
            </button></li>`;
        }).join(''));
        box.querySelectorAll('[data-open]:not([data-bound])').forEach((b) => {
            b.dataset.bound = '1';
            b.addEventListener('click', () => {
                const [view, id] = b.dataset.open.split(':');
                show(view, Number(id));
            });
        });
    };
    let cursor = points.meta?.next_cursor ?? null;
    if (!points.data.items.length) box.outerHTML = `<p class="muted">${tr('Ακόμη τίποτα. Κατέγραψε μια βόλτα για τους πρώτους σου πόντους.')}</p>`;
    else addRows(points.data.items);
    moreBtn.parentElement.hidden = !cursor;
    moreBtn.addEventListener('click', async () => {
        moreBtn.disabled = true;
        try {
            const r = await api('/points?limit=20&cursor=' + encodeURIComponent(cursor));
            if (!isCurrent('achievements')) return;
            addRows(r.data.items);
            cursor = r.meta?.next_cursor ?? null;
            moreBtn.parentElement.hidden = !cursor;
        } catch (e) {
            app.querySelector('#ach-err').textContent = e.message;
        } finally {
            moreBtn.disabled = false;
        }
    });
}

/** Share an achievement as a post: a few words (optional) and who sees it. */
function shareSheet(code) {
    const [icon, title] = ACHIEVEMENTS[code];
    document.querySelector('.sheet')?.remove();
    const el = document.createElement('div');
    el.className = 'sheet';
    el.innerHTML = `<div class="sheet__body" role="dialog" aria-label="${tr('Κοινοποίηση επιτεύγματος')}">
        <h2>${tr('Κοινοποίηση επιτεύγματος')}</h2>
        <p><span aria-hidden="true">${icon}</span> <strong>${esc(title)}</strong></p>
        <form id="share-ach">
            <label>${tr('Λίγα λόγια (προαιρετικά)')} <textarea name="text" rows="3" maxlength="2000"></textarea></label>
            <label>${tr('Ποιος τη βλέπει')} <select name="visibility">${Object.entries(POST_VISIBILITY).map(([v, t]) => `<option value="${v}">${t}</option>`).join('')}</select></label>
            <p class="error" role="alert"></p>
            <div class="row"><button class="button button--route" type="submit">${tr('Δημοσίευση')}</button>
                <button class="button button--quiet" type="button" data-close>${tr('Άκυρο')}</button></div>
        </form></div>`;
    document.body.append(el);
    el.addEventListener('click', (e) => { if (e.target === el || e.target.closest('[data-close]')) el.remove(); });
    onLeave(() => el.remove());
    const form = el.querySelector('form');
    api('/profile/me').then((r) => { if (form.isConnected) form.visibility.value = r.data.privacy?.default_post_visibility || 'followers'; }).catch(() => {});
    form.text.addEventListener('input', () => { form.querySelector('.error').textContent = ''; });
    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const btn = form.querySelector('[type=submit]');
        btn.disabled = true;
        try {
            const r = await api('/achievements/' + code + '/post', { method: 'POST', body: { text: form.text.value.trim() || null, visibility: form.visibility.value } });
            el.remove();
            show('post', r.data.id);
        } catch (err) {
            form.querySelector('.error').textContent = err.message;
            btn.disabled = false;
        }
    });
}
