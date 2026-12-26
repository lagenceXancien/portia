// @vitest-environment jsdom

import { describe, expect, it, vi } from 'vitest';
import { approvalOf, isDecision, isLate, isQuestion, modelOf, payloadOf, pickerValue, processKind, questionAnswer, questionRows } from '../../resources/assets/js/app/task-pane.js';

describe('task card (lot 1, 09/11)', () => {
    const task = {
        id: 't1',
        title: 'Valider la proposition',
        description: '[Réunion de lancement](/app/transcriber/abc)\n\nVérifier le budget.',
        status: 'in_progress',
        priority: 'high',
        due_at: 1794412800,
        remind_at: null,
        assignee: { id: 'u1', name: 'Aya Kouassi' },
        metadata: { process_run: 'r1', process_node: 's3', process_kind: 'approval', process_name: 'Nouveau prospect' },
    };

    it('reads the fields it edits, the meeting link kept apart', () => {
        expect(modelOf(task)).toEqual({
            title: 'Valider la proposition',
            description: 'Vérifier le budget.',
            status: 'in_progress',
            priority: 'high',
            due_at: '1794412800',
            remind_at: '',
            assignee_ids: ['u1'],
        });
        expect(modelOf(null).status).toBe('todo');
    });

    it('sends back the meeting link with the text, and nobody as null', () => {
        const origin = { label: 'Réunion de lancement', href: '/app/transcriber/abc' };
        const payload = payloadOf({ ...modelOf(task), assignee_ids: [], title: '  Valider  ' }, origin);
        expect(payload.title).toBe('Valider');
        expect(payload.description).toBe('[Réunion de lancement](/app/transcriber/abc)\n\nVérifier le budget.');
        expect(payload.assignee_ids).toEqual([]);
        // Several people (24/11): everyone who has it, the assignee first.
        expect(modelOf({ ...task, assignees: [{ id: 'u1' }, { id: 'u2' }] }).assignee_ids).toEqual(['u1', 'u2']);
    });

    it('saves nothing when the card is opened: what it read is what it would send', () => {
        const origin = { label: 'Réunion de lancement', href: '/app/transcriber/abc' };
        const read = payloadOf(modelOf(task), origin);
        expect(read.description).toBe(task.description);
        expect(read.due_at).toBe('1794412800');
    });

    it('tells a process decision from a plain task', () => {
        expect(processKind(task)).toBe('approval');
        expect(isDecision(task)).toBe(true);
        expect(isDecision({ ...task, metadata: { ...task.metadata, process_kind: 'task' } })).toBe(false);
        expect(processKind({ metadata: { process_kind: 'choice' } })).toBe('');
        expect(processKind({})).toBe('');
        // An approval an Agent asked for reads as one (14/11); its plain task is no decision.
        expect(isDecision({ metadata: { agent_mission: 'm1', process_kind: 'approval' } })).toBe(true);
        expect(processKind({ metadata: { agent_mission: 'm1' } })).toBe('');
    });

    it('is late only before today and while not done', () => {
        const now = new Date('2026-11-12T10:00:00');
        expect(isLate({ due_at: new Date('2026-11-10T00:00:00').getTime() / 1000, status: 'todo' }, now)).toBe(true);
        expect(isLate({ due_at: new Date('2026-11-12T00:00:00').getTime() / 1000, status: 'todo' }, now)).toBe(false);
        expect(isLate({ due_at: new Date('2026-11-10T00:00:00').getTime() / 1000, status: 'done' }, now)).toBe(false);
        expect(isLate({ due_at: null }, now)).toBe(false);
    });

    it('holds dates as the pickers do', () => {
        expect(pickerValue(1794412800)).toBe('1794412800');
        expect(pickerValue(null)).toBe('');
        expect(pickerValue(0)).toBe('');
    });
});

describe('a run stopped by hand (09/11)', async () => {
    const { stoppedWithRun } = await import('../../resources/assets/js/app/work-folder.js');

    it('reads its steps under way as stopped, the others as they are', () => {
        expect(stoppedWithRun({ status: 'cancelled' }, { status: 'active', task_id: 't' })).toEqual({ status: 'stopped', task_id: 't' });
        expect(stoppedWithRun({ status: 'cancelled' }, { status: 'done' })).toEqual({ status: 'done' });
        expect(stoppedWithRun({ status: 'active' }, { status: 'active' })).toEqual({ status: 'active' });
        expect(stoppedWithRun({ status: 'cancelled' }, null)).toBeNull();
    });
});

describe('a project in three tabs (lot 3 of « Projets », 18/11)', async () => {
    const { isPastRun, runProgress } = await import('../../resources/assets/js/app/work-folder.js');
    const { projectTabFromAddress } = await import('../../resources/assets/js/app/project-page.js');

    it('opens a project on « Tout », and the old addresses of e-mails where their content went', () => {
        expect(projectTabFromAddress('')).toBe('all');
        expect(projectTabFromAddress('?tab=todo')).toBe('todo');
        expect(projectTabFromAddress('?panel=tasks')).toBe('todo');
        expect(projectTabFromAddress('?panel=memory')).toBe('know');
        expect(['overview', 'documents', 'canvas', 'links', 'contents'].map((panel) => projectTabFromAddress(`?panel=${panel}`)))
            .toEqual(['all', 'all', 'all', 'all', 'all']);
        // The processes panel left with lot 11.4 of « Projets »: its address leads to « À faire », which says where they advance.
        expect(projectTabFromAddress('?panel=processes')).toBe('todo');
        expect(projectTabFromAddress('?tab=processes')).toBe('todo');
        expect(projectTabFromAddress('?panel=activity')).toBe('todo');
        expect(projectTabFromAddress('?tab=nonsense')).toBe('all');
    });

    it('reads how far a run has gone', () => {
        const item = (id, status, type = 'task') => ({ node: { id, type }, step: status ? { status } : null });
        const progress = runProgress([item('a', 'done'), item('b', 'skipped'), item('m', 'done', 'milestone'), item('c', 'active'), item('d', null)]);
        expect(progress.total).toBe(4);
        expect(progress.done).toBe(2);
        expect(progress.current.node.id).toBe('c');
        expect(runProgress([item('a', 'done')]).current).toBeNull();
    });

    it('sets done and stopped runs apart', () => {
        expect(isPastRun({ status: 'active' })).toBe(false);
        expect(isPastRun({ status: 'blocked' })).toBe(false);
        expect(isPastRun({ status: 'done' })).toBe(true);
        expect(isPastRun({ status: 'cancelled' })).toBe(true);
    });
});

describe('an Agent asks in a task (17/11)', () => {
    const task = {
        id: 'q1',
        status: 'todo',
        metadata: { agent_question: {
            mission_id: 'm1', operation_id: 'o1', fingerprint: 'fp',
            question: 'Quelle adresse ?', options: ['Je l’écris', ''], multiple: false,
            more_questions: [{ question: 'Quel budget ?', options: ['5 000 €', '10 000 €'], multiple: true }],
        } },
    };

    it('shows each question with its answers, and sends what was picked or written', () => {
        const rows = questionRows(task);
        expect(rows.map((row) => [row.question, row.options, row.multiple])).toEqual([
            ['Quelle adresse ?', ['Je l’écris'], false],
            ['Quel budget ?', ['5 000 €', '10 000 €'], true],
        ]);
        expect(questionAnswer(task, rows)).toBeNull();
        rows[0].text = '  12 rue des Jardins ';
        rows[1].picked = ['5 000 €'];
        expect(questionAnswer(task, rows)).toEqual({
            fingerprint: 'fp', selected: [], text: '12 rue des Jardins', more: [{ selected: ['5 000 €'], text: '' }],
        });
        expect(questionRows({ metadata: {} })).toEqual([]);
        expect(isDecision(task)).toBe(false);
    });
});

describe('waitsForAnswer (17/11)', () => {
    it('keeps a decision, an open Agent question and an open Agent task from being ticked', async () => {
        const { isDecision, waitsForAnswer } = await import('../../resources/assets/js/app/task-pane.js');
        expect(waitsForAnswer({ status: 'todo', metadata: { process_run: 'r', process_kind: 'choice' } })).toBe(true);
        expect(waitsForAnswer({ status: 'todo', metadata: { process_run: 'r', process_kind: 'access' } })).toBe(true);
        expect(isDecision({ status: 'todo', metadata: { process_run: 'r', process_kind: 'access' } })).toBe(true);
        expect(waitsForAnswer({ status: 'done', metadata: { process_run: 'r', process_kind: 'approval' } })).toBe(true);
        expect(waitsForAnswer({ status: 'todo', metadata: { agent_question: { fingerprint: 'f' } } })).toBe(true);
        expect(waitsForAnswer({ status: 'done', metadata: { agent_question: { fingerprint: 'f' } } })).toBe(false);
        expect(waitsForAnswer({ status: 'todo', metadata: { agent_mission: 'm' } })).toBe(true);
        expect(waitsForAnswer({ status: 'done', metadata: { agent_mission: 'm' } })).toBe(false);
        expect(isDecision({ status: 'todo', metadata: { process_run: 'r', process_kind: 'client' } })).toBe(true);
        expect(waitsForAnswer({ status: 'todo', metadata: { process_run: 'r', process_kind: 'client' } })).toBe(true);
        expect(waitsForAnswer({ status: 'todo', metadata: { process_run: 'r', process_kind: 'wait', process_wait_event: 'folder.document_added' } })).toBe(true);
        expect(waitsForAnswer({ status: 'todo', metadata: { process_run: 'r', process_kind: 'document', process_awaits_document: true } })).toBe(true);
        expect(waitsForAnswer({ status: 'todo', metadata: { process_run: 'r', process_kind: 'incident', process_incident: { blocked: true } } })).toBe(true);
        expect(waitsForAnswer({ status: 'todo', metadata: { process_run: 'r', process_kind: 'incident', process_incident: { blocked: false } } })).toBe(false);
        expect(waitsForAnswer({ status: 'todo', metadata: { process_run: 'r', process_kind: 'present' } })).toBe(true);
        expect(waitsForAnswer({ status: 'done', metadata: { process_run: 'r', process_kind: 'present' } })).toBe(false);
        expect(waitsForAnswer({ status: 'todo', metadata: {} })).toBe(false);
    });
});

describe('an approval an Agent working alone asks for (verrou 1, 07/12)', () => {
    const task = {
        id: 't9',
        status: 'todo',
        metadata: { agent_question: { mission_id: 'm1', operation_id: 'o1', fingerprint: 'fp', approval: true,
            question: 'HubSpot · Create contact', details: ['firstname : Awa', '', 'lastname : Koné'], options: [], more_questions: [] } },
    };

    it('waits like a question, shows the action and what it sends, and has no answer rows', () => {
        expect(isQuestion(task)).toBe(true);
        expect(approvalOf(task)).toEqual({ action: 'HubSpot · Create contact', details: ['firstname : Awa', 'lastname : Koné'] });
        expect(questionRows(task)).toEqual([]);
        expect(approvalOf({ metadata: { agent_question: { question: 'Où ?' } } })).toBeNull();
    });
});

describe('a task whose step ended elsewhere (audit 22/12)', async () => {
    const { default: api } = await import('../../resources/assets/js/app/api');
    const { default: Alpine } = await import('alpinejs');
    const { taskPaneView } = await import('../../resources/assets/js/app/task-pane.js');

    it('is read again when its run moves, and shown as over only once it closed', async () => {
        const data = vi.spyOn(Alpine, 'data').mockImplementation(() => {});
        taskPaneView();
        const pane = data.mock.calls.findLast(([name]) => name === 'taskPane')[1]();
        const task = { id: 't', status: 'todo', title: 'Kick-off', metadata: { process_run: 'r', process_node: 'n', process_kind: 'meeting' } };
        vi.stubGlobal('sidebar', { isOpen: () => true });
        const get = vi.spyOn(api, 'get').mockResolvedValue({ data: { ...task } });
        pane.fill(task);
        pane.model.title = 'En cours de saisie';
        await pane.followRun('other');
        expect(get).not.toHaveBeenCalled();
        await pane.followRun('r');
        expect(pane.model.title).toBe('En cours de saisie');
        get.mockResolvedValue({ data: { ...task, status: 'cancelled' } });
        await pane.followRun('r');
        expect([pane.task.status, pane.stepOver()]).toEqual(['cancelled', true]);
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });
});

describe('a task handed to an Agent (lot 6, 25/12)', async () => {
    const { default: api } = await import('../../resources/assets/js/app/api');
    const { default: Alpine } = await import('alpinejs');
    const { taskPaneView } = await import('../../resources/assets/js/app/task-pane.js');

    it('is given with a budget, once at a time, and may be given again when its Agent has ended', async () => {
        const data = vi.spyOn(Alpine, 'data').mockImplementation(() => {});
        taskPaneView();
        const pane = data.mock.calls.findLast(([name]) => name === 'taskPane')[1]();
        const task = { id: 't', status: 'todo', title: 'Relire le bail', metadata: {} };
        let status = 'running';
        vi.spyOn(api, 'get').mockImplementation(async (path) => ({ data: path === '/missions/catalogue'
            ? { agents: [{ id: 'a', name: 'Juriste' }] } : path.startsWith('/missions/') ? { status } : [] }));
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: {
            ...task, status: 'in_progress', metadata: { entrusted: { mission_id: 'm', agent: 'Juriste' } },
        } });
        pane.fill(task);
        expect(pane.canEntrust()).toBe(true);
        await pane.chooseEntrusted();
        pane.entrusting.cap = '';
        await pane.entrust();
        expect(post).not.toHaveBeenCalled();
        pane.entrusting.cap = '400';
        await pane.entrust();
        expect(post.mock.calls[0].slice(0, 2)).toEqual(['/work-folder-tasks/t/entrust', { agent_id: 'a', credit_cap: 400 }]);
        await pane.readEntrusted();
        expect([pane.canEntrust(), pane.entrusting]).toEqual([false, null]);
        status = 'succeeded';
        await pane.readEntrusted();
        expect(pane.canEntrust()).toBe(true);
        pane.fill({ ...task, metadata: { process_run: 'r', process_kind: 'approval' } });
        expect(pane.canEntrust()).toBe(false);
        vi.restoreAllMocks();
    });
});
