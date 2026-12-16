import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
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

const apiPost = vi.fn();
const apiGet = vi.fn();
vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: {
        get: (...args) => apiGet(...args),
        post: (...args) => apiPost(...args),
        delete: vi.fn(),
    },
}));

import Alpine from 'alpinejs';
import { toast } from '../../resources/assets/js/base/toast.js';
import { chat } from '../../resources/assets/js/app/chat.js';
import { memoriesView } from '../../resources/assets/js/app/memories.js';

function persisted(id, role, parentId = null) {
    return { id, role, parent_id: parentId, content: 'msg-' + id, parts: [], temporary: false };
}

function makeChat(messages = [], compactions = []) {
    Alpine.data.mockClear();
    chat();
    const [, factory] = Alpine.data.mock.calls.at(-1);
    const instance = factory(null, [], null, null, [], 'T', 'P', { preserveCurrentUrl: true });
    instance.$refs = {};
    instance.$nextTick = cb => cb?.();
    instance.conversation = instance.normalizeConversation({
        id: 'conv-1',
        messages,
        compactions,
        meta: {},
    });
    instance.map = new Map(messages.map(m => [m.id, m]));
    instance.generateTree();
    return instance;
}

beforeEach(() => {
    apiPost.mockReset();
    apiGet.mockReset();
    toast.show.mockReset();
    toast.success.mockReset();
    toast.error.mockReset();
});

describe('chat compaction controls and /compact command', () => {
    it('enables compaction only for persisted conversations with at least 4 messages', () => {
        const short = makeChat([
            persisted('u1', 'user'),
            persisted('a1', 'assistant', 'u1'),
        ]);
        expect(short.canCompactConversation).toBe(false);

        const long = makeChat([
            persisted('u1', 'user'),
            persisted('a1', 'assistant', 'u1'),
            persisted('u2', 'user', 'a1'),
            persisted('a2', 'assistant', 'u2'),
        ]);
        expect(long.canCompactConversation).toBe(true);

        long.conversation.id = 'tmp-123';
        expect(long.canCompactConversation).toBe(false);
    });

    it('matches the latest compaction checkpoint anchored to a message and toggles expansion', () => {
        const instance = makeChat(
            [persisted('u1', 'user'), persisted('a1', 'assistant', 'u1')],
            [
                { id: 'cp-1', up_to_message_id: 'a1', summary: 'Older summary', compacted_message_count: 2 },
                { id: 'cp-2', up_to_message_id: 'a1', summary: 'Latest summary', compacted_message_count: 4 },
            ],
        );

        const cp = instance.compactionForMessage('a1');
        expect(cp?.id).toBe('cp-2');
        expect(instance.compactionForMessage('u1')).toBeNull();

        expect(instance.expandedCompactions['cp-2']).toBeFalsy();
        instance.toggleCompactionExpanded('cp-2');
        expect(instance.expandedCompactions['cp-2']).toBe(true);
        instance.toggleCompactionExpanded('cp-2');
        expect(instance.expandedCompactions['cp-2']).toBe(false);
    });

    it('calls the compact endpoint, appends the checkpoint, and intercepts /compact in submit()', async () => {
        const instance = makeChat([
            persisted('u1', 'user'),
            persisted('a1', 'assistant', 'u1'),
            persisted('u2', 'user', 'a1'),
            persisted('a2', 'assistant', 'u2'),
        ]);
        instance.adapter = { model: { key: 'gpt-6-luna' } };
        apiPost.mockResolvedValueOnce({
            data: {
                compaction: {
                    id: 'cp-new',
                    up_to_message_id: 'a1',
                    summary: 'Compacted summary',
                    compacted_message_count: 2,
                },
            },
        });

        instance.prompt = '/compact';
        await instance.submit();

        expect(instance.prompt).toBe('');
        expect(apiPost).toHaveBeenCalledWith('/ai/conversations/conv-1/compact', {
            leaf_message_id: 'a2',
            model: 'gpt-6-luna',
        });
        expect(instance.compactionForMessage('a1')?.id).toBe('cp-new');
        expect(toast.success).toHaveBeenCalledWith('Conversation compacted.');
        expect(instance.isCompacting).toBe(false);
    });

    it('shows an informational toast when /compact is run on a short conversation or when server skips compaction', async () => {
        const short = makeChat([persisted('u1', 'user')]);
        short.prompt = '/compact';
        await short.submit();
        expect(apiPost).not.toHaveBeenCalled();
        expect(toast.show).toHaveBeenCalledWith('This conversation is already compact enough.');

        const long = makeChat([
            persisted('u1', 'user'),
            persisted('a1', 'assistant', 'u1'),
            persisted('u2', 'user', 'a1'),
            persisted('a2', 'assistant', 'u2'),
        ]);
        apiPost.mockResolvedValueOnce({ data: { compaction: null } });
        await long.compactConversation();
        expect(toast.show).toHaveBeenCalledWith('This conversation is already compact enough.');
    });

    it('exposes the compacting status label for SSE phase updates', () => {
        const instance = makeChat([persisted('u1', 'user')]);
        const label = instance.generationPhaseLabel('compacting');
        expect(label).toBe('Summarizing earlier conversation...');
    });

    it('renders the compaction summary via <x-markdown> inside a calm pill-and-panel checkpoint', () => {
        const root = resolve(process.cwd());
        const twig = readFileSync(resolve(root, 'resources/views/templates/app/chat.twig'), 'utf8');
        const css = readFileSync(resolve(root, 'resources/assets/css/message.css'), 'utf8');

        const start = twig.indexOf('data-testid="compaction-checkpoint"');
        expect(start).toBeGreaterThan(-1);
        const block = twig.slice(start, start + 2200);

        expect(block).toContain('<x-markdown class="avata-compaction-markdown');
        expect(block).toContain('avata-compaction-trigger');
        expect(block).toContain('avata-compaction-panel');
        expect(block).not.toMatch(/x-text="[^"]*\.summary"/);

        expect(css).toContain('.avata-compaction-panel');
        expect(css).toContain('.avata-compaction-markdown > div');
    });
});

describe('memoriesView typed memory kind', () => {
    it('defaults kind to fact, preserves memory.kind on edit, and sends kind in save payloads', async () => {
        const dispatchEvent = vi.fn();
        const modal = { open: vi.fn(), close: vi.fn() };
        vi.stubGlobal('window', {
            addEventListener: vi.fn(),
            dispatchEvent,
            modal,
        });
        vi.stubGlobal('CustomEvent', class {
            constructor(type, init) {
                this.type = type;
                this.detail = init?.detail;
            }
        });

        Alpine.data.mockClear();
        memoriesView();
        const [, factory] = Alpine.data.mock.calls.at(-1);
        const editor = factory();

        editor.openNew();
        expect(editor.kind).toBe('fact');

        editor.draft = 'Always answer in French.';
        editor.kind = 'preference';
        apiPost.mockResolvedValueOnce({
            json: async () => ({ id: 'm1', content: 'Always answer in French.', kind: 'preference' }),
        });
        editor.save();
        await new Promise(resolve => setTimeout(resolve, 0));

        expect(apiPost).toHaveBeenCalledWith('/library/memories', {
            content: 'Always answer in French.',
            kind: 'preference',
        });

        editor.openEdit({ id: 'm2', content: 'Project Q4 roadmap', kind: 'project_state' });
        expect(editor.kind).toBe('project_state');

        apiPost.mockResolvedValueOnce({
            json: async () => ({ id: 'm2', content: 'Project Q4 roadmap', kind: 'reference' }),
        });
        editor.kind = 'reference';
        editor.save();
        await new Promise(resolve => setTimeout(resolve, 0));

        expect(apiPost).toHaveBeenCalledWith('/library/m2', {
            content: 'Project Q4 roadmap',
            kind: 'reference',
        });

        vi.unstubAllGlobals();
    });
});
