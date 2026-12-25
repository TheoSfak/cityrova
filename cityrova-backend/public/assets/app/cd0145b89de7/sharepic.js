// A picture the app drew (a story card, a bingo card, a month) to the phone's share sheet; in a browser, to the
// phone browser's own sheet, or saved with the downloads where there is none.

import { Share, Files } from './app.js';

const cancelled = (e) => /cancel|abort/i.test([e.name, e.message].join(' '));

/** data: a PNG as a data URL. name: the file's name without its ending. text: a link that travels with it. title: the sheet's. */
export async function sharePicture(data, name, { text, title } = {}) {
    if (Share && Files) {
        const file = await Files.writeFile({ path: name + '.png', data: data.split(',')[1], directory: 'CACHE' });
        await Share.share({ title: 'CITYROVA', text: text || undefined, files: [file.uri], dialogTitle: title })
            .catch((e) => { if (!cancelled(e)) throw e; });
        return;
    }
    const bytes = Uint8Array.from(atob(data.split(',')[1]), (c) => c.charCodeAt(0));
    const file = new File([bytes], name + '.png', { type: 'image/png' });
    // A computer's own share window is of little use: there the picture is simply saved.
    if (matchMedia('(pointer: coarse)').matches && navigator.canShare?.({ files: [file] })) {
        try {
            return await navigator.share({ files: [file], ...(text ? { text } : {}) });
        } catch (e) {
            if (cancelled(e)) return;
            // Drawing took longer than the browser lets a tap count for: saved instead.
        }
    }
    const url = URL.createObjectURL(file);
    const a = document.createElement('a');
    a.href = url;
    a.download = file.name;
    document.body.append(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 60000);
}
