'use strict';

/**
 * The meeting being recorded, kept second by second in this browser (t05, 28/09):
 * a crash or a closed tab no longer loses it. One recording at a time; every
 * call fails quietly (private browsing, no IndexedDB), the recording going on.
 */
const DATABASE = 'avatawork-recording';
const STORE = 'chunks';

function open() {
    return new Promise((resolve, reject) => {
        const request = indexedDB.open(DATABASE, 1);
        request.onupgradeneeded = () => request.result.createObjectStore(STORE, { autoIncrement: true });
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error);
    });
}

async function run(mode, use) {
    const db = await open();
    try {
        return await new Promise((resolve, reject) => {
            const transaction = db.transaction(STORE, mode);
            const result = use(transaction.objectStore(STORE));
            transaction.oncomplete = () => resolve(result?.result ?? result);
            transaction.onerror = () => reject(transaction.error);
        });
    } finally {
        db.close();
    }
}

export async function saveChunk(mimeType, blob) {
    try { await run('readwrite', (store) => store.add({ mimeType, blob })); } catch { /* the recording goes on */ }
}

export async function clearBackup() {
    try { await run('readwrite', (store) => store.clear()); } catch { /* nothing kept */ }
}

/** @returns {Promise<{blob: Blob, mimeType: string, seconds: number}|null>} */
export async function readBackup() {
    try {
        const rows = await run('readonly', (store) => store.getAll());
        if (!Array.isArray(rows) || rows.length === 0) return null;
        const mimeType = rows[0].mimeType || 'audio/webm';
        // One chunk per second (MediaRecorder timeslice of 1000 ms).
        return { blob: new Blob(rows.map((row) => row.blob), { type: mimeType }), mimeType, seconds: rows.length };
    } catch {
        return null;
    }
}
