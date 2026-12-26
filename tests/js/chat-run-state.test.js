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
import { reactive } from '@vue/reactivity';
import api from '../../resources/assets/js/app/api.js';
import { toast } from '../../resources/assets/js/base/toast.js';
import { chat } from '../../resources/assets/js/app/chat.js';

function persisted(id, role, parentId = null) {
    return { id, role, parent_id: parentId, content: 'x', parts: [], temporary: false };
}

function chatWith(messages) {
    Alpine.data.mockClear();
    chat();
    const [, factory] = Alpine.data.mock.calls.at(-1);
    const instance = factory(null, [], null, null, [], 'T', 'P', { preserveCurrentUrl: true });
    instance.$refs = {};
    instance.$nextTick = callback => callback?.();
    instance.conversation = instance.normalizeConversation({ id: 'c1', messages, meta: {} });
    instance.map = new Map(messages.map(message => [message.id, message]));
    instance.generateTree();

    return instance;
}

const ids = instance => instance.conversation.messages.map(message => message.id);

it('refreshes the authoritative conversation cost without replacing agent messages', async () => {
    const instance = chatWith([persisted('a1', 'assistant')]);
    api.get.mockResolvedValueOnce({ data: { id: 'c1', cost: 35.357685 } });
    await instance.refreshAgentConversationCost('c1');
    expect(instance.conversation.cost).toBe(35.357685);
    expect(ids(instance)).toEqual(['a1']);
    api.get.mockResolvedValueOnce({ data: { id: 'c1', cost: 999 } });
    instance.conversation = { id: 'c2', cost: 3 };
    await instance.refreshAgentConversationCost('c1');
    expect(instance.conversation.cost).toBe(3);
});

it('gives back what was typed and joined when it was lost before the server saved it', () => {
    post.mockResolvedValue({ data: {} });
    const instance = chatWith([persisted('a1', 'assistant')]);
    const [brief, note] = [new File(['x'], 'brief.pdf'), { id: 'l1' }];
    const send = () => instance.startActiveRun({ prompt: 'Résume', parentId: 'a1', quote: 'cité', files: [brief], libraryAttachments: [note] });
    const composer = () => [instance.prompt, instance.files, instance.libraryAttachments, instance.quote];

    // Received, and the thread read again after the failure does not have it.
    Object.assign(send(), { userAccepted: true, userMessageId: 'u1' });
    instance.stopActiveRun({ failed: true });
    expect(composer()).toEqual(['Résume', [brief], [note], 'cité']);
    expect(ids(instance)).toEqual(['a1']);

    // Refused before it left the page: what is still joined comes back once.
    Object.assign(instance, { prompt: '', quote: null });
    send();
    instance.stopActiveRun({ failed: true });
    expect(composer()).toEqual(['Résume', [brief], [note], 'cité']);

    // Saved: it is read in the thread, nothing comes back.
    Object.assign(instance, { prompt: '', quote: null, files: [], libraryAttachments: [] });
    Object.assign(send(), { userAccepted: true, userMessageId: 'a1' });
    instance.stopActiveRun({ failed: true });
    expect(composer()).toEqual(['', [], [], null]);
});

it('keeps Agent work running when the chat stop control is used', async () => {
    const message = { ...persisted('agent-answer', 'assistant'), agent: {}, isProcessing: true };
    const instance = chatWith([message]);
    const controller = { isRunning: () => true, canSteer: () => true, canAnswer: () => true, executionStatus: () => 'running', stop: vi.fn().mockResolvedValue(), error: '' };
    instance.messageController = () => controller;
    expect(instance.composerShowsStop).toBe(true);
    await instance.stopAllGenerations();
    expect(controller.stop).not.toHaveBeenCalled();
    expect(message.isProcessing).toBe(true);
    expect(instance.isStoppingGeneration).toBe(false);
    await instance.stopAllGenerations(true);
    expect(controller.stop).toHaveBeenCalledOnce();
});

it('stops on the server an answer whose page was left, and shows one that goes on without it', async () => {
    vi.useFakeTimers();
    post.mockReset().mockResolvedValue({ data: {} });
    const instance = chatWith([persisted('u1', 'user')]);
    instance.followServerRun('c1');
    expect(instance.composerShowsStop).toBe(true);
    await instance.stopAllGenerations();
    expect(post.mock.calls.map(call => call[0])).toEqual(['/ai/conversations/c1/stop']);
    expect(instance.composerShowsStop).toBe(false);

    instance.followServerRun('c1');
    const read = state => ({ data: { id: 'c1', state, meta: {}, messages: [persisted('u1', 'user'), persisted('a1', 'assistant', 'u1')] } });
    Object.assign(instance, { $store: {}, selectAssistant: vi.fn(), applyModel: vi.fn() });
    // The answer already begun reads as under way, not as one that failed.
    // A connection lost for a moment does not end it.
    api.get.mockRejectedValueOnce(new Error('offline')).mockResolvedValueOnce(read(2)).mockResolvedValueOnce(read(3));
    await vi.runOnlyPendingTimersAsync();
    await vi.runOnlyPendingTimersAsync();
    expect(instance.getLastMessage().answering).toBe(true);
    await vi.runOnlyPendingTimersAsync();
    expect(instance.getLastMessage().answering).toBeFalsy();
    expect(ids(instance)).toEqual(['u1', 'a1']);
    expect(instance.composerShowsStop).toBe(false);
    vi.useRealTimers();
});

it('answers together the actions asked together, a no with its reason', () => {
    const ask = (id, result = null) => ({ type: 'tool', id, name: 'composio__gmail_send_email', params: {}, result });
    const instance = chatWith([{ ...persisted('a1', 'assistant'), parts: [ask('p0', '{}'), ask('p1'), ask('p2')] }]);
    const no = { decision: 'deny', reason: 'Plutôt demain' };
    expect(instance.gatherAnswers('a1', 'p1', { decision: 'allow_once' })).toBeNull();
    instance.reconsiderAnswer({ callId: 'p1' });
    expect(instance.gatherAnswers('a1', 'p2', no)).toBeNull();
    expect(instance.gatherAnswers('a1', 'p1', { decision: 'allow_once' }))
        .toEqual({ calls: { p1: { decision: 'allow_once' }, p2: no } });
    expect(instance.approvalAnswers).toEqual({});
    // Alone, it leaves as before.
    instance.map.get('a1').parts[2].result = '{}';
    expect(instance.gatherAnswers('a1', 'p1', no)).toEqual(no);
});

it('resumes from the ordinary composer and preserves the prompt on failure', async () => {
    const message = { ...persisted('agent-answer', 'assistant'), agent: {} };
    const instance = chatWith([message]);
    const controller = {
        canSteer: () => true, canAnswer: () => true, revoked: () => false, resumeInstruction: () => 'Créer le PDF',
        resume: vi.fn(), error: 'offline',
    };
    instance.messageController = () => controller;
    instance.prepareMessageResume(message);
    expect(instance.prompt).toBe('Créer le PDF');
    instance.prompt = 'Créer le PDF en français';
    await instance.submit();
    expect(controller.resumePrompt).toBe('Créer le PDF en français');
    expect(instance.resumingMessageId).toBe(message.id);
    expect(instance.prompt).toBe('Créer le PDF en français');
    controller.error = '';
    await instance.submit();
    expect(instance.resumingMessageId).toBeNull();
    expect(instance.prompt).toBe('');
});

it('routes a message explicitly to the queue while an Agent works', async () => {
    const message = { ...persisted('agent-answer', 'assistant'), agent: {} };
    const instance = chatWith([message]);
    let running = true;
    instance.messageController = () => ({ isRunning: () => running, canSteer: () => true, canAnswer: () => true, executionStatus: () => 'running' });
    instance.$nextTick = callback => callback();
    instance.composerRoute = 'queue';
    instance.prompt = 'Ajoute une section témoignages';
    // Typing switches the unified composer button from Stop to Send.
    expect(instance.composerShowsStop).toBe(false);
    await instance.submit();
    expect(instance.queue.map(item => item.text)).toEqual(['Ajoute une section témoignages']);
    expect(instance.prompt).toBe('');
    // With empty input while the Agent runs, the unified composer Stop button is shown.
    expect(instance.composerShowsStop).toBe(true);

    instance.submit = vi.fn();
    instance.flushQueue();
    expect(instance.submit).not.toHaveBeenCalled();
    running = false;
    instance.flushQueue();
    expect([instance.queue.length, instance.prompt, instance.submit.mock.calls.length]).toEqual([1, 'Ajoute une section témoignages', 1]);
    expect(instance.queue[0].chatKey).toEqual(expect.any(String));
});

it('keeps queued messages waiting when an Agent is paused for budget', () => {
    const message = { ...persisted('agent-answer', 'assistant'), agent: {} };
    const instance = chatWith([message]);
    instance.messageController = () => ({ isRunning: () => true, canSteer: () => true, canAnswer: () => true, executionStatus: () => 'waiting_budget' });
    instance.$nextTick = callback => callback();
    instance.submit = vi.fn();
    instance.queue = [{ id: 'q1', text: 'Suite' }];
    expect(instance.agentWorking).toBe(false);
    instance.flushQueue();
    expect(instance.submit).not.toHaveBeenCalled();
    expect(instance.queue).toHaveLength(1);
});

it('sends an explicit precision to the Agent and preserves a late one for chat', async () => {
    const message = { ...persisted('agent-answer', 'assistant'), agent: {} };
    const instance = chatWith([message]);
    let running = true;
    const thread = {
        missionId: 'm1', pendingQuestions: () => [],
        isRunning: () => running, canSteer: () => true, canAnswer: () => true, executionStatus: () => 'running',
        command: vi.fn().mockResolvedValueOnce(true).mockResolvedValueOnce(null),
        refresh: vi.fn(() => { running = false; }), errorCode: '',
    };
    instance.messageController = () => thread;
    instance.composerRoute = 'agent';
    instance.prompt = 'Ajoute une conclusion';
    await instance.submit();
    expect(thread.command).toHaveBeenCalledWith('message', { text: 'Ajoute une conclusion' },
        { idempotencyKey: expect.any(String) });
    expect(instance.prompt).toBe('');

    instance.prompt = 'Puis relis le résumé';
    thread.errorCode = 'create_new_mission_for_completed_work';
    await instance.submit();
    expect(thread.refresh).toHaveBeenCalledOnce();
    expect(instance.composerRoute).toBe('chat');
    expect(instance.prompt).toBe('Puis relis le résumé');
});

it('keeps an uncertain precision tied to its original Agent and key after reload', async () => {
    const stored = {};
    globalThis.localStorage = { getItem: key => stored[key] ?? null,
        setItem: (key, value) => { stored[key] = value; }, removeItem: key => { delete stored[key]; } };
    const message = { ...persisted('agent-answer', 'assistant'), agent: {} };
    const instance = chatWith([message]);
    let running = true;
    const thread = { missionId: 'm1', pendingQuestions: () => [], isRunning: () => running, canSteer: () => true, canAnswer: () => true,
        executionStatus: () => running ? 'running' : 'succeeded',
        command: vi.fn().mockResolvedValueOnce(null).mockResolvedValueOnce({ found: true }),
        refresh: vi.fn(), errorCode: 'connection_lost' };
    instance.messageController = () => thread;
    instance.composerRoute = 'agent';
    instance.prompt = 'Corrige le sommaire';

    await instance.submit();
    expect(instance.prompt).toBe('');
    expect(instance.queuePaused).toBe(true);
    expect(instance.queue).toHaveLength(1);
    const originalKey = instance.queue[0].commandKey;
    instance.clearQueue();
    expect(instance.queue).toHaveLength(1);
    expect(JSON.parse(stored['chat-queue:c1'])[0]).toMatchObject({
        text: 'Corrige le sommaire', agentMissionId: 'm1', commandKey: originalKey,
    });

    const reloaded = chatWith([message]);
    reloaded.messageController = () => thread;
    reloaded.restoreQueue();
    running = false;
    reloaded.submit = vi.fn();
    reloaded.queuePaused = false;
    reloaded.flushQueue();
    expect(reloaded.queuePaused).toBe(true);
    expect(reloaded.submit).not.toHaveBeenCalled();

    await reloaded.sendQueuedNow(reloaded.queue[0]);
    expect(thread.command).toHaveBeenLastCalledWith('message', { text: 'Corrige le sommaire' },
        { idempotencyKey: originalKey });
    expect(reloaded.queue).toEqual([]);
    expect(reloaded.submit).not.toHaveBeenCalled();
    delete globalThis.localStorage;
});

it('keeps the queue across a reload, paused until the person resumes it', () => {
    const store = {};
    globalThis.localStorage = { getItem: key => store[key] ?? null, setItem: (key, value) => { store[key] = value; }, removeItem: key => { delete store[key]; } };
    const instance = chatWith([]);
    instance.conversation = { id: 'c1', messages: [] };
    instance.queue = [{ id: 'q1', text: 'Puis envoie-le à Marc.' }];
    instance.saveQueue();

    const reloaded = chatWith([]);
    reloaded.conversation = { id: 'c1', messages: [] };
    reloaded.restoreQueue();
    expect([reloaded.queue.map(item => item.text), reloaded.queuePaused]).toEqual([['Puis envoie-le à Marc.'], true]);
    delete globalThis.localStorage;
});

it('reuses the same chat turn after a queued send is interrupted and the page reloads', async () => {
    const stored = {};
    globalThis.localStorage = { getItem: key => stored[key] ?? null,
        setItem: (key, value) => { stored[key] = value; }, removeItem: key => { delete stored[key]; } };
    const instance = chatWith([persisted('a1', 'assistant')]);
    instance.generateTree = vi.fn();
    instance.queue = [{ id: 'q1', text: 'Explique le résultat' }];
    let firstKey;
    instance.submit = vi.fn(async () => {
        const item = instance.queue[0];
        const run = instance.startActiveRun({ prompt: instance.prompt, parentId: 'a1',
            idempotencyKey: item.chatKey, queuedItemId: item.id });
        firstKey = run.idempotencyKey;
        instance.stopActiveRun({ failed: true });
    });
    instance.flushQueue();
    await new Promise(resolve => setTimeout(resolve, 0));
    expect(instance.queuePaused).toBe(true);
    expect(instance.prompt).toBe('');
    expect(JSON.parse(stored['chat-queue:c1'])[0].chatKey).toBe(firstKey);

    const reloaded = chatWith([persisted('a1', 'assistant')]);
    reloaded.generateTree = vi.fn();
    reloaded.restoreQueue();
    reloaded.submit = vi.fn(async () => {
        const item = reloaded.queue[0];
        const run = reloaded.startActiveRun({ prompt: reloaded.prompt, parentId: 'a1',
            idempotencyKey: item.chatKey, queuedItemId: item.id });
        expect(run.idempotencyKey).toBe(firstKey);
        run.userAccepted = true;
        reloaded.stopActiveRun();
    });
    await reloaded.sendQueuedNow(reloaded.queue[0]);
    await new Promise(resolve => setTimeout(resolve, 0));
    expect(reloaded.queue).toEqual([]);
    expect(stored['chat-queue:c1']).toBeUndefined();
    delete globalThis.localStorage;
});

it('does not send a queued precision twice when an Agent finishes during its delivery', async () => {
    const message = { ...persisted('agent-answer', 'assistant'), agent: {} };
    const instance = chatWith([message]);
    let running = true;
    let resolveCommand;
    const thread = {
        isRunning: () => running, canSteer: () => true, canAnswer: () => true, executionStatus: () => 'running',
        command: vi.fn(() => new Promise(resolve => { resolveCommand = resolve; })),
    };
    instance.messageController = () => thread;
    instance.submit = vi.fn();
    const item = { id: 'q1', text: 'Ajoute une section' };
    instance.queue = [item];

    const sending = instance.sendQueuedNow(item);
    running = false;
    instance.flushQueue();
    expect(instance.submit).not.toHaveBeenCalled();
    resolveCommand(true);
    await sending;
    expect(thread.command).toHaveBeenCalledOnce();
    expect(instance.queue).toEqual([]);
    expect(instance.submit).not.toHaveBeenCalled();
});

it('returns a rejected late precision to the chat once, and pauses uncertain sends', async () => {
    const message = { ...persisted('agent-answer', 'assistant'), agent: {} };
    const instance = chatWith([message]);
    let running = true;
    const thread = {
        isRunning: () => running, canSteer: () => true, canAnswer: () => true, executionStatus: () => 'running',
        errorCode: 'create_new_mission_for_completed_work',
        command: vi.fn().mockResolvedValue(null),
        refresh: vi.fn(() => { running = false; }),
    };
    instance.messageController = () => thread;
    instance.submit = vi.fn();
    const item = { id: 'q1', text: 'Ajoute une section' };
    instance.queue = [item];

    await instance.sendQueuedNow(item);
    expect(thread.refresh).toHaveBeenCalledOnce();
    expect(instance.submit).toHaveBeenCalledOnce();
    expect(instance.prompt).toBe('');
    expect(instance.queue[0].chatKey).toEqual(expect.any(String));

    instance.queue = [{ id: 'q2', text: 'Autre précision' }];
    running = true;
    thread.errorCode = 'connection_lost';
    await instance.sendQueuedNow(instance.queue[0]);
    running = false;
    instance.flushQueue();
    expect(instance.queuePaused).toBe(true);
    expect(instance.queue).toHaveLength(1);
    expect(instance.submit).toHaveBeenCalledOnce();
});

it('never force-opens the work pane when an Agent starts; opens it only on explicit click', () => {
    globalThis.window = { matchMedia: () => ({ matches: true }), sidebar: { open: vi.fn() } };
    const instance = chatWith([]);
    instance.openPanel = vi.fn();
    instance.fetchDeliverables = vi.fn();
    instance.following = true;
    const event = { conversationId: 'c1', missionId: 'm1', running: true, status: 'running', artifacts: 0 };
    instance.followAgentThread(event);
    instance.followAgentThread(event);
    expect(instance.openPanel).not.toHaveBeenCalled();

    instance.focusAgentThread({ missionId: 'm1' }, { name: 'Analyste marché' });
    expect(instance.openPanel).toHaveBeenCalledWith('work');
    expect(instance.isAgentFocused).toBe(true);

    instance.clearAgentFocus();
    expect(instance.isAgentFocused).toBe(false);
    delete globalThis.window;
});

it('focuses a launched process in the existing right pane via focusProcessRun or @Process mention and clears cleanly', () => {
    globalThis.window = { matchMedia: () => ({ matches: true }), sidebar: { open: vi.fn() } };
    const instance = chatWith([]);
    instance.openPanel = vi.fn();
    instance.focusAgentThread({ missionId: 'm1' }, { name: 'Analyste marché' });
    expect(instance.isAgentFocused).toBe(true);

    const message = {
        parts: [{
            name: 'workflow',
            result: JSON.stringify({ status: 'launched', run: { id: 'run-44', folder_id: 'f-1', name: 'Nouveau prospect' } }),
        }],
    };
    const fakeEvent = {
        preventDefault: vi.fn(),
        target: { closest: () => ({ getAttribute: () => '#open:process' }) },
    };
    instance.openMention(fakeEvent, message);

    expect(instance.isAgentFocused).toBe(false);
    expect(instance.focusedProcess).toEqual({ runId: 'run-44', folderId: 'f-1', name: 'Nouveau prospect' });
    expect(instance.openPanel).toHaveBeenCalledWith('work');

    instance.clearAgentFocus();
    expect(instance.focusedProcess).toBeNull();
    delete globalThis.window;
});

it('turns the deliverables and the folder an answer names into links, even wrapped in ** or `', () => {
    const instance = chatWith([]);
    instance.workFolder = { name: 'Client X', href: '/app/folders/1' };
    const message = { files: [{ id: 'f1', name: 'note.md' }, { id: 'f2', name: 'note.md.bak' }] };
    expect(instance.linkDeliverables('Voici **note.md**, `note.md.bak` et note.md, rangés dans Client X.', message))
        .toBe('Voici [note](#open:f1), [note.md.bak](#open:f2) et [note](#open:f1), rangés dans [Client X](#open:folder).');
    // A text goes by its title: a link where it is named, never in the middle of an ordinary sentence.
    const budget = { files: [{ id: 'f1', name: 'Budget', fileName: 'Budget.md' }] };
    expect(instance.linkDeliverables('Budget prêt : « Budget », **Budget** ou Budget.md.', budget))
        .toBe('Budget prêt : « [Budget](#open:f1) », [Budget](#open:f1) ou [Budget](#open:f1).');
});

it('opens an Agent report in the chat Canvas as it stands today, or the copy this person may read', async () => {
    post.mockReset().mockResolvedValue({ data: { id: 'canvas-1', version: 3 } });
    const instance = chatWith([]);
    instance.$store = { canvas: { isAvailable: true, openPending: vi.fn(), close: vi.fn() } };
    instance.openCanvas = vi.fn();
    vi.stubGlobal('crypto', { randomUUID: () => 'gesture-key-123' });
    const file = { id: 'artifact-1', missionId: 'mission-1', name: 'rapport.md', canvasArtifactId: 'canvas-1', canvasVersion: 2 };
    await instance.openAgentCanvas(file);
    expect(post).toHaveBeenCalledWith('/missions/mission-1/artifacts/artifact-1/canvas', {},
        { headers: { 'Idempotency-Key': 'gesture-key-123' }, errorHandler: false });
    // Corrected in the editor since: the third version, not the one the card was handed over with.
    expect(instance.openCanvas).toHaveBeenLastCalledWith({ id: 'canvas-1', version: 3, title: 'rapport.md' });
    // A colleague who may only read the conversation: the chat's copy.
    post.mockRejectedValue(new Error('403'));
    await instance.openAgentCanvas(file);
    expect(instance.openCanvas).toHaveBeenLastCalledWith({ id: 'canvas-1', version: 2, title: 'rapport.md' });
    // Nothing to open: said, and the panel closed.
    await instance.openAgentCanvas({ id: 'artifact-2', missionId: 'mission-1', name: 'perdu.md' });
    expect(instance.openCanvas).toHaveBeenCalledTimes(2);
    expect(instance.$store.canvas.close).toHaveBeenCalledTimes(1);
    vi.unstubAllGlobals();
});

it('keeps agent progress and incoming files in the conversation without opening a pane', () => {
    const instance = chatWith([]);
    instance.openPanel = vi.fn();
    instance.fetchDeliverables = vi.fn();
    const event = { conversationId: 'c1', missionId: 'm1', running: true, artifacts: 0 };
    instance.followAgentThread(event);
    instance.followAgentThread({ ...event, artifacts: 1 });
    instance.followAgentThread({ ...event, artifacts: 1, running: false });
    instance.followAgentThread({ ...event, artifacts: 1, running: false });
    expect(instance.openPanel).not.toHaveBeenCalled();
    expect(instance.fetchDeliverables).toHaveBeenCalledTimes(2);
});

describe('stopping a run before the server acknowledged it', () => {
    let instance;

    beforeEach(() => {
        post.mockReset();
        // Anchoring the tree persists last_message_id; only metadata comes back.
        post.mockResolvedValue({ data: { id: 'c1', meta: {} } });
        instance = chatWith([persisted('u1', 'user'), persisted('a1', 'assistant', 'u1')]);
    });

    it('drops both optimistic bubbles, restores the prompt and keeps the thread as parent', () => {
        instance.startActiveRun({ prompt: 'hello', parentId: 'a1' });
        expect(ids(instance)).toHaveLength(4);
        expect(instance.lastPersistedMessageId()).toBe('a1');

        instance.stopActiveRun();

        expect(ids(instance)).toEqual(['u1', 'a1']);
        expect(instance.prompt).toBe('hello');
        expect(instance.lastPersistedMessageId()).toBe('a1');
        expect(instance.getLastMessage().id).toBe('a1');
    });

    it('keeps a failed bubble only once its user message is persisted', () => {
        instance.startActiveRun({ prompt: 'hello', parentId: 'a1' });
        instance.addMessage({ ...persisted('u2', 'user', 'a1'), content: 'hello', conversation: 'c1' });

        instance.stopActiveRun({ failed: true });

        const last = instance.getLastMessage();
        expect(last.role).toBe('assistant');
        expect(last.generation_failed).toBe(true);
        expect(last.parent_id).toBe('u2');
        expect(instance.prompt).toBeNull();
        expect(instance.lastPersistedMessageId()).toBe('u2');
    });
});

describe('stream failure messages', () => {
    it('never shows the browser or proxy wording to the user', () => {
        const instance = chatWith([]);

        expect(instance.errorMessage(new TypeError('Failed to fetch'))).toBe(
            'Can’t reach the server. Check your connection and try again.'
        );
        expect(instance.errorMessage({ response: { data: {} }, message: 'Request Entity Too Large' })).toBe(
            'The server couldn’t process the request. Try again in a moment.'
        );
        expect(instance.errorMessage({ response: { data: { message: 'Crédits insuffisants.' } } })).toBe(
            'Crédits insuffisants.'
        );
    });
});

describe('composer attachments', () => {
    const MB = 1024 * 1024;
    const file = (name, size, type = 'image/png') => ({ name, size, type, lastModified: 1 });

    it('tells the user why a file was not attached and bounds the size like the server', async () => {
        toast.error.mockReset();
        const instance = chatWith([]);
        instance.adapter = { file_types: ['image/png'] };

        await instance.addFiles([
            file('ok.png', 2 * MB),
            file('notes.txt', 1, 'text/plain'),
            file('huge.png', 26 * MB),
            file('big.png', 24 * MB),
            file('overflow.png', 25 * MB),
            file('after-overflow.png', 1),
        ]);

        expect(instance.files.map(item => item.name)).toEqual(['ok.png', 'big.png']);
        expect(toast.error.mock.calls.map(([message]) => message)).toEqual([
            'Unsupported file type: notes.txt',
            'huge.png exceeds the 25 MB size limit.',
            'Attachments can’t exceed 50 MB in total.',
        ]);
    });

    it('refuses an eleventh file with a reason', async () => {
        toast.error.mockReset();
        const instance = chatWith([]);
        instance.adapter = { file_types: ['image/png'] };
        instance.files = Array.from({ length: 10 }, (_, index) => file(`${index}.png`, 1));

        await instance.addFiles([file('eleventh.png', 1)]);

        expect(instance.files).toHaveLength(10);
        expect(toast.error).toHaveBeenCalledWith('You can attach up to 10 files.');
    });

    it('does not send while an IME is composing', () => {
        const instance = chatWith([]);
        instance.prompt = '日本';
        instance.submit = vi.fn();

        instance.enter({ key: 'Enter', isComposing: true, preventDefault() {} });
        instance.enter({ key: 'Enter', keyCode: 229, preventDefault() {} });
        expect(instance.submit).not.toHaveBeenCalled();

        instance.enter({ key: 'Enter', preventDefault() {} });
        expect(instance.submit).toHaveBeenCalledTimes(1);
    });
});

describe('a live generation and the conversation around it', () => {
    const sse = events => new Response(
        events.map(([event, data]) => `event: ${event}\ndata: ${JSON.stringify(data)}\n\n`).join('')
    );

    it('never leaves a text-less user message marked as processing', async () => {
        post.mockReset();
        post.mockResolvedValueOnce(sse([
            ['message', { ...persisted('u2', 'user', 'a1'), content: '', conversation: { id: 'c1' } }],
            ['message', { ...persisted('a2', 'assistant', 'u2'), content: 'Bonjour', conversation: { id: 'c1' } }],
            ['finish', { status: 'completed', persisted: true, message_id: 'a2' }],
        ]));
        post.mockResolvedValue({ data: { id: 'c1', meta: {} } });

        const instance = chatWith([persisted('u1', 'user'), persisted('a1', 'assistant', 'u1')]);
        instance.startActiveRun({ prompt: '', parentId: 'a1', addUser: true });
        await instance.ask(new FormData());

        expect(instance.findMessage('u2').isProcessing).toBeFalsy();
        expect(instance.findMessage('a2').isProcessing).toBe(false);
        expect(instance.hasActiveGeneration).toBe(false);
    });

    it('stops the stream before deleting the conversation it belongs to', async () => {
        del.mockReset();
        del.mockResolvedValue({});
        globalThis.window = { modal: { close() {} } };

        const instance = chatWith([persisted('u1', 'user')]);
        instance.startActiveRun({ prompt: 'hello', parentId: 'u1' });
        const controller = { abort: vi.fn() };
        instance.generationControllers.push(controller);

        instance.remove(instance.conversation);
        await new Promise(resolve => setTimeout(resolve, 0));

        expect(controller.abort).toHaveBeenCalled();
        expect(instance.activeRun).toBeNull();
        expect(del).toHaveBeenCalledWith('/library/conversations/c1');

        delete globalThis.window;
    });
});

describe('creating the conversation on first send', () => {
    it('carries only the active run into the new conversation', async () => {
        post.mockReset();
        post.mockResolvedValue({ data: { id: 'c2', messages: [], meta: {} } });
        globalThis.document = { documentElement: { dataset: {} }, body: { style: { removeProperty() {} } } };
        globalThis.window = { modal: { close() {} } };

        const instance = chatWith([]);
        instance.conversation = null;
        // A stale optimistic bubble from an earlier send that never reached the server.
        instance.startActiveRun({ prompt: 'first try' });
        const stale = instance.activeRunAssistantMessage();
        instance.activeRun = null;

        const run = instance.startActiveRun({ prompt: 'second try' });
        await instance.createConversation();

        expect(post).toHaveBeenCalledWith('/ai/conversations', {});
        expect(ids(instance)).toEqual([run.userTempId, run.assistantTempId]);
        expect(ids(instance)).not.toContain(stale.id);
        expect(instance.activeRun.conversationId).toBe('c2');

        delete globalThis.document;
        delete globalThis.window;
    });
});

describe('an answer that the page never managed to show', () => {
    const sse = events => new Response(
        events.map(([event, data]) => `event: ${event}\ndata: ${JSON.stringify(data)}\n\n`).join('')
    );

    it('reads an assistant turn holding nothing as empty', () => {
        const instance = chatWith([]);

        expect(instance.isMessageEmpty(null)).toBe(true);
        expect(instance.isMessageEmpty({ content: '', parts: [] })).toBe(true);
        // The streamer opens a blank text part before the first delta lands.
        expect(instance.isMessageEmpty({ content: '', parts: [{ type: 'text', text: '  ' }] })).toBe(true);
        expect(instance.isMessageEmpty({ content: 'Bonjour', parts: [] })).toBe(false);
        expect(instance.isMessageEmpty({ content: '', parts: [{ type: 'tool', name: 'web_search' }] })).toBe(false);
    });

    it('fetches the stored answer when the run completes with a blank bubble', async () => {
        post.mockReset();
        api.get.mockReset();
        toast.error.mockClear();
        post.mockResolvedValueOnce(sse([
            ['message', { ...persisted('u2', 'user', 'a1'), conversation: { id: 'c1' } }],
            // The answer is announced, then its deltas never reach this page.
            ['message', {
                ...persisted('a2', 'assistant', 'u2'),
                content: '',
                parts: [],
                conversation: { id: 'c1' },
            }],
            ['finish', { status: 'completed', persisted: true, message_id: 'a2' }],
        ]));
        post.mockResolvedValue({ data: { id: 'c1', meta: {} } });
        api.get.mockResolvedValue({
            data: {
                id: 'c1',
                meta: {},
                messages: [
                    persisted('u1', 'user'),
                    persisted('a1', 'assistant', 'u1'),
                    persisted('u2', 'user', 'a1'),
                    {
                        id: 'a2',
                        role: 'assistant',
                        parent_id: 'u2',
                        content: 'La réponse écrite par le serveur',
                        parts: [{ type: 'text', text: 'La réponse écrite par le serveur' }],
                        temporary: false,
                    },
                ],
            },
        });

        globalThis.document = { documentElement: { dataset: {} }, body: { style: { removeProperty() {} } } };
        const instance = chatWith([persisted('u1', 'user'), persisted('a1', 'assistant', 'u1')]);
        instance.startActiveRun({ prompt: 'question', parentId: 'a1', addUser: true });
        await instance.ask(new FormData());
        delete globalThis.document;

        expect(api.get).toHaveBeenCalledWith(
            '/library/conversations/c1',
            {},
            { errorHandler: false, cache: 'no-store' }
        );
        expect(toast.error).not.toHaveBeenCalled();
        expect(instance.findMessage('a2').content).toBe('La réponse écrite par le serveur');
        expect(instance.hasActiveGeneration).toBe(false);
    });
});

describe('an image attached from the library', () => {
    it('names the file after what the bytes are, not after a guess', () => {
        const instance = chatWith([]);

        // The trigger appends ".png" to the item title whatever the format is.
        expect(instance.remoteMediaName({ name: 'Un cahier de chant.png' }, { type: 'image/jpeg' }))
            .toBe('Un cahier de chant.jpg');
        expect(instance.remoteMediaName({ name: 'affiche.png' }, { type: 'image/webp' }))
            .toBe('affiche.webp');
        expect(instance.remoteMediaName({ name: 'visuel.png' }, { type: 'image/png' }))
            .toBe('visuel.png');
        // A title carrying its own dots keeps them, the extension is appended.
        expect(instance.remoteMediaName({ name: 'v1.2 affiche' }, { type: 'image/jpeg' }))
            .toBe('v1.2 affiche.jpg');
        expect(instance.remoteMediaName({}, {})).toBe('image.png');
    });
});

describe('the chat actions kept in place while scrolling', () => {
    it('measures what the layout already pins above them', () => {
        const instance = chatWith([]);
        const heights = [37, 12];
        instance.contentElement = {
            children: [
                // The bar itself is skipped: it must not push itself down.
                { hasAttribute: name => name === 'data-chat-pinned-actions', getBoundingClientRect: () => ({ height: 99 }) },
                ...heights.map(height => ({ hasAttribute: () => false, getBoundingClientRect: () => ({ height }) })),
            ],
            getBoundingClientRect: () => ({ top: 0 }),
        };
        globalThis.getComputedStyle = () => ({ position: 'sticky' });

        instance.measurePinnedBarOffset();
        expect(instance.pinnedBarOffset).toBe(49);
    });

    it('lands at the very top when nothing is pinned above', () => {
        const instance = chatWith([]);
        instance.contentElement = {
            children: [{ hasAttribute: () => false, getBoundingClientRect: () => ({ height: 80 }) }],
            getBoundingClientRect: () => ({ top: 0 }),
        };
        globalThis.getComputedStyle = () => ({ position: 'static' });

        instance.measurePinnedBarOffset();
        expect(instance.pinnedBarOffset).toBe(0);
    });
});

it('keeps following when a tall card lands, and stops when the reader goes up', () => {
    const instance = chatWith([]);
    const el = instance.contentElement = { scrollHeight: 2782, clientHeight: 695, scrollTop: 2087 };
    instance.followAfterScroll();
    expect(instance._followBottom).toBe(true);
    // The card adds 333 px while the thread still glides: the scroll event finds a gap nobody made.
    el.scrollHeight = 3115;
    instance.followAfterScroll();
    expect(instance._followBottom).toBe(true);
    // Same thread, moved up: the reader's own gesture.
    el.scrollTop = 1500;
    instance.followAfterScroll();
    expect(instance._followBottom).toBe(false);
});

it('adds what an automation wrote to the open conversation, without reloading it', async () => {
    const instance = chatWith([persisted('u1', 'user'), persisted('a1', 'assistant', 'u1')]);
    const automation = [persisted('u2', 'user', 'a1'), persisted('a2', 'assistant', 'u2')];
    api.get.mockReset();
    api.get
        .mockResolvedValueOnce({ data: { data: [{ status: 'active', payload: { mission: { conversation_id: 'c1' } } }] } })
        .mockResolvedValueOnce({ data: { id: 'c1', meta: { last_message_id: 'a2' },
            messages: [persisted('u1', 'user'), persisted('a1', 'assistant', 'u1'), ...automation] } });
    await instance.refreshFromAutomation();
    expect(ids(instance)).toEqual(['u1', 'a1', 'u2', 'a2']);
    expect(instance.getLastMessage().id).toBe('a2');

    // Sans automatisme actif dans cette conversation, rien n'est relu.
    instance.automationCheck = { id: 'c1', at: Date.now(), active: false };
    api.get.mockClear();
    await instance.refreshFromAutomation();
    expect(api.get).not.toHaveBeenCalled();
});

it('asks all of an Agent’s questions in one card and answers even the skipped one', async () => {
    const instance = chatWith([persisted('agent-answer', 'assistant')]);
    const questions = [
        // One call carrying two questions (more_questions, 26/09), then a separate one.
        { id: 'q1', arguments: { question: 'Ton ?', options: ['Sobre', 'Vif'], more_questions: [{ question: 'Public ?', options: ['Direction', 'Équipe'] }] } },
        { id: 'q2', arguments: { question: 'Longueur ?', options: ['Court', 'Long'], multiple: true } },
    ];
    const controller = {
        canSteer: () => true, canAnswer: () => true, busy: false, answer: vi.fn().mockResolvedValue(),
        pendingQuestions: () => questions, pendingApprovals: () => [],
        askedIn: operation => [operation.arguments, ...(operation.arguments.more_questions || [])].map((asked, index) => ({
            key: index ? `${operation.id}#${index}` : operation.id, question: asked.question, options: asked.options, multiple: asked.multiple === true })),
    };
    instance.messageController = () => controller;
    const [request] = instance.messageRequests({ id: 'agent-answer' });
    expect(request.type).toBe('questions');
    const part = instance.agentQuestionPart({ id: 'agent-answer' }, request.operations);
    expect(part.params.questions.map(question => [question.id, question.multiple, question.allow_other])).toEqual([['q1', false, true], ['q1#1', false, true], ['q2', true, true]]);
    await instance.respondToMessage({ id: 'agent-answer' }, request, { answers: [
        { id: 'q1', selected: ['Vif'], other: null }, { id: 'q1#1', selected: [], other: 'Les deux' }, { id: 'q2', selected: [], other: null }] });
    expect(controller.answer.mock.calls).toEqual([
        [questions[0], ['Vif'], '', [{ selected: [], text: 'Les deux' }]],
        [questions[1], [], 'No preference: use your judgment.', []],
    ]);
});

it('queues a message for after the work while the chat is still writing its handoff', async () => {
    const instance = chatWith([persisted('a1', 'assistant')]);
    Object.defineProperty(instance, 'hasActiveGeneration', { get: () => true });
    Object.defineProperty(instance, 'agentWorking', { get: () => true });
    vi.stubGlobal('crypto', { randomUUID: () => 'queued-1' });
    instance.composerRoute = 'queue';
    instance.prompt = 'Résume-moi le guide en une phrase.';
    await instance.submit();
    expect(instance.queue.map(item => item.text)).toEqual(['Résume-moi le guide en une phrase.']);
    expect(instance.prompt).toBe('');

    // A chat turn still waits for the chat to finish.
    instance.composerRoute = 'chat';
    instance.prompt = 'Une question au chat.';
    await instance.submit();
    expect(instance.prompt).toBe('Une question au chat.');
    vi.unstubAllGlobals();
});

it('keeps the queue waiting until the Agent is seen done, even between two thread objects', () => {
    const instance = chatWith([persisted('a1', 'assistant')]);
    instance.queue = [{ id: 'q1', text: 'Après le travail' }];
    instance.submit = vi.fn();
    instance.fetchDeliverables = vi.fn();
    instance.followAgentThread({ conversationId: 'c1', missionId: 'm1', running: true, artifacts: 0 });
    // The old thread is gone and the new one has not reported yet: nothing is known to run.
    instance.flushQueue();
    expect(instance.submit).not.toHaveBeenCalled();

    instance.followAgentThread({ conversationId: 'c1', missionId: 'm1', running: false, artifacts: 1 });
    instance.flushQueue();
    expect(instance.submit).toHaveBeenCalledTimes(1);
});

it('records the first opening of an Agent deliverable once, without delaying it', async () => {
    post.mockReset().mockResolvedValue({ data: {} });
    const instance = chatWith([]);
    const file = { id: 'artifact-1', missionId: 'mission-1', url: 'https://cdn/x.pdf', extension: 'pdf' };
    globalThis.window = { open: vi.fn() };
    instance.openDeliverable(file);
    instance.markOpened(file);
    instance.markOpened({ id: 'no-mission' });
    expect(post.mock.calls.map(call => call[0])).toEqual(['/missions/mission-1/artifacts/artifact-1/opened']);
    expect(window.open).toHaveBeenCalledTimes(1);
    delete globalThis.window;
});

describe('a process that moves while the chat writes (essai 17/12)', () => {
    it('reads the thread once the chat is done, instead of never', async () => {
        const instance = chatWith([persisted('a1', 'assistant')]);
        api.get.mockReset().mockResolvedValue({ data: { id: 'c1', messages: [persisted('a1', 'assistant'), persisted('a2', 'assistant', 'a1')], meta: {} } });
        instance.isProcessing = true;
        await instance.refreshProcessThread();
        expect(api.get).not.toHaveBeenCalled();
        instance.isProcessing = false;
        instance.catchUpProcessThread();
        await vi.waitFor(() => expect(ids(instance)).toContain('a2'));
        expect(instance.getLastMessage().id).toBe('a2');
        instance.catchUpProcessThread();
        expect(api.get).toHaveBeenCalledTimes(1);
    });

    it('shows the project the chat created for the conversation', () => {
        const result = JSON.stringify({ status: 'project_created', project: { id: 'p9', name: 'Savana' }, conversation_in_project: true });
        const instance = chatWith([{ ...persisted('a1', 'assistant'), parts: [{ type: 'tool', name: 'project_files', result }] }]);
        // The server already wrote the project on the conversation: the bar still has to show it.
        instance.conversation.meta = { work_folder_id: 'p9' };
        instance.followCreatedProject();
        expect(instance.workFolder).toMatchObject({ id: 'p9', name: 'Savana' });
        expect(instance.conversation.meta.work_folder_id).toBe('p9');
    });
});

it('sends what is written as a message, whatever the Agent asks: the server makes it the answer', async () => {
    const instance = chatWith([persisted('agent-answer', 'assistant')]);
    const shown = [];
    const thread = { missionId: 'm1', pendingQuestions: () => [{ id: 'q1', arguments: { question: 'Ton ?', options: ['Sobre'] } }],
        isRunning: () => true, canSteer: () => true, canAnswer: () => true, executionStatus: () => 'waiting_user',
        answer: vi.fn(), say: vi.fn(item => shown.push(item?.text ?? null)),
        command: vi.fn(async () => { shown.push('sent'); return true; }) };
    instance.messageController = () => thread;
    instance.composerRoute = 'agent';
    // The page can be late on the Agent: taken for a second answer to the same question, the next message was lost (23/12).
    for (const words of ['Sobre, plutôt', 'Et pour vendredi']) {
        instance.prompt = words;
        await instance.submit();
    }
    expect(thread.answer).not.toHaveBeenCalled();
    expect(thread.command.mock.calls.map(call => call[1])).toEqual([{ text: 'Sobre, plutôt' }, { text: 'Et pour vendredi' }]);
    expect(shown).toEqual(['Sobre, plutôt', 'sent', null, 'Et pour vendredi', 'sent', null]);
});

describe('a conversation with an Agent (23/12)', () => {
    const agents = [{ id: 'a1', name: 'Rapports', modes: ['auto'] }, { id: 'a2', name: 'Veille', modes: ['auto'] }];
    const at = (agentId, over = {}) => ({
        missionId: 'm-' + agentId, mission: { agent_id: agentId }, error: '', errorCode: '', busy: false,
        isRunning: () => true, canSteer: () => true, canAnswer: () => true, isStopping: () => false, isPausing: () => false, canPause: () => true,
        pendingQuestions: () => [], pendingApprovals: () => [], executionStatus: () => 'running', answer: vi.fn(),
        command: vi.fn().mockResolvedValue(true), refresh: vi.fn(), pause: vi.fn(), resume: vi.fn(), stop: vi.fn(), ...over,
    });
    const working = (...threads) => {
        const instance = chatWith(threads.map((_, index) => ({ ...persisted('r' + index, 'assistant'), agent: {} })));
        instance.agents = agents;
        instance.messageController = message => threads[Number(message.id.slice(1))];
        instance.composerRoute = 'agent';
        instance.scrollToBottom = instance.scrollToMessage = vi.fn();
        return instance;
    };
    beforeEach(() => post.mockReset());

    it('goes on with the Agent it was with when it is reopened, until its cross is clicked', () => {
        const call = { type: 'tool', name: 'call_agent', params: { agent_id: 'a1' } };
        const reopened = (askedFor, { meta = {}, answer = {}, after = [] } = {}) => {
            const instance = chatWith([{ ...persisted('u1', 'user'), agent_id: askedFor },
                { ...persisted('r1', 'assistant', 'u1'), parts: [call], ...answer }, ...after]);
            instance.conversation.meta = meta;
            instance.agents = agents;
            instance.resumeAgent();
            return instance;
        };
        const instance = reopened('a1');
        expect(instance.selectedAgentId).toBe('a1');
        instance.chooseAgent(null);
        instance.resumeAgent();
        expect([instance.selectedAgentId, instance.composerRoute]).toEqual([null, 'chat']);

        // Called by the chat on its own: the chat stays in charge, except in a project's.
        expect(reopened(null).selectedAgentId).toBeNull();
        expect(reopened(null, { meta: { work_folder_id: 'p1' } }).selectedAgentId).toBe('a1');
        // Something else was said since, or a process had started it.
        expect(reopened('a1', { after: [persisted('u2', 'user', 'r1'), persisted('r2', 'assistant', 'u2')] }).selectedAgentId).toBeNull();
        const step = { type: 'tool', name: 'call_agent', params: { task: 'Relire' } };
        expect(reopened(null, { answer: { process_handoff: true, parts: [step] } }).selectedAgentId).toBeNull();
        // The person gave this Agent the work themselves (25/12): the next message is for it.
        expect(reopened(null, { answer: { process_handoff: true } }).selectedAgentId).toBe('a1');
    });

    it('writes to the Agent chosen, else to the last one that asks', () => {
        const [reports, watch] = [at('a1'), at('a2', { executionStatus: () => 'waiting_user', pendingQuestions: () => [{ id: 'q1' }] })];
        const instance = working(watch, reports);
        expect([instance.agentListens, instance.listeningThread]).toEqual([true, watch]);
        instance.selectedAgentId = 'a1';
        expect([instance.agentListens, instance.listeningThread]).toEqual([true, reports]);
        // Another Agent than those at work: the message starts a request for that one.
        expect(Object.assign(working(reports), { selectedAgentId: 'a2' }).agentListens).toBe(false);
    });

    it('leaves nothing in the queue once the Agent has the message', async () => {
        let arrived;
        const thread = at('a1', { command: vi.fn(() => new Promise(resolve => { arrived = resolve; })) });
        // As on screen: Alpine's proxies, which a row read back from the list is, and the object put in it is not.
        const instance = reactive(working(thread));
        instance.prompt = 'Ajoute octobre';
        const sending = instance.submit();
        await vi.waitFor(() => expect(thread.command).toHaveBeenCalledOnce());
        expect([instance.queue.length, instance.waitingQueue.length]).toEqual([1, 0]);
        arrived(true);
        await sending;
        expect(instance.queue).toHaveLength(0);
    });

    it('gives the documents joined during the work, and keeps them when the Agent had just finished', async () => {
        const thread = at('a1');
        const instance = working(thread);
        const brief = new File(['x'], 'brief.pdf');
        instance.files = [brief];
        instance.libraryAttachments = [{ id: 'l1', title: 'Charte' }];
        // The network fails once: the second try files the same document, not a second one.
        post.mockRejectedValueOnce(new Error('offline')).mockResolvedValue({ data: { id: 'up1' } });
        instance.prompt = 'Voici le brief';
        await instance.submit();
        expect([thread.command.mock.calls.length, instance.prompt, instance.files.length]).toEqual([0, 'Voici le brief', 1]);
        await instance.submit();
        expect(post.mock.calls.map(call => call[0])).toEqual(['/missions/uploads', '/missions/uploads']);
        expect(post.mock.calls[1][1].get('file').name).toBe('brief.pdf');
        expect(post.mock.calls[1][2].headers).toEqual(post.mock.calls[0][2].headers);
        expect(thread.command).toHaveBeenCalledWith('message', {
            text: 'Voici le brief', sources: [{ type: 'library_item', id: 'l1' }, { type: 'library_item', id: 'up1' }],
        }, { idempotencyKey: expect.any(String) });
        expect([instance.prompt, instance.files, instance.libraryAttachments, instance.queue]).toEqual(['', [], [], []]);

        // Without a word, a document of the Library still goes.
        instance.libraryAttachments = [{ id: 'l2' }];
        expect(instance.canSend).toBe(true);
        thread.command.mockResolvedValueOnce(null);
        thread.errorCode = 'create_new_mission_for_completed_work';
        await instance.submit();
        expect([instance.prompt, instance.libraryAttachments, instance.composerRoute]).toEqual(['', [{ id: 'l2' }], 'chat']);

        // With words, it asks for the next work by itself, and nothing is said to have failed.
        Object.assign(instance, { composerRoute: 'agent', prompt: 'Avec 5 % de remise' });
        thread.command.mockResolvedValueOnce(null);
        thread.error = 'La demande n’a pas abouti.';
        const submit = instance.submit.bind(instance);
        instance.submit = vi.fn();
        await submit();
        expect(instance.submit).toHaveBeenCalledOnce();
        expect([instance.prompt, instance.composerRoute, instance.queue, thread.error]).toEqual(['Avec 5 % de remise', 'chat', [], '']);
    });

    it('takes the files the Agent opens, whatever the model of the chat reads', () => {
        const instance = working(at('a1'));
        instance.adapter = { file_types: ['audio/mpeg'] };
        expect(instance.fileTypes).toContain('.xlsx');
        expect(instance.fileTypes).not.toContain('audio/mpeg');
        instance.composerRoute = 'chat';
        expect(instance.fileTypes).toEqual(['audio/mpeg']);
        // Nobody at work: the model's own, until an Agent is chosen.
        const alone = Object.assign(chatWith([persisted('u1', 'user')]), { adapter: { file_types: ['audio/mpeg'] } });
        expect(alone.fileTypes).toEqual(['audio/mpeg']);
        alone.selectedAgentId = 'a1';
        expect(alone.fileTypes).toContain('.docx');
    });

    it('interrupts the Agent for one message only', async () => {
        const thread = at('a1');
        const instance = working(thread);
        instance.composerRoute = 'interrupt';
        instance.prompt = 'Laisse, fais d’abord le devis';
        await instance.submit();
        expect(thread.command.mock.calls[0][1]).toEqual({ text: 'Laisse, fais d’abord le devis', interrupt: true });
        expect(instance.composerRoute).toBe('agent');
    });

    it('sends the passage answered and the notes left on a document with the words', async () => {
        const thread = at('a1');
        const instance = working(thread);
        const canvas = { comments: [], toPayload: () => [{ text: 'Budget 2026', comment: 'À revoir', artifact_title: 'Devis' }] };
        instance.$store = { canvas };
        instance.quote = 'Deux lignes\nà reprendre';
        instance.prompt = 'Corrige';
        await instance.submit();
        expect(thread.command.mock.calls[0][1].text).toBe('> Deux lignes\n> à reprendre\n\nDevis\n> Budget 2026\n\nÀ revoir\n\nCorrige');
        expect(instance.quote).toBeNull();
    });

    it('holds the work and sets it going again; words typed meanwhile still reach it', async () => {
        const [busy, held] = [at('a1'), at('a2', { executionStatus: () => 'paused', canPause: () => false })];
        const instance = working(busy, held);
        await instance.pauseActiveWork();
        await instance.resumeActiveWork();
        expect([busy.pause.mock.calls.length, held.pause.mock.calls.length, busy.resume.mock.calls.length, held.resume.mock.calls.length]).toEqual([1, 0, 0, 1]);
        const paused = working(held);
        expect([paused.agentWorking, paused.agentPlaceholder()]).toEqual([true, 'Write to it and it goes on']);
        // What it waits for says what to write (essai 25/12).
        const hint = more => working(at('a3', more)).agentPlaceholder();
        expect([hint({ pendingQuestions: () => [{}] }), hint({ pendingApprovals: () => [{}] }), hint({})])
            .toEqual(['Answer here, or on the card', 'Allow it, or say what to change', 'Add details to the ongoing work']);
    });

    it('lets a teammate speak to the Agent, and leaves Stop to the person who launched it', async () => {
        const thread = at('a1', { canSteer: () => false });
        const instance = working(thread);
        expect([instance.agentWorking, instance.composerShowsStop, instance.canStopAgent]).toEqual([true, false, false]);
        await instance.stopAllGenerations(true);
        expect(thread.stop).not.toHaveBeenCalled();
        instance.prompt = 'Ajoute la TVA';
        await instance.submit();
        expect(thread.command).toHaveBeenCalledOnce();
    });

    it('changes at once how far the Agent at work goes alone, and shows what it goes by', async () => {
        const mission = { agent_id: 'a1', authorization_mode: 'plan' };
        const thread = at('a1', { mission });
        const instance = working(thread);
        instance.agents = [{ id: 'a1', name: 'Rapports', modes: ['manual', 'auto', 'bypass', 'plan'], default_mode: 'auto' }, agents[1]];
        instance.selectedAgentId = 'a1';
        expect(instance.agentModeId()).toBe('plan');
        await instance.setAgentModeValue('plan');
        expect(thread.command).not.toHaveBeenCalled();
        instance.agentPlanning = false;
        await instance.setAgentModeValue('bypass');
        expect(thread.command.mock.calls).toEqual([['mode', { authorization_mode: 'bypass' }]]);
        expect(instance.agentModeId()).toBe('bypass');

        // It ended meanwhile: the choice is for the next request, and nothing looks broken.
        thread.command = vi.fn(async () => { Object.assign(thread, { error: 'x', errorCode: 'create_new_mission_for_completed_work' }); return null; });
        await instance.setAgentModeValue('manual');
        expect([instance.agentModeId(), thread.error]).toEqual(['manual', '']);
        expect(toast.show).toHaveBeenCalledWith('This choice applies from your next request.');

        // Chosen just after sending: the work that message starts takes it, and only that one (24/12, « Full access »
        // chosen in time, and four approvals asked).
        const born = at('a1', { mission: { agent_id: 'a1', authorization_mode: 'manual' } });
        const early = Object.assign(working(born), { selectedAgentId: 'a1' });
        const controller = early.messageController;
        Object.assign(early, { messageController: () => null, activeRun: { conversationId: early.conversation.id } });
        await early.setAgentModeValue('bypass');
        Object.assign(early, { messageController: controller, activeRun: null });
        const home = early.conversation;
        early.conversation = { ...home, id: 'elsewhere' };
        early.passModeOn();
        expect(born.command).not.toHaveBeenCalled();
        early.conversation = home;
        early.passModeOn();
        early.passModeOn();
        expect(born.command.mock.calls).toEqual([['mode', { authorization_mode: 'bypass' }]]);

        // Somebody else's work, or another Agent than the one at work: only the next requests change.
        const theirs = at('a1', { mission, canSteer: () => false });
        await Object.assign(working(theirs), { selectedAgentId: 'a1' }).setAgentModeValue('auto');
        const other = at('a2');
        const elsewhere = Object.assign(working(other), { selectedAgentId: 'a1' });
        await elsewhere.setAgentModeValue('auto');
        expect([theirs.command.mock.calls, other.command.mock.calls, elsewhere.agentModeId()]).toEqual([[], [], 'auto']);
    });

    it('writes nothing to an Agent that is being stopped', () => {
        const thread = at('a1', { mission: { agent_id: 'a1', hears: false } });
        const instance = working(thread);
        expect([instance.agentWorking, instance.agentListens, instance.listeningThread]).toEqual([false, false, null]);
    });

    it('keeps documents out of what waits for the end of the work', async () => {
        const instance = working(at('a1'));
        instance.composerRoute = 'queue';
        instance.libraryAttachments = [{ id: 'l1' }];
        instance.prompt = 'Puis relis';
        await instance.submit();
        expect([instance.queue, instance.prompt, toast.error.mock.calls.length > 0]).toEqual([[], 'Puis relis', true]);
    });
});
