// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const get = vi.fn();
const post = vi.fn();
let listens = true;
vi.mock('../../resources/assets/js/app/api.js', () => ({ default: { get: (...args) => get(...args), post: (...args) => post(...args), delete: vi.fn() } }));
vi.mock('../../resources/assets/js/app/realtime.js', () => ({ listening: () => listens }));
vi.mock('../../resources/assets/js/base/translate', () => ({ __: (text) => text }));

import { projectLocalFolders, IMPORT_FOLLOW_MS } from '../../resources/assets/js/app/project-local-folders.js';

/** The window of a computer folder filed in project p1, opened on C:\Devis. */
const opened = () => {
    const folders = projectLocalFolders('p1');
    folders.view = { folder: { id: 'lf1', device_id: 'd1', path: 'C:\\Devis' }, path: 'C:\\Devis', entries: [], loading: false };
    folders.fetchFiledItems = vi.fn();
    folders.fetchLinks = vi.fn();
    return folders;
};

describe('« Importer » on a file of a computer folder', () => {
    let toast;

    beforeEach(() => {
        vi.useFakeTimers();
        get.mockReset();
        post.mockReset();
        listens = true;
        toast = { success: vi.fn(), error: vi.fn() };
        window.toast = toast;
        post.mockResolvedValue({ data: { id: 'a1' } });
    });

    afterEach(() => {
        vi.useRealTimers();
        delete window.toast;
    });

    it('asks for the file, reads Portia when rung, then shows it in the project', async () => {
        get.mockResolvedValue({ data: { status: 'claimed' } });
        const folders = opened();

        const importing = folders.importFile({ kind: 'file', name: 'Devis Martin.pdf' });
        await vi.advanceTimersByTimeAsync(0);
        expect(post).toHaveBeenCalledWith('/companion/projects/p1/local-folders/lf1/imports', { path: 'C:\\Devis\\Devis Martin.pdf' }, { errorHandler: false });
        expect(folders.importing).toBe('C:\\Devis\\Devis Martin.pdf');
        expect(get).toHaveBeenCalledTimes(1);

        await vi.advanceTimersByTimeAsync(60_000);
        expect(get).toHaveBeenCalledTimes(1); // listening: never read on a timer

        get.mockResolvedValue({ data: { status: 'done', output: { target: 'document', id: 'doc-1' } } });
        window.dispatchEvent(new Event('realtime:jobs'));
        await importing;

        expect(get).toHaveBeenLastCalledWith('/companion/requests/a1', {}, { errorHandler: false });
        expect(folders.importing).toBeNull();
        expect(folders.fetchFiledItems).toHaveBeenCalled();
        expect(folders.fetchLinks).toHaveBeenCalled();
        expect(toast.success).toHaveBeenCalledWith('« Devis Martin.pdf » is in the project.');
    });

    it('says why the computer or Portia refused it, and files nothing', async () => {
        get.mockResolvedValue({ data: { status: 'failed', error: 'Ce fichier est trop volumineux pour être importé (100 Mo au plus).' } });
        const folders = opened();

        await folders.importFile({ kind: 'file', name: 'film.mp4' });

        expect(toast.error).toHaveBeenCalledWith('Ce fichier est trop volumineux pour être importé (100 Mo au plus).');
        expect(folders.fetchFiledItems).not.toHaveBeenCalled();
    });

    it('says what Portia answers when the file cannot even be asked for', async () => {
        post.mockRejectedValue({ response: { data: { message: 'Only images, videos and documents (PDF, Word, text) can be imported.' } } });
        const folders = opened();

        await folders.importFile({ kind: 'file', name: 'setup.exe' });

        expect(get).not.toHaveBeenCalled();
        expect(toast.error).toHaveBeenCalledWith('Only images, videos and documents (PDF, Word, text) can be imported.');
        expect(folders.importing).toBeNull();
    });

    it('reads every 1.5 s on a page that does not listen, and gives up in time', async () => {
        listens = false;
        get.mockResolvedValue({ data: { status: 'pending' } });
        const folders = opened();

        const importing = folders.importFile({ kind: 'file', name: 'a.pdf' });
        await vi.advanceTimersByTimeAsync(3_000);
        expect(get).toHaveBeenCalledTimes(3);

        await vi.advanceTimersByTimeAsync(IMPORT_FOLLOW_MS);
        await importing;
        expect(toast.error).toHaveBeenCalledWith('Your computer did not answer. Is it on?');
        const calls = get.mock.calls.length;
        await vi.advanceTimersByTimeAsync(10_000);
        expect(get.mock.calls.length).toBe(calls); // stopped reading
    });

    it('shows what the computer wrote as text, never as HTML', async () => {
        get.mockResolvedValue({ data: { status: 'failed', error: '<img src=x onerror=alert(1)>' } });
        await opened().importFile({ kind: 'file', name: 'a.pdf' });
        expect(toast.error).toHaveBeenCalledWith('&lt;img src=x onerror=alert(1)&gt;');

        get.mockResolvedValue({ data: { status: 'done', output: {} } });
        await opened().importFile({ kind: 'file', name: '<b onmouseover=x>.png' });
        expect(toast.success).toHaveBeenCalledWith('« &lt;b onmouseover=x&gt;.png » is in the project.');
    });

    it('reads again on reconnection, and no more once the import ended', async () => {
        get.mockResolvedValue({ data: { status: 'claimed' } });
        const importing = opened().importFile({ kind: 'file', name: 'a.pdf' });
        await vi.advanceTimersByTimeAsync(0);
        get.mockClear();

        get.mockResolvedValue({ data: { status: 'done', output: {} } });
        window.dispatchEvent(new Event('realtime:connected'));
        await importing;
        expect(get).toHaveBeenCalledTimes(1);

        window.dispatchEvent(new Event('realtime:jobs'));
        window.dispatchEvent(new Event('realtime:connected'));
        await vi.advanceTimersByTimeAsync(0);
        expect(get).toHaveBeenCalledTimes(1);
    });

    it('never imports a folder', async () => {
        await opened().importFile({ kind: 'folder', name: '2026' });
        expect(post).not.toHaveBeenCalled();
    });

    it('imports one file at a time, and never a folder', async () => {
        get.mockResolvedValue({ data: { status: 'claimed' } });
        const folders = opened();

        folders.importFile({ kind: 'file', name: 'a.pdf' });
        await folders.importFile({ kind: 'file', name: 'b.pdf' });
        await folders.importFile({ kind: 'folder', name: '2026' });

        expect(post).toHaveBeenCalledTimes(1);
    });
});
