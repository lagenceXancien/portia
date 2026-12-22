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
        expect(rows).toEqual([['Item', 'projects'], ['Name', 'Maison Horizon']]);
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
