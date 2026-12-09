// "My month": your own month of walking (kilometres, walks, the days you walked, your longest walk, badges,
// your rank in the city ranking if you are in it), month by month, and a 1080×1920 story card to share it.
// Nobody else sees this screen. The server sends a notification on the 1st that opens last month here.
// Shares app.js's helpers; only functions are used from it at run time, so the import cycle is safe.

import { tr, intl } from './i18n.js';
import { app, api, esc, name, goBack, isCurrent, cityName, Share, Files } from './app.js';
import { ACHIEVEMENTS } from './points.js';
import { myProfile } from './social.js';

const MONTHS = [tr('Ιανουάριος'), tr('Φεβρουάριος'), tr('Μάρτιος'), tr('Απρίλιος'), tr('Μάιος'), tr('Ιούνιος'),
    tr('Ιούλιος'), tr('Αύγουστος'), tr('Σεπτέμβριος'), tr('Οκτώβριος'), tr('Νοέμβριος'), tr('Δεκέμβριος')];
const WEEKDAYS = [tr('Δε'), tr('Τρ'), tr('Τε'), tr('Πε'), tr('Πα'), tr('Σα'), tr('Κυ')];

const monthLabel = (ym) => {
    const [y, m] = ym.split('-').map(Number);
    return `${MONTHS[m - 1]} ${y}`;
};
const num = (n, d = 1) => Number(n || 0).toLocaleString(intl, { maximumFractionDigits: d });
const hours = (minutes) => (minutes < 60 ? tr('{n} λεπτά', { n: minutes }) : tr('{n} ώρες', { n: num(minutes / 60) }));

/** Monday-first weeks of a month: blanks before the 1st, then each day with whether you walked. */
function calendar(d) {
    const [y, m] = d.month.split('-').map(Number);
    const lead = (new Date(y, m - 1, 1).getDay() + 6) % 7;
    const walked = new Set(d.days_walked);
    return [...Array(lead).fill(null), ...Array.from({ length: d.days_in_month }, (_, i) => ({ day: i + 1, on: walked.has(i + 1) }))];
}

/** Compared with the month before: "+12%" or "−8%", or null when there is nothing to compare. */
function change(d) {
    if (!d.before.km || !d.km) return null;
    const pct = Math.round(((d.km - d.before.km) / d.before.km) * 100);
    return pct === 0 ? null : `${pct > 0 ? '+' : '−'}${Math.abs(pct)}%`;
}

export async function viewMonth(month) {
    app.innerHTML = `<button class="back" data-back>${tr('‹ Πίσω')}</button><h1>${tr('Ο μήνας μου')}</h1><p class="muted">${tr('Φόρτωση…')}</p>`;
    app.querySelector('[data-back]').addEventListener('click', goBack);
    let d;
    try {
        d = (await api('/me/month' + (month ? '?month=' + encodeURIComponent(month) : ''))).data;
    } catch (e) {
        app.querySelector('p').outerHTML = `<p class="error">${esc(e.message)}</p>`;
        return;
    }
    if (!isCurrent('month')) return;
    const delta = change(d);
    const badges = d.achievements.filter((c) => ACHIEVEMENTS[c]);
    app.innerHTML = `<button class="back" data-back>${tr('‹ Πίσω')}</button>
        <h1>${tr('Ο μήνας μου')}</h1>
        <div class="month-nav">
            <button type="button" class="button button--quiet" data-month="${esc(d.previous_month || '')}" ${d.previous_month ? '' : 'disabled'} aria-label="${tr('Προηγούμενος μήνας')}">‹</button>
            <strong>${esc(monthLabel(d.month))}</strong>
            <button type="button" class="button button--quiet" data-month="${esc(d.next_month || '')}" ${d.next_month ? '' : 'disabled'} aria-label="${tr('Επόμενος μήνας')}">›</button>
        </div>
        ${d.walks === 0 ? `<p class="notice">${d.current ? tr('Δεν έχεις ακόμη βόλτα αυτόν τον μήνα. Η πρώτη μετράει!') : tr('Καμία βόλτα αυτόν τον μήνα.')}</p>` : `
        <div class="month-hero">
            <strong>${num(d.km)}</strong><span>km</span>
            ${delta ? `<small class="month-hero__delta">${tr('{pct} σε σχέση με τον προηγούμενο μήνα', { pct: delta })}</small>` : ''}
        </div>
        <div class="stats">
            <div><strong>${d.walks}</strong><span>${d.walks === 1 ? tr('βόλτα') : tr('βόλτες')}</span></div>
            <div><strong>${d.days_walked.length}</strong><span>${tr('μέρες με βόλτα')}</span></div>
            <div><strong>${esc(hours(d.active_minutes))}</strong><span>${tr('περπάτημα')}</span></div>
        </div>
        <ol class="month-cal" aria-label="${tr('Οι μέρες που περπάτησες')}">
            ${WEEKDAYS.map((w) => `<li class="month-cal__head" aria-hidden="true">${esc(w)}</li>`).join('')}
            ${calendar(d).map((c) => (c ? `<li class="${c.on ? 'month-cal__on' : ''}"><span class="visually-hidden">${c.day}: ${c.on ? tr('βόλτα') : tr('χωρίς βόλτα')}</span><i aria-hidden="true">${c.day}</i></li>` : '<li aria-hidden="true"></li>')).join('')}
        </ol>
        <ul class="month-facts">
            <li>📏 ${tr('Μεγαλύτερη βόλτα: {km} km', { km: num(d.longest_km) })}</li>
            ${d.best_day ? `<li>🔥 ${tr('Καλύτερη μέρα: {day}, {km} km', { day: esc(new Date(Number(d.month.slice(0, 4)), Number(d.month.slice(5)) - 1, d.best_day.day).toLocaleDateString(intl, { day: 'numeric', month: 'long' })), km: num(d.best_day.km) })}</li>` : ''}
            ${d.ranking ? `<li>🏆 ${tr('#{rank} στην κατάταξη: {city}', { rank: d.ranking.rank, city: esc(cityName(d.ranking.city)) })}</li>` : ''}
            ${d.group_walks ? `<li>👟 ${tr('Ομαδικές βόλτες: {n}', { n: d.group_walks })}</li>` : ''}
            ${d.cities > 1 ? `<li>🏙️ ${tr('Πόλεις: {n}', { n: d.cities })}</li>` : ''}
            ${d.points ? `<li>⭐ ${tr('Πόντοι: {n}', { n: num(d.points, 0) })}</li>` : ''}
        </ul>
        ${badges.length ? `<h2 class="section-title">${tr('Νέα επιτεύγματα')}</h2>
            <ul class="month-badges">${badges.map((c) => `<li><span aria-hidden="true">${ACHIEVEMENTS[c][0]}</span>${esc(ACHIEVEMENTS[c][1])}</li>`).join('')}</ul>` : ''}
        <div class="row"><button type="button" class="button button--route" data-share>${tr('Μοιράσου τον μήνα σου')}</button></div>
        <p class="error" aria-live="polite"></p>
        <p class="muted small">${tr('Αυτή τη σελίδα τη βλέπεις μόνο εσύ. Μετρούν οι βόλτες που πέρασαν τον έλεγχο. Στην κάρτα μπαίνουν μόνο οι αριθμοί, ποτέ η διαδρομή σου.')}</p>`}`;
    app.querySelector('[data-back]').addEventListener('click', goBack);
    app.querySelectorAll('[data-month]').forEach((b) => b.addEventListener('click', () => b.dataset.month && viewMonth(b.dataset.month)));
    app.querySelector('[data-share]')?.addEventListener('click', (e) => storyCard(d, e.target, app.querySelector('.error')));
}

/** A 1080×1920 card for stories: the month's kilometres, walks, days and calendar. Never a route or a place. */
async function storyCard(d, button, out) {
    button.disabled = true;
    out.textContent = '';
    try {
        const me = await myProfile().catch(() => null);
        const c = document.createElement('canvas');
        c.width = 1080; c.height = 1920;
        const ctx = c.getContext('2d');
        const font = (size, weight = 700) => `${weight} ${size}px "Segoe UI", Roboto, "Noto Sans", sans-serif`;
        const bg = ctx.createLinearGradient(0, 0, 1080, 1920);
        bg.addColorStop(0, '#F47A5E'); bg.addColorStop(0.45, '#E0457E'); bg.addColorStop(1, '#14324A');
        ctx.fillStyle = bg; ctx.fillRect(0, 0, 1080, 1920);
        ctx.textAlign = 'center';
        ctx.fillStyle = '#FFFFFF';
        ctx.font = font(44, 800);
        ctx.letterSpacing = '10px';
        ctx.fillText('CITYROVA', 540, 150);
        ctx.letterSpacing = '0px';
        ctx.font = font(56, 800);
        ctx.fillText(tr('Ο μήνας μου'), 540, 290);
        ctx.fillStyle = '#FFE7A3';
        ctx.font = font(48, 700);
        ctx.fillText(monthLabel(d.month), 540, 360);

        // The kilometres, big.
        ctx.fillStyle = '#FFFFFF';
        ctx.font = font(260, 900);
        ctx.fillText(num(d.km), 540, 640);
        ctx.font = font(64, 800);
        ctx.fillText('km', 540, 730);

        // Three numbers on white cards.
        const cards = [[String(d.walks), d.walks === 1 ? tr('βόλτα') : tr('βόλτες')], [String(d.days_walked.length), tr('μέρες με βόλτα')], [hours(d.active_minutes), tr('περπάτημα')]];
        cards.forEach(([big, small], i) => {
            const x = 70 + i * 320;
            ctx.fillStyle = 'rgba(255,255,255,0.95)';
            ctx.beginPath(); ctx.roundRect(x, 820, 300, 200, 36); ctx.fill();
            ctx.fillStyle = '#14324A';
            ctx.font = font(big.length > 6 ? 52 : 72, 900);
            ctx.fillText(big, x + 150, 925);
            ctx.font = font(32, 700);
            ctx.fillStyle = '#4A6274';
            ctx.fillText(small, x + 150, 980);
        });

        // The calendar: a dot for each day, filled on the days walked.
        const cells = calendar(d);
        const size = 92, gap = 14, left = (1080 - (7 * size + 6 * gap)) / 2, top = 1100;
        cells.forEach((cell, i) => {
            if (!cell) return;
            const x = left + (i % 7) * (size + gap) + size / 2, y = top + Math.floor(i / 7) * (size + gap) + size / 2;
            ctx.beginPath(); ctx.arc(x, y, size / 2, 0, Math.PI * 2);
            ctx.fillStyle = cell.on ? '#F2C230' : 'rgba(255,255,255,0.16)';
            ctx.fill();
            ctx.fillStyle = cell.on ? '#14324A' : 'rgba(255,255,255,0.75)';
            ctx.font = font(34, 800);
            ctx.textBaseline = 'middle';
            ctx.fillText(String(cell.day), x, y + 2);
            ctx.textBaseline = 'alphabetic';
        });

        const rows = Math.ceil(cells.length / 7);
        let y = top + rows * (size + gap) + 70;
        ctx.fillStyle = '#FFFFFF';
        ctx.font = font(44, 800);
        if (d.ranking) {
            // Canvas text, not HTML: nothing to escape.
            ctx.fillText('🏆 ' + tr('#{rank} στην κατάταξη: {city}', { rank: d.ranking.rank, city: cityName(d.ranking.city) }), 540, y);
            y += 70;
        }
        const icons = d.achievements.filter((code) => ACHIEVEMENTS[code]).slice(0, 6).map((code) => ACHIEVEMENTS[code][0]);
        if (icons.length) {
            ctx.font = font(70, 400);
            ctx.fillText(icons.join(' '), 540, y + 10);
        }
        ctx.fillStyle = '#FFFFFF';
        ctx.font = font(42, 700);
        if (me?.profile) ctx.fillText(name(me.profile), 540, 1790);
        ctx.fillStyle = '#B8C7CF';
        ctx.font = font(34, 600);
        ctx.fillText('cityrova.gr', 540, 1860);

        const data = c.toDataURL('image/png');
        if (!Share || !Files) {
            const w = window.open();
            if (w) w.document.write(`<img src="${data}" style="max-width:100%">`);
            return;
        }
        const file = await Files.writeFile({ path: 'cityrova-month-' + d.month + '.png', data: data.split(',')[1], directory: 'CACHE' });
        await Share.share({ title: 'CITYROVA', files: [file.uri], dialogTitle: tr('Μοιράσου τον μήνα σου') }).catch((e) => {
            if (!/cancel/i.test(e.message || '')) throw e;
        });
    } catch (e) {
        out.textContent = e.message;
    } finally {
        button.disabled = false;
    }
}
