// Share cards for the city ranking, a squad, a Walking Club and a group walk: a 1080×1920 picture for stories,
// shared through the phone's own share sheet (Facebook, Instagram, WhatsApp, Viber…), with the page's link
// where there is a public one. Facebook takes no ready-made text from apps, so the message is in the picture.
// Privacy: nothing on a card that its page does not show already: the ranking pseudonym (never the name),
// no squad member names, a walk's meeting point only as its label.
import { intl } from './i18n.js';
import { Share, Files } from './app.js';

const FONT = (size, weight = 700) => `${weight} ${size}px "Segoe UI", Roboto, "Noto Sans", sans-serif`;

/** Centred text over at most `lines` lines, the last one cut with "…". Returns the y below it. */
export function wrapText(ctx, text, x, y, width, lineHeight, lines) {
    const words = String(text).split(/\s+/);
    const out = [];
    let line = '';
    for (const w of words) {
        const test = line ? line + ' ' + w : w;
        if (ctx.measureText(test).width > width && line) { out.push(line); line = w; } else line = test;
    }
    if (line) out.push(line);
    const shown = out.slice(0, lines);
    if (out.length > lines) shown[lines - 1] = shown[lines - 1].replace(/\s*\S*$/, '') + '…';
    shown.forEach((l, i) => ctx.fillText(l, x, y + i * lineHeight));
    return y + shown.length * lineHeight;
}

/** A rounded progress bar, centred. */
function bar(ctx, y, pct, colour) {
    const x = 140, w = 800, h = 34;
    const round = (bx, bw) => { ctx.beginPath(); ctx.roundRect(bx, y, bw, h, h / 2); ctx.fill(); };
    ctx.fillStyle = 'rgba(255,255,255,0.22)';
    round(x, w);
    ctx.fillStyle = colour;
    if (pct > 0) round(x, Math.max(h, w * Math.min(100, pct) / 100));
}

/**
 * Draws a card and shares it. spec: { file, dialogTitle, kicker, big, title, lines: [text…], pct, footer, link }.
 * The kicker (yellow) sits on top, big is a number or emoji, title the name; lines go under it, a progress bar
 * if pct is given, then the footer. Returns once the share sheet closes; a cancel is not an error.
 */
export async function shareCard(spec) {
    const c = document.createElement('canvas');
    c.width = 1080; c.height = 1920;
    const ctx = c.getContext('2d');
    const bg = ctx.createLinearGradient(0, 0, 1080, 1920);
    bg.addColorStop(0, '#14324A'); bg.addColorStop(0.6, '#1E4A66'); bg.addColorStop(1, '#C2306F');
    ctx.fillStyle = bg; ctx.fillRect(0, 0, 1080, 1920);
    // Light hexagons: the city map's cells.
    ctx.strokeStyle = 'rgba(255,255,255,0.07)';
    ctx.lineWidth = 3;
    for (let row = 0; row < 14; row++) {
        for (let col = 0; col < 8; col++) {
            const cx = col * 156 + (row % 2) * 78, cy = row * 135 + 60, r = 78;
            ctx.beginPath();
            for (let k = 0; k < 6; k++) {
                const a = Math.PI / 3 * k + Math.PI / 6;
                ctx[k ? 'lineTo' : 'moveTo'](cx + r * Math.cos(a), cy + r * Math.sin(a));
            }
            ctx.closePath(); ctx.stroke();
        }
    }
    ctx.textAlign = 'center';
    ctx.fillStyle = '#FFFFFF';
    ctx.font = FONT(44, 800);
    ctx.letterSpacing = '10px';
    ctx.fillText('CITYROVA', 540, 160);
    ctx.letterSpacing = '0px';

    let y = 430;
    if (spec.kicker) {
        ctx.fillStyle = '#F2C230';
        ctx.font = FONT(52, 800);
        y = wrapText(ctx, spec.kicker, 540, y, 940, 64, 2) + 40;
    }
    if (spec.big) {
        ctx.fillStyle = '#FFFFFF';
        ctx.font = FONT(spec.big.length > 3 ? 220 : 300, 800);
        ctx.textBaseline = 'middle';
        ctx.fillText(spec.big, 540, y + 170);
        ctx.textBaseline = 'alphabetic';
        y += 400;
    }
    ctx.fillStyle = '#FFFFFF';
    ctx.font = FONT(84, 800);
    y = wrapText(ctx, spec.title, 540, y + 40, 940, 96, 2) + 30;
    ctx.fillStyle = '#DCE5E0';
    ctx.font = FONT(44, 500);
    for (const line of spec.lines || []) {
        if (line) y = wrapText(ctx, line, 540, y + 20, 920, 58, 2);
    }
    if (spec.pct != null) {
        bar(ctx, y + 50, spec.pct, '#F2C230');
        y += 120;
    }
    if (spec.footer) {
        ctx.fillStyle = '#FFFFFF';
        ctx.font = FONT(42, 700);
        wrapText(ctx, spec.footer, 540, Math.max(y + 80, 1640), 940, 54, 2);
    }
    ctx.fillStyle = '#B8C7CF';
    ctx.font = FONT(34, 600);
    ctx.fillText('cityrova.gr', 540, 1850);

    const data = c.toDataURL('image/png');
    if (!Share || !Files) {
        // In a browser, no share sheet: open the picture in a new tab.
        const w = window.open();
        if (w) {
            const img = w.document.createElement('img');
            img.src = data;
            img.style.maxWidth = '100%';
            w.document.body.append(img);
        }
        return;
    }
    const file = await Files.writeFile({ path: 'cityrova-' + spec.file + '.png', data: data.split(',')[1], directory: 'CACHE' });
    await Share.share({ title: 'CITYROVA', text: spec.link || undefined, files: [file.uri], dialogTitle: spec.dialogTitle })
        .catch((e) => { if (!/cancel/i.test(e.message || '')) throw e; });
}

/** Wires a share button: disables it while the card is drawn, and shows any error in `out`. */
export function shareButton(button, out, spec) {
    button?.addEventListener('click', async () => {
        button.disabled = true;
        try {
            await shareCard(typeof spec === 'function' ? await spec() : spec);
        } catch (e) {
            if (out) out.textContent = e.message;
        } finally {
            button.disabled = false;
        }
    });
}

export const monthLabel = (d = new Date()) => d.toLocaleDateString(intl, { month: 'long', year: 'numeric' });
export const kmText = (km) => Number(km || 0).toLocaleString(intl, { maximumFractionDigits: 1 }) + ' km';
