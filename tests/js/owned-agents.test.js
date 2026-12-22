import { describe, expect, it, vi } from 'vitest';

vi.mock('../../resources/assets/js/app/agent-api.js', () => ({ default: { get: vi.fn(), post: vi.fn() } }));
vi.mock('../../resources/assets/js/base/sidebar.js', () => ({ default: { hasPane: () => false, isOpen: () => false, open: vi.fn(), close: vi.fn() } }));
import api from '../../resources/assets/js/app/agent-api.js';
import sidebar from '../../resources/assets/js/base/sidebar.js';
import { CHAT_SHEET, actionTitle, agentSheetCard, agentSheetPane, asked, stepsOf, bodyOf, copyOf, draftOf, groupTools, left, loadFailure, refusal, shortDescription, takeChatSheet } from '../../resources/assets/js/app/owned-agents.js';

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

describe('making an Agent in the chat (14/11)', () => {
    const store = () => { const kept = {}; return { getItem: (k) => kept[k] ?? null, setItem: (k, v) => { kept[k] = String(v); }, removeItem: (k) => { delete kept[k]; } }; };

    it('reads the sheet the chat left once', () => {
        const storage = store();
        storage.setItem(CHAT_SHEET, JSON.stringify({ sheet: { name: 'Relances' }, back: '/app/chat/x' }));
        expect(takeChatSheet(storage)).toEqual({ sheet: { name: 'Relances' }, back: '/app/chat/x' });
        expect(takeChatSheet(storage)).toBeNull();
        storage.setItem(CHAT_SHEET, '{oops');
        expect(takeChatSheet(storage)).toBeNull();
    });

    it('shows on the card only a sheet the tool prepared', () => {
        expect(agentSheetCard({ result: '{"status":"prepared","sheet":{"name":"A"}}' }).sheet).toEqual({ name: 'A' });
        expect(agentSheetCard({ result: 'How to write the sheet…' }).sheet).toBeNull();
        expect(agentSheetCard({ result: '{"status":"unavailable"}' }).reason).not.toBe('');
    });

    it('makes the Agent from the pane with the owner limit', async () => {
        const pane = agentSheetPane();
        pane.scratch = { models: [{ id: 'claude-sonnet-5-5', label: 'Claude', tools: [{ name: 'read_selected_document', label: 'Lire' }] }], connectors: [] };
        pane.loaded = true;
        pane.sheet = { name: 'Relances', role: 'Suivi', instructions: '1. Lister.', model: 'claude-sonnet-5-5', tools: ['read_selected_document'], automation: true };
        await pane.prepare();
        expect(pane.actions.map((tool) => tool.label)).toEqual(['Lire']);
        expect(pane.level('library').icon).toBe('ti-circle-check');
        expect(pane.budgetMissing).toBe(true);
        // « 300 par passage », said in the chat, is on the sheet already (audit 22/12).
        pane.sheet.run_budget = 300;
        await pane.prepare();
        expect([pane.draft.run_budget, pane.budgetMissing]).toEqual([300, false]);
        delete pane.sheet.run_budget;
        await pane.prepare();
        await pane.make();
        expect(api.post).not.toHaveBeenCalled();

        pane.draft.run_budget = '1500';
        api.post.mockResolvedValueOnce({ data: { agents: [{ id: 'a1', name: 'Relances' }] } });
        await pane.make();
        const body = api.post.mock.calls[0][1];
        expect([body.run_budget, body.automation]).toEqual([1500, { enabled: true, max_credits: 1500 }]);
        expect(pane.made).toEqual({ id: 'a1', name: 'Relances' });
    });

    it('lists the job as numbered steps', () => {
        expect(stepsOf(['1. **Lister** les devis.', 'Note libre', '2) Relancer.', '- Puce'].join(String.fromCharCode(10)))).toEqual([
            { n: '1', text: 'Lister les devis.' }, { n: null, text: 'Note libre' }, { n: '2', text: 'Relancer.' }, { n: null, text: 'Puce' },
        ]);
    });

    it('does not offer again an Agent already made from the sheet', async () => {
        const pane = agentSheetPane();
        pane.scratch = { models: [{ id: 'm', label: 'M', tools: [] }], connectors: [] };
        pane.agents = [{ id: 'a1', name: 'Relanceur de devis' }];
        pane.loaded = true;
        await pane.offer({ name: 'relanceur de devis ' }, 'call-1');
        expect(sidebar.open).not.toHaveBeenCalled();
        pane.sheet = { name: 'Relanceur de devis' };
        await pane.prepare();
        expect(pane.made).toEqual({ id: 'a1', name: 'Relanceur de devis', already: true });
    });
});

describe('the Agent sheet, in words (17/11)', () => {
    it('titles a connector action by its description, else its code in words', () => {
        expect(actionTitle({ slug: 'GMAIL_SEND_EMAIL', description: 'Sends an email.' }, 'gmail')).toBe('Sends an email.');
        expect(actionTitle({ slug: 'GMAIL_SEND_EMAIL', description: '' }, 'gmail')).toBe('Send email');
        expect(actionTitle({ slug: 'OUTLOOK_LIST', description: '' }, 'gmail')).toBe('Outlook list');
    });

    it('tells a refusal from a network failure when the page loads', () => {
        expect(loadFailure({ response: { status: 403, data: { code: 'workspace_owner_required' } } })).toBe('owner');
        expect(loadFailure({ response: { status: 500 } })).toBe('network');
        expect(loadFailure(new Error('Network Error'))).toBe('network');
    });
});
