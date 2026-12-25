// The Profile's "Game" side: the one home of everything that is played. The level on the route line, the album of
// place cards over the city's fog, the weekly bingo, squads, challenges, coupons, the city ranking, achievements.
// Shares app.js's helpers; only functions are used from it at run time, so the import cycle is safe.

import { tr, intl } from './i18n.js';
import { app, api, esc, show, isCurrent, ICON } from './app.js';
import { myProfile } from './social.js';
import { LEVELS, achievementSummary } from './points.js';
import { kindOf } from './places.js';
import { rankingCard } from './leaderboard.js';

const INK = '#14324A';
/** Small drawings for some kinds of place; the others keep their emoji. */
const DRAWN = {
    fortress: ['#8ED8F0', `<path d="M8 108V56h10v-8h9v8h9v-8h9v8h9v-8h9v8h30v-8h8v8h11v52z" fill="#F3D29A"/><path d="M63 56h49v52H63z" fill="#D9A860"/><path d="M28 108V88a11 11 0 0 1 22 0v20z" fill="${INK}"/><path d="M74 76h8v12h-8zM92 76h8v12h-8z" fill="${INK}"/><path d="M39 48V22" stroke="${INK}" stroke-width="3"/><path d="M40 22h20l-6 6 6 6H40z" fill="#E0457E"/>`],
    fountain: ['#C2306F', `<path d="M14 88h92l-8 20H22z" fill="#EEF2EF"/><path d="M20 88h80v-5H20z" fill="#4FCFC0"/><path d="M54 84h12V58H54z" fill="#EEF2EF"/><path d="M34 52h52c0 8-10 12-26 12S34 60 34 52z" fill="#EEF2EF"/><path d="M34 52h52v-4H34z" fill="#4FCFC0"/><path d="M60 46V24M60 26c-8-8-16-2-17 14M60 26c8-8 16-2 17 14" stroke="#4FCFC0" stroke-width="4.5" fill="none" stroke-linecap="round"/>`],
    worship: ['#F7C52B', `<path d="M26 108V66h68v42z" fill="#fff"/><path d="M36 66a24 24 0 0 1 48 0z" fill="#C2306F"/><path d="M57 42h6V30h-6z" fill="#C2306F"/><path d="M60 14v16M54 20h12" stroke="${INK}" stroke-width="3.5" stroke-linecap="round"/><path d="M50 108V90a10 10 0 0 1 20 0v18z" fill="${INK}"/><path d="M34 78h8v12h-8zM78 78h8v12h-8z" fill="${INK}"/>`],
    monument: ['#1C7C8C', `<path d="M10 108V34h100v74z" fill="#F47A5E"/><path d="M6 28h108v8H6zM10 68h100v5H10z" fill="#fff"/>${[18, 41, 64, 87].map((x) => `<path d="M${x} 108V90a7.5 7.5 0 0 1 15 0v18zM${x} 66V52a7.5 7.5 0 0 1 15 0v14z" fill="${INK}"/>`).join('')}`],
};

function stampOf(kind) {
    const art = DRAWN[kind];
    return art ? `<span class="album__card" style="--card:${art[0]}"><svg viewBox="0 0 120 120" aria-hidden="true">${art[1]}</svg></span>`
        : `<span class="album__card" style="--card:#8ED8F0" aria-hidden="true"><i>${kindOf(kind)[0]}</i></span>`;
}

/** The fog behind the album: a field of hexagons, some of them walked. */
const HEXES = (() => {
    let out = '';
    for (let r = 0; r < 8; r++) {
        for (let c = 0; c < 14; c++) {
            const x = c * 34.6 + (r % 2 ? 17.3 : 0), y = r * 30, lit = Math.hypot(x - 300, y - 85) < 62 && (r + c) % 5 !== 0;
            out += `<path class="${lit ? 'on' : (r * 5 + c * 3) % 4 ? '' : 'dim'}" d="M${x} ${y - 19}l16.5 9.5v19l-16.5 9.5-16.5-9.5v-19z"/>`;
        }
    }
    return out;
})();

/** The level as a stretch of the route: how far along it is to the next stop. */
function levelHtml(x) {
    const n = Number(x?.level) || 1, [icon, title] = LEVELS[n] || LEVELS[1];
    const pct = Math.max(0, Math.min(100, Number(x?.pct || 0))), at = 8 + pct * 3.24;
    const left = x?.next_xp ? Math.max(0, x.next_xp - (x.xp ?? 0)) : 0;
    return `<section class="level" aria-label="${tr('Επίπεδο XP')}">
        <div class="level__top"><h1>${tr('Επίπεδο {n}', { n })}</h1>
            <span>${x?.next_xp ? tr('{n} XP ως το επίπεδο {next}', { n: left.toLocaleString(intl), next: n + 1 }) : tr('Ανώτατο επίπεδο!')}</span></div>
        <svg viewBox="0 0 340 40" aria-hidden="true"><path class="level__road" d="M8 20H332"/><path class="level__done" d="M8 20H${at}"/>
            ${[0, 25, 50, 75, 100].map((p) => `<circle class="${p <= pct ? 'on' : ''}" cx="${8 + p * 3.24}" cy="20" r="7"/>`).join('')}
            <circle class="level__me" cx="${at}" cy="20" r="13"/><circle class="level__dot" cx="${at}" cy="20" r="5.5"/></svg>
        <p>${icon} ${esc(title)}<span>${(x?.xp ?? 0).toLocaleString(intl)} XP</span></p>
    </section>`;
}

const tile = (go, cls, art, title) => `<button type="button" class="tile ${cls}" data-go="${go}">${art}
    <span class="tile__text"><strong>${title}</strong><span data-sub="${go}">&nbsp;</span></span></button>`;
const photo = (n) => `<img src="img/${n}.webp" alt="">`;
const grid = (done) => `<span class="tile__grid" aria-hidden="true">${done.map((d) => `<i${d ? ' class="on"' : ''}></i>`).join('')}</span>`;

/** Fills the Game side under the Profile's switch. */
export async function viewPlay(box) {
    const alive = () => box.isConnected && isCurrent('profile');
    box.innerHTML = `<div id="level">${levelHtml(null)}</div>
        <div class="album">
            <svg class="album__fog" viewBox="0 0 390 220" preserveAspectRatio="xMidYMid slice" aria-hidden="true">${HEXES}</svg>
            <button type="button" class="album__open" data-go="places">
                <span class="album__count" id="album-count">&nbsp;</span><strong>${tr('Κάρτες τόπων')}</strong><span id="album-last">${tr('Περπάτησε κοντά σε ένα αξιοθέατο για να ξεκλειδώσεις την κάρτα του')}</span>
            </button>
            <span class="album__cards" id="album-cards" aria-hidden="true">${stampOf('fortress')}${stampOf('fountain')}</span>
            <button type="button" class="album__map" data-go="fog">${ICON.map}<span id="fog-pct">${tr('Εξερεύνηση πόλης')}</span></button>
        </div>
        <div class="tiles">
            ${tile('bingo', 'tile--lemon', `<span id="bingo-grid">${grid(Array(9).fill(false))}</span>`, tr('Μπίνγκο'))}
            ${tile('squads', 'tile--photo', photo('street'), tr('Παρέες'))}
            ${tile('challenges', 'tile--photo', photo('dusk'), tr('Προκλήσεις'))}
            ${tile('coupons', 'tile--sea', ICON.gift, tr('Κουπόνια'))}
        </div>
        <button type="button" class="trophies" data-go="achievements">${ICON.cup}<span><strong>${tr('Επιτεύγματα και πόντοι')}</strong><span id="ach-sum"></span></span><span aria-hidden="true">›</span></button>
        <section id="ranking-box" hidden></section>`;
    box.querySelectorAll('[data-go]').forEach((b) => b.addEventListener('click', () => show(b.dataset.go)));
    const sub = (go, text) => { if (alive()) box.querySelector(`[data-sub="${go}"]`).textContent = text; };
    sub('bingo', tr('Εννιά μικροί στόχοι'));
    sub('squads', tr('Ένας στόχος μαζί'));
    sub('challenges', tr('Με όλους ή με το club σου'));
    sub('coupons', tr('Από τα σεντούκια'));
    achievementSummary(box.querySelector('#ach-sum'));
    rankingCard(box.querySelector('#ranking-box'));
    myProfile(60000).then((me) => { if (alive() && me?.profile?.xp_level) box.querySelector('#level').innerHTML = levelHtml(me.profile.xp_level); }).catch(() => {});
    api('/places').then(({ data: d }) => {
        if (!alive() || !d.city || !d.total) return;
        const mine = d.cards.filter((c) => c.unlocked).sort((a, b) => new Date(b.unlocked_at) - new Date(a.unlocked_at));
        box.querySelector('#album-count').innerHTML = `${d.unlocked}<small>/${d.total}</small>`;
        if (!mine.length) return;
        box.querySelector('#album-last').textContent = tr('Τελευταία: {name}', { name: mine[0].name });
        const two = [mine.find((c) => DRAWN[c.kind]) || mine[0], mine.find((c, i) => i && c.kind !== mine[0].kind)].filter(Boolean);
        box.querySelector('#album-cards').innerHTML = two.map((c) => stampOf(c.kind)).join('');
    }).catch(() => {});
    api('/explore/brief').then(({ data: b }) => {
        if (alive() && b.city) box.querySelector('#fog-pct').textContent = tr('{pct} χωρίς ομίχλη', { pct: Number(b.pct).toLocaleString(intl, { maximumFractionDigits: 1 }) + '%' });
    }).catch(() => {});
    api('/bingo?brief=1').then(({ data: b }) => {
        if (!alive() || !b) return;
        box.querySelector('#bingo-grid').innerHTML = grid(b.done);
        sub('bingo', b.full ? tr('Γεμάτη κάρτα!') : tr('{n} από 9 αυτή την εβδομάδα', { n: b.squares }));
    }).catch(() => {});
    api('/squads').then(({ data: list }) => {
        const asked = list.filter((s) => s.my_status === 'invited').length, mine = list.length - asked;
        if (asked) sub('squads', tr('Σε κάλεσαν!'));
        else if (mine) sub('squads', mine === 1 ? list[0].name : tr('{n} παρέες', { n: mine }));
    }).catch(() => {});
    api('/coupons').then(({ data: c }) => {
        if (c.active) sub('coupons', c.active === 1 ? tr('1 σε περιμένει') : tr('{n} σε περιμένουν', { n: c.active }));
    }).catch(() => {});
}
