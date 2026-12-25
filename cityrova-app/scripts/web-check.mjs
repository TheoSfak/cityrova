// The web app's addresses (www/web.js): every screen gives an address that opens the same screen, and an address
// that names nothing, or something that cannot open from its address alone, opens none. Run by npm run check.

import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const www = join(dirname(fileURLToPath(import.meta.url)), '..', 'www');
let base = '/';
globalThis.document = { querySelector: () => ({ content: JSON.stringify({ base }) }) };
const problems = [];
const same = (a, b) => JSON.stringify(a ?? null) === JSON.stringify(b ?? null);

/** The screens of app.js, from its SCREENS table. */
const table = /const SCREENS = \{([\s\S]*?)\n\};/.exec(readFileSync(join(www, 'app.js'), 'utf8'))[1];
const screens = [...table.matchAll(/(\w+): \[(?:view\w+|\(id\))/g)].map((m) => m[1]);
if (screens.length < 60) problems.push(`only ${screens.length} screens found in app.js`);
/** Screens that need more than an id: they come back after a reload, but not from a copied address. */
const STATE_ONLY = new Set(['checkEmail', 'googleFinish', 'pendingDeletion', 'pingNew', 'people', 'zone', 'place', 'link', 'cities']);

for (base of ['/', '/cityrova/']) {
    const { address, screenAt } = await import(`../www/web.js?base=${encodeURIComponent(base)}`);
    for (const view of screens) {
        const tries = [undefined, 12, { id: 12 }, {}].map((arg) => screenAt(address(view, arg))).filter(Boolean);
        if (STATE_ONLY.has(view) ? tries.length : !tries.some((s) => s.view === view)) problems.push(`${view}: ${STATE_ONLY.has(view) ? 'should have no address of its own' : 'no address opens it (add it to web.js)'}`);
    }
    for (const [view, arg] of [['home'], ['walk', 5], ['eventChat', 7], ['profile'], ['profile', 'play'], ['fog', 'agios-nikolaos'], ['theme', '2026-12-21'],
        ['planner'], ['planner', 3], ['tourEdit', { id: 4 }], ['clubEdit', {}], ['editProfile', 'city']]) {
        const back = screenAt(address(view, arg));
        if (back?.view !== view || !same(back.arg, arg)) problems.push(`${view} ${JSON.stringify(arg)} → ${address(view, arg)} → ${JSON.stringify(back)}`);
    }
    for (const path of ['walk', 'walk/0', 'walk/x', 'walk/5/6', 'nothing', 'constructor', 'profile/other', 'fog/<b>', 'tour-edit', '../admin']) {
        if (screenAt(base + 'app/' + path)) problems.push(`/app/${path} should open no screen`);
    }
    if (screenAt(base + 'apple')) problems.push('/apple is not the app');
}
if (problems.length) {
    console.log(problems.join('\n'));
    process.exit(1);
}
console.log(`web addresses ok: ${screens.length} screens`);
