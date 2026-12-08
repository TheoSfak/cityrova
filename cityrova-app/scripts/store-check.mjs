// Checks the Google Play store listing in fastlane/metadata/android/<locale>/ against Play's limits:
//   title.txt ≤ 30, short_description.txt ≤ 80, full_description.txt ≤ 4000, changelogs/<versionCode>.txt ≤ 500
//   characters, none empty and none carrying a [DEV] marker;
//   images/icon.png 512×512 PNG with alpha; images/featureGraphic.png 1024×500 PNG without alpha;
//   images/phoneScreenshots/ 2 to 8 PNG (without alpha) or JPEG, each side 320–3840 px, the long side at most
//   twice the short.
// Both locales must have the changelog of the versionCode in android/app/build.gradle.
// Run: node scripts/store-check.mjs (part of npm run check). Exit 1 on any problem.

import { existsSync, readFileSync, readdirSync, statSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const metadata = join(root, 'fastlane', 'metadata', 'android');
const LOCALES = ['el-GR', 'en-US'];
const TEXTS = { 'title.txt': 30, 'short_description.txt': 80, 'full_description.txt': 4000 };

const problems = [];
const versionCode = readFileSync(join(root, 'android', 'app', 'build.gradle'), 'utf8').match(/versionCode\s+(\d+)/)?.[1];
if (!versionCode) problems.push('android/app/build.gradle: no versionCode');

/** Width, height and whether it has alpha, from a PNG's or JPEG's header. */
function imageInfo(file) {
    const b = readFileSync(file);
    if (b.subarray(0, 8).equals(Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]))) {
        const type = b[25];
        const trns = b.includes(Buffer.from('tRNS'));
        return { kind: 'png', width: b.readUInt32BE(16), height: b.readUInt32BE(20), alpha: type === 4 || type === 6 || trns, bits: b[24] };
    }
    if (b[0] === 0xff && b[1] === 0xd8) {
        for (let i = 2; i < b.length - 9;) {
            if (b[i] !== 0xff) return null;
            const marker = b[i + 1];
            if (marker >= 0xc0 && marker <= 0xcf && ![0xc4, 0xc8, 0xcc].includes(marker)) {
                return { kind: 'jpeg', width: b.readUInt16BE(i + 7), height: b.readUInt16BE(i + 5), alpha: false, bits: 8 };
            }
            i += 2 + b.readUInt16BE(i + 2);
        }
    }
    return null;
}

const text = (file, max) => {
    const name = file.slice(metadata.length + 1).replaceAll('\\', '/');
    if (!existsSync(file)) return problems.push(`${name}: missing`);
    const raw = readFileSync(file, 'utf8');
    const t = raw.trim();
    const length = [...t].length;
    if (length === 0) problems.push(`${name}: empty`);
    if (length > max) problems.push(`${name}: ${length} characters, Play allows ${max}`);
    if (/\[DEV\]/i.test(t)) problems.push(`${name}: carries a [DEV] marker`);
    if (raw.includes('\r')) problems.push(`${name}: Windows line endings`);
    return length;
};

const summary = [];
for (const locale of LOCALES) {
    const dir = join(metadata, locale);
    const lengths = Object.entries(TEXTS).map(([f, max]) => `${f.replace('.txt', '')} ${text(join(dir, f), max)}/${max}`);
    if (versionCode) text(join(dir, 'changelogs', `${versionCode}.txt`), 500);

    const images = join(dir, 'images');
    const want = (file, w, h, alpha) => {
        const name = `${locale}/images/${file}`;
        if (!existsSync(join(images, file))) return problems.push(`${name}: missing (npm run store-art draws it)`);
        const i = imageInfo(join(images, file));
        if (!i || i.kind !== 'png') return problems.push(`${name}: not a PNG`);
        if (i.width !== w || i.height !== h) problems.push(`${name}: ${i.width}×${i.height}, Play wants ${w}×${h}`);
        if (alpha && !(i.alpha && i.bits === 8)) problems.push(`${name}: Play wants a 32-bit PNG with alpha`);
        if (!alpha && i.alpha) problems.push(`${name}: Play refuses alpha here (24-bit PNG or JPEG)`);
        if (statSync(join(images, file)).size > 1024 * 1024) problems.push(`${name}: over 1 MB`);
    };
    want('icon.png', 512, 512, true);
    want('featureGraphic.png', 1024, 500, false);

    const shotsDir = join(images, 'phoneScreenshots');
    const shots = existsSync(shotsDir) ? readdirSync(shotsDir).filter((f) => /\.(png|jpe?g)$/i.test(f)).sort() : [];
    if (shots.length < 2 || shots.length > 8) problems.push(`${locale}/images/phoneScreenshots: ${shots.length} screenshots, Play wants 2 to 8`);
    for (const f of shots) {
        const name = `${locale}/images/phoneScreenshots/${f}`;
        const i = imageInfo(join(shotsDir, f));
        if (!i) {
            problems.push(`${name}: not a PNG or JPEG`);
            continue;
        }
        const short = Math.min(i.width, i.height), long = Math.max(i.width, i.height);
        if (short < 320 || long > 3840) problems.push(`${name}: ${i.width}×${i.height}, each side must be 320–3840 px`);
        if (long > 2 * short) problems.push(`${name}: ${i.width}×${i.height}, the long side may be at most twice the short`);
        if (i.alpha) problems.push(`${name}: has alpha, Play wants 24-bit PNG or JPEG (npm run store-art flattens it)`);
        if (statSync(join(shotsDir, f)).size > 8 * 1024 * 1024) problems.push(`${name}: over 8 MB`);
    }
    summary.push(`  ${locale}: ${lengths.join(', ')}; ${shots.length} screenshots`);
}

if (problems.length) {
    console.error('store-check: the Play listing has problems:\n' + problems.map((p) => '  ' + p).join('\n'));
    process.exit(1);
}
console.log('store-check: the Play listing is within Play\'s limits\n' + summary.join('\n'));
