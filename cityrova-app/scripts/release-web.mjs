// Puts the app on the website, at cityrova.gr/app: copies www/ to cityrova-backend/public/assets/app/<version>/, where
// the version is made from the files themselves, and writes the version in cityrova-backend/config/webapp.php, which
// is what the page loads (WebAppController.php). The version before it stays, for tabs that are still open on it.
// Nothing is live until the repository is pushed.
// Run: npm run release:web                checks the app, then copies it
//      node scripts/release-web.mjs --check   only says whether the website has the app as it is now (exit 1 if not)

import { createHash } from 'node:crypto';
import { existsSync, mkdirSync, readFileSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { dirname, extname, join, relative } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const www = join(here, '..', 'www');
const backend = join(here, '..', '..', 'cityrova-backend');
const target = join(backend, 'public', 'assets', 'app');
const config = join(backend, 'config', 'webapp.php');
const app = JSON.parse(readFileSync(join(here, '..', 'package.json'), 'utf8')).version;

const TEXT = new Set(['.js', '.css', '.html', '.svg', '.json', '.txt', '']);
/** Every file with Unix line endings, as Git keeps them: the version is the same on every computer. */
function filesOf(root) {
    return readdirSync(root, { recursive: true, withFileTypes: true }).filter((f) => f.isFile())
        .map((f) => join(f.parentPath ?? f.path, f.name))
        .map((path) => {
            const raw = readFileSync(path);
            return { name: relative(root, path).replaceAll('\\', '/'), data: TEXT.has(extname(path)) ? Buffer.from(raw.toString('utf8').replaceAll('\r\n', '\n')) : raw };
        }).sort((a, b) => (a.name < b.name ? -1 : 1));
}
function versionOf(files) {
    const h = createHash('sha256');
    for (const f of files) h.update(f.name + '\0' + f.data.length + '\0').update(f.data);
    return h.digest('hex').slice(0, 12);
}
const saved = (key) => (existsSync(config) ? new RegExp(`'${key}' => '([^']*)'`).exec(readFileSync(config, 'utf8'))?.[1] : null) ?? '';

const files = filesOf(www);
const version = versionOf(files);
const live = saved('version');
const complete = (v) => /^[a-f0-9]{12}$/.test(v) && existsSync(join(target, v)) && versionOf(filesOf(join(target, v))) === v;

if (process.argv.includes('--check')) {
    const problem = live !== version ? `the website has version ${live || 'none'}, the app is now ${version}` : !complete(live) ? `the files of version ${live} are not as they were copied` : null;
    console.log(problem ? `web app: ${problem}. Run: npm run release:web` : `web app ok: ${version}`);
    process.exit(problem ? 1 : 0);
}

if (!complete(version)) {
    rmSync(join(target, version), { recursive: true, force: true });
    for (const f of files) {
        const to = join(target, version, f.name);
        mkdirSync(dirname(to), { recursive: true });
        writeFileSync(to, f.data);
    }
}
const previous = live === version ? saved('previous') : live;
for (const d of readdirSync(target, { withFileTypes: true })) {
    if (d.isDirectory() && /^[a-f0-9]{12}$/.test(d.name) && d.name !== version && d.name !== previous) rmSync(join(target, d.name), { recursive: true });
}
writeFileSync(config, `<?php

declare(strict_types=1);

// Written by "npm run release:web" (cityrova-app/scripts/release-web.mjs): do not edit by hand.
return [
    // The folder of public/assets/app/ that /app loads, the one before it, and the app's own version.
    'version' => '${version}',
    'previous' => '${previous}',
    'app' => '${app}',
];
`);
console.log(`web app ${app}: ${files.length} files in public/assets/app/${version}${previous ? `, ${previous} kept for open tabs` : ''}`);
