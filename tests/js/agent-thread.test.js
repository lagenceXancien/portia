import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';

const mocks = vi.hoisted(() => ({ data: vi.fn(), post: vi.fn(), get: vi.fn(), store: vi.fn() }));
vi.mock('alpinejs', () => ({ default: { data: mocks.data, store: mocks.store } }));
vi.mock('../../resources/assets/js/app/api.js', () => ({ default: { post: mocks.post, get: mocks.get } }));
vi.mock('../../resources/assets/js/app/api', () => ({ default: { post: mocks.post, get: mocks.get } }));
vi.mock('../../resources/assets/js/base/translate', () => ({ __: text => text, p__: (context, text) => text }));

import { agentThread } from '../../resources/assets/js/app/agent-thread.js';

function panel() {
    agentThread();

    return mocks.data.mock.calls.findLast(([name]) => name === 'agentThread')[1]();
}

/** La carte d'un appel à l'Agent, montée sur la partie d'outil du chat. */
function card(result, message = { id: 'm-1' }) {
    agentThread();
    const factory = mocks.data.mock.calls.findLast(([name]) => name === 'agentCall')[1];
    const view = factory({ params: { task: 'Rédiger le rapport.' }, result: JSON.stringify(result) }, message, 'c-1');
    // init() lit ce résultat puis arme son garde-fou : le test lit seulement le résultat.
    view.result = result;
    return view;
}

describe('agent call card in a chat answer', () => {
    let events;
    beforeEach(() => {
        events = [];
        mocks.data.mockClear(); mocks.get.mockReset(); mocks.post.mockReset();
        vi.stubGlobal('window', { dispatchEvent: event => events.push(event.detail), addEventListener() {}, removeEventListener() {} });
        vi.stubGlobal('localStorage', { getItem: () => null, setItem() {} });
        vi.stubGlobal('CustomEvent', class { constructor(type, init) { this.type = type; this.detail = init.detail; } });
    });
    afterEach(() => vi.unstubAllGlobals());

    // Audit 22/12: the note an Agent filed in the project had neither card nor link.
    it('names the notes and documents the Agent wrote, and says how much a short budget misses', () => {
        const wrote = (answer, status = 'done') => ({ name: 'write_in_portia', status, result: { output: JSON.stringify({ status: 201, ok: true, answer: JSON.stringify(answer) }) } });
        const thread = panel();
        thread.mission = {
            operations: [wrote({ object: 'work_folder_item', type: 'note', id: 'n1', title: 'Questions', body: '1. Quand ?' }), wrote({ object: 'work_folder_task', id: 't1' }), wrote({ object: 'document', id: 'd1', title: 'Brief' }), wrote({ object: 'document', id: 'd2' }, 'refused')],
            execution_status: 'waiting_budget', auto_budget: false, committed_credits: 0, credit_cap: 2, budget_missing: 158,
        };
        expect(thread.writtenDocuments()).toEqual([{ id: 'n1', title: 'Questions', body: '1. Quand ?' }, { id: 'd1', title: 'Brief' }]);
        expect(thread.budgetSentence('Awa')).toBe('Awa can’t start: its budget is too small. Add at least 158 credits.');
        // What is proposed is always enough to go on (24/12: 500 were proposed where 578 were missing).
        thread.mission = { ...thread.mission, committed_credits: 90, credit_cap: 90, budget_missing: 578 };
        expect(thread.budgetSentence('Awa')).toBe('Awa has reached its budget: 90 of 90 credits used. Add at least 578 credits.');
        expect(thread.nextTranche()).toBe(1050);
    });

    it('shows what the Agent last said on the way, until its answer takes over', () => {
        const view = card({ status: 'started', mission_id: 'mis-1', agent: 'Awa' });
        const steps = [{ type: 'text', text: 'Je lis les ventes.', at: 10 }, { type: 'tool' }, { type: 'text', text: 'Je vérifie les totaux. ', at: 20 }, { type: 'thinking', text: '…' }];
        let phase = 'running';
        view.running = () => phase === 'running'; view.waiting = () => phase === 'waiting_approval';
        expect(view.lastWords(steps, [])).toBe('Je vérifie les totaux.');
        phase = 'waiting_approval';
        expect(view.lastWords(steps, [{ type: 'text', text: 'Un premier point.', at: 15 }])).toBe('Je vérifie les totaux.');
        expect(view.lastWords(steps, [{ type: 'text', text: 'Voici les ventes.', at: 30 }])).toBe('');
        // What it handed over since says more than words older than it (essai 25/12).
        const handedAt = moment => { view.thread = () => ({ mission: { artifacts: [{ id: 'a', created_at: moment }] } }); };
        handedAt(25);
        expect(view.lastWords(steps, [])).toBe('');
        handedAt(12);
        expect(view.lastWords(steps, [])).toBe('Je vérifie les totaux.');
        phase = 'succeeded';
        expect(view.lastWords(steps, [])).toBe('');
    });

    // Chat V2 (23/11): the calm card shows one gesture, the one the Agent waits for, and only to whom may make it.
    it('offers the gesture the Agent waits for, and only to the person who may make it', () => {
        const view = card({ status: 'started', mission_id: 'mis-1', agent: 'Rédactrice' });
        view.missionId = 'mis-1';
        const thread = { mission: { status: 'running' }, canAnswer: () => true, canSteer: () => true, resumable: () => true, planReady: () => false };
        view.thread = () => thread;
        const at = phase => { view.phase = () => phase; return view.cardAction(); };
        expect(at('waiting_approval')).toBe('approve');
        expect(at('waiting_user')).toBe('answer');
        expect(at('waiting_budget')).toBe('credits');
        expect(at('failed')).toBe('resume');
        expect(at('running')).toBe(null);
        expect(at('succeeded')).toBe(null);
        // A project member who did not launch it reads « Waits for … to answer » and only sees « See ».
        thread.canAnswer = () => false; thread.canSteer = () => false;
        expect(at('waiting_user')).toBe(null);
        expect(at('failed')).toBe(null);
    });

    it('keeps its details folded once the work runs, open while a decision is made right there', () => {
        const view = card({ status: 'started', mission_id: 'mis-1', agent: 'Rédactrice' });
        const thread = { planReady: () => false };
        view.thread = () => thread;
        expect(view.detailsOpen()).toBe(true); // not launched yet: the brief and Start stay in view
        view.missionId = 'mis-1';
        expect(view.detailsOpen()).toBe(false);
        thread.planReady = () => true;
        expect(view.detailsOpen()).toBe(true);
        view.toggleDetails();
        expect(view.detailsOpen()).toBe(false);
    });

    it('says in one line what it waits for, does, or how it ended', () => {
        const view = card({ status: 'started', mission_id: 'mis-1', agent: 'Rédactrice' });
        view.stateLine = () => '';
        view.phase = () => 'succeeded';
        expect(view.cardLine()).toBe('Done');
        view.phase = () => 'failed';
        expect(view.cardLine()).toBe('Did not finish');
        view.stateLine = () => 'Waits for your answer to go on.';
        expect(view.cardLine()).toBe('Waits for your answer to go on.');
        expect(card({ status: 'started' }, { id: 'm-2' }).title()).toBe('Rédiger le rapport.');
    });

    it('binds a work the chat already started to its message', async () => {
        const view = card({ status: 'started', mission_id: 'mis-1', agent: 'Rapports' });
        await view.resolve();
        expect(events).toContainEqual({ messageId: 'm-1', missionId: 'mis-1' });
    });

    it('counts its actions as steps when it stopped before saying anything', () => {
        const view = card({ status: 'started', mission_id: 'mis-1', agent: 'Rapports' });
        view.waiting = () => false; view.running = () => false;
        expect(view.processLabel([{ type: 'tool' }, { type: 'tool' }])).toBe('2 steps done');
        expect(view.processLabel([{ type: 'text' }, { type: 'tool' }])).toBe('1 step done');
    });

    it('shows what it has made and engaged while it works, then what it cost', () => {
        const view = card({ status: 'started', mission_id: 'mis-1', agent: 'Studio' });
        view.waiting = () => false; view.phase = () => 'running';
        const mission = { committed_credits: 1234.2, creations: [{ status: 'ready' }, { status: 'pending' }, { status: 'failed' }] };
        const thread = { mission, isRunning: () => true };
        view.thread = () => thread;
        expect(view.meta()).toBe(`2 creations · ${(1235).toLocaleString()} credits`);
        thread.isRunning = () => false; view.phase = () => 'succeeded';
        Object.assign(mission, { charged_credits: 900, created_at: 0, finished_at: 600 });
        expect(view.meta()).toBe('2 creations · 10 min · 900 credits');
    });

    it('shows the same concrete waiting stage in the card as in the chat status', () => {
        const view = card({ status: 'started', mission_id: 'mis-1', agent: 'Rapports' });
        view.missionId = 'mis-1';
        const thread = { mission: { waiting_for: null }, activityStage: () => 'connecting',
            summary: name => `${name} is connecting to its provider…` };
        mocks.store.mockImplementation(name => name === 'agentThreads' ? { threads: { 'm-1': thread } } : null);
        expect(view.activity([])).toBe('Rapports is connecting to its provider…');
        expect(view.activity([{ type: 'tool', result: null }])).toBe('Rapports is connecting to its provider…');
        mocks.store.mockReset();
    });

    it('waits for the person, then launches exactly the proposal under the budget they sign', async () => {
        mocks.get.mockResolvedValue({ data: { id: 'prep-1', mission_id: null, credit_cap: 9, available_credits: 50 } });
        mocks.post.mockResolvedValue({ data: { id: 'mis-2' } });
        const view = card({ status: 'awaiting_confirmation', preparation_id: 'prep-1', agent: 'Rapports', estimated_credits: 8.2 });
        await view.resolve();
        expect(view.pending).toBe(true);
        expect(view.budget).toBe(9);
        expect(events).toEqual([]);

        // Au-delà du disponible, rien ne part.
        view.budget = '80';
        expect(view.budgetValid()).toBe(false);
        await view.launch();
        expect(mocks.post).not.toHaveBeenCalled();

        view.budget = '30';
        vi.stubGlobal('crypto', { randomUUID: () => 'key-1' });
        await view.launch();
        expect(mocks.post).toHaveBeenCalledWith('/missions/preparations/prep-1/launch', { accepted: true, credit_cap: 30 }, { errorHandler: false, headers: { 'Idempotency-Key': 'key-1' } });
        expect(events).toContainEqual({ messageId: 'm-1', missionId: 'mis-2' });
    });

    it('raises a signed budget only by the amount the person adds', async () => {
        const view = panel();
        view.missionId = 'mis-9';
        view.refresh = vi.fn();
        view.mission = { execution_status: 'waiting_budget', auto_budget: false, credit_cap: 30 };
        expect(view.signedBudget()).toBe(true);
        // The server alone knows what the workspace can still pay for; told once, in the Agent's card or on the strip.
        expect(view.outOfCredits()).toBe(false);
        view.mission.can_steer = true;
        expect(view.raisable()).toBe(true);
        expect(view.hasVisibleActions({ suppressStoppedReason: true, budgetHere: false })).toBe(false);
        expect(view.hasVisibleActions({ suppressStoppedReason: true, budgetHere: true })).toBe(true);
        view.mission.out_of_credits = true;
        expect(view.raisable()).toBe(false);
        expect(view.budgetSentence('Awa')).toBe('Your workspace is out of credits: Awa is paused.');
        view.mission.out_of_credits = false;
        mocks.post.mockResolvedValue({ data: { id: 'mis-9' } });
        vi.stubGlobal('crypto', { randomUUID: () => 'key-9' });
        view.extraBudget = '20';
        await view.extendBudget();
        expect(mocks.post).toHaveBeenCalledWith('/missions/mis-9/budget', { additional_credits: 20, accept_credit_cap: true }, { errorHandler: false, headers: { 'Idempotency-Key': 'key-9' } });
        expect(view.extraBudget).toBeNull();
    });

    it('keeps the chat answer and adds the Agent work after it', () => {
        const view = panel();
        view.refresh = vi.fn();
        const answer = { type: 'text', text: 'L’agent Rapports s’en charge.' };
        const message = { id: 'answer', parts: [answer], files: [], agent: { state: 'running', mission_id: 'mis-4', embedded: true } };
        view.attach(message, 'conv');
        view.mission = { execution_status: 'running', artifacts: [{ id: 'f1', path: 'rapport.md', url: '/files/f1' }] };
        view.history = [{ id: 'a1', role: 'assistant', text: 'Rapport déposé.', created_at: 1 }];
        view.projectMessage();
        expect(message.parts[0]).toBe(answer);
        expect(message.parts[1]).toMatchObject({ type: 'text', text: 'Rapport déposé.' });
        expect(message.files[0]).toMatchObject({ name: 'rapport', fileName: 'rapport.md' });
        // Le composeur reste libre : le message du chat n'est pas « en cours ».
        expect(message.isProcessing).toBeUndefined();
    });

    it('cancels the proposal on the server, for every device', async () => {
        mocks.get.mockResolvedValue({ data: { id: 'prep-5', mission_id: null, status: 'active' } });
        mocks.post.mockResolvedValue({ data: { id: 'prep-5', mission_id: null, status: 'cancelled' } });
        vi.stubGlobal('crypto', { randomUUID: () => 'key-5' });
        const view = card({ status: 'awaiting_confirmation', preparation_id: 'prep-5' });
        await view.resolve();
        await view.cancel();
        expect(mocks.post).toHaveBeenCalledWith('/missions/preparations/prep-5/cancel', {}, { errorHandler: false, headers: { 'Idempotency-Key': 'key-5' } });
        expect(view.state()).toBe('Aborted');

        // Un autre appareil relit la proposition annulée : pas de bouton Lancer.
        mocks.get.mockResolvedValue({ data: { id: 'prep-5', mission_id: null, status: 'cancelled' } });
        const other = card({ status: 'awaiting_confirmation', preparation_id: 'prep-5' });
        await other.resolve();
        expect(other.pending).toBe(false);
        expect(other.state()).toBe('Aborted');
    });

    it('finds a launched work after its proposal expired', async () => {
        mocks.get.mockImplementation(url => url.startsWith('/missions/preparations/')
            ? Promise.reject(Object.assign(new Error('gone'), { response: { status: 404 } }))
            : Promise.resolve({ data: { data: [{ id: 'mis-3', preparation_id: 'prep-3' }] } }));
        const view = card({ status: 'awaiting_confirmation', preparation_id: 'prep-3' });
        await view.resolve();
        expect(events).toContainEqual({ messageId: 'm-1', missionId: 'mis-3' });
    });

    it('tells a network failure apart from an expired proposal, and tries again', async () => {
        mocks.get.mockRejectedValueOnce(new TypeError('Failed to fetch'));
        const view = card({ status: 'awaiting_confirmation', preparation_id: 'prep-4' });
        await view.resolve();
        expect(view.expired).toBe(false);
        expect(view.phase()).toBe('load_failed');

        mocks.get.mockResolvedValueOnce({ data: { id: 'prep-4', mission_id: null, status: 'active', credit_cap: 5 } });
        view.loadFailed = false;
        await view.resolve();
        expect(view.pending).toBe(true);
    });
});

describe('agent turn inside the conversation', () => {
    it('does not duplicate saved answer documents as deliverable cards', () => {
        const view = panel();
        view.boundMessage = {};
        view.mission = { status: 'succeeded', artifacts: [{ id: 'text', document_id: 'doc' }] };
        view.history = [{ id: 'answer', role: 'assistant', text: 'Réponse finale' }];
        view.projectMessage();
        expect(view.boundMessage.content).toBe('Réponse finale');
        expect(view.boundMessage.items).toEqual([]);
    });

    it('does not offer a retry when session creation needs reconciliation', () => {
        const view = panel();
        view.mission = { status: 'reconciliation', error: 'session_creation_requires_reconciliation' };
        view.canSteer = () => true;
        expect(view.resumable()).toBe(false);
    });
    it('does not show a stale reconciliation error after successful execution', () => {
        const view = panel();
        view.mission = { execution_status: 'succeeded', error: 'usage_pending' };
        expect(view.stoppedReason()).toBeNull();
    });
    beforeEach(() => {
        mocks.store.mockReset();
        mocks.post.mockReset();
        mocks.get.mockReset();
        mocks.data.mockClear();
    });

    it('projects streamed and saved output onto the same chat message', async () => {
        const view = panel();
        view.refresh = vi.fn();
        const message = { id: 'answer', agent: { state: 'running', mission_id: 'm1' } };
        view.attach(message, 'conv');
        view.mission = { execution_status: 'running', items: [], artifacts: [] };
        view.acceptLivePart({ type: 'agent.session.turn.output_text.delta', item_id: 'i1', delta: '**Bonjour**' });
        expect(message.parts).toEqual([{ id: 'agent-live-text', type: 'text', text: '**Bonjour**', agent: true }]);
        expect(message.isProcessing).toBe(true);
        view.mission = { execution_status: 'succeeded', items: [{ item: { id: 'i1' } }], artifacts: [{ id: 'f1', path: 'result.pdf', url: '/files/f1' }] };
        mocks.get.mockResolvedValue({ data: { data: [{ id: 'saved', role: 'assistant', text: '**Bonjour**', created_at: 1 }] } });
        await view.loadHistory();
        expect(message.parts).toHaveLength(1);
        expect(message.content).toBe('**Bonjour**');
        expect(message.files[0]).toMatchObject({ name: 'result.pdf', url: '/files/f1' });
        expect(message.isProcessing).toBe(false);
    });

    it('does not say twice words the history already keeps, even before the work lists them', async () => {
        const view = panel();
        view.missionId = 'm1';
        view.mission = { execution_status: 'running', items: [] };
        view.boundMessage = {};
        view.liveParts = { part: { answer: true, itemId: 'said', text: 'Je cherche.' } };
        mocks.get.mockResolvedValue({ data: { data: [{ id: 'row', item_id: 'said', role: 'commentary', text: 'Je cherche.', created_at: 1 }] } });
        await view.loadHistory();
        expect(view.liveText).toBe('');
        expect(view.boundMessage.parts).toHaveLength(1);
    });

    it('clears native output and closes the stream when access is revoked', async () => {
        const view = panel();
        view.missionId = 'm1';
        view.boundMessage = { parts: [{ type: 'text', text: 'Private' }], files: [{ url: '/private' }] };
        view.mission = { execution_status: 'running' };
        view.history = [{ id: '1', role: 'assistant', text: 'Private' }];
        view.liveParts = { part: { answer: true, text: 'Private' } };
        view.liveText = 'Private';
        const close = vi.fn();
        view.stream = { close };
        mocks.get.mockRejectedValue({ response: { status: 403 } });
        await view.refresh();
        expect(close).toHaveBeenCalledOnce();
        expect(view.boundMessage.parts).toEqual([]);
        expect(view.boundMessage.files).toEqual([]);
        expect(view.boundMessage.isProcessing).toBe(false);
        expect(view.liveParts).toEqual({});
    });

    it('keeps up with an Agent that moves faster than the network: one look at a time, then a last one', async () => {
        vi.stubGlobal('window', new EventTarget());
        const view = panel();
        view.missionId = 'm1';
        const answers = [];
        let status = 'running';
        mocks.get.mockImplementation(path => path !== '/missions/m1' ? Promise.resolve({ data: { data: [] } })
            : new Promise(resolve => answers.push(() => resolve({ data: { id: 'm1', status, execution_status: status } }))));
        const looks = [view.refresh(), view.refresh(), view.refresh()];
        expect(answers).toHaveLength(1);
        status = 'paused';
        answers[0]();
        await looks[0];
        // What was seen is shown, however many looks were asked for since; they are one, asked after them all.
        expect(view.mission.status).toBe('paused');
        status = 'succeeded';
        await vi.waitFor(() => expect(answers).toHaveLength(2));
        answers[1]();
        await Promise.all(looks);
        expect([view.mission.status, answers.length]).toEqual(['succeeded', 2]);
        view.destroy();
        vi.unstubAllGlobals();
    });

    it('tells the rest of the page about a work just given, not about an older one it opens', async () => {
        const told = vi.fn();
        vi.stubGlobal('window', new EventTarget());
        window.addEventListener('task-changed', told);
        for (const age of [2, 600]) {
            const view = panel();
            view.missionId = 'm1';
            mocks.get.mockImplementation(async path => ({ data: path.endsWith('/history') ? { data: [] }
                : { id: 'm1', status: 'queued', execution_status: 'queued', server_now: 5000, created_at: 5000 - age } }));
            await view.refresh();
            view.destroy();
        }
        vi.unstubAllGlobals();
        expect(told).toHaveBeenCalledOnce();
    });

    it('never carries an amount: the request is already running when the answer arrives', () => {
        const view = panel();
        view.refresh = vi.fn();
        view.attach({ id: 'answer', agent: { state: 'running', mission_id: 'mission-1', documents: ['note.txt'] } }, 'conv');

        expect(view.missionId).toBe('mission-1');
        expect(view.documents).toEqual(['note.txt']);
        expect('creditCap' in view).toBe(false);
        // Rien n'est demandé avant le départ ; seul un budget signé et atteint
        // se complète ensuite, montant à l'appui (règle du 22/09).
        expect(typeof view.confirm).toBe('undefined');
    });

    it('reattaches to a running request after a reload, from the message alone', async () => {
        const view = panel();
        view.refresh = vi.fn();

        view.attach({ id: 'answer', agent: { state: 'running', mission_id: 'mission-1' } }, 'conv');

        expect(view.missionId).toBe('mission-1');
        expect(view.refresh).toHaveBeenCalledTimes(1);

        // The same state arriving again must not restart the follow-up.
        view.attach({ id: 'answer', agent: { state: 'running', mission_id: 'mission-1' } }, 'conv');
        expect(view.refresh).toHaveBeenCalledTimes(1);
    });

    it('looks once, at once, when the stream says that something happened', async () => {
        vi.useFakeTimers();
        const view = panel();
        view.missionId = 'mission-1';
        view.refresh = vi.fn();
        const frame = (id, type, payload = {}) => `id: ${id}\nevent: mission\ndata: ${JSON.stringify({ type, payload })}\n\n`;
        mocks.get.mockResolvedValueOnce(new Response(frame(1, 'mission.live', { item_id: 'i', type: 'output_text.delta', delta: 'Novembre' })
            + frame(2, 'mission.updated') + frame(3, 'mission.updated'), { headers: { 'Content-Type': 'text/event-stream' } }))
            .mockRejectedValue(new Error('cut'));

        const following = view.follow('mission-1');
        await vi.advanceTimersByTimeAsync(400);
        expect(view.liveText).toBe('Novembre');
        expect(view.refresh).not.toHaveBeenCalled();
        await vi.advanceTimersByTimeAsync(2000);
        await following;
        expect(view.refresh).toHaveBeenCalledTimes(1);
        vi.useRealTimers();
    });

    it('stops following a request that is no longer running', async () => {
        const view = panel();
        view.missionId = 'mission-1';
        view.follow = vi.fn();
        mocks.get.mockImplementation(url => url.includes('/history')
            ? Promise.resolve({ data: { data: [] } })
            : Promise.resolve({ data: { id: 'mission-1', status: 'succeeded' } }));

        await view.refresh();

        expect(view.isRunning()).toBe(false);
        expect(view.follow).not.toHaveBeenCalled();
        expect(view.timer).toBeNull();
    });

    it('leaves a process step to its process: no retry and no routine link in the thread (17/12)', () => {
        const view = panel();
        view.canSteer = () => true;
        view.mission = { status: 'failed', execution_status: 'failed', artifacts: [] };
        expect(view.resumable()).toBe(true);
        view.mission = { ...view.mission, process_step: true, routine_id: null };
        expect(view.resumable()).toBe(false);
    });

    it('keeps following a request the server is still starting after a failed attempt', () => {
        const view = panel();
        view.mission = { id: 'mission-1', status: 'reconciliation', error: 'provider_or_worker_unavailable' };
        expect(view.isRunning()).toBe(true);
        // Ce que le serveur envoie vraiment : le statut en repli.
        view.mission = { id: 'mission-1', status: 'reconciliation', execution_status: 'reconciliation', error: 'provider_or_worker_unavailable' };
        expect(view.isRunning()).toBe(true);
        expect(view.resumable()).toBe(false);

        view.mission = { id: 'mission-1', status: 'reconciliation', execution_status: 'succeeded', error: 'usage_pending' };
        expect(view.isRunning()).toBe(false);
    });

    it('says that its service does not answer, and that it goes on by itself', () => {
        const view = panel();
        view.mission = { id: 'mission-1', status: 'running', execution_status: 'running', provider_session_ready: true, items: [{}],
            repeated_error: { code: 'connection_timeout', count: 1 } };
        expect([view.isAway(), view.summary('Portia')]).not.toContain('Its service isn’t responding: it goes on by itself');
        view.mission = { ...view.mission, status: 'reconciliation', repeated_error: { code: 'connection_timeout', count: 2 } };
        expect([view.isAway(), view.summary('Portia')]).toEqual([true, 'Its service isn’t responding: it goes on by itself']);
    });

    it('ends a check the engine refused for good, so it can be resumed (A.1.5)', () => {
        const view = panel();
        view.mission = { id: 'mission-1', status: 'reconciliation', execution_status: 'reconciliation', error: 'provider_resource_configuration_changed' };
        expect(view.stalled()).toBe(true);
        expect(view.isRunning()).toBe(false);
        view.mission = { id: 'mission-1', status: 'reconciliation', error: 'anthropic_http_400' };
        expect(view.stalled()).toBe(true);
        view.mission = { id: 'mission-1', status: 'reconciliation', error: 'anthropic_http_503' };
        expect(view.stalled()).toBe(false);
    });

    it('goes on looking while the server still tries a refused start: it ends the work itself', () => {
        const view = panel();
        const refusal = (count, age) => ({ id: 'mission-1', status: 'reconciliation', execution_status: 'reconciliation',
            error: 'anthropic_http_400', repeated_error: { code: 'anthropic_http_400', count, last_at: Date.now() / 1000 - age } });
        view.mission = refusal(1, 3);
        expect([view.isRunning(), view.resumable(), view.isAway()]).toEqual([true, false, false]);
        view.mission = refusal(2, 3);
        expect([view.isRunning(), view.resumable(), view.isAway()]).toEqual([true, false, false]);
        // Nobody has tried for a while: it is an end, to be resumed.
        view.mission = refusal(2, 600);
        expect([view.isRunning(), view.stalled()]).toEqual([false, true]);
    });

    it('explains an unavailable agent instead of answering as a plain chat', () => {
        const view = panel();
        view.attach({
            id: 'answer',
            agent: { state: 'unavailable', message: 'Le mode agent n’est pas encore ouvert pour cet espace de travail.' },
        }, 'conv');

        expect(view.summary()).toBe('Le mode agent n’est pas encore ouvert pour cet espace de travail.');
        expect(view.missionId).toBeNull();
    });

    it('holds one idempotency key until the request is answered', async () => {
        const stored = {};
        globalThis.sessionStorage = {
            getItem: key => stored[key] ?? null,
            setItem: (key, value) => { stored[key] = value; },
            removeItem: key => { delete stored[key]; },
        };
        const view = panel();
        view.missionId = 'mission-1';
        view.refresh = vi.fn();

        const key = () => mocks.post.mock.calls.at(-1)[2].headers['Idempotency-Key'];

        // Sans réponse, on ignore si la demande a atteint le serveur : le
        // nouvel essai doit repartir sur la même clé.
        mocks.post.mockRejectedValueOnce(new Error('offline'));
        await view.stop();
        const unanswered = key();
        expect(Object.keys(stored)).toEqual(['agent-gestures:mission-1']);
        expect(stored['agent-gestures:mission-1']).not.toContain('/missions/mission-1/cancel');

        const reloaded = panel();
        reloaded.missionId = 'mission-1';
        reloaded.pendingKeys = reloaded.readPendingKeys();
        reloaded.refresh = vi.fn();

        mocks.post.mockResolvedValue({ data: {} });
        await reloaded.stop();
        expect(key()).toBe(unanswered);

        // Une fois ce geste abouti, le suivant est un geste à part entière.
        await reloaded.stop();
        expect(key()).not.toBe(unanswered);
        expect(stored).toEqual({});
        delete globalThis.sessionStorage;
    });

    it('reconciles a lost response from the server receipt before retrying', async () => {
        const view = panel();
        view.missionId = 'mission-1';
        view.refresh = vi.fn();
        mocks.post.mockRejectedValueOnce(new Error('reply lost'));
        mocks.get.mockResolvedValueOnce({ data: { found: true, status: 'pending' } });

        await view.stop();

        const key = mocks.post.mock.calls[0][2].headers['Idempotency-Key'];
        expect(mocks.get).toHaveBeenCalledWith('/missions/mission-1/commands', { key }, { errorHandler: false });
        expect(view.refresh).toHaveBeenCalledOnce();
        expect(view.pendingKeys).toEqual({});
        expect(view.error).toBe('');
    });

    it('reuses the queue-owned key even after a receipt refresh cleared its gesture slot', async () => {
        const view = panel();
        view.missionId = 'mission-1';
        view.refresh = vi.fn();
        const key = '11111111-1111-4111-8111-111111111111';
        mocks.post.mockRejectedValueOnce(new Error('reply lost'));
        mocks.get.mockRejectedValueOnce(new Error('offline'));
        await view.command('message', { text: 'Suite' }, { idempotencyKey: key });
        expect(mocks.post.mock.calls[0][2].headers['Idempotency-Key']).toBe(key);

        view.pendingKeys = {};
        mocks.post.mockResolvedValueOnce({ data: { id: 'mission-1' } });
        await view.command('message', { text: 'Suite' }, { idempotencyKey: key });
        expect(mocks.post.mock.calls[1][2].headers['Idempotency-Key']).toBe(key);
        expect(view.pendingKeys).toEqual({});
    });

    it('recognizes a pending gesture restored after a reload', async () => {
        const view = panel();
        view.missionId = 'mission-1';
        view.pendingKeys = { 'sha256:abc': '11111111-1111-4111-8111-111111111111' };
        mocks.get.mockResolvedValueOnce({ data: { found: true, status: 'done' } });

        await view.reconcilePendingGestures();

        expect(mocks.get).toHaveBeenCalledWith('/missions/mission-1/commands',
            { key: '11111111-1111-4111-8111-111111111111' }, { errorHandler: false });
        expect(view.pendingKeys).toEqual({});
        expect(view.notice).toBe(''); // L'action est passée : rien à annoncer.
    });

    it('explains an uncertain provider session instead of showing only a spinner', () => {
        const view = panel();
        view.mission = { id: 'mission-1', status: 'reconciliation', execution_status: 'reconciliation',
            error: 'session_creation_requires_reconciliation' };
        expect(view.summary()).toBe('The start couldn’t be confirmed. A check is needed before restarting.');
        expect(view.resumable()).toBe(false);
    });

    it('resumes on the confirmed documents without a checkbox, unless an access was revoked', async () => {
        const view = panel();
        view.missionId = 'mission-1';
        view.refresh = vi.fn();
        view.mission = {
            id: 'mission-1', prompt: 'Demande initiale',
            sources: [{ type: 'assistant', id: 'a' }], connections: {},
        };
        mocks.post.mockResolvedValue({ data: {} });

        await view.resume();

        expect(mocks.post.mock.calls[0][0]).toBe('/missions/mission-1/resume');
        expect(mocks.post.mock.calls[0][1]).toMatchObject({
            confirm_context: true,
            prompt: 'Demande initiale',
            sources: [{ type: 'assistant', id: 'a' }],
        });

        // Après une révocation, le contexte restant se confirme d'abord.
        mocks.post.mockClear();
        view.mission.context_revoked = true;
        await view.resume();
        expect(mocks.post).not.toHaveBeenCalled();

        view.confirmResume = true;
        await view.resume();
        expect(mocks.post).toHaveBeenCalledTimes(1);
    });

    it('separates the answer being written from the work being done', () => {
        const view = panel();
        view.mission = { execution_status: 'running', items: [] };

        view.acceptLivePart({ type: 'agent.session.turn.output_text.delta', item_id: 'i1', turn_id: 't', delta: 'Voici ' });
        view.acceptLivePart({ type: 'agent.session.turn.output_text.delta', item_id: 'i1', turn_id: 't', delta: 'le rapport.' });
        view.acceptLivePart({ type: 'agent.session.turn.command_execution.output.delta', item_id: 'i2', turn_id: 't', delta: 'ligne 1\n' });
        view.acceptLivePart({ type: 'agent.session.turn.command_execution.output.delta', item_id: 'i2', turn_id: 't', delta: 'ligne 2' });

        expect(view.liveText).toBe('Voici le rapport.');
        expect(view.liveDetail).toBe('ligne 1\nligne 2');

        // Ce qui est déjà enregistré ne se réaffiche pas en double.
        view.mission.items = [{ item: { id: 'i1' } }, { item: { id: 'i2' } }];
        view.acceptLivePart({ type: 'agent.session.turn.output_text.delta', item_id: 'i3', turn_id: 't', delta: 'Suite.' });
        expect(view.liveText).toBe('Suite.');
        expect(view.liveDetail).toBe('');

        // Le travail d'un délégué ne remonte pas dans le fil principal.
        view.acceptLivePart({ type: 'agent.session.turn.output_text.delta', item_id: 'i4', turn_id: 't', subagent_id: 'sub', delta: 'ailleurs' });
        expect(view.liveText).toBe('Suite.');
    });

    it('removes saved streaming text on history refresh without waiting for another delta', async () => {
        const view = panel();
        view.missionId = 'mission-1';
        view.mission = { execution_status: 'running', items: [] };
        view.acceptLivePart({ type: 'agent.session.turn.output_text.delta', item_id: 'i1', delta: 'Voici **le rapport**.' });
        view.acceptLivePart({ type: 'agent.session.turn.command_execution.output.delta', item_id: 'i2', delta: 'Conversion en cours' });
        view.mission.items = [{ item: { id: 'i1' } }];
        mocks.get.mockResolvedValue({ data: { data: [
            { id: 'h1', role: 'assistant', text: 'Voici **le rapport**.', created_at: 1 },
        ] } });

        await view.loadHistory();

        expect(view.liveText).toBe('');
        expect(view.liveDetail).toBe('Conversion en cours');
        expect(view.timeline().map(entry => entry.text)).toEqual(['Voici **le rapport**.']);
    });

    it('resumes on the same request, and sends what the person adds as a remark', async () => {
        const view = panel();
        view.missionId = 'mission-1';
        view.refresh = vi.fn();
        view.mission = { id: 'mission-1', prompt: 'Fais le point.', sources: [], connections: {} };
        mocks.post.mockResolvedValue({ data: {} });

        expect(view.resumeInstruction()).toBe('');
        await view.resume();
        expect(mocks.post.mock.calls[0][1]).toMatchObject({ prompt: 'Fais le point.' });
        expect(mocks.post.mock.calls[0][1]).not.toHaveProperty('remark');

        // t25 : la demande ne se renvoie pas ; la personne n'ajoute qu'une précision.
        view.resumePrompt = '  Reprends, mais en deux pages.  ';
        await view.resume();
        expect(mocks.post.mock.calls[1][1]).toMatchObject({ prompt: 'Fais le point.', remark: 'Reprends, mais en deux pages.' });
        expect(view.resumePrompt).toBeNull();

        // Une précision vide ne relance rien.
        mocks.post.mockClear();
        view.resumePrompt = '   ';
        await view.resume();
        expect(mocks.post).not.toHaveBeenCalled();
    });

    it('says the credits ran out and offers to continue, never an amount', () => {
        const view = panel();
        view.mission = { execution_status: 'waiting_budget', can_steer: true, cleanup_status: 'retained' };

        expect(view.exhausted()).toBe(true);
        expect(view.isRunning()).toBe(true);
        expect(view.resumable()).toBe(false);
    });

    it('keeps a delegate out of the main thread and readable in its own fold', () => {
        const view = panel();
        view.mission = { subagents: [{ id: 'sub-1', name: 'Relecteur', status: 'done' }] };
        view.history = [
            { id: '1', role: 'action', type: 'command_execution', text: 'principal', detail: '' },
            { id: '2', role: 'assistant', type: 'message', text: 'Réponse du délégué.', detail: '', subagent_id: 'sub-1' },
            { id: '3', role: 'reasoning', type: 'reasoning', text: 'Je compare les deux versions.', detail: '' },
        ];

        expect(view.timeline().map(entry => entry.id)).toEqual(['1', '3']);
        expect(view.subagentEntries({ id: 'sub-1' }).map(entry => entry.id)).toEqual(['2']);
        expect(view.subagentEntries({ id: 'sub-inconnu' })).toEqual([]);

        // Ce que fait un delegue ne devient pas l'activite affichee en haut.
        view.mission.execution_status = 'running';
        view.history.push({ id: '4', role: 'action', type: 'command_execution', text: 'du délégué', detail: '', subagent_id: 'sub-1' });
        expect(view.currentAction()).toBe('principal');

        // Seen in the real trial of 25/12: three helpers at work, and the screen only said « Portia travaille… ».
        expect(view.helpersAtWork()).toBeNull();
        view.mission.subagents = ['running', 'running', 'idle'].map((status, id) => ({ id, status }));
        expect(view.helpersAtWork()).toBe('2 helpers are working');
    });

    it('warns before the credit wall, as a share and never as an amount', () => {
        const view = panel();
        const store = { workspace: {} };
        mocks.store.mockImplementation(key => store[key]);

        store.workspace.credit_left_percent = 64;
        expect(view.creditsLeft()).toBeNull();

        store.workspace.credit_left_percent = 12;
        expect(view.creditsLeft()).toBe(12);

        // Rien à annoncer quand rien ne plafonne.
        store.workspace.credit_left_percent = null;
        expect(view.creditsLeft()).toBeNull();
    });

    it('says why a request stopped, once it is no longer running', () => {
        const view = panel();
        view.mission = { execution_status: 'cancelled', error: 'environment_expired' };

        expect(view.stoppedReason()).toContain('work environment');

        // Pendant le travail, une erreur passee n'a pas a s'afficher.
        view.mission.execution_status = 'running';
        expect(view.stoppedReason()).toBeNull();
    });

    it('says which access changed and offers to rebuild on what is left', () => {
        const view = panel();
        view.mission = {
            context_revoked: true,
            cleanup_status: 'retained',
            error: 'source_access_revoked',
            execution_status: 'failed',
            can_steer: true,
        };

        expect(view.revoked()).toBe(true);
        expect(view.erased()).toBe(false);
        expect(view.summary()).toBe('Access to confirm');
        expect(view.revokedReason()).toContain('document');
        expect(view.resumable()).toBe(true);
    });

    it('never offers to resume work that was erased on request', () => {
        const view = panel();
        view.mission = {
            context_revoked: true,
            cleanup_status: 'pending',
            execution_status: 'cancelled',
        };

        expect(view.erased()).toBe(true);
        expect(view.summary()).toBe('Work deleted');
        expect(view.resumable()).toBe(false);
    });

    it('still offers to resume a mission that simply finished', () => {
        const view = panel();
        view.mission = { execution_status: 'succeeded', cleanup_status: 'retained', can_steer: true };

        expect(view.revoked()).toBe(false);
        expect(view.resumable()).toBe(true);
    });
    it('offers nothing it cannot carry out to someone who only follows the work', () => {
        const view = panel();
        view.mission = { execution_status: 'succeeded', cleanup_status: 'retained', can_steer: false };

        expect(view.canSteer()).toBe(false);
        expect(view.resumable()).toBe(false);
    });

    it('offers the same work to the person who started it', () => {
        const view = panel();
        view.mission = { execution_status: 'succeeded', cleanup_status: 'retained', can_steer: true };

        expect(view.canSteer()).toBe(true);
        expect(view.resumable()).toBe(true);
    });
    it('says a previous request keeps running when the assistant changed under it', () => {
        const view = panel();
        view.refresh = vi.fn();
        view.attach({
            id: 'answer',
            agent: { state: 'running', mission_id: 'mission-2', running_before: 'mission-precedente' },
        }, 'conv');

        expect(view.runningBefore).toBe('mission-precedente');
    });

    it('says nothing of the sort when no earlier work is running', () => {
        const view = panel();
        view.refresh = vi.fn();
        view.attach({ id: 'answer', agent: { state: 'running', mission_id: 'mission-2' } }, 'conv');

        expect(view.runningBefore).toBeNull();
    });
    it('shows what the person attached to their own request', () => {
        const view = panel();
        view.refresh = vi.fn();
        view.attach({
            id: 'answer',
            agent: { state: 'running', mission_id: 'mission-2', documents: ['note.txt', 'bilan.pdf'] },
        }, 'conv');

        expect(view.documents).toEqual(['note.txt', 'bilan.pdf']);
    });
    it('shows what the agent does, not only what it says', () => {
        const view = panel();
        view.history = [
            { id: '1', role: 'action', type: 'command_execution', text: 'pandoc rapport.md -o rapport.docx', detail: 'Code 0' },
            { id: '2', role: 'commentary', type: 'message', text: 'Je regarde le dossier.', detail: '' },
            { id: '3', role: 'assistant', type: 'message', text: 'Voici le rapport.', detail: '' },
            { id: '4', role: 'instruction', type: null, text: 'Fais le point.', detail: '' },
            { id: '5', role: 'assistant', type: 'message', text: '', detail: '' },
        ];

        // L'ordre du fil est conserve ; une consigne et un item vide n'y sont pas.
        expect(view.timeline().map(entry => entry.id)).toEqual(['1', '2', '3']);
        expect(view.actionIcon(view.history[0])).toBe('ti-terminal-2');
        expect(view.actionIcon({ type: 'web_search_call' })).toBe('ti-world-search');
        expect(view.actionIcon({ type: 'inconnu' })).toBe('ti-tool');
        expect(view.actionLabel({ type: 'web_search_call', text: 'tarifs 2026' })).toBe('Web search: tarifs 2026');
    });

    it('says what it is doing right now, and for how long', () => {
        const view = panel();
        view.mission = { execution_status: 'running', provider_session_ready: true, created_at: Math.floor(Date.now() / 1000) - 75 };
        view.history = [{ id: '1', role: 'action', type: 'command_execution', status: 'running', text: 'pandoc rapport.md', detail: '' }];

        view.tick();

        expect(view.currentAction()).toBe('pandoc rapport.md');
        expect(view.summary()).toBe('pandoc rapport.md');
        expect(view.elapsedLabel()).toBe('01:15');

        view.mission.execution_status = 'queued';
        expect(view.summary()).not.toBe('pandoc rapport.md');

        // Le travail termine, l'horloge s'arrete et l'etat reprend la main.
        view.mission.execution_status = 'succeeded';
        view.tick();
        expect(view.clock).toBeNull();
        expect(view.summary()).not.toBe('pandoc rapport.md');
    });

    it('names each waiting stage and stops repeating a completed tool as current work', () => {
        const view = panel();
        view.mission = { execution_status: 'queued', session_creation_started: false, provider_session_ready: false };
        expect(view.summary('Rapports')).toBe('Rapports is waiting for its turn');
        view.mission.session_creation_started = true;
        expect(view.summary('Rapports')).toBe('Rapports is connecting to its provider…');
        view.mission.provider_connection_uncertain = true;
        expect(view.summary()).toBe('The Agent is checking that it started…');
        view.mission = { execution_status: 'running', provider_session_ready: true, created_at: Math.floor(Date.now() / 1000) - 40 };
        view.tick();
        expect(view.summary('Rapports')).toBe('Rapports is thinking…');
        view.history = [{ id: 'done', role: 'action', status: 'done', text: 'Ancienne commande', created_at: Math.floor(Date.now() / 1000) - 25 }];
        expect(view.currentAction()).toBeNull();
        expect(view.summary('Rapports')).toBe('Rapports is still working · last activity 25 s ago');
    });

    it('sends the correction that comes with a refusal, and nothing when approving', async () => {
        const view = panel();
        view.missionId = 'mission-1';
        view.refresh = vi.fn();
        mocks.post.mockResolvedValue({ data: {} });
        const operation = { id: 'op-1', fingerprint: 'empreinte' };

        view.refusals['op-1'] = 'Utilise le dossier client.';
        view.history = [{ id: 'a1', role: 'action', status: 'in_progress', text: 'Générer une vidéo' }];
        expect(view.currentAction()).toBe('Générer une vidéo');
        await view.decide(operation, false);
        // Refusée, elle ne reste pas affichée comme « en cours » jusqu'au prochain relevé.
        expect(view.currentAction()).toBeNull();

        expect(mocks.post.mock.calls[0][1]).toMatchObject({ approve: false, reason: 'Utilise le dossier client.' });
        // La consigne ne survit pas au geste : elle valait pour ce refus.
        expect(view.refusals['op-1']).toBeUndefined();

        await view.decide(operation, true);
        expect(mocks.post.mock.calls[1][1]).toMatchObject({ approve: true, reason: '' });
    });

    it('asks the server to stop asking, only when approving', async () => {
        const view = panel();
        view.missionId = 'mission-1';
        view.refresh = vi.fn();
        mocks.post.mockResolvedValue({ data: {} });
        const operation = { id: 'op-1', fingerprint: 'empreinte' };

        view.blanket['op-1'] = true;
        await view.decide(operation, true);

        expect(mocks.post.mock.calls[0][1]).toMatchObject({ approve: true, always: true });
        expect(view.notice).toContain('won’t be asked again');
        expect(view.blanket['op-1']).toBeUndefined();

        // Un refus n'accorde jamais rien pour la suite.
        view.blanket['op-2'] = true;
        await view.decide({ id: 'op-2', fingerprint: 'e2' }, false);
        expect(mocks.post.mock.calls[1][1]).toMatchObject({ approve: false, always: false });
    });

    it('reads an approval in business words, never in JSON', () => {
        const view = panel();
        const operation = {
            name: 'file_email',
            label: 'Classer un e-mail',
            arguments: {
                destinataires: ['a@example.test', 'b@example.test'],
                message: { objet: 'Bilan', corps: 'Voici le bilan.' },
                brouillon: null,
            },
        };

        expect(view.operationName(operation)).toBe('Classer un e-mail');

        const fields = view.operationFields(operation);
        expect(fields.map(f => `${f.key} = ${f.value}`)).toEqual([
            'destinataires = a@example.test, b@example.test',
            'Message · objet = Bilan',
            'Message · corps = Voici le bilan.',
        ]);
        expect(fields.some(f => f.value.includes('{'))).toBe(false);
    });

    it('names what will be written instead of showing source indexes and internal keys', () => {
        // Vu le 17/09 : « source index 0 », « blueprint · blocks 1 · key ».
        // A correction of a document: each passage, then what takes its place (25/12).
        const corrected = panel().operationFields({ name: 'write_in_portia', arguments: {
            title: 'Mémo', edits: [{ old_string: 'Deux jours.', new_string: 'Trois jours, le temps de réunir les pièces.' }, { old_string: 'À confirmer.', new_string: '' }] } });
        expect(corrected.map(field => [field.key, field.value])).toEqual([['Title', 'Mémo'],
            ['Replace', 'Deux jours.'], ['By', 'Trois jours, le temps de réunir les pièces.'], ['Replace', 'À confirmer.'], ['By', 'Nothing']]);
        // A passage that only grows: where, and what is added, not the same lines twice (essai 25/12).
        const grown = panel().operationFields({ name: 'write_in_portia', arguments: {
            edits: [{ old_string: '- Statuts\n- Pièce d’identité', new_string: '- Statuts\n- Pièce d’identité\n- Frais : 25 000 F CFA' }] } });
        expect(grown.map(field => [field.key, field.value])).toEqual([['After', '- Pièce d’identité'], ['Add', '- Frais : 25 000 F CFA']]);

        const fields = panel().operationFields({
            name: 'fill_work_folder',
            context: { source_index_label: 'Dossier Dupont' },
            arguments: { source_index: 0, blueprint: { title: 'Recette', blocks: [{ key: 'phase_1', type: 'phase', title: 'Recette agent' }, { key: 't', parent_key: 'phase_1', type: 'task', title: 'Contrôler le coût' }] } },
        });

        expect(fields.map(f => `${f.key} = ${f.value}`)).toEqual([
            'target = Dossier Dupont',
            'Title = Recette',
            'blocks 1 · Type = phase',
            'blocks 1 · Title = Recette agent',
            'blocks 2 · Type = task',
            'blocks 2 · Title = Contrôler le coût',
        ]);
    });

    it('falls back to the action name when the version carries no label', () => {
        const view = panel();

        expect(view.operationName({ name: 'read_document' })).toBe('read document');
        expect(view.operationName({ name: 'x', label: 'Outlook · OUTLOOK_CREATE_DRAFT' })).toBe('Outlook');
    });
    it('attributes a delegated answer to the assistant that produced it', () => {
        const view = panel();
        view.mission = { subagents: [{ id: 'sub-1', name: 'Relecteur juridique', status: 'done' }] };

        expect(view.subagentName({ subagent_id: 'sub-1' })).toBe('Relecteur juridique');
        expect(view.subagentName({ subagent_id: 'sub-inconnu' })).toBe('Delegated assistant');
        expect(view.subagentName({})).toBeNull();
    });
});

describe('automation proposed in a chat answer', () => {
    beforeEach(() => { mocks.data.mockClear(); mocks.get.mockReset(); mocks.post.mockReset(); });

    it('turns on only when the person clicks, with their own time zone and a budget per run', async () => {
        agentThread();
        const factory = mocks.data.mock.calls.findLast(([name]) => name === 'agentSchedule')[1];
        const proposal = { id: 'sch-1', status: 'active', agent: 'Rapports', every: 'week', first_run: '2030-01-07T09:00', until: '2030-04-07', credit_cap: 12, automation: null };
        mocks.get.mockResolvedValue({ data: proposal });
        const view = factory({ params: { task: 'Rapport IA.' }, result: JSON.stringify({ status: 'awaiting_confirmation', schedule_id: 'sch-1' }) });
        view.init();
        await vi.waitFor(() => expect(view.proposal).toEqual(proposal));
        expect(mocks.post).not.toHaveBeenCalled();
        expect(view.state()).toBe('To enable');
        expect(view.rhythm()).toContain('Every week');
        // « En semaine » and « Une seule fois » had no label: the card showed nothing.
        view.proposal = { ...proposal, every: 'weekdays' };
        expect(view.rhythm()).toContain('Weekdays');
        view.proposal = { ...proposal, every: 'once' };
        expect(view.rhythm()).toContain('Once');
        view.proposal = proposal;
        expect(view.budget).toBe(12);

        // Sans budget valable, rien ne s'active.
        view.budget = '0';
        await view.decide('accept');
        expect(mocks.post).not.toHaveBeenCalled();
        view.budget = '25';

        mocks.post.mockResolvedValue({ data: { ...proposal, status: 'accepted', automation: { id: 't-1', status: 'active' } } });
        await view.decide('accept');
        const [path, body] = mocks.post.mock.calls[0];
        expect(path).toBe('/missions/schedules/sch-1/accept');
        expect(body.timezone).toBe(Intl.DateTimeFormat().resolvedOptions().timeZone);
        expect(body.credit_cap).toBe(25);
        expect(view.state()).toBe('Turned on');
    });
});

describe('questions asked together', () => {
    it('splits one call into its questions', () => {
        const view = panel();
        const operation = { id: 'op', status: 'waiting_answer', arguments: { question: 'Ton ?', options: ['Sobre', 'Vif'],
            more_questions: [{ question: 'Sections ?', options: ['Chiffres', 'Risques'], multiple: true }] } };
        expect(view.askedIn(operation).map(asked => [asked.key, asked.question, asked.options, asked.multiple]))
            .toEqual([['op', 'Ton\u00a0?', ['Sobre', 'Vif'], false], ['op#1', 'Sections\u00a0?', ['Chiffres', 'Risques'], true]]);
    });

    it('shows what is written at once', () => {
        const view = panel();
        view.boundMessage = {};
        view.history = [{ id: 'said', role: 'assistant', text: 'Quelle remise ?', created_at: 1 }];
        view.say({ id: 'k', text: 'Aucune', documents: ['prix.pdf'] });
        expect(view.boundMessage.parts.map(part => [part.type, part.text])).toEqual([['text', 'Quelle remise ?'], ['instruction', 'Aucune']]);
        expect(view.boundMessage.parts[1].documents).toEqual(['prix.pdf']);
        view.say(null);
        expect(view.boundMessage.parts).toHaveLength(1);
    });

    it('no longer shows as under way what the person has just answered otherwise', () => {
        const view = panel();
        view.boundMessage = {};
        view.history = [{ id: 'send', role: 'action', status: 'running', text: 'Envoyer un e-mail' }];
        view.mission = { operations: [{ id: 'op', status: 'waiting_approval' }] };
        expect(view.currentAction()).toBe('Envoyer un e-mail');
        view.say({ id: 'k', text: 'Demain plutôt' });
        expect(view.currentAction()).toBeNull();
    });
});

it('says what a connected app will do, and shows no internal number (essai 17/12)', async () => {
    const { appActionSentence, operationFields } = await import('../../resources/assets/js/app/agent-operations.js');
    expect(appActionSentence('composio__outlook_create_draft')).toContain('Nothing is sent');
    expect(appActionSentence('composio__gmail_create_draft_reply')).toContain('Nothing is sent');
    expect(appActionSentence('composio__outlook_send_draft')).toContain('sending');
    expect(appActionSentence('composio__gmail_reply_to_thread')).toContain('sending');
    expect(appActionSentence('composio__gmail_delete_draft')).toContain('deletion');
    expect(appActionSentence('composio__notion_query_database')).toBeNull();
    const fields = operationFields({ arguments: { assignee: 'Awa', assignee_ids: ['019f50c7-1111-7000-8000-000000000000'], status: 'todo' } });
    expect(fields.map(f => `${f.key} = ${f.value}`)).toEqual(['Assignee = Awa', 'Status = To do']);
});

describe('a work held by the person (23/12)', () => {
    beforeEach(() => mocks.store.mockReturnValue({ threads: {} }));

    it('is paused then set going again, without being ended', async () => {
        const thread = panel();
        const mission = { id: 'mis-1', status: 'running', execution_status: 'running', can_pause: true, can_steer: true, can_answer: true };
        Object.assign(thread, { missionId: 'mis-1', mission, command: vi.fn().mockResolvedValue(true) });
        expect(thread.canPause()).toBe(true);
        await thread.pause();
        expect(thread.command).toHaveBeenLastCalledWith('pause', {});

        // The action under way ends first: the click is already seen.
        thread.mission = { ...mission, pausing: true };
        expect([thread.isPausing(), thread.summary()]).toEqual([true, 'Pausing…']);
        await thread.pause();
        expect(thread.command).toHaveBeenCalledOnce();

        thread.mission = { ...mission, status: 'paused', execution_status: 'paused' };
        expect([thread.isRunning(), thread.isWaiting(), thread.isPausing(), thread.canPause()]).toEqual([true, true, false, false]);
        await thread.resume();
        expect(thread.command).toHaveBeenLastCalledWith('resume', {});
        // An engine that cannot hold its work offers no pause.
        thread.mission = { ...mission, can_pause: false };
        expect(thread.canPause()).toBe(false);
    });

    it('says so on its card, calls nobody, and only tells how to go on to who may', () => {
        const view = card({ status: 'started', mission_id: 'mis-1', agent: 'Awa' });
        const thread = { mission: { owner_name: 'Yves' }, isRunning: () => true, executionStatus: () => 'paused', stalled: () => false, activityStage: () => 'paused', canAnswer: () => true, canSteer: () => false };
        Object.assign(view, { missionId: 'mis-1', thread: () => thread });
        expect([view.phase(), view.waiting(), view.yourTurn()]).toEqual(['paused', true, false]);
        expect(view.stateLine()).toBe('Paused. Write to it, or resume: it goes on where it was.');
        thread.canAnswer = () => false;
        expect([view.stateLine(), view.headline()]).toEqual(['', 'is paused']);
    });

    it('points to the work a request joined, instead of a card of its own', async () => {
        const view = card({ status: 'passed_on', mission_id: 'mis-1', agent: 'Awa' });
        await view.resolve();
        expect([view.phase(), view.workMessage()]).toEqual(['elsewhere', undefined]);
        mocks.store.mockReturnValue({ threads: { 'm-0': { missionId: 'mis-1' } } });
        expect(view.workMessage()).toBe('m-0');
    });
});
