// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';

const fill = (text, values = {}) => Object.entries(values).reduce((out, [key, value]) => out.replace(key, value), text);
vi.mock('../../resources/assets/js/base/translate.js', () => ({ __: (text, values) => fill(text, values), p__: (context, text, values) => fill(text, values) }));
vi.mock('../../resources/assets/js/base/sidebar.js', () => ({ default: { isOpen: () => false, hasPane: () => true, open() {}, close() {} } }));
vi.mock('../../resources/assets/js/base/panel-resize.js', () => ({ resizablePanel() {} }));
const server = vi.hoisted(() => ({ calls: [], answers: {} }));
vi.mock('../../resources/assets/js/app/agent-api.js', () => ({ default: {
    get: async () => ({ data: { data: [] } }),
    post: async (url, body) => {
        server.calls.push([url, body]);
        const answer = server.answers[url];
        return { data: typeof answer === 'function' ? await answer(body) : answer || {} };
    },
} }));

import { agentTag, processSheetPane, withStep } from '../../resources/assets/js/app/process-sheet.js';

const RELIRE = '[Agent : Relire ; agent : Lecteur ; consigne : « Relis ; puis dis. »]';
const sheet = () => ({ name: 'P', text: `[Processus : P]\n${RELIRE}`, process_id: null, savoir_faire: null, notes: [],
    steps: [{ type: 'agent', label: 'Relire', who: 'Lecteur', tag: RELIRE }],
    new_agents: [{ name: 'Lecteur', connectors: [], connector_actions: {}, mcp: { accepts: false } }] });
const CHECK = '/missions/process-sheet/check';
const MADE = '/missions/process-sheet/made';
const settle = () => new Promise((done) => setTimeout(done));

// Plan « 4 correctifs », lots B2, C1 and C2 (28/12): the pane reads the sheet with the server as it opens and changes.
describe('the sheet checked for this person', () => {
    beforeEach(() => {
        sessionStorage.clear();
        server.calls = [];
        server.answers = { [CHECK]: ({ sheet: asked }) => ({ sheet: asked, may_make_agents: true, steps: [], agents: [], new_agents: [], apps: [], servers: [], problems: ['x'] }) };
    });
    const opened = async (given = sheet()) => { const pane = processSheetPane(); pane.show(given); await settle(); return pane; };

    it('gives a step to another Agent and no longer makes the one nobody asks for', async () => {
        const pane = await opened();
        await pane.chooseAgent(0, 'Assistant');

        expect(pane.sheet.text).toContain('[Agent : Relire ; agent : Assistant ; consigne : « Relis ; puis dis. »]');
        expect(pane.sheet.new_agents).toEqual([]);
        expect(server.calls.at(-1)[0]).toBe(CHECK);
    });

    it('writes the step asked for, even beside a step with the very same tag', () => {
        const twice = { ...sheet(), text: `${RELIRE}\n${RELIRE}`, steps: [sheet().steps[0], sheet().steps[0]] };
        const changed = withStep(twice, 1, { who: 'B', tag: agentTag(RELIRE, 'B') });

        expect(changed.text.split('\n')[0]).toBe(RELIRE);
        expect(changed.text.split('\n')[1]).toContain('agent : B');
        expect(changed.steps.map((step) => step.who)).toEqual(['Lecteur', 'B']);
    });

    it('sends the applications chosen for a new Agent, and forgets the actions of one taken away', async () => {
        const pane = await opened();
        await pane.addApp(0, 'outlook');
        await pane.toggleAction(0, 'outlook', 'OUTLOOK_SEARCH', true);
        await pane.make();
        const sent = server.calls.find(([url]) => url === '/missions/process-sheet')[1].sheet.new_agents[0];
        expect([sent.connectors, sent.connector_actions]).toEqual([['outlook'], { outlook: ['OUTLOOK_SEARCH'] }]);

        await pane.removeApp(0, 'outlook');
        expect([pane.sheet.new_agents[0].connectors, pane.sheet.new_agents[0].connector_actions]).toEqual([[], {}]);
    });

    it('finds the changes again after a reload, and starts over for another sheet', async () => {
        await (await opened()).addApp(0, 'outlook');

        expect((await opened()).sheet.new_agents[0].connectors).toEqual(['outlook']);
        // The same text with other settings is another sheet.
        const other = { ...sheet(), new_agents: [{ ...sheet().new_agents[0], connectors: ['gmail'] }] };
        expect((await opened(other)).sheet.new_agents[0].connectors).toEqual(['gmail']);
    });

    it('shows what was already made, whatever the check would say', async () => {
        server.answers[MADE] = { made: { process: { id: 'p1', name: 'P' }, agents: [], savoir_faire: null } };
        const pane = await opened();

        expect(pane.made.process.id).toBe('p1');
        expect(server.calls.map(([url]) => url)).not.toContain(CHECK);
    });

    it('keeps the last change when an earlier check answers after it', async () => {
        const pane = await opened();
        const waiting = [];
        server.answers[CHECK] = ({ sheet: asked }) => new Promise((done) => waiting.push(() => done({ sheet: asked, problems: [], steps: [], agents: [] })));
        const first = pane.addApp(0, 'outlook');
        const second = pane.addApp(0, 'gmail');
        waiting[1](); await second;
        waiting[0](); await first;

        expect(pane.sheet.new_agents[0].connectors).toEqual(['outlook', 'gmail']);
    });

    it('keeps what was typed when making it is refused', async () => {
        const pane = await opened();
        await pane.addApp(0, 'outlook');
        server.answers['/missions/process-sheet'] = () => { throw { response: { data: { message: 'Not any more.' } } }; };
        await pane.make();

        expect([pane.error, pane.saving, pane.sheet.new_agents[0].connectors]).toEqual(['Not any more.', false, ['outlook']]);
    });
});

// Lot D2 (28/12): the sheet is tried before anything of it is made.
describe('the sheet simulated', () => {
    const TRY = '/processes/dry-run-preview';
    const step = (node, end, ends = ['yes', 'no']) => ({ node, label: node, end, ends: ends.map((one) => ({ end: one, label: one })), sends: [], reads: [], gives: [] });
    beforeEach(() => {
        sessionStorage.clear();
        server.calls = [];
        server.answers = {
            [CHECK]: ({ sheet: asked }) => ({ sheet: asked, may_make_agents: true, steps: [], agents: [], new_agents: [], apps: [], servers: [], problems: [] }),
            [TRY]: ({ ends }) => ({
                cases: [...(ends ? [{ name: 'chosen', state: 'done', steps: [step('a', 'yes'), step('b', ends.b?.[0] || 'no')] }] : []),
                    { name: 'success', state: 'done', steps: [step('a', 'yes'), step('b', 'yes')] }, { name: 'refusal', state: 'blocked', steps: [step('a', 'no')] }],
                data: [{ name: 'Client', example: 'X', options: [] }], then: '',
                ways: [{ node: 'a', port: 'yes', end: 'yes', followed: true }, { node: 'b', port: 'failed', end: 'failed', followed: false }],
            }),
        };
    });
    const tried = async () => { const pane = processSheetPane(); pane.show(sheet()); await settle(); await pane.simulate(); return pane; };

    it('makes nothing, shows its cases and the ways none of them took', async () => {
        const pane = await tried();

        expect(server.calls.filter(([url]) => url === '/missions/process-sheet')).toEqual([]);
        expect(pane.made).toBeNull();
        expect(pane.trialCase().name).toBe('success');
        expect(pane.untriedWays().map((way) => way.node)).toEqual(['b']);
        expect(pane.isTrialOld()).toBe(false);
    });

    it('says its result is old once the sheet or an example has changed', async () => {
        const pane = await tried();
        pane.examples.Client = '';
        expect(pane.isTrialOld()).toBe(true);
        await pane.simulateAgain();
        expect([pane.isTrialOld(), server.calls.at(-1)[1].values]).toEqual([false, { Client: '' }]);

        await pane.chooseAgent(0, 'Assistant');
        expect(pane.isTrialOld()).toBe(true);
    });

    it('changes how one step ends, and keeps what came before it', async () => {
        const pane = await tried();
        await pane.endStep(1, 'no');

        expect(server.calls.at(-1)[1]).toMatchObject({ ends: { a: ['yes'], b: ['no'] }, from: 'success' });
        expect(pane.trialCase().name).toBe('chosen');
        await pane.tryWay(pane.untriedWays()[0]);
        expect(server.calls.at(-1)[1].ends).toEqual({ b: ['failed'] });
        await pane.simulateAgain();
        expect(pane.trialCase().name).toBe('success');
    });

    it('says why a step stopped, and forgets the trial with another sheet', async () => {
        const pane = await tried();
        expect(pane.trialStop({ reason: 'loop_limit', why: '' })).toBe('This step came back too many times.');
        expect(pane.trialStop({ reason: '', why: '' })).toBe('');
        expect(pane.trialRead({ name: 'Réf', value: null, step: 'Lire' })).toBe('Réf = missing, given by “Lire”');

        pane.show({ ...sheet(), text: '[Processus : Autre]' });
        expect(pane.simulation).toBeNull();
    });

    it('tells the reason when the sheet cannot be tried', async () => {
        const pane = processSheetPane();
        pane.show(sheet());
        await settle();
        server.answers[TRY] = () => { throw { response: { data: { message: 'Champ inconnu' } } }; };
        await pane.simulate();
        expect([pane.simulation, pane.simulationError, pane.simulating]).toEqual([null, 'Champ inconnu', false]);
    });
});
