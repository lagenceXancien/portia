// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('alpinejs', () => ({ default: { data: vi.fn(), raw: value => value, store: vi.fn(() => ({})) } }));
vi.mock('../../resources/assets/css/citation.css', () => ({}));
vi.mock('../../resources/assets/js/app/citations.js', () => ({ bindCitationCardPositioning: vi.fn() }));
vi.mock('../../resources/assets/js/base/translate.js', () => ({ __: str => str }));
vi.mock('../../resources/assets/js/base/toast.js', () => ({
    toast: { show: vi.fn(), success: vi.fn(), error: vi.fn() },
}));
vi.mock('../../resources/assets/js/app/last-used.js', () => ({
    lastUsed: { getLastUsed: vi.fn(() => null), setLastUsed: vi.fn() },
}));
const post = vi.fn();
const del = vi.fn();
vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: { get: vi.fn(), post: (...args) => post(...args), delete: (...args) => del(...args) },
}));

import Alpine from 'alpinejs';
import api from '../../resources/assets/js/app/api.js';
import { toast } from '../../resources/assets/js/base/toast.js';
import { chat } from '../../resources/assets/js/app/chat.js';

function chatWith(messages) {
    Alpine.data.mockClear();
    chat();
    const [, factory] = Alpine.data.mock.calls.at(-1);
    const instance = factory(null, [], null, null, [], 'T', 'P', { preserveCurrentUrl: true });
    instance.$refs = {};
    instance.$nextTick = callback => callback?.();
    instance.conversation = { id: 'c1', messages, meta: {} };
    instance.save = vi.fn();
    return instance;
}

describe('putting a conversation under way in a folder (14/11)', () => {
    beforeEach(() => {
        post.mockReset();
        toast.success.mockClear();
        toast.error.mockClear();
        window.modal = { open: vi.fn(), close: vi.fn() };
    });

    const folder = { id: 'f1', name: 'Budget' };

    it('moves it at once when nobody\u2019s access changes', async () => {
        const instance = chatWith([{ id: 'm1', role: 'user' }]);
        post.mockResolvedValueOnce({ data: { from_folder_id: null, to_folder_id: 'f1', requires_confirmation: false, fingerprint: 'fp' } })
            .mockResolvedValueOnce({ data: {} });
        await instance.chooseWorkFolder(folder);
        expect(post.mock.calls.map(call => call[0])).toEqual(['/access/library_item/c1/move-preview', '/access/library_item/c1/move']);
        expect(post.mock.calls[1][1]).toEqual({ folder_id: 'f1', fingerprint: 'fp' });
        expect(instance.workFolderId).toBe('f1');
        expect(toast.success).toHaveBeenCalled();
    });

    it('asks first when access changes, and keeps the folder out until confirmed', async () => {
        const instance = chatWith([{ id: 'm1', role: 'user' }]);
        post.mockResolvedValueOnce({ data: { from_folder_id: null, to_folder_id: 'f1', gained: [{ id: 'u2' }], requires_confirmation: true, fingerprint: 'fp' } });
        await instance.chooseWorkFolder(folder);
        expect(window.modal.open).toHaveBeenCalled();
        expect(instance.workFolderId).toBeFalsy();
        expect(instance.conversationMoveSummary()).toBe('1 person gains access');

        post.mockResolvedValueOnce({ data: {} });
        await instance.confirmConversationMove();
        expect(instance.workFolderId).toBe('f1');
        expect(instance.folderMove).toBeNull();
    });

    it('sets the folder of a conversation not started yet without any move', async () => {
        const instance = chatWith([]);
        await instance.chooseWorkFolder(folder);
        expect(post).not.toHaveBeenCalled();
        expect(instance.workFolderId).toBe('f1');
    });

    it('says when the move is refused and leaves the folder out', async () => {
        const instance = chatWith([{ id: 'm1', role: 'user' }]);
        post.mockRejectedValueOnce(new Error('403'));
        await instance.chooseWorkFolder(folder);
        expect(toast.error).toHaveBeenCalled();
        expect(instance.workFolderId).toBeFalsy();
    });

    it('holds a message sent with a folder the conversation is not in yet, then sends it once moved', async () => {
        const instance = chatWith([{ id: 'm1', role: 'user' }]);
        post.mockResolvedValueOnce({ data: { from_folder_id: null, to_folder_id: 'f1', lost: [{ id: 'u3' }], requires_confirmation: true, fingerprint: 'fp' } });
        expect(await instance.settleFolderMove(folder, true)).toBe(false);
        expect(window.modal.open).toHaveBeenCalled();

        instance.submit = vi.fn();
        post.mockResolvedValueOnce({ data: {} });
        await instance.confirmConversationMove();
        expect(instance.submit).toHaveBeenCalledTimes(1);
        // Settled: the next send does not ask the server again.
        expect(await instance.settleFolderMove(folder, true)).toBe(true);
        expect(post).toHaveBeenCalledTimes(2);
    });

    it('lets a message go when the bar knows only the id of the folder (essai 17/12)', async () => {
        const instance = chatWith([{ id: 'm1', role: 'user' }]);
        let kept = null;
        // Alpine hands back a proxy, never the object put in.
        Object.defineProperty(instance, 'folderMove', { configurable: true, get: () => kept && { ...kept, folder: { ...kept.folder } }, set: value => { kept = value; } });
        post.mockResolvedValueOnce({ data: { from_folder_id: 'f1', to_folder_id: 'f1', requires_confirmation: false, fingerprint: 'fp' } });
        expect(await instance.settleFolderMove({ id: 'f1', name: '' }, true)).toBe(true);
    });

    it('lets a message go when the server says the conversation is already in the folder', async () => {
        const instance = chatWith([{ id: 'm1', role: 'user' }]);
        post.mockResolvedValueOnce({ data: { from_folder_id: 'f1', to_folder_id: 'f1', requires_confirmation: false, fingerprint: 'fp' } });
        expect(await instance.settleFolderMove(folder, true)).toBe(true);
        expect(post).toHaveBeenCalledTimes(1);
    });
});

describe('searching the folders (15/11)', () => {
    it('shows the answer to the last search typed, not to an older one still loading', async () => {
        const instance = chatWith([]);
        const answers = {};
        api.get.mockImplementation((url, params) => new Promise(resolve => { answers[params.query] = resolve; }));
        instance.workFolderQuery = 'B';
        instance.fetchWorkFolders(true);
        instance.workFolderQuery = 'Budget';
        instance.fetchWorkFolders(true);
        expect(api.get).toHaveBeenCalledTimes(2);

        answers.Budget({ data: { data: [{ id: 'f1', name: 'Budget' }] } });
        await new Promise(resolve => setTimeout(resolve));
        answers.B({ data: { data: [{ id: 'f2', name: 'Brief' }, { id: 'f1', name: 'Budget' }] } });
        await new Promise(resolve => setTimeout(resolve));
        expect(instance.workFolders.map(folder => folder.name)).toEqual(['Budget']);
        expect(instance.workFoldersLoading).toBe(false);
    });
});

