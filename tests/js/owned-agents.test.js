import { describe, expect, it, vi } from 'vitest';

vi.mock('../../resources/assets/js/app/agent-api.js', () => ({ default: { get: vi.fn(), post: vi.fn() } }));
import { answersText, asked, bodyOf, copyOf, draftOf, groupTools, left, mergeSketch, refusal, sheetOf, shortDescription } from '../../resources/assets/js/app/owned-agents.js';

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

    it('opens a new Agent from scratch when the platform offers it, everything the owner sets (14/11)', () => {
        const scratch = { models: [{ id: 'claude-sonnet-5-5', tools: [{ name: 'read_work' }] }], connectors: [{ toolkit: 'outlook' }] };
        const fresh = draftOf(null, [{ id: 'm1' }], scratch);
        expect(fresh).toMatchObject({ template_id: '', model: 'claude-sonnet-5-5', tools: [], gestures: [], connectors: [], mcp: false });
        expect(fresh.portia_access.folders).toBe('write');

        const body = bodyOf({ ...fresh, name: 'Prospects', instructions: 'Suis mes prospects.', gestures: ['folder_give_task'], gestures_ask: ['folder_give_task', 'folder_notify'],
            connectors: ['outlook'], connector_actions: { outlook: ['OUTLOOK_CREATE_DRAFT'] }, run_budget: '300' });
        expect(body).toMatchObject({ template_id: '', model: 'claude-sonnet-5-5', gestures: ['folder_give_task'], gestures_ask: ['folder_give_task'],
            connectors: ['outlook'], connector_actions: { outlook: ['OUTLOOK_CREATE_DRAFT'] }, mcp: { accepts: false }, run_budget: 300 });
        // Only the actions ticked; none ticked yet for a new one. No budget figure, the default.
        expect(body.tools).toEqual([]);
        expect(bodyOf({ ...fresh, name: 'x', instructions: 'y', tools: ['read_work'] }).tools).toEqual(['read_work']);
        expect(bodyOf({ ...fresh, name: 'x', instructions: 'y' })).not.toHaveProperty('run_budget');
        // On a starting model, nothing of this is sent.
        expect(bodyOf({ ...fresh, template_id: 'm1', name: 'x', instructions: 'y' })).not.toHaveProperty('model');
    });

    it('copies a starting model into the sheet, the owner’s to change, and says which (14/11, step 3)', () => {
        const model = { id: 'm1', sheet: { name: 'Lecteur de brief', usage: 'Lire', instructions: 'Lis le brief.', model: 'claude-sonnet-5-5', tools: ['read_work'],
            gestures: ['folder_notify'], gestures_ask: [], connectors: ['outlook'], connector_actions: {}, portia_access: { folders: 'read' }, mcp: true, run_budget: 500, automation: true, max_credits: 200 } };
        const copy = copyOf(model, { models: [], connectors: [] });
        expect(copy).toMatchObject({ template_id: '', copy_of: 'm1', name: 'Lecteur de brief', instructions: 'Lis le brief.', model: 'claude-sonnet-5-5',
            tools: ['read_work'], gestures: ['folder_notify'], connectors: ['outlook'], mcp: true, run_budget: 500, automation: true, max_credits: 200 });
        expect(copy.portia_access).toMatchObject({ folders: 'read', media: 'write' });
        expect(bodyOf(copy)).toMatchObject({ template_id: '', copy_of: 'm1', model: 'claude-sonnet-5-5', tools: ['read_work'] });
        // Without a base, a new Agent opens on the first model, copied.
        expect(draftOf(null, [model], { models: [] })).toMatchObject({ copy_of: 'm1', name: 'Lecteur de brief' });
        // Changing an Agent already made never sends it again.
        expect(bodyOf({ ...copy, id: 'a1', revision: 2 })).not.toHaveProperty('copy_of');
    });

    it('groups the actions by kind and says each in one sentence (14/11)', () => {
        const tools = ['generate_image', 'read_work', 'read_selected_document', 'mount_takes', 'something_new'].map((name) => ({ name }));
        expect(groupTools(tools).map((group) => [group.key, group.tools.map((tool) => tool.name)])).toEqual([
            ['documents', ['read_selected_document']], ['media', ['generate_image']], ['montage', ['mount_takes']], ['work', ['read_work']], ['other', ['something_new']],
        ]);
        expect(shortDescription('Agent Claude seulement : range dans la Bibliothèque une image. Puis le reste.')).toBe('range dans la Bibliothèque une image.');
    });

    it('reads what a link from the Processes chat asks for', () => {
        expect(asked('?agent=new&alone=1&name=Relecteur&usage=Relire%20le%20livrable')).toEqual({ name: 'Relecteur', usage: 'Relire le livrable', alone: true });
        expect(asked('?agent=new')).toEqual({ name: '', usage: '', alone: false });
        expect(asked('?agent=new&name=' + 'x'.repeat(300)).name).toHaveLength(120);
        expect(asked('?tab=team')).toBeNull();
        expect(asked('')).toBeNull();
    });

    it('says a refusal in plain words, whatever the code', () => {
        expect(refusal('agent_cap_reached')).not.toBe(refusal('agent_budget_required'));
        expect(refusal('something_else')).toBe(refusal(undefined));
    });
});

describe('making an Agent by talking (14/11, « Directement B »)', () => {
    const scratch = { models: [{ id: 'claude-sonnet-5-5' }] };

    it('lays a turn over the sheet and keeps what only the owner sets', () => {
        const draft = { ...sheetOf({ model: 'claude-sonnet-5-5', tools: [], connectors: ['outlook'] }), id: null, key: 'k', copy_of: '', name: 'Prospects',
            run_budget: 500, max_credits: 900, mcp: true, connector_actions: { outlook: ['OUTLOOK_SEND'] } };
        const next = mergeSketch(draft, { name: '', role: 'Commercial', tools: ['read_selected_document'], connectors: ['outlook'], automation: true }, scratch);
        expect(next.name).toBe('Prospects');
        expect(next.role).toBe('Commercial');
        expect(next.tools).toEqual(['read_selected_document']);
        expect(next.automation).toBe(true);
        expect([next.key, next.run_budget, next.max_credits, next.mcp]).toEqual(['k', 500, 900, true]);
        expect(next.connector_actions).toEqual({ outlook: ['OUTLOOK_SEND'] });
        expect(mergeSketch(null, { name: 'Neuf' }, scratch).model).toBe('claude-sonnet-5-5');
    });

    it('sends back what the sheet says, never its budgets', () => {
        expect(sheetOf(null)).toBeNull();
        expect(Object.keys(sheetOf({ name: 'A', run_budget: 5, connector_actions: {} }))).not.toContain('run_budget');
    });

    it('says the answers of the question card as one message', () => {
        const questions = { questions: [{ id: 'q1', question: 'Qui valide ?' }, { id: 'q2', question: 'Quand ?' }, { id: 'q3', question: 'Rien ?' }] };
        expect(answersText(questions, [{ selected: ['Moi'] }, { selected: [], other: 'Le lundi' }, { selected: [] }])).toBe('Qui valide ? Moi' + String.fromCharCode(10) + 'Quand ? Le lundi');
    });
});
