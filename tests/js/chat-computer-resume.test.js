// @vitest-environment jsdom
import { beforeEach, expect, it, vi } from 'vitest';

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
const post = vi.fn();
vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: { get: (...args) => get(...args), post: (...args) => post(...args), delete: vi.fn() },
}));
let listens = false;
vi.mock('../../resources/assets/js/app/realtime.js', () => ({ listening: () => listens }));

import Alpine from 'alpinejs';
import { chat } from '../../resources/assets/js/app/chat.js';

/** A conversation whose last answer is parked on a change on the person's computer. */
function parkedChat(name = 'on_my_computer_change', mockSubmit = true) {
    const messages = [
        { id: 'u1', role: 'user', parent_id: null, content: 'Écris le devis', parts: [], temporary: false },
        {
            id: 'a1', role: 'assistant', parent_id: 'u1', content: '', temporary: false,
            parts: [{ type: 'tool', id: 'call-1', name, params: { action: 'write_file' }, state: 'call', result: null }],
        },
    ];
    Alpine.data.mockClear();
    chat();
    const [, factory] = Alpine.data.mock.calls.at(-1);
    const instance = factory(null, [], null, null, [], 'T', 'P', { preserveCurrentUrl: true });
    instance.$refs = {};
    instance.$nextTick = callback => callback?.();
    instance.conversation = instance.normalizeConversation({ id: 'c1', messages, meta: {} });
    instance.map = new Map(instance.conversation.messages.map(message => [message.id, message]));
    instance.generateTree();
    if (mockSubmit) {
        instance.submitAnswers = vi.fn();
    }

    return instance;
}

const action = status => url => url === '/companion/messages/a1/action'
    ? Promise.resolve({ data: { id: '0b6f4c9e-1d1a-4a8e-9c55-3f8f6c7d2a10', kind: 'write_file', status, decision: 'approved' } })
    : Promise.reject(new Error('unexpected ' + url));

beforeEach(() => { get.mockReset(); });

it('resumes the parked turn once, keyed by the action, when the computer is done', async () => {
    const instance = parkedChat();
    get.mockImplementation(action('done'));

    await instance.resumeComputerTurn();

    expect(get).toHaveBeenCalledOnce();
    expect(instance.submitAnswers).toHaveBeenCalledOnce();
    expect(instance.submitAnswers).toHaveBeenCalledWith({
        messageId: 'a1', payload: {}, idempotencyKey: '0b6f4c9e-1d1a-4a8e-9c55-3f8f6c7d2a10',
    });
});

it('resumes on a refusal or an expiry too: the turn says why it was not done', async () => {
    for (const status of ['refused', 'failed', 'expired']) {
        const instance = parkedChat();
        get.mockImplementation(action(status));
        await instance.resumeComputerTurn();
        expect(instance.submitAnswers).toHaveBeenCalledOnce();
    }
});

it('keeps waiting while the computer works', async () => {
    for (const status of ['pending', 'claimed']) {
        const instance = parkedChat();
        get.mockImplementation(action(status));
        await instance.resumeComputerTurn();
        expect(instance.submitAnswers).not.toHaveBeenCalled();
    }
});

it('asks nothing when the turn waits on a question, or on nothing', async () => {
    await parkedChat('ask_questions').resumeComputerTurn();
    const done = parkedChat();
    done.conversation.messages[1].parts[0].result = '{"status":"done"}';
    done.generateTree();
    await done.resumeComputerTurn();

    expect(get).not.toHaveBeenCalled();
});

it('the composer gives way while the turn is parked on the computer', () => {
    expect(parkedChat().pendingQuestions?.messageId).toBe('a1');
});

it('a ring during a read is read again afterwards, not lost', async () => {
    const instance = parkedChat();
    let release;
    get.mockImplementationOnce(() => new Promise(resolve => { release = resolve; }));
    get.mockImplementationOnce(action('done'));

    const first = instance.resumeComputerTurn();
    await instance.resumeComputerTurn(); // rung while the first read is out
    release({ data: { id: 'x', status: 'claimed', decision: 'approved' } });
    await first;

    expect(get).toHaveBeenCalledTimes(2);
    expect(instance.submitAnswers).toHaveBeenCalledOnce();
});

it('the resume carries its idempotency key to the request', async () => {
    const instance = parkedChat('on_my_computer_change', false);
    instance.resolveRunnableModel = () => 'gpt-test';
    instance.rememberModel = vi.fn();
    instance.startActiveRun = vi.fn();
    instance.ask = vi.fn();

    await instance.submitAnswers({ messageId: 'a1', payload: {}, idempotencyKey: 'key-1' });

    expect(instance.startActiveRun).toHaveBeenCalledWith(expect.objectContaining({ idempotencyKey: 'key-1', parentId: 'a1' }));
});

it('a turn says the page listens only when it does, so only such a turn parks on the computer', async () => {
    const sent = [];
    post.mockImplementation((url, data) => {
        sent.push([url, data.get('page_listens')]);

        return Promise.reject(new Error('stop here'));
    });
    for (const value of [false, true]) {
        listens = value;
        const instance = parkedChat();
        instance.activeRun = { id: 'r1', idempotencyKey: 'k1' };
        const data = new FormData();
        data.append('content', 'Écris le devis');

        await instance.ask(data).catch(() => null);
    }

    expect(sent).toEqual([['/ai/conversations/c1/messages', null], ['/ai/conversations/c1/messages', '1']]);
    listens = false;
});

it('the card saying the action is over resumes the turn on a page nobody rings, until the Chat is gone', async () => {
    const instance = parkedChat();
    instance.$watch = vi.fn();
    instance.$el = document.createElement('div');
    instance.init();
    instance.resumeComputerTurn = vi.fn();

    window.dispatchEvent(new CustomEvent('companion:parked-over', { detail: { messageId: 'a1' } }));
    expect(instance.resumeComputerTurn).toHaveBeenCalledOnce();

    instance.destroy();
    window.dispatchEvent(new CustomEvent('companion:parked-over', { detail: { messageId: 'a1' } }));
    expect(instance.resumeComputerTurn).toHaveBeenCalledOnce();
});
