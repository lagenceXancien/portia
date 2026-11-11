import { describe, expect, it, vi } from 'vitest';

vi.mock('../../resources/assets/js/app/agent-api.js', () => ({ default: { get: vi.fn(), post: vi.fn() } }));
import { bodyOf, draftOf, left, refusal } from '../../resources/assets/js/app/owned-agents.js';

describe('the Agents a workspace owner makes (11/11, lot 3)', () => {
    it('counts what the plan still allows', () => {
        expect(left(3, 1)).toBe(2);
        expect(left(1, 4)).toBe(0);
        expect(left(0, 0)).toBe(0);
        expect(left(null, 12)).toBeNull();
    });

    it('opens a new Agent on the first starting model, and an Agent made on what it holds', () => {
        const fresh = draftOf(null, [{ id: 'm1' }, { id: 'm2' }]);
        expect(fresh).toMatchObject({ id: null, template_id: 'm1', name: '', automation: false, status: true });
        expect(fresh.key).toBeTruthy();

        const made = draftOf({ id: 'a1', revision: 4, template_id: 'm2', name: 'Relecteur', role: 'Analyste', usage: 'Relire', instructions: 'Relis.', automation: true, max_credits: 200, status: false }, []);
        expect(made).toEqual({ id: 'a1', revision: 4, template_id: 'm2', name: 'Relecteur', role: 'Analyste', usage: 'Relire', instructions: 'Relis.', automation: true, max_credits: 200, status: false });
    });

    it('sends only what an owner may say, a budget only when the Agent works alone', () => {
        const draft = { ...draftOf(null, [{ id: 'm1' }]), name: '  Relecteur ', instructions: ' Relis. ', max_credits: '150' };
        expect(bodyOf(draft)).toEqual({
            template_id: 'm1', name: 'Relecteur', role: '', usage: '', instructions: 'Relis.', status: true,
            automation: { enabled: false, max_credits: null },
        });
        expect(bodyOf({ ...draft, automation: true }).automation).toEqual({ enabled: true, max_credits: 150 });
        // Changing one says which version it changes.
        expect(bodyOf({ ...draft, id: 'a1', revision: 7 }).revision).toBe(7);
    });

    it('says a refusal in plain words, whatever the code', () => {
        expect(refusal('agent_cap_reached')).not.toBe(refusal('agent_budget_required'));
        expect(refusal('something_else')).toBe(refusal(undefined));
    });
});
