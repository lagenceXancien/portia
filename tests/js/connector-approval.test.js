import { describe, expect, it, vi } from 'vitest';

let card;
vi.mock('alpinejs', () => ({ default: { data: (name, factory) => { card = factory; } } }));
const { appActionSentence, lastingAllowed, operationFields } = await import('../../resources/assets/js/app/agent-operations.js');
const { connectorApproval } = await import('../../resources/assets/js/app/connector-approval.js');

const generic = { methode: 'POST', chemin: '/api/projects', corps: '{"name":"Maison Horizon"}' };

describe('a connected app asks before acting', () => {
    it('says in words what a generic call does, and on what', () => {
        expect(appActionSentence('call_api', generic)).toBe('Allow creating this?');
        expect(appActionSentence('call_api', { ...generic, methode: 'DELETE' })).toBe('Allow a deletion?');
        expect(appActionSentence('call_api', { ...generic, methode: 'GET' })).toBe('Allow reading this?');
        const rows = operationFields({ arguments: generic }).map(row => [row.key, row.value]);
        expect(rows).toEqual([['Item', 'Project'], ['Name', 'Maison Horizon']]);
    });

    it('says a field in words, however the other software spells it', () => {
        const fields = { clientProfile: { name: 'Maison Horizon' }, clientReferentEmail: 'a@example.com', dueDate: 'vendredi', aspect_ratio: '1:1', vatRate: 18 };
        expect(operationFields({ arguments: fields }).map(row => row.key))
            .toEqual(['Profile (client) · Name', 'Email (client, referent)', 'Due date', 'Format', 'vat rate']);
    });

    it('says a task of Portia as the person sees it, and nothing for a deletion without fields', () => {
        vi.stubGlobal('document', { documentElement: { lang: 'en' } });
        const task = { status: 'in_progress', priority: 'low', due_at: '2027-01-08T09:00:00Z', sort_order: 3 };
        const rows = operationFields({ arguments: { method: 'POST', path: '/api/work-folders/1/tasks', body: task } });
        const said = Object.fromEntries(rows.map(row => [row.key.toLowerCase(), row.value]));
        expect(Object.values(said)).toEqual(expect.arrayContaining(['In progress', 'Minor']));
        expect(Object.values(said).join()).toMatch(/January 8, 2027 at/);
        // A due date without an hour comes with midnight: the day alone says it (25/12).
        const [due] = operationFields({ arguments: { due_at: '2027-01-08T00:00:00' } });
        expect(due.value).toBe('January 8, 2027');
        expect(Object.values(said)).not.toContain('3');
        // 24/12: Portia gives an empty body back as a list, and the card showed an empty box.
        expect(operationFields({ arguments: [] })).toEqual([]);
        vi.unstubAllGlobals();
    });

    it('never offers « always » for what cannot be undone, nor for a tool that can do everything', () => {
        expect(lastingAllowed('GMAIL_SEND_EMAIL')).toBe(false);
        expect(lastingAllowed('deleteFile')).toBe(false);
        expect(lastingAllowed('call_api', generic)).toBe(false);
        expect(lastingAllowed('GMAIL_CREATE_DRAFT', { subject: 'Bonjour' })).toBe(true);
    });

    it('takes no click during its first second', () => {
        vi.useFakeTimers();
        connectorApproval();
        const instance = Object.assign(card('m1', { name: 'mcp__x', params: {} }), { $dispatch: vi.fn(), $nextTick: vi.fn(),
            config: { connectorTools: { mcp__x: { name: 'Lancer', action: 'run_it', connector: 'Horizon' } } } });
        expect(instance.action).toBe('Allow “Lancer” in Horizon?');
        instance.init();
        instance.decide('allow_once');
        instance.dismiss();
        expect(instance.$dispatch).not.toHaveBeenCalled();
        vi.advanceTimersByTime(1000);
        instance.decide('allow_once');
        expect(instance.$dispatch).toHaveBeenCalledOnce();
        vi.useRealTimers();
    });
});
