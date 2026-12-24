// Weekly bingo ("Μπίνγκο της εβδομάδας"): a 3×3 card of small tasks, the same for everyone each week, a walk in
// the centre. Full lines and a full card give points; a full card gives that season's stamp. Walking Buddies see
// only how many squares and lines someone has, and only if that person allows it.
// Shares app.js's helpers; only functions are used from it at run time, so the import cycle is safe.

import { tr } from './i18n.js';
import { app, api, esc, name, show, goBack, isCurrent, km, Share, Files } from './app.js';
import { sheet, myProfile } from './social.js';

/** code => [icon, short name, what it takes, the screen that helps]. The codes are the server's (BingoService::TASKS). */
export const TASKS = {
    walk_1: ['👟', tr('Μια βόλτα'), tr('Οποιαδήποτε βόλτα αυτή την εβδομάδα.'), 'record'],
    walks_3: ['🥾', tr('3 βόλτες'), tr('Κατέγραψε 3 βόλτες μέσα στην εβδομάδα.'), 'record'],
    km_10: ['🛣️', tr('10 km'), tr('Περπάτησε 10 χιλιόμετρα μέσα στην εβδομάδα.'), 'record'],
    long_5: ['🎒', tr('Βόλτα 5 km'), tr('Μία βόλτα τουλάχιστον 5 χιλιομέτρων.'), 'record'],
    days_3: ['📆', tr('3 μέρες'), tr('Περπάτησε σε 3 διαφορετικές μέρες.'), 'record'],
    early: ['🌅', tr('Πρωινή βόλτα'), tr('Μια βόλτα τουλάχιστον 1 km που ξεκινά 4 με 8 το πρωί.'), 'record'],
    evening: ['🌆', tr('Βραδινή βόλτα'), tr('Μια βόλτα τουλάχιστον 1 km που ξεκινά 7 με 12 το βράδυ.'), 'record'],
    weekend: ['☀️', tr('Σαββατοκύριακο'), tr('Περπάτησε και το Σάββατο και την Κυριακή.'), 'record'],
    streak_3: ['🔥', tr('3 μέρες στη σειρά'), tr('Περπάτησε 3 μέρες στη σειρά.'), 'record'],
    cowalk: ['👣', tr('Βόλτα με παρέα'), tr('Μια βόλτα με Walking Buddy που επιβεβαίωσε ότι ήσασταν μαζί.'), 'pingNew'],
    cheers_3: ['🙌', tr('3 cheers'), tr('Στείλε 3 cheers σε φίλους που περπατούν.'), 'home'],
    invite: ['🚶', tr('«Πάμε βόλτα;»'), tr('Ρώτα τους Walking Buddies σου αν πάνε για βόλτα.'), 'pingNew'],
    group_walk: ['👥', tr('Ομαδική βόλτα'), tr('Περπάτησε σε μια ομαδική βόλτα και κατέγραψέ τη.'), 'events'],
    post: ['📝', tr('Μια ανάρτηση'), tr('Μοιράσου κάτι στη ροή.'), 'compose'],
    squad_walk: ['👯', tr('Βόλτα για την παρέα'), tr('Περπάτησε όσο είσαι μέλος μιας παρέας.'), 'squads'],
    moment: ['📸', tr('Ένα Moment'), tr('Κράτησε μια στιγμή σε μια βόλτα σου.'), 'record'],
    new_area: ['🧭', tr('Νέα γειτονιά'), tr('Περπάτησε σε μέρος της πόλης όπου δεν είχες περπατήσει ποτέ.'), 'map'],
    route: ['🛤️', tr('Περπάτησε μια διαδρομή'), tr('Ακολούθησε ολόκληρη μια διαδρομή με «Περπάτησέ την».'), 'plans'],
    plan: ['✏️', tr('Σχεδίασε διαδρομή'), tr('Σχεδίασε μια διαδρομή στον χάρτη.'), 'planner'],
    tour_stop: ['🎧', tr('Στάση ξενάγησης'), tr('Φτάσε σε μια στάση μιας ξενάγησης.'), 'tours'],
    cards_2: ['🃏', tr('2 κάρτες τόπων'), tr('Ξεκλείδωσε 2 νέες κάρτες τόπων περπατώντας κοντά σε αξιοθέατα.'), 'places'],
};
const LINES = [[0, 1, 2], [3, 4, 5], [6, 7, 8], [0, 3, 6], [1, 4, 7], [2, 5, 8], [0, 4, 8], [2, 4, 6]];
const SEASONS = { winter: ['❄️', tr('Χειμώνας')], spring: ['🌸', tr('Άνοιξη')], summer: ['☀️', tr('Καλοκαίρι')], autumn: ['🍂', tr('Φθινόπωρο')] };
const DISTANCE = new Set(['km_10', 'long_5']);

const backButton = `<button class="back" data-back>${tr('‹ Πίσω')}</button>`;
const bar = (pct) => `<span class="progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="${pct}"><i style="width:${pct}%"></i></span>`;
const linesText = (n) => (n === 1 ? tr('1 γραμμή') : tr('{n} γραμμές', { n }));
const daysLeft = (n) => (n <= 1 ? tr('Τελευταία μέρα') : tr('Απομένουν {n} μέρες', { n }));
/** "Χειμώνας 2026–27", "Άνοιξη 2027". */
const seasonName = (s) => `${SEASONS[s.name]?.[1] || ''} ${s.name === 'winter' ? `${s.year}–${String(s.year + 1).slice(2)}` : s.year}`; // esc-check: a key of SEASONS picks our own text; callers escape the result
const progressText = (q) => (DISTANCE.has(q.code) ? tr('{done} από {goal} km', { done: km(q.progress), goal: km(q.goal).replace(/[.,]00$/, '') }) : `${q.progress}/${q.goal}`);

/** The Feed's small card: nine dots and how far the card is. */
export function bingoMini(b) {
    return `<button type="button" class="bingo-mini${b.full ? ' bingo-mini--full' : ''}" data-bingo>
        <span class="bingo-mini__grid" aria-hidden="true">${b.done.map((d) => `<i${d ? ' class="on"' : ''}></i>`).join('')}</span>
        <span class="bingo-mini__text"><strong>${b.full ? '🎉 ' + tr('Μπίνγκο!') : tr('Μπίνγκο της εβδομάδας')}</strong>
            <span class="small">${tr('{n}/9 τετράγωνα', { n: b.squares })} · ${esc(linesText(b.lines))}</span>
            <span class="muted small">${esc(daysLeft(b.days_left))}</span></span>
        ${b.to_celebrate ? '<span class="bingo-mini__new" aria-hidden="true">✨</span>' : ''}
        <span aria-hidden="true">›</span>
    </button>`;
}

export async function viewBingo() {
    app.innerHTML = `${backButton}<h1>${tr('Μπίνγκο της εβδομάδας')}</h1><p class="muted" style="margin-top:1rem">${tr('Φόρτωση…')}</p>`;
    app.querySelector('[data-back]').addEventListener('click', () => goBack('profile'));
    let b;
    try {
        b = (await api('/bingo')).data;
    } catch (e) {
        if (!isCurrent('bingo')) return;
        app.innerHTML = `${backButton}<h1>${tr('Μπίνγκο της εβδομάδας')}</h1><p class="error" style="margin-top:1rem">${esc(e.message)}</p>`;
        app.querySelector('[data-back]').addEventListener('click', () => goBack('profile'));
        return;
    }
    if (!isCurrent('bingo')) return;
    const inLine = new Set(b.lines.flatMap((i) => LINES[i]));
    const done = b.squares.filter((q) => q.done).length;
    app.innerHTML = `${backButton}
        <h1>${tr('Μπίνγκο της εβδομάδας')}</h1>
        <p class="muted small">${tr('Ίδια κάρτα για όλους, καινούρια κάθε Δευτέρα.')} ${esc(daysLeft(b.days_left))}.</p>
        <div class="bingo${b.full ? ' bingo--full' : ''}" role="list">
            ${b.squares.map((q, i) => `<button type="button" role="listitem" class="bingo__sq bingo__sq--${esc(q.category)}${q.done ? ' bingo__sq--done' : ''}${inLine.has(i) ? ' bingo__sq--line' : ''}" data-sq="${i}">
                <span class="bingo__icon" aria-hidden="true">${TASKS[q.code]?.[0] || '⭐'}</span>
                <span class="bingo__name">${esc(TASKS[q.code]?.[1] || '')}</span>
                <span class="bingo__state small">${q.done ? '✓' : esc(progressText(q))}</span>
            </button>`).join('')}
        </div>
        <p class="bingo-sum"><strong>${tr('{n}/9 τετράγωνα', { n: done })}</strong> · ${esc(linesText(b.lines.length))}${b.full ? ' · 🎉 ' + tr('Γεμάτη κάρτα!') : ''}</p>
        <p class="muted small">${tr('Κάθε γραμμή, οριζόντια, κάθετη ή διαγώνια: +{line} πόντοι. Γεμάτη κάρτα: +{card} πόντοι και η σφραγίδα της εποχής.', { line: b.points.line, card: b.points.card })}</p>
        ${b.full ? `<div class="row"><button class="button button--route" data-story>📸 ${tr('Story')}</button></div>` : ''}
        ${b.last_week ? `<p class="muted small" style="margin-top:0.8rem">${tr('Την προηγούμενη εβδομάδα: {n}/9 τετράγωνα', { n: b.last_week.squares })} · ${esc(linesText(b.last_week.lines))}${b.last_week.full ? ' 🎉' : ''}</p>` : ''}
        <p class="error" id="err" role="alert"></p>
        <h2 class="section-title">${tr('Οι Walking Buddies σου')}</h2>
        ${b.buddies.length ? `<ul class="bingo-buddies">${b.buddies.map((x) => `<li><button type="button" class="linkish" data-user="${x.user.id}">${esc(name(x.user))}</button>
            <span class="small">${x.squares}/9 · ${esc(linesText(x.lines))}${x.full ? ' · 🎉' : ''}</span></li>`).join('')}</ul>`
            : `<p class="muted small">${tr('Κανένας Walking Buddy σου δεν έχει τετράγωνο αυτή την εβδομάδα ακόμη. Στείλε ένα «Πάμε βόλτα;».')}</p>`}
        <label class="switch" style="margin-top:0.8rem"><input type="checkbox" id="show-bingo" ${b.show_to_buddies ? 'checked' : ''}>
            <span>${tr('Να βλέπουν οι Walking Buddies μου πόσα τετράγωνα και γραμμές έχω (ποτέ ποια)')}</span></label>
        <h2 class="section-title">${tr('Σφραγίδες εποχών')}</h2>
        ${b.stamps.length ? `<ul class="stamps">${b.stamps.map((s) => `<li class="stamp stamp--${esc(s.name)}"><span class="stamp__icon" aria-hidden="true">${/* esc-check: our own icon */ SEASONS[s.name]?.[0] || '⭐'}</span>
            <strong>${esc(seasonName(s))}</strong><span class="muted small">${s.cards === 1 ? tr('1 γεμάτη κάρτα') : tr('{n} γεμάτες κάρτες', { n: s.cards })}</span></li>`).join('')}</ul>` : ''}
        ${b.stamps.some((s) => s.key === b.season.key) ? '' : `<p class="muted small">${tr('Γέμισε μια κάρτα για τη σφραγίδα: {season}.', { season: esc(seasonName(b.season)) })}</p>`}`;
    app.querySelector('[data-back]').addEventListener('click', () => goBack('profile'));
    app.querySelectorAll('[data-sq]').forEach((el) => el.addEventListener('click', () => squareSheet(b.squares[Number(el.dataset.sq)])));
    app.querySelectorAll('.bingo-buddies [data-user]').forEach((el) => el.addEventListener('click', () => show('user', Number(el.dataset.user))));
    app.querySelector('[data-story]')?.addEventListener('click', (e) => storyCard(b, e.target, app.querySelector('#err')));
    const toggle = app.querySelector('#show-bingo');
    toggle.addEventListener('change', async () => {
        toggle.disabled = true;
        try {
            const r = await api('/profile/me/privacy', { method: 'PATCH', body: { bingo_buddies: toggle.checked } });
            toggle.checked = r.data.privacy?.bingo_buddies !== false;
        } catch (x) {
            toggle.checked = !toggle.checked;
            app.querySelector('#err').textContent = x.message;
        } finally {
            toggle.disabled = false;
        }
    });
    if (b.new_lines.length || b.full_new) celebrateLines(b);
}

/** One square: what it takes, how far, and the screen that helps. */
function squareSheet(q) {
    const [icon, title, how, go] = TASKS[q.code] || ['⭐', '', '', null];
    const el = sheet(`<div class="ach-detail">
            <span class="bingo__big" aria-hidden="true">${icon}</span>
            <h2>${esc(title)}</h2>
            <p class="muted">${esc(how)}</p>
            ${q.done ? `<p class="small">✓ ${tr('Έγινε αυτή την εβδομάδα')}</p>` : `${bar(Math.round((q.progress / q.goal) * 100))}<p class="small">${esc(progressText(q))}</p>`}
        </div>
        <div class="row">${!q.done && go ? `<button class="button button--route" data-go>${tr('Πάμε')}</button>` : ''}
            <button class="button button--quiet" data-close>${tr('Κλείσιμο')}</button></div>`);
    el.querySelector('[data-go]')?.addEventListener('click', () => { el.remove(); show(go); });
}

/** New lines (or the full card) since the app last showed them: confetti, then they count as seen. */
function celebrateLines(b) {
    if (document.querySelector('.sheet')) return;
    api('/bingo/seen', { method: 'POST', body: {} }).catch(() => {});
    navigator.vibrate?.([40, 60, 40, 60, 120]);
    const n = b.new_lines.length;
    const el = sheet(`<div class="celebrate">
            <div class="confetti" aria-hidden="true">${Array.from({ length: 28 }, (_, i) => `<i style="--i:${i}"></i>`).join('')}</div>
            <p class="celebrate__kicker">${b.full_new ? tr('Μπίνγκο!') : n === 1 ? tr('Νέα γραμμή!') : tr('{n} νέες γραμμές!', { n })}</p>
            <span class="bingo__big" aria-hidden="true">${b.full_new ? '🎉' : '✨'}</span>
            <h2>${b.full_new ? tr('Γέμισες την κάρτα της εβδομάδας') : esc(linesText(b.lines.length)) + ' ' + tr('στην κάρτα σου')}</h2>
            <p class="muted">${b.full_new ? tr('+{n} πόντοι και η σφραγίδα: {season}.', { n: b.points.card, season: esc(seasonName(b.season)) })
                : tr('+{n} πόντοι', { n: n * b.points.line })}</p>
        </div>
        <div class="row">${b.full_new ? `<button class="button button--route" data-story>📸 ${tr('Story')}</button>` : ''}
            <button class="button button--quiet" data-close>${tr('Συνέχεια')}</button></div>
        <p class="error" role="alert"></p>`);
    el.querySelector('[data-story]')?.addEventListener('click', (e) => storyCard(b, e.target, el.querySelector('.error')));
}

/** A 1080×1920 card for stories: the full card, the season and the person. Shared as a PNG. */
async function storyCard(b, button, out) {
    button.disabled = true;
    try {
        const me = await myProfile();
        const c = document.createElement('canvas');
        c.width = 1080; c.height = 1920;
        const ctx = c.getContext('2d');
        const font = (size, weight = 700) => `${weight} ${size}px "Segoe UI", Roboto, "Noto Sans", sans-serif`;
        const bg = ctx.createLinearGradient(0, 0, 1080, 1920);
        bg.addColorStop(0, '#14324A'); bg.addColorStop(0.55, '#1C7C8C'); bg.addColorStop(1, '#F47A5E');
        ctx.fillStyle = bg; ctx.fillRect(0, 0, 1080, 1920);
        const colours = ['#F47A5E', '#F2C230', '#6FD0C4', '#E0457E', '#FFFFFF'];
        for (let i = 0; i < 70; i++) {
            const x = (i * 263) % 1080, y = (i * 577) % 1700 + 60, w = 10 + (i % 4) * 5;
            ctx.save(); ctx.translate(x, y); ctx.rotate((i * 37) % 180 * Math.PI / 180);
            ctx.globalAlpha = 0.45; ctx.fillStyle = colours[i % colours.length]; ctx.fillRect(-w / 2, -4, w, 8); ctx.restore();
        }
        ctx.globalAlpha = 1;
        ctx.textAlign = 'center';
        ctx.fillStyle = '#FFFFFF';
        ctx.font = font(44, 800);
        ctx.letterSpacing = '10px';
        ctx.fillText('CITYROVA', 540, 160);
        ctx.letterSpacing = '0px';
        ctx.fillStyle = '#F2C230';
        ctx.font = font(110, 800);
        ctx.fillText(tr('Μπίνγκο!'), 540, 340);
        ctx.fillStyle = '#FFFFFF';
        ctx.font = font(44, 600);
        ctx.fillText(tr('Γέμισα την κάρτα της εβδομάδας'), 540, 420);
        // The nine squares.
        const size = 250, gap = 24, left = (1080 - 3 * size - 2 * gap) / 2, top = 520;
        b.squares.forEach((q, i) => {
            const x = left + (i % 3) * (size + gap), y = top + Math.floor(i / 3) * (size + gap);
            ctx.fillStyle = 'rgba(255,255,255,0.95)';
            ctx.beginPath(); ctx.roundRect(x, y, size, size, 36); ctx.fill();
            ctx.fillStyle = '#14324A';
            ctx.font = font(110, 400);
            ctx.textBaseline = 'middle';
            ctx.fillText(TASKS[q.code]?.[0] || '⭐', x + size / 2, y + size / 2 - 24);
            ctx.textBaseline = 'alphabetic';
            ctx.font = font(28, 700);
            ctx.fillText(TASKS[q.code]?.[1] || '', x + size / 2, y + size - 34, size - 24);
            ctx.fillStyle = '#1C7C8C';
            ctx.beginPath(); ctx.arc(x + size - 34, y + 34, 22, 0, Math.PI * 2); ctx.fill();
            ctx.fillStyle = '#FFFFFF';
            ctx.font = font(28, 800);
            ctx.textBaseline = 'middle';
            ctx.fillText('✓', x + size - 34, y + 36);
            ctx.textBaseline = 'alphabetic';
        });
        ctx.fillStyle = '#FFFFFF';
        ctx.font = font(52, 800);
        ctx.fillText(`${SEASONS[b.season.name]?.[0] || ''} ${seasonName(b.season)}`, 540, 1440); // esc-check: drawn on a canvas, not HTML
        ctx.font = font(44, 700);
        ctx.fillText(me?.profile ? name(me.profile) : '', 540, 1700);
        ctx.fillStyle = '#FFF3E8';
        ctx.font = font(34, 600);
        ctx.fillText('cityrova.gr', 540, 1850);

        const data = c.toDataURL('image/png');
        if (!Share || !Files) {
            const w = window.open();
            if (w) w.document.write(`<img src="${data}" style="max-width:100%">`);
            return;
        }
        const file = await Files.writeFile({ path: 'cityrova-bingo-' + b.week_start + '.png', data: data.split(',')[1], directory: 'CACHE' });
        await Share.share({ title: 'CITYROVA', files: [file.uri], dialogTitle: tr('Μοιράσου το μπίνγκο σου') }).catch((e) => {
            if (!/cancel/i.test(e.message || '')) throw e;
        });
    } catch (e) {
        out.textContent = e.message;
    } finally {
        button.disabled = false;
    }
}
