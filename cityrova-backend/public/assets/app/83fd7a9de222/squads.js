// Squads ("Παρέες"): two to five Walking Buddies with one shared weekly goal and a streak of weeks met
// together, plus the Feed's "This week" box (the bingo card and the squads at a glance).
// Members see each other's kilometres of the week and whether each walked: never routes, places or times.
// Shares app.js's helpers; only functions are used from it at run time, so the import cycle is safe.

import { tr } from './i18n.js';
import { app, api, esc, name, show, goBack, leaveTo, isCurrent, km } from './app.js';
import { sheet, buddies } from './social.js';
import { avatar } from './profile.js';
import { bingoMini } from './bingo.js';
import { fogMini } from './fog.js';
import { shareButton } from './sharecard.js';
import { topBar, mainButton, tiles, bindMore } from './actions.js';
import { confirmSheet } from './leave.js';

/** The squad signs the server accepts (SquadService::EMOJIS). */
const EMOJIS = ['🦁', '🐢', '🦊', '🐬', '🦉', '🌵', '🍋', '🔥', '⚡', '🌊', '🌻', '🚀'];
const GOALS = [10, 20, 30, 50];
const MAX_INVITES = 4;

const backButton = `<button class="back" data-back>${tr('‹ Πίσω')}</button>`;
const bar = (pct) => `<span class="progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="${pct}"><i style="width:${pct}%"></i></span>`;
const weeksText = (n) => (n === 1 ? tr('1 εβδομάδα στη σειρά') : tr('{n} εβδομάδες στη σειρά', { n }));
const daysLeft = (n) => (n <= 1 ? tr('Τελευταία μέρα της εβδομάδας') : tr('Απομένουν {n} μέρες', { n }));
const errorOf = (x) => Object.values(x.fields || {})[0] || x.message;

/** "12,40 από 20 km": the week's pooled distance. */
const weekAmount = (w) => tr('{done} από {goal} km', { done: km(w.meters), goal: km(w.goal_meters).replace(/[.,]00$/, '') });

/** One squad as a card (the list and the Feed). */
function squadCard(s) {
    if (s.my_status === 'invited') {
        return `<article class="invite squad-invite" data-squad="${s.id}">
            <p><span class="squad-emoji" aria-hidden="true">${esc(s.emoji)}</span> ${s.invited_by
                ? tr('{name} σε καλεί στην παρέα «{title}».', { name: `<strong>${esc(name(s.invited_by))}</strong>`, title: esc(s.name) })
                : tr('Σε καλούν στην παρέα «{title}».', { title: esc(s.name) })}</p>
            <p class="muted small">${tr('Στόχος της εβδομάδας: {km} km όλοι μαζί.', { km: esc(km(s.week.goal_meters).replace(/[.,]00$/, '')) })}</p>
            <div class="row">
                <button class="button" data-join>${tr('Μπαίνω')}</button>
                <button class="button button--quiet" data-decline>${tr('Όχι, ευχαριστώ')}</button>
                <button class="button button--quiet" data-open>${tr('Δες την')}</button>
            </div>
        </article>`;
    }
    const waiting = s.waiting_on.map((u) => esc(name(u))).join(', ') + (s.waiting_count > s.waiting_on.length ? '…' : '');
    return `<button type="button" class="squad-card${s.week.met ? ' squad-card--met' : ''}" data-squad="${s.id}" data-open>
        <span class="squad-card__top"><span class="squad-emoji" aria-hidden="true">${esc(s.emoji)}</span><strong>${esc(s.name)}</strong>
            ${s.streak ? `<span class="squad-flame" title="${esc(weeksText(s.streak))}">🔥 ${s.streak}</span>` : ''}</span>
        ${bar(s.week.percent)}
        <span class="small">${s.week.met ? '🎉 ' + tr('Πιάσατε τον στόχο!') : esc(weekAmount(s.week))}
            ${!s.week.met && s.waiting_count ? `<span class="muted"> · ${tr('Περιμένουμε: {who}', { who: waiting })}</span>` : ''}</span>
    </button>`;
}

function bindSquadCards(box, onChange) {
    box.querySelectorAll('[data-squad]').forEach((card) => {
        const id = Number(card.dataset.squad);
        card.querySelectorAll('[data-open]').forEach((b) => b.addEventListener('click', () => show('squad', id)));
        if (card.matches('[data-open]')) card.addEventListener('click', () => show('squad', id));
        card.querySelector('[data-join]')?.addEventListener('click', async (e) => {
            e.target.disabled = true;
            try {
                await api('/squads/' + id + '/join', { method: 'POST' });
                show('squad', id);
            } catch (x) {
                e.target.disabled = false;
                card.insertAdjacentHTML('beforeend', `<p class="error small">${esc(errorOf(x))}</p>`);
            }
        });
        card.querySelector('[data-decline]')?.addEventListener('click', async () => {
            try {
                await api('/squads/' + id + '/membership', { method: 'DELETE' });
            } catch { /* gone already */ }
            card.remove();
            onChange?.();
        });
    });
}

// ====================================================================== the Feed's "This week"

/** The Feed's box: squad invitations, then in one row that scrolls sideways the bingo card, each squad's week and the city explored. */
export async function weekBox(box) {
    if (!box) return;
    const [bingo, squads, fog] = await Promise.all([
        api('/bingo?brief=1').then((r) => r.data, () => null),
        api('/squads').then((r) => r.data, () => null),
        api('/explore/brief').then((r) => r.data, () => null),
    ]);
    if (!box.isConnected || (!bingo && !squads)) return;
    box.innerHTML = `<div class="section-head"><h2 class="section-title">${tr('Αυτή την εβδομάδα')}</h2>
            <button type="button" class="linkish" data-squads>${tr('Παρέες')} ›</button></div>
        ${(squads || []).filter((x) => x.my_status === 'invited').map(squadCard).join('')}
        <div class="week-box__strip">
            ${bingo ? bingoMini(bingo) : ''}
            ${(squads || []).filter((x) => x.my_status !== 'invited').map(squadCard).join('')}
            ${fog?.city ? fogMini(fog) : ''}
        </div>
        ${squads && !squads.length ? `<button type="button" class="notice notice--button" data-new-squad>👯 ${tr('Φτιάξε μια παρέα με Walking Buddies: ένας κοινός στόχος κάθε εβδομάδα.')}</button>` : ''}`;
    box.querySelector('[data-bingo]')?.addEventListener('click', () => show('bingo'));
    box.querySelector('[data-fog]')?.addEventListener('click', () => show('fog'));
    box.querySelector('[data-squads]').addEventListener('click', () => show('squads'));
    box.querySelector('[data-new-squad]')?.addEventListener('click', () => squadSheet());
    bindSquadCards(box, () => weekBox(box));
}

// ====================================================================== the list

export async function viewSquads() {
    app.innerHTML = `${backButton}<h1>${tr('Παρέες')}</h1>
        <p class="muted small">${tr('Δύο έως πέντε Walking Buddies, ένας κοινός στόχος χιλιομέτρων κάθε εβδομάδα. Τον πιάνετε όταν φτάσετε τα χιλιόμετρα όλοι μαζί και περπατήσει ο καθένας τουλάχιστον μία φορά.')}</p>
        <div id="list"><p class="muted" style="margin-top:1rem">${tr('Φόρτωση…')}</p></div>
        <div class="row"><button class="button button--route" data-new>${tr('＋ Νέα παρέα')}</button></div>
        <p class="muted small" style="margin-top:1rem">${tr('Τα μέλη βλέπουν μόνο τα χιλιόμετρα της εβδομάδας και αν περπάτησε ο καθένας, ποτέ διαδρομές, μέρη ή ώρες.')}</p>`;
    app.querySelector('[data-back]').addEventListener('click', () => goBack('profile'));
    app.querySelector('[data-new]').addEventListener('click', () => squadSheet());
    const box = app.querySelector('#list');
    try {
        const list = (await api('/squads')).data;
        if (!isCurrent('squads')) return;
        box.innerHTML = list.length ? `<div class="squads">${list.map(squadCard).join('')}</div>`
            : `<p class="notice" style="margin-top:1rem">${tr('Δεν είσαι σε καμία παρέα ακόμη. Φτιάξε μία και κάλεσε Walking Buddies σου.')}</p>`;
        bindSquadCards(box, () => show('squads'));
    } catch (e) {
        if (isCurrent('squads')) box.innerHTML = `<p class="error">${esc(e.message)}</p>`;
    }
}

// ====================================================================== one squad

const RESULT = {
    met: ['🔥', tr('Πιάσατε τον στόχο')],
    rested: ['💤', tr('Εβδομάδα ξεκούρασης')],
    missed: ['○', tr('Δεν πιάσατε τον στόχο')],
    open: ['⏳', tr('Μετράει ακόμη')],
};

export async function viewSquad(id) {
    app.innerHTML = `${backButton}<p class="muted" style="margin-top:1rem">${tr('Φόρτωση…')}</p>`;
    app.querySelector('[data-back]').addEventListener('click', () => goBack('squads'));
    let s;
    try {
        s = (await api('/squads/' + id)).data;
    } catch (e) {
        if (!isCurrent('squad')) return;
        app.innerHTML = `${backButton}<p class="notice" style="margin-top:1rem">${esc(e.message)}</p>`;
        app.querySelector('[data-back]').addEventListener('click', () => goBack('squads'));
        return;
    }
    if (!isCurrent('squad')) return;
    const invited = s.me.status === 'invited';
    const w = s.week;
    const history = [...s.history].reverse();
    const member = (m) => `<li class="squad-member${m.status === 'invited' ? ' squad-member--invited' : ''}" data-user="${m.user.id}">
        ${avatar(m.user, 'mini-avatar')}
        <span class="squad-member__who">
            <span class="squad-member__name"><button type="button" class="linkish" data-profile ${m.is_me ? 'disabled' : ''}>${esc(m.is_me ? tr('Εσύ') : name(m.user))}</button>${m.role === 'owner' ? '<span aria-label="' + esc(tr('Έφτιαξε την παρέα')) + '">👑</span>' : ''}</span>
            <span class="muted small">${m.status === 'invited' ? tr('Προσκλήθηκε')
                : `${esc(km(m.week_meters))} km · ${m.walked ? '✓ ' + tr('περπάτησε') : m.required ? '⏳ ' + tr('δεν έχει περπατήσει ακόμη') : tr('μπήκε αυτή την εβδομάδα')}`}</span>
        </span>
        <span class="squad-member__acts">
            ${m.can_nudge ? `<button type="button" class="button button--small" data-nudge>👋 ${tr('Πάμε;')}</button>` : ''}
            ${m.nudged_today ? `<span class="muted small">👋 ${tr('Στάλθηκε')}</span>` : ''}
            ${!m.is_me && m.status === 'active' && !invited ? `<button type="button" class="button button--small button--quiet" data-walk aria-label="${esc(tr('Κάλεσέ τον για βόλτα'))}">🚶</button>` : ''}
            ${s.can_manage && !m.is_me ? `<button type="button" class="button button--small button--quiet" data-remove aria-label="${esc(m.status === 'invited' ? tr('Ακύρωση πρόσκλησης') : tr('Αφαίρεση από την παρέα'))}">✕</button>` : ''}
        </span>
    </li>`;
    const more = [
        !invited && { icon: 'leave', label: tr('Αποχώρηση'), danger: true, run: leave },
    ];
    app.innerHTML = `${topBar(more)}
        <header class="squad-hero">
            <span class="squad-hero__emoji" aria-hidden="true">${esc(s.emoji)}</span>
            <h1>${esc(s.name)}</h1>
            <p class="squad-hero__streak">${s.streak ? '🔥 ' + esc(weeksText(s.streak)) : tr('Ξεκινήστε το σερί σας αυτή την εβδομάδα')}${s.best_streak > s.streak ? ` · <span class="muted">${tr('Καλύτερο: {n}', { n: s.best_streak })}</span>` : ''}</p>
        </header>
        ${invited ? `<section class="invite">
            <p>${tr('Σε κάλεσαν σε αυτή την παρέα. Αν μπεις, τα μέλη θα βλέπουν τα χιλιόμετρά σου της εβδομάδας και αν περπάτησες.')}</p>
            <div class="row"><button class="button" data-join>${tr('Μπαίνω')}</button><button class="button button--quiet" data-leave>${tr('Όχι, ευχαριστώ')}</button></div></section>` : ''}
        <section class="squad-week${w.met ? ' squad-week--met' : ''}">
            <p class="squad-week__amount"><strong>${esc(km(w.meters))}</strong> ${tr('από {goal} km', { goal: esc(km(w.goal_meters).replace(/[.,]00$/, '')) })}</p>
            ${bar(w.percent)}
            <p class="small">${w.met ? '🎉 ' + tr('Πιάσατε τον στόχο της εβδομάδας! Όποιος περπατήσει ακόμη, παίρνει κι αυτός την εβδομάδα.') : esc(daysLeft(w.days_left))}</p>
            ${!w.met && s.active_count < s.min_members ? `<p class="notice">${tr('Μια παρέα μετράει από δύο άτομα. Κάλεσε Walking Buddies σου.')}</p>` : ''}
            ${!w.met && s.active_count >= s.min_members ? `<p class="muted small">${tr('Για τον στόχο: τα χιλιόμετρα όλοι μαζί, και μία βόλτα τουλάχιστον από τον καθένα.')}</p>` : ''}
        </section>
        ${s.can_invite ? mainButton('data-invite', 'plus', tr('Κάλεσε Walking Buddies')) + '<div id="invite"></div>' : ''}
        ${invited ? '' : tiles(['data-share', 'share', tr('Μοιράσου')], s.can_manage && ['data-edit', 'gear', tr('Ρυθμίσεις')])}
        <p class="error" id="err" role="alert"></p>
        <h2 class="section-title">${tr('Η παρέα')} <span class="muted small">${s.active_count}/${s.max_members}</span></h2>
        <ul class="squad-members">${s.members.map(member).join('')}</ul>
        <h2 class="section-title">${tr('Οι τελευταίες εβδομάδες')}</h2>
        ${history.length ? `<ol class="squad-weeks">${history.map((h) => `<li class="squad-weeks--${esc(h.result)}" title="${esc(RESULT[h.result]?.[1] || '')}">
            <span aria-hidden="true">${RESULT[h.result]?.[0] || '○'}</span><span class="visually-hidden">${esc(RESULT[h.result]?.[1] || '')}</span></li>`).join('')}
            <li class="squad-weeks--now"><span aria-hidden="true">${w.met ? '🔥' : '…'}</span><span class="visually-hidden">${tr('Αυτή η εβδομάδα')}</span></li></ol>`
            : `<p class="muted small">${tr('Η πρώτη σας εβδομάδα. Εδώ θα φαίνονται οι εβδομάδες που πιάσατε τον στόχο.')}</p>`}
        <p class="muted small">💤 ${tr('Μία εβδομάδα ξεκούρασης τον μήνα: αν δεν πιάσετε τον στόχο, το σερί δεν χάνεται.')} ${s.rest_available ? tr('Αυτόν τον μήνα είναι ακόμη διαθέσιμη.') : tr('Αυτόν τον μήνα χρησιμοποιήθηκε.')}</p>
        <p class="muted small" style="margin-top:1rem">${tr('Τα μέλη βλέπουν μόνο τα χιλιόμετρα της εβδομάδας και αν περπάτησε ο καθένας, ποτέ διαδρομές, μέρη ή ώρες.')}</p>`;
    app.querySelector('[data-back]').addEventListener('click', () => goBack('squads'));
    const err = (x) => { app.querySelector('#err').textContent = errorOf(x); };
    const reload = () => show('squad', id);
    const byId = Object.fromEntries(s.members.map((m) => [m.user.id, m]));
    app.querySelectorAll('.squad-member').forEach((li) => {
        const m = byId[Number(li.dataset.user)];
        li.querySelector('[data-profile]')?.addEventListener('click', () => { if (!m.is_me) show('user', m.user.id); });
        li.querySelector('[data-walk]')?.addEventListener('click', () => show('pingNew', { to: m.user }));
        li.querySelector('[data-nudge]')?.addEventListener('click', async (e) => {
            e.target.disabled = true;
            try {
                await api('/squads/' + id + '/nudge', { method: 'POST', body: { user_id: m.user.id } });
                navigator.vibrate?.(30);
                reload();
            } catch (x) { e.target.disabled = false; err(x); }
        });
        li.querySelector('[data-remove]')?.addEventListener('click', async () => {
            const q = m.status === 'invited' ? { title: tr('Να ακυρωθεί η πρόσκληση;'), yes: tr('Ακύρωση πρόσκλησης'), no: tr('Όχι') }
                : { title: tr('Να αφαιρεθεί από την παρέα;'), yes: tr('Αφαίρεση') };
            if (await confirmSheet({ ...q, text: name(m.user), danger: true })) api('/squads/' + id + '/members/' + m.user.id, { method: 'DELETE' }).then(reload, err);
        });
    });
    app.querySelector('[data-join]')?.addEventListener('click', () => api('/squads/' + id + '/join', { method: 'POST' }).then(reload, err));
    // The card shows the squad, the week and the streak; never the members' names.
    shareButton(app.querySelector('[data-share]'), app.querySelector('#err'), {
        file: 'squad-' + s.id, dialogTitle: tr('Μοιράσου την παρέα'),
        kicker: w.met ? tr('Πιάσαμε τον στόχο της εβδομάδας!') : tr('Η παρέα μου περπατάει'),
        big: s.emoji || '🚶', title: s.name,
        lines: [weekAmount(w), s.streak ? '🔥 ' + weeksText(s.streak) : null],
        pct: w.percent,
        footer: s.active_count === 1 ? tr('1 μέλος') : tr('{n} μέλη', { n: s.active_count }),
    });
    async function leave() {
        if (!invited && !(await confirmSheet({ title: tr('Να αποχωρήσεις από την παρέα;'), yes: tr('Αποχώρηση'), danger: true }))) return;
        api('/squads/' + id + '/membership', { method: 'DELETE' }).then(() => leaveTo('squads', undefined, ['squad']), err);
    }
    app.querySelector('[data-leave]')?.addEventListener('click', leave);
    bindMore(more, err);
    app.querySelector('[data-edit]')?.addEventListener('click', () => squadSheet(s));
    app.querySelector('[data-invite]')?.addEventListener('click', async (e) => {
        e.currentTarget.hidden = true;
        const box = app.querySelector('#invite');
        const taken = new Set(s.members.map((m) => m.user.id));
        const room = s.max_members - s.members.length;
        const people = (await buddies().catch(() => [])).filter((u) => !taken.has(u.id));
        box.innerHTML = people.length ? `<form class="picker">${people.map((u) => `<label class="check"><input type="checkbox" name="u" value="${u.id}"><span>${esc(name(u))}</span></label>`).join('')}
            <p class="muted small">${room === 1 ? tr('Χωράει ένα ακόμη άτομο.') : tr('Χωρούν ακόμη {n} άτομα.', { n: room })}</p>
            <button class="button" type="submit">${tr('Αποστολή πρόσκλησης')}</button></form>` : `<p class="muted small">${tr('Δεν υπάρχουν άλλοι Walking Buddies να καλέσεις.')}</p>`;
        box.querySelector('form')?.addEventListener('submit', (ev) => {
            ev.preventDefault();
            const ids = new FormData(ev.target).getAll('u').map(Number);
            if (ids.length) api('/squads/' + id + '/invites', { method: 'POST', body: { user_ids: ids } }).then(reload, err);
        });
    });
}

// ====================================================================== new squad, settings

/** Making a squad (no argument) or the owner's settings for one. */
function squadSheet(squad = null) {
    const goal = squad ? squad.next_goal_meters / 1000 : 20;
    const el = sheet(`<form novalidate>
        <h2>${squad ? tr('Ρυθμίσεις παρέας') : tr('Νέα παρέα')}</h2>
        <label>${tr('Όνομα')} <input name="name" maxlength="40" required value="${esc(squad?.name || '')}" placeholder="${esc(tr('π.χ. Οι πρωινοί'))}"></label>
        <fieldset><legend>${tr('Σήμα')}</legend><div class="emoji-pick">${EMOJIS.map((e, i) => `<label><input type="radio" name="emoji" value="${e}" ${(squad ? squad.emoji === e : i === 0) ? 'checked' : ''}><span>${e}</span></label>`).join('')}</div></fieldset>
        <fieldset><legend>${tr('Στόχος της εβδομάδας, όλοι μαζί')}</legend>
            <div class="chips" role="group">${GOALS.map((g) => `<button type="button" data-goal="${g}" aria-pressed="${g === goal}">${g} km</button>`).join('')}</div>
            <label class="small">${tr('Ή άλλος στόχος (km)')} <input name="goal" type="number" min="5" max="200" step="1" inputmode="numeric" value="${goal}"></label>
            ${squad ? `<p class="muted small">${tr('Ο νέος στόχος ισχύει από την επόμενη εβδομάδα.')}</p>` : ''}</fieldset>
        ${squad ? '' : `<fieldset><legend>${tr('Κάλεσε Walking Buddies (έως 4)')}</legend><div id="people"><p class="muted small">${tr('Φόρτωση…')}</p></div></fieldset>`}
        <p class="error" role="alert"></p>
        <div class="row"><button class="button button--route" type="submit">${squad ? tr('Αποθήκευση') : tr('Δημιουργία')}</button><button class="button button--quiet" type="button" data-close>${tr('Άκυρο')}</button></div>
    </form>`);
    const form = el.querySelector('form'), out = el.querySelector('.error');
    el.querySelectorAll('[data-goal]').forEach((b) => b.addEventListener('click', () => {
        form.elements.goal.value = b.dataset.goal;
        el.querySelectorAll('[data-goal]').forEach((x) => x.setAttribute('aria-pressed', String(x === b)));
    }));
    form.elements.goal.addEventListener('input', () => {
        el.querySelectorAll('[data-goal]').forEach((x) => x.setAttribute('aria-pressed', String(x.dataset.goal === form.elements.goal.value)));
    });
    if (!squad) {
        buddies().then((people) => {
            el.querySelector('#people').innerHTML = people.length
                ? `<div class="picker">${people.map((u) => `<label class="check"><input type="checkbox" name="u" value="${u.id}"><span>${esc(name(u))}</span></label>`).join('')}</div>`
                : `<p class="muted small">${tr('Δεν έχεις Walking Buddies ακόμη: όσοι ακολουθείτε ο ένας τον άλλον. Μπορείς να τους καλέσεις και αργότερα.')}</p>`;
            el.querySelectorAll('[name=u]').forEach((c) => c.addEventListener('change', () => {
                const n = el.querySelectorAll('[name=u]:checked').length;
                out.textContent = n > MAX_INVITES ? tr('Μια παρέα έχει έως 5 άτομα μαζί με εσένα.') : '';
            }));
        }).catch(() => {});
    }
    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        out.textContent = '';
        const f = new FormData(form);
        const body = {
            name: String(f.get('name')).trim(),
            emoji: f.get('emoji'),
            weekly_goal_meters: Math.round(Number(String(f.get('goal')).replace(',', '.')) * 1000),
        };
        if (!squad) body.invite_ids = f.getAll('u').map(Number);
        const btn = form.querySelector('[type=submit]');
        btn.disabled = true;
        try {
            const r = squad
                ? await api('/squads/' + squad.id, { method: 'PATCH', body })
                : await api('/squads', { method: 'POST', body });
            el.remove();
            show('squad', r.data.id);
        } catch (x) {
            out.textContent = errorOf(x);
            btn.disabled = false;
        }
    });
}
