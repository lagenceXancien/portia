// @vitest-environment jsdom

import { describe, expect, it } from 'vitest';
import { isDecision, isLate, modelOf, payloadOf, pickerValue, processKind } from '../../resources/assets/js/app/task-pane.js';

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
            assignee_id: 'u1',
        });
        expect(modelOf(null).status).toBe('todo');
    });

    it('sends back the meeting link with the text, and nobody as null', () => {
        const origin = { label: 'Réunion de lancement', href: '/app/transcriber/abc' };
        const payload = payloadOf({ ...modelOf(task), assignee_id: '', title: '  Valider  ' }, origin);
        expect(payload.title).toBe('Valider');
        expect(payload.description).toBe('[Réunion de lancement](/app/transcriber/abc)\n\nVérifier le budget.');
        expect(payload.assignee_id).toBeNull();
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

describe('folder tab from the address (09/11)', async () => {
    const { panelFromAddress } = await import('../../resources/assets/js/app/work-folder.js');

    it('opens a known tab, else the folder default', () => {
        expect(panelFromAddress('tasks', '?panel=processes')).toBe('processes');
        expect(panelFromAddress('tasks', '?panel=nope')).toBe('tasks');
        expect(panelFromAddress('tracking', '')).toBe('tracking');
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
