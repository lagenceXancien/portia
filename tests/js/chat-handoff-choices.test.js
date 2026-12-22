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
const get = vi.fn();
vi.mock('../../resources/assets/js/app/api.js', () => ({ default: { get: (...args) => get(...args), post: vi.fn() } }));
let parked = null;
vi.mock('../../resources/assets/js/app/chat-handoff.js', () => ({
    // As the browser stores it: a proxy anywhere in the payload would throw here.
    storeHandoff: async payload => { parked = structuredClone(payload); return 'ticket'; },
    takeHandoff: async () => parked,
}));

import Alpine from 'alpinejs';
import { chat } from '../../resources/assets/js/app/chat.js';

const composer = options => {
    Alpine.data.mockClear();
    chat();
    const instance = Alpine.data.mock.calls.at(-1)[1](null, [], null, null, [], 'T', 'P', options);
    instance.$refs = {};
    instance.submit = vi.fn();
    instance.resolveWorkFolderSelection = vi.fn();
    instance.applyModel = vi.fn();
    return instance;
};
const agent = { id: 'a1', name: 'Rapports', modes: ['manual', 'auto'], default_mode: 'manual' };

describe('a message composed on a project’s page', () => {
    beforeEach(() => {
        parked = null;
        get.mockReset().mockResolvedValue({ data: { agents: [agent] } });
        vi.spyOn(console, 'error').mockImplementation(() => {}); // jsdom does not navigate
    });

    it('reaches the chat with its Agent, its mode, its Library items and its Studio settings', async () => {
        const page = composer({ handoff: true });
        page.agents = [agent];
        page.prompt = 'Lis la fiche';
        page.chooseAgent('a1');
        page.agentMode = 'auto';
        page.libraryAttachments = new Proxy([new Proxy({ id: 'l1', title: 'Fiche' }, {})], {});
        page.studioBrief = () => ({ kind: 'image', model: 'm' });
        await page.handOff('model-1');

        const there = composer({});
        await there.resumeHandoff(parked);
        expect(there.selectedAgent()?.name).toBe('Rapports');
        expect(there.agentModeId()).toBe('auto');
        expect(there.showsAgentControls()).toBe(true);
        expect(there.libraryAttachments).toEqual([{ id: 'l1', title: 'Fiche' }]);
        expect(there.handedStudio).toEqual({ kind: 'image', model: 'm' });
        expect(there.prompt).toBe('Lis la fiche');
        expect(there.submit).toHaveBeenCalledOnce();
    });

    it('leaves with a Library item alone, and stays automatic when no Agent was picked', async () => {
        const page = composer({ handoff: true });
        page.studioBrief = () => null;
        page.libraryAttachments = [{ id: 'l1' }];
        await page.handOff('model-1');

        const there = composer({});
        await there.resumeHandoff(parked);
        expect(there.selectedAgentId).toBeNull();
        expect(get).not.toHaveBeenCalled();
        expect(there.libraryAttachments).toEqual([{ id: 'l1' }]);
        expect(there.submit).toHaveBeenCalledOnce();
    });
});
