// The app on a computer (cityrova.gr/app in a wide window): a second column. The screens are written for a phone, one
// thing under the other; here the parts named below move into an <aside> beside the rest, and app.css (html.web) sets
// both side by side. Back in a narrow window everything returns to its place. The phone app never runs this.

import { web } from './web.js';

const WIDE = matchMedia('(min-width: 64rem)');

/**
 * What stands in the second column of each screen, in this order. `left`: before the rest instead of after it.
 * `top`: what keeps the whole width, above both columns. `box`: where the screen's parts are, when not in <main>.
 */
const COLUMNS = {
    home: { side: ['#stops', '#happening', '#week-box', '#news'] },
    profile: { box: '#side', left: true, side: ['.me', '.stats', '#requests', '#week', '#buddies-card', '.menu', '.menu + p'] },
    user: { left: true, top: ['.topbar'], side: ['.topbar ~ :not(#user-posts-title, #user-posts, #user-tours, .badges, .section-title, .row, .wide-side)'] },
    club: { left: true, top: ['.topbar'], side: ['.me', '.me ~ p:not(#walks ~ *, .section-title ~ *)', '.stats', '#requests', '.main-act', '.act-tiles'] },
    squad: { left: true, top: ['.topbar'], side: ['.squad-hero', '.squad-week', '.main-act', '.act-tiles'] },
    challenge: { side: ['.block ~ .block'] },
    post: { side: ['#comments-title', '#comments-title ~ .row', '#comments', '#comment-form', '#comment-err'] },
    ping: { left: true, top: ['.back'], side: ['#head', '#meet'] },
    bingo: { side: ['.bingo ~ :not(.wide-side)'] },
    month: { side: ['.month-cal ~ :not(.wide-side)'] },
    buddies: { side: ['.invite-card', '.invite-card + .notice--button', 'p:has([data-reset])'] },
    walkers: { side: ['#me-hint', '.chips', '.walker-filters'] },
    tourEdit: { left: true, top: ['.back', 'h1'], side: ['#tour-form', '.block ~ .block'] },
    clubs: { side: ['.search', 'label:has(select)', '.chips'] },
};

let away = []; // what moved, each with the mark it left behind: [element, comment]

const inBox = (box, selector) => [...box.querySelectorAll(selector.split(/,(?![^(]*\))/).map((s) => ':scope > ' + s.trim()).join(','))];

function arrange(app, view) {
    const plan = COLUMNS[view], box = plan && (plan.box ? app.querySelector(plan.box) : app);
    if (!WIDE.matches || !box) return;
    let aside = box.querySelector(':scope > .wide-side');
    if (!aside) away = [];
    const move = plan.side.flatMap((s) => (view === 'home' ? [...box.querySelectorAll(s)] : inBox(box, s))).filter((el) => !el.closest('.wide-side'));
    if (!move.length) return;
    if (!aside) {
        aside = document.createElement('aside');
        aside.className = 'wide-side';
        if (plan.left) aside.classList.add('wide-side--left');
        const top = (plan.top || []).flatMap((s) => inBox(box, s));
        top.forEach((el) => el.classList.add('wide-top'));
        aside.style.setProperty('--from', top.length + 1);
        // Read in the order it is seen.
        if (plan.left) (top.at(-1) ? top.at(-1).after(aside) : box.prepend(aside)); else box.append(aside);
        height.disconnect();
        height.observe(aside);
        box.classList.add('has-side');
    }
    for (const el of move) {
        if (el.matches('.walker-filters')) el.open = true; // there is room for them
        const mark = document.createComment('');
        el.before(mark);
        away.push([el, mark]);
        aside.append(el);
    }
}

function putBack() {
    for (const [el, mark] of away) if (mark.isConnected) mark.replaceWith(el);
    away = [];
    document.querySelectorAll('.wide-side').forEach((x) => x.remove());
    document.querySelectorAll('.has-side').forEach((x) => x.classList.remove('has-side'));
}

/** A column taller than the window stays at its end while the other goes on, not at its start. */
const height = new ResizeObserver(([e]) => e.target.style.setProperty('--h', Math.ceil(e.target.offsetHeight) + 'px'));

/** Watches the screen: each view draws itself when its data arrives, and is arranged before the browser paints it. */
export function startWide(app, view) {
    if (!web) return;
    const go = () => arrange(app, view());
    new MutationObserver(go).observe(app, { childList: true, subtree: true });
    WIDE.addEventListener('change', () => { if (WIDE.matches) go(); else putBack(); });
}
