// A mouse and a keyboard (cityrova.gr/app on a computer): Enter sends a message or a comment, and pictures can be
// dropped on the page. Both listen on the whole document, so every form has them. The phone app never runs this.

import { web, mouse } from './web.js';
import { tr } from './i18n.js';

/** Where Enter sends. Longer texts (a post, a description) keep it for a new line. */
const SENDS = '.composer textarea, .comment-form textarea';

function enter(e) {
    if (e.key !== 'Enter' || e.shiftKey || e.ctrlKey || e.altKey || e.isComposing || e.defaultPrevented || !e.target.matches?.(SENDS)) return;
    e.preventDefault();
    const button = e.target.form.querySelector('[type=submit]');
    if (!button.disabled) e.target.form.requestSubmit(button); // disabled: the one before is still on its way
}

/** Said once per form, on the button: the keys do not show anywhere else. */
function explain(e) {
    if (!e.target.matches?.(SENDS)) return;
    const button = e.target.form.querySelector('[type=submit]');
    if (button) button.title = tr('Enter για αποστολή, Shift+Enter για νέα γραμμή');
}

/** The file field a drop at el is for: the one under it, else its form's, else the only one of the screen or sheet. */
function fieldAt(el) {
    const here = [...document.querySelectorAll('.sheet')].at(-1) || document.getElementById('app');
    if (!here.contains(el)) return null;
    const near = el.closest('label')?.control;
    if (near?.type === 'file') return near.disabled ? null : near;
    for (const root of [el.closest('form'), here]) {
        const fields = root ? [...root.querySelectorAll('input[type=file]:not(:disabled)')] : [];
        if (fields.length === 1) return fields[0];
    }
    return null;
}

function drops() {
    const files = (e) => e.dataTransfer?.types.includes('Files');
    let lit = null;
    const light = (field) => {
        const label = field?.closest('label') || null;
        if (label === lit) return;
        lit?.classList.remove('is-drop');
        (lit = label)?.classList.add('is-drop');
    };
    document.addEventListener('dragover', (e) => {
        if (!files(e)) return;
        e.preventDefault(); // or the browser would leave the app to show the picture, and lose what was written
        const field = fieldAt(e.target);
        e.dataTransfer.dropEffect = field ? 'copy' : 'none';
        light(field);
    });
    document.addEventListener('dragleave', (e) => { if (!e.relatedTarget) light(null); });
    document.addEventListener('drop', (e) => {
        if (!files(e)) return;
        e.preventDefault();
        light(null);
        const field = fieldAt(e.target);
        const pictures = [...e.dataTransfer.files].filter((f) => f.type.startsWith('image/'));
        if (!field || !pictures.length) return;
        const chosen = new DataTransfer();
        for (const f of field.multiple ? pictures : pictures.slice(0, 1)) chosen.items.add(f);
        field.files = chosen.files;
        field.dispatchEvent(new Event('change', { bubbles: true }));
    });
}

export function startDesk() {
    if (!web) return;
    drops();
    if (!mouse) return; // on a phone's keyboard Enter is the only way to a new line
    document.addEventListener('keydown', enter);
    document.addEventListener('focusin', explain);
}
