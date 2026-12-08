// Checks the app's English: every tr('…') text in www/*.js has an entry in www/i18n-en.js with
// the same {placeholders}, no Greek is left outside tr(), and no entry is unused.
// Run: node scripts/i18n-check.mjs   (exit 1 on any problem)

import { readFileSync, readdirSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const www = join(dirname(fileURLToPath(import.meta.url)), '..', 'www');
// Loaded as a data: URL so Node does not warn that www/ has no package.json saying "module".
const { EN } = await import('data:text/javascript;charset=utf-8,' + encodeURIComponent(readFileSync(join(www, 'i18n-en.js'), 'utf8')));

const GREEK = /[Ͱ-Ͽἀ-῿]/;
const CALL = /\btr\('((?:[^'\\]|\\.)*)'/g;
// Written in its own language on purpose (the language picker).
const ALLOWED = ['Ελληνικά'];

const problems = [];
const used = new Set();
const placeholders = (s) => [...s.matchAll(/\{(\w+)\}/g)].map((m) => m[1]).sort().join(',');

const files = readdirSync(www).filter((f) => f.endsWith('.js') && !f.startsWith('i18n'));
for (const file of files) {
    const src = readFileSync(join(www, file), 'utf8');
    for (const m of src.matchAll(CALL)) {
        const key = m[1].replace(/\\'/g, "'");
        used.add(key);
        if (!(key in EN)) problems.push(`${file}: no English for "${key}"`);
        else if (placeholders(key) !== placeholders(EN[key])) problems.push(`${file}: placeholders differ for "${key}"`);
    }
    // Greek left outside tr(): strip the calls, comments and the allowed words, then look.
    let rest = src.replace(CALL, "tr(''").replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');
    for (const word of ALLOWED) rest = rest.split(word).join('');
    rest.split('\n').forEach((line, i) => {
        if (GREEK.test(line)) problems.push(`${file}: Greek outside tr() near: ${line.trim().slice(0, 90)}`);
    });
}

// Tab labels in index.html are translated at boot (app.js) with their Greek text as the key.
const html = readFileSync(join(www, 'index.html'), 'utf8');
for (const m of html.matchAll(/<span class="tab__label">([^<]+)<\/span>/g)) {
    used.add(m[1].trim());
    if (!(m[1].trim() in EN)) problems.push(`index.html: no English for tab "${m[1].trim()}"`);
}

for (const key of Object.keys(EN)) {
    if (!used.has(key)) problems.push(`i18n-en.js: unused entry "${key}"`);
    if (GREEK.test(EN[key])) problems.push(`i18n-en.js: Greek in the English of "${key}"`);
}

if (problems.length) {
    console.error(problems.join('\n'));
    console.error(`\n${problems.length} problem(s)`);
    process.exit(1);
}
console.log(`i18n ok: ${used.size} texts, all translated`);
