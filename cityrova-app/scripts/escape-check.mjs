// Checks that the app's templates never put a server text field into a page unescaped (the kind of bug found in
// Phase 9 step 10, a club's name inside the post composer). It reads every ${…} in the template strings of
// www/*.js and fails when one uses a text field the server sends (a name, a body, a title, a URL…) or a helper
// that returns one (name(), cityName()) outside esc() or encodeURIComponent().
// A field only tested (a ? b : c, a && b, a === b, !a) never reaches the page and is not a problem.
// A ${…} that is safe for another reason says so with a comment on its line, for example:
//   // esc-check: escaped inside linkHead()
// Run: node scripts/escape-check.mjs   (exit 1 on any problem)

import { readFileSync, readdirSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const www = join(dirname(fileURLToPath(import.meta.url)), '..', 'www');

// Text the server sends that a person (or the server's settings) wrote, under any object.
export const TEXT_FIELDS = [
    'name', 'display_name', 'username', 'full_name', 'first_name', 'email', 'bio', 'body', 'text', 'text_content',
    'title', 'description', 'caption', 'message', 'details', 'note', 'reason', 'label', 'area_label',
    'meeting_point_label', 'city_name', 'slug', 'url', 'thumb_url', 'medium_url', 'large_url', 'avatar_url',
    'cover_url', 'share_url', 'web_url',
];
// Functions that return such text.
export const TEXT_HELPERS = ['name', 'cityName'];
// What makes it safe: HTML escaping, URL encoding for a path or query, or a helper reviewed to escape all it
// inserts (profile.js avatar(): its URL and initial go through esc(); postparts.js textHtml(): every piece of the
// text goes through esc(), only the buttons around mentioned names are added).
const SAFE_WRAPPERS = ['esc', 'encodeURIComponent', 'avatar', 'textHtml'];

const FIELD = new RegExp(`\\.(?:${TEXT_FIELDS.join('|')})\\b(?!\\s*\\()`, 'g');
const HELPER = new RegExp(`(?<![\\w.$])(?:${TEXT_HELPERS.join('|')})\\s*\\(`, 'g');
const WRAPPER = new RegExp(`(?<![\\w.$])(?:${SAFE_WRAPPERS.join('|')})\\s*\\($`);

/**
 * Finds the ${…} expressions of every template literal in a JavaScript source. Strings, comments and regular
 * expressions are skipped; a template inside an expression is blanked out there and its own ${…} are listed
 * separately. Returns [{ expr, line }].
 */
export function interpolations(src) {
    const out = [];
    let i = 0;
    let line = 1;
    let prev = ''; // the last significant character, to tell a regex from a division

    const advance = () => { if (src[i] === '\n') line++; i++; };
    const skipString = (q) => { advance(); while (i < src.length && src[i] !== q) { if (src[i] === '\\') advance(); advance(); } advance(); };
    const skipRegex = () => {
        advance();
        let cls = false;
        while (i < src.length && src[i] !== '\n') {
            if (src[i] === '\\') { advance(); advance(); continue; }
            if (src[i] === '[') cls = true;
            else if (src[i] === ']') cls = false;
            else if (src[i] === '/' && !cls) break;
            advance();
        }
        advance();
        while (/[a-z]/i.test(src[i] ?? '')) advance();
    };
    // Reads a template from the backtick; returns its text with each ${…} kept, nested templates blanked.
    const template = () => {
        advance();
        while (i < src.length && src[i] !== '`') {
            if (src[i] === '\\') { advance(); advance(); continue; }
            if (src[i] === '$' && src[i + 1] === '{') {
                advance(); advance();
                const start = line;
                const expr = code('}');
                out.push({ expr, line: start });
                advance();
                continue;
            }
            advance();
        }
        advance();
    };
    // Reads code up to the closing character at depth 0; returns it with nested templates blanked to ``.
    const code = (close) => {
        let text = '';
        let depth = 0;
        while (i < src.length) {
            const c = src[i];
            if (depth === 0 && c === close) return text;
            if (c === '/' && src[i + 1] === '/') { while (i < src.length && src[i] !== '\n') advance(); continue; }
            if (c === '/' && src[i + 1] === '*') { advance(); advance(); while (i < src.length && !(src[i] === '*' && src[i + 1] === '/')) advance(); advance(); advance(); continue; }
            if (c === '\'' || c === '"') { const s = i; skipString(c); text += src.slice(s, i); prev = c; continue; }
            if (c === '`') { template(); text += '``'; prev = '`'; continue; }
            if (c === '/' && (prev === '' || /[(,=:[!&|?{};+\-*%<>~^]/.test(prev) || /\b(?:return|typeof|case|of|in)$/.test(text.trimEnd()))) {
                const s = i; skipRegex(); text += src.slice(s, i); prev = '/'; continue;
            }
            if (c === '{' || c === '(' || c === '[') depth++;
            if (c === '}' || c === ')' || c === ']') depth--;
            text += c;
            if (!/\s/.test(c)) prev = c;
            advance();
        }
        return text;
    };
    while (i < src.length) {
        code('\u0000');
        if (i < src.length) advance();
    }
    return out;
}

/** True when the match at `at` in expr sits inside an esc(…) or encodeURIComponent(…) call. */
function wrapped(expr, at) {
    let depth = 0;
    for (let j = at - 1; j >= 0; j--) {
        const c = expr[j];
        if (c === ')' || c === ']' || c === '}') depth++;
        else if (c === '(' || c === '[' || c === '{') {
            if (depth > 0) { depth--; continue; }
            if (c === '(' && WRAPPER.test(expr.slice(0, j + 1))) return true;
        }
    }
    return false;
}

/** True when the value at [at, end) is only tested: a condition, a comparison or negated. */
function onlyTested(expr, at, end) {
    const after = expr.slice(end).trimStart();
    const before = expr.slice(0, at).replace(/[\w$.?]+$/, '').trimEnd();
    return /^(?:\?(?![.?])|===?|!==?|&&|<=?|>=?)/.test(after) || /(?:!|===?|!==?|<=?|>=?|typeof)$/.test(before);
}

/** The unescaped server text in one source: [{ line, what, expr }]. */
export function problemsIn(src) {
    const lines = src.split('\n');
    const found = [];
    for (const { expr, line } of interpolations(src)) {
        const last = line + expr.split('\n').length - 1;
        if (lines.slice(line - 1, last).some((l) => l.includes('esc-check:'))) continue;
        // Strings inside the expression are not code ('.name' in a selector is not a field).
        const bare = expr.replace(/'(?:[^'\\]|\\.)*'|"(?:[^"\\]|\\.)*"/g, (s) => ' '.repeat(s.length));
        for (const re of [FIELD, HELPER]) {
            for (const m of bare.matchAll(re)) {
                // A field read as part of a longer member chain ends where its name ends; a helper is a call.
                if (re === FIELD && onlyTested(bare, m.index, m.index + m[0].length)) continue;
                if (!wrapped(bare, m.index)) found.push({ line, what: m[0].replace(/\s*\($/, '()'), expr: expr.trim().replace(/\s+/g, ' ').slice(0, 100) });
            }
        }
    }
    return found;
}

// The check checks itself first: what it must catch, and what it must leave alone.
const MUST_CATCH = [
    'x = `<p>${club.name}</p>`;',
    'x = `<b>${name(u)}</b>`;',
    "x = `<h1>${r.title || 'x'}</h1>`;",
    'x = `<img src="${m.media.thumb_url}">`;',
    "x = `${ok ? `<p>${c.body}</p>` : ''}`;",
    "x = `${list.map((c) => `<li>${c.description}</li>`).join('')}`;",
    "y = s.replace(/`/g, ''); x = `<i>${u.bio}</i>`;",
];
const MUST_PASS = [
    'x = `<p>${esc(club.name)}</p>`;',
    "x = `${c.caption ? `<p>${esc(c.caption)}</p>` : ''}`;",
    'x = `<li data-id="${u.id}">${u.followers_count}</li>`;',
    "x = `${document.querySelector('.name')}`;",
    'x = `/users/${encodeURIComponent(u.username)}`;',
    "x = `${avatar(u)}${!u.bio ? 'none' : ''}${a.slug === b ? ' selected' : ''}`;",
    "x = `${/* esc-check: escaped inside */ head(r.title)}`;",
    "// `${club.name}` in a comment\nx = '${club.name}';",
];
const selfTest = [
    ...MUST_CATCH.filter((s) => problemsIn(s).length === 0).map((s) => `missed: ${s}`),
    ...MUST_PASS.filter((s) => problemsIn(s).length > 0).map((s) => `false alarm: ${s}`),
];

if (process.argv[1] && fileURLToPath(import.meta.url) === process.argv[1]) {
    if (selfTest.length) {
        console.error('escape-check is broken:\n' + selfTest.join('\n'));
        process.exit(1);
    }
    const problems = [];
    let count = 0;
    for (const file of readdirSync(www).filter((f) => f.endsWith('.js') && !f.startsWith('i18n'))) {
        const src = readFileSync(join(www, file), 'utf8');
        count += interpolations(src).length;
        for (const p of problemsIn(src)) problems.push(`${file}:${p.line}: ${p.what} not escaped in \${${p.expr}}`);
    }
    if (problems.length) {
        console.error(problems.join('\n'));
        console.error(`\n${problems.length} problem(s): wrap server text in esc() (or encodeURIComponent() in a URL)`);
        process.exit(1);
    }
    console.log(`escape ok: ${count} template values, no server text unescaped`);
}
