// Draws the Google Play store art from the pages in store-art/ with a headless Edge or Chrome:
//   fastlane/metadata/android/<locale>/images/icon.png              512×512, 32-bit PNG (Play asks for alpha)
//   fastlane/metadata/android/<locale>/images/featureGraphic.png    1024×500, 24-bit PNG (Play refuses alpha)
//   ../cityrova-backend/public/assets/img/brand/logo-on-{light,dark}.png   1600×560, the full logo, with alpha
// The phone screenshots are taken on the emulator, not here (docs/PLAY_RELEASE.md says how); this only drops the
// alpha channel the emulator gives them, since Play refuses it.
// Run: npm run store-art      (BROWSER=path\to\chrome.exe picks the browser)

import { existsSync, mkdirSync, mkdtempSync, readFileSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, relative } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { spawnSync } from 'node:child_process';
import { deflateSync, inflateSync } from 'node:zlib';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const LOCALES = { 'el-GR': 'el', 'en-US': 'en' };

const browser = [
    process.env.BROWSER,
    'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
    'C:/Program Files/Microsoft/Edge/Application/msedge.exe',
    'C:/Program Files/Google/Chrome/Application/chrome.exe',
    '/usr/bin/google-chrome',
    '/usr/bin/chromium',
    '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
].find((p) => p && existsSync(p));
if (!browser) {
    console.error('No Edge or Chrome found: set BROWSER to one.');
    process.exit(1);
}

const work = mkdtempSync(join(tmpdir(), 'cityrova-art-'));

/** A page drawn at its exact size, as PNG bytes. */
function render(page, width, height) {
    const out = join(work, 'shot.png');
    rmSync(out, { force: true });
    const r = spawnSync(browser, [
        '--headless=new', '--disable-gpu', '--hide-scrollbars', '--force-device-scale-factor=1', '--no-first-run',
        '--default-background-color=00000000', // see-through where a page draws nothing (the logo files)
        `--user-data-dir=${join(work, 'profile')}`, `--window-size=${width},${height}`, `--screenshot=${out}`, page,
    ], { stdio: 'ignore', timeout: 60000 });
    if (!existsSync(out)) throw new Error(`the browser drew nothing for ${page} (exit ${r.status})`);
    return readFileSync(out);
}

// --- just enough PNG to read the browser's output and to write it back with or without alpha

const CRC_TABLE = Array.from({ length: 256 }, (_, n) => {
    let c = n;
    for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1;
    return c >>> 0;
});
const crc32 = (buf) => {
    let c = 0xffffffff;
    for (const b of buf) c = CRC_TABLE[(c ^ b) & 0xff] ^ (c >>> 8);
    return (c ^ 0xffffffff) >>> 0;
};

/** Width, height and RGBA pixels of an 8-bit, non-interlaced RGB or RGBA PNG. */
function decode(png) {
    let pos = 8;
    let width = 0, height = 0, type = 0;
    const idat = [];
    while (pos < png.length) {
        const len = png.readUInt32BE(pos);
        const kind = png.toString('ascii', pos + 4, pos + 8);
        const data = png.subarray(pos + 8, pos + 8 + len);
        if (kind === 'IHDR') {
            width = data.readUInt32BE(0);
            height = data.readUInt32BE(4);
            type = data[9];
            if (data[8] !== 8 || data[12] !== 0 || (type !== 2 && type !== 6)) throw new Error('unexpected PNG format');
        } else if (kind === 'IDAT') {
            idat.push(data);
        }
        pos += 12 + len;
    }
    const bpp = type === 6 ? 4 : 3;
    const raw = inflateSync(Buffer.concat(idat));
    const stride = width * bpp;
    const px = Buffer.alloc(width * height * 4);
    let prev = Buffer.alloc(stride);
    for (let y = 0; y < height; y++) {
        const filter = raw[y * (stride + 1)];
        const line = Buffer.from(raw.subarray(y * (stride + 1) + 1, (y + 1) * (stride + 1)));
        for (let i = 0; i < stride; i++) {
            const a = i >= bpp ? line[i - bpp] : 0, b = prev[i], c = i >= bpp ? prev[i - bpp] : 0;
            let add = 0;
            if (filter === 1) add = a;
            else if (filter === 2) add = b;
            else if (filter === 3) add = (a + b) >> 1;
            else if (filter === 4) {
                const p = a + b - c, pa = Math.abs(p - a), pb = Math.abs(p - b), pc = Math.abs(p - c);
                add = pa <= pb && pa <= pc ? a : pb <= pc ? b : c;
            }
            line[i] = (line[i] + add) & 0xff;
        }
        for (let x = 0; x < width; x++) {
            line.copy(px, (y * width + x) * 4, x * bpp, x * bpp + 3);
            px[(y * width + x) * 4 + 3] = bpp === 4 ? line[x * bpp + 3] : 255;
        }
        prev = line;
    }
    return { width, height, px };
}

/** A PNG of the pixels: colour type 6 (RGBA, 32-bit) with alpha, else 2 (RGB, 24-bit). */
function encode({ width, height, px }, alpha) {
    const bpp = alpha ? 4 : 3;
    const raw = Buffer.alloc(height * (width * bpp + 1));
    for (let y = 0; y < height; y++) {
        for (let x = 0; x < width; x++) {
            const at = y * (width * bpp + 1) + 1 + x * bpp;
            px.copy(raw, at, (y * width + x) * 4, (y * width + x) * 4 + bpp);
        }
    }
    const chunk = (kind, data) => {
        const head = Buffer.alloc(8);
        head.writeUInt32BE(data.length, 0);
        head.write(kind, 4, 'ascii');
        const crc = Buffer.alloc(4);
        crc.writeUInt32BE(crc32(Buffer.concat([head.subarray(4), data])), 0);
        return Buffer.concat([head, data, crc]);
    };
    const ihdr = Buffer.alloc(13);
    ihdr.writeUInt32BE(width, 0);
    ihdr.writeUInt32BE(height, 4);
    ihdr[8] = 8;
    ihdr[9] = alpha ? 6 : 2;
    return Buffer.concat([
        Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]),
        chunk('IHDR', ihdr), chunk('IDAT', deflateSync(raw, { level: 9 })), chunk('IEND', Buffer.alloc(0)),
    ]);
}

function write(file, image, alpha, want) {
    if (image.width !== want[0] || image.height !== want[1]) throw new Error(`${file}: drawn ${image.width}×${image.height}, not ${want.join('×')}`);
    mkdirSync(dirname(file), { recursive: true });
    writeFileSync(file, encode(image, alpha));
    console.log(`  ${relative(root, file).replaceAll('\\', '/')}  ${want.join('×')}${alpha ? ', with alpha' : ''}`);
}

try {
    const art = (name) => pathToFileURL(join(root, 'store-art', name)).href;
    const icon = decode(render(art('icon.html'), 512, 512));
    // The full logo for use anywhere else (print, social posts, press), on a see-through background.
    const brand = join(root, '..', 'cityrova-backend', 'public', 'assets', 'img', 'brand');
    for (const tone of ['light', 'dark']) {
        write(join(brand, `logo-on-${tone}.png`), decode(render(art('logo.html') + '?tone=' + tone, 1600, 560)), true, [1600, 560]);
    }
    for (const [locale, lang] of Object.entries(LOCALES)) {
        const images = join(root, 'fastlane', 'metadata', 'android', locale, 'images');
        write(join(images, 'icon.png'), icon, true, [512, 512]);
        write(join(images, 'featureGraphic.png'), decode(render(art('feature.html') + '?lang=' + lang, 1024, 500)), false, [1024, 500]);
        // The emulator's screenshots come with an alpha channel, which Play refuses: they are opaque, so drop it.
        const shots = join(images, 'phoneScreenshots');
        for (const f of existsSync(shots) ? readdirSync(shots).filter((n) => n.endsWith('.png')) : []) {
            const png = readFileSync(join(shots, f));
            if (png[25] !== 6) continue;
            const image = decode(png);
            if (image.px.some((v, i) => i % 4 === 3 && v !== 255)) throw new Error(`${locale}/${f}: has see-through pixels`);
            write(join(shots, f), image, false, [image.width, image.height]);
        }
    }
} finally {
    rmSync(work, { recursive: true, force: true });
}
