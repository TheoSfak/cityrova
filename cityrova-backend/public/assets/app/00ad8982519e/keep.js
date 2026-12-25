// A few values that must be on the phone's disk at once. The WebView writes localStorage to disk late (up to
// minutes later), so what was saved just before the app closes can be lost; IndexedDB writes when it says so.
// Where IndexedDB is not available, nothing is kept and the app works from localStorage alone.

const STORE = 'keep';
let opening = null;

function open() {
    opening ??= new Promise((ok, no) => {
        const r = indexedDB.open('crv', 1);
        r.onupgradeneeded = () => r.result.createObjectStore(STORE);
        r.onsuccess = () => ok(r.result);
        r.onerror = () => no(r.error);
    });
    return opening;
}

/** Saves a value; resolves once it is on the disk. Calls are written in the order they were made. */
export async function keep(key, value) {
    try {
        const db = await open();
        await new Promise((ok, no) => {
            const t = db.transaction(STORE, 'readwrite', { durability: 'strict' });
            t.objectStore(STORE).put(value, key);
            t.oncomplete = ok;
            t.onerror = t.onabort = () => no(t.error);
        });
    } catch (e) { console.warn('keep failed', String(e)); }
}

/** The saved value, or null. */
export async function kept(key) {
    try {
        const db = await open();
        return await new Promise((ok, no) => {
            const r = db.transaction(STORE).objectStore(STORE).get(key);
            r.onsuccess = () => ok(r.result ?? null);
            r.onerror = () => no(r.error);
        });
    } catch { return null; }
}
