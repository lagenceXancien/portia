import { readFileSync } from 'node:fs';
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';

const mocks = vi.hoisted(() => ({ data: vi.fn(), post: vi.fn(), get: vi.fn(), store: vi.fn() }));
vi.mock('alpinejs', () => ({ default: { data: mocks.data, store: mocks.store } }));
vi.mock('../../resources/assets/js/app/api.js', () => ({ default: { post: mocks.post, get: mocks.get } }));
vi.mock('../../resources/assets/js/app/api', () => ({ default: { post: mocks.post, get: mocks.get } }));
vi.mock('../../resources/assets/js/base/translate', () => ({ __: text => text, p__: (_ctx, text) => text, noop__: text => text }));
vi.mock('../../resources/assets/js/base/toast', () => ({ toast: { success() {}, error() {} } }));

import { agentThread } from '../../resources/assets/js/app/agent-thread.js';
import * as agentMessage from '../../resources/assets/js/app/agent-message.js';
import { operationFields } from '../../resources/assets/js/app/agent-operations.js';

const readTemplate = (rel) => readFileSync(new URL(`../../resources/views/${rel}`, import.meta.url), 'utf8');

function threadController() {
    agentThread();
    return mocks.data.mock.calls.findLast(([name]) => name === 'agentThread')[1]();
}

describe('UX PR 1 — Unified WhatsApp-style Chat & Agents', () => {
    beforeEach(() => {
        mocks.data.mockClear();
        mocks.get.mockReset();
        mocks.post.mockReset();
        mocks.store.mockReset();
        vi.stubGlobal('window', { dispatchEvent() {}, addEventListener() {}, removeEventListener() {} });
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    describe('normalizeMessageGroups (no double Réflexion)', () => {
        it('merges adjacent activity groups created when call_agent is moved after intro text', () => {
            expect(typeof agentMessage.normalizeMessageGroups).toBe('function');
            const groups = [
                { type: 'activity', parts: [{ type: 'reasoning', text: 'Analyse de la demande.' }] },
                { type: 'activity', parts: [{ type: 'reasoning', text: 'Je confie au spécialiste.' }] },
                { type: 'text', content: 'Je confie votre étude à Analyste marché.' },
                { type: 'agent_call', part: { name: 'call_agent' }, steps: [], answer: [] },
            ];

            const normalized = agentMessage.normalizeMessageGroups(groups, false);
            expect(normalized.map(g => g.type)).toEqual(['activity', 'text', 'agent_call']);
            expect(normalized[0].parts).toHaveLength(2);
        });

        it('drops empty reasoning activity groups once finished, keeping active ones while processing', () => {
            const groups = [
                { type: 'activity', parts: [{ type: 'reasoning', text: '   ' }] },
                { type: 'text', content: 'Bonjour.' },
            ];

            expect(agentMessage.normalizeMessageGroups(groups, false).map(g => g.type)).toEqual(['text']);
            expect(agentMessage.normalizeMessageGroups(groups, true).map(g => g.type)).toEqual(['activity', 'text']);
        });
    });

    describe('linkAgentMentions (@AgentName clickable in Chat prose)', () => {
        it('links the called Agent name as a clickable @mention without breaking markdown links', () => {
            expect(typeof agentMessage.linkAgentMentions).toBe('function');
            const message = {
                parts: [
                    { name: 'call_agent', params: { agent_id: 'a-1' }, result: JSON.stringify({ status: 'started', agent: 'Analyste marché', mission_id: 'm-1' }) },
                ],
            };

            expect(agentMessage.linkAgentMentions('Je confie votre étude à Analyste marché, il prend le relais.', message))
                .toBe('Je confie votre étude à [@Analyste marché](#open:agent), il prend le relais.');

            expect(agentMessage.linkAgentMentions('Je passe la main à @Analyste marché.', message))
                .toBe('Je passe la main à [@Analyste marché](#open:agent).');

            expect(agentMessage.linkAgentMentions('Voir [Analyste marché](https://example.test) ici.', message))
                .toBe('Voir [Analyste marché](https://example.test) ici.');
        });
    });

    describe('accurate elapsed time & clean live activity (no 38356:03 timer)', () => {
        it('measures from attempt_started_at minus waited_seconds and corrects client/server clock skew', () => {
            const view = threadController();
            const clientNow = Math.floor(Date.now() / 1000);
            const serverNow = clientNow - 26 * 86400; // 26 days behind client clock

            view.clockOffset = clientNow - serverNow;
            view.mission = {
                execution_status: 'running',
                provider_session_ready: true,
                created_at: serverNow - 86400, // older mission resumed later
                attempt_started_at: serverNow - 95,
                waited_seconds: 20,
                server_now: serverNow,
            };

            view.tick();
            expect(view.elapsed).toBe(75);
            expect(view.elapsedLabel()).toBe('01:15');
            clearInterval(view.clock);
        });

        it('formats durations over an hour as hours and minutes instead of huge minute counts', () => {
            const view = threadController();
            view.elapsed = 3905;
            expect(view.elapsedLabel()).toBe('1 h 05 min');
        });

        it('stops ticking while waiting on the user', () => {
            const view = threadController();
            view.mission = {
                execution_status: 'waiting_user',
                created_at: Math.floor(Date.now() / 1000) - 30,
            };
            view.tick();
            expect(view.clock).toBeNull();
        });

        it('does not keep displaying ask_user as live activity after questions were answered', () => {
            const view = threadController();
            view.mission = {
                execution_status: 'running',
                provider_session_ready: true,
                operations: [{ id: 'op-1', name: 'ask_user', status: 'done' }],
            };
            view.history = [
                { id: 'a-1', role: 'action', status: 'in_progress', text: 'Poser une question', tool: { name: 'ask_user', label: 'Poser une question' } },
            ];
            expect(view.currentAction()).toBeNull();
        });
    });

    describe('WhatsApp-style & Claude-readability template contracts', () => {
        it('removes nested box chrome, internal brief leak, MCP line, plug icon, stopwatch, isolated Stop and robotic closing from agent-call.twig', () => {
            const tpl = readTemplate('snippets/chat/agent-call.twig');

            expect(tpl).not.toContain('p-3.5 rounded-2xl border bg-main border-line');
            expect(tpl).not.toContain('My brief for :name');
            expect(tpl).not.toContain(':name is on it');
            expect(tpl).not.toContain('Uses: :names');
            expect(tpl).not.toContain('ti-plug-connected');
            expect(tpl).not.toContain('elapsedLabel()');
            expect(tpl).not.toContain('That’s done: :name has finished');
            expect(tpl).not.toContain('confirmStop(');
            // Peer WhatsApp participant geometry aligned flush with user & Chat messages.
            expect(tpl).toContain('-ms-8');
            expect(tpl).toContain('focusAgentThread(');
            expect(tpl).toContain('x-text="agentName"');
        });

        it('wires unified Stop control in composer.twig for both Chat and active Agent work', () => {
            const tpl = readTemplate('snippets/chat/composer.twig');

            expect(tpl).toContain('composerShowsStop ? stopActiveWork() : submit()');
        });

        it('keeps direct agent-steps.twig calm, collapsible, and free of plug icons or inline raw shell commands', () => {
            const tpl = readTemplate('snippets/chat/agent-steps.twig');

            expect(tpl).not.toContain('ti-plug-connected');
            expect(tpl).not.toContain('x-text="step.command"');
            expect(tpl).toContain('expanded');
        });

        it('folds answered native questions identically to Agent questions in cards/questions.twig', () => {
            const tpl = readTemplate('snippets/cards/questions.twig');

            expect(tpl).toContain("{{ __('Questions') }}");
            expect(tpl).toContain('expanded');
        });

        it('provides a recovery link when Agent questions are dismissed and a single Resume button on failure', () => {
            const reqTpl = readTemplate('snippets/chat/message-requests.twig');
            const actTpl = readTemplate('snippets/chat/message-work-actions.twig');

            expect(reqTpl).toContain('agent-questions-dismissed');
            expect(reqTpl).toContain('reopen the questions');
            expect(actTpl).not.toContain('Resume with a note');
        });

        it('renders Agent approval cards with Claude-like structure, localized labels, collapsible Markdown preview, and hides follow-ups while Agent work is active', async () => {
            const reqTpl = readTemplate('snippets/chat/message-requests.twig');
            const followUpsTpl = readTemplate('snippets/chat/follow-ups.twig');
            const msgTpl = readTemplate('snippets/cards/message.twig');

            expect(reqTpl).toContain('data-testid="agent-approval-card"');
            expect(reqTpl).toContain('data-testid="approval-field-preview"');
            expect(reqTpl).toContain('data-testid="approval-field-toggle"');
            expect(reqTpl).toContain('<x-markdown');
            expect(reqTpl).toContain('menu menu-tr');
            expect(followUpsTpl).toContain('hasPendingAgentWork(');
            expect(msgTpl).toContain('hasPendingAgentWork(');

            const { operationFields } = await import('../../resources/assets/js/app/agent-operations.js');
            const longDoc = '## 1. Synthèse\n\n- **Prospect :** Atelier Nordique\n- Budget : 45 k€\n\n' + 'Détail de la recommandation stratégique. '.repeat(12);
            const fields = operationFields({
                name: 'save_document',
                arguments: { content: longDoc, title: 'Recommandation et budget Atelier Nordique', work_folder: 'Atelier Nordique' },
            });

            expect(fields.map(f => f.key)).toEqual(['Title', 'Folder', 'Content']);
            expect(fields[0]).toMatchObject({ long: false, markdown: false, collapsible: false });
            expect(fields[1]).toMatchObject({ long: false, markdown: false, collapsible: false });
            expect(fields[2]).toMatchObject({ long: true, markdown: true, collapsible: true });
        });

        it('never duplicates projected agent files when an embedded message object is re-attached', () => {
            const view = threadController();
            view.refresh = vi.fn();
            const firstMsg = { id: 'm-1', parts: [{ type: 'text', text: 'OK' }], files: [], agent: { state: 'running', mission_id: 'mis-1', embedded: true } };
            view.attach(firstMsg, 'conv-1');
            view.mission = { execution_status: 'succeeded', artifacts: [{ id: 'a1', path: 'doc.md', url: '/files/1', version: 1 }] };
            view.projectMessage();
            expect(firstMsg.files).toHaveLength(1);

            const clonedMsg = { ...firstMsg, parts: [...firstMsg.parts], files: [...firstMsg.files] };
            view.attach(clonedMsg, 'conv-1');
            view.projectMessage();
            expect(clonedMsg.files).toHaveLength(1);
        });

        it('opens dedicated plain-language Agent detail in the existing right side pane with null-safe access and zero internal prompt leak', () => {
            const tpl = readTemplate('snippets/chat/side-panel.twig');

            expect(tpl).toContain('!isAgentFocused');
            expect(tpl).toContain('clearAgentFocus()');
            expect(tpl).toContain('agentStepsOf(');
            expect(tpl).toContain('agentBudgetOf(');
            expect(tpl).toContain('avatar-sm');
            expect(tpl).not.toContain('followView().');
            expect(tpl).not.toContain("p__('label', 'Request')");
            expect(tpl).not.toContain('ti-plug-connected');
        });

        it('removes horizontal margin on inline #open links so punctuation sits flush without a gap', () => {
            const css = readFileSync(new URL('../../resources/assets/css/input.css', import.meta.url), 'utf8');
            const openBlock = css.slice(css.indexOf('x-markdown a[href^="#open:"]'), css.indexOf('/* ---- Avatawork'));

            expect(openBlock).not.toContain('mx-0.5');
            expect(openBlock).toContain('&[href="#open:agent"]');
        });

        it('hides empty work-actions container so completed Agent turns have no phantom vertical gap', () => {
            const view = threadController();
            view.mission = { execution_status: 'succeeded', cleanup_status: 'retained', can_steer: true, artifacts: [] };
            expect(view.hasVisibleActions({ suppressStoppedReason: true, shareInMenu: true, hasContent: true })).toBe(false);

            view.error = 'Erreur réseau';
            expect(view.hasVisibleActions({ suppressStoppedReason: true, shareInMenu: true, hasContent: true })).toBe(true);
        });

        it('labels permanently refused reconciliation missions as Did not finish and avoids raw 3rd-person meta-prompt titles in agents-waiting.js', async () => {
            const { agentsWaitingView } = await import('../../resources/assets/js/app/agents-waiting.js');
            agentsWaitingView();
            const factory = mocks.data.mock.calls.findLast(([name]) => name === 'agentsAtWork')[1];
            const list = factory();

            const refused = { id: 'm1', status: 'reconciliation', error: 'anthropic_http_400', agent_label: 'Analyste marché', prompt: 'L’utilisateur souhaite réaliser une étude.' };
            expect(list.state(refused)).toBe('Did not finish');
            expect(list.title(refused)).toBe('Analyste marché');

            const normal = { id: 'm2', status: 'running', agent_label: 'Nouveau prospect', prompt: 'Dans Outlook, crée un dossier.' };
            expect(list.title(normal)).toBe('Dans Outlook, crée un dossier.');
            expect(list.creditsText({ charged_credits: 0, credit_cap: 0 })).toContain('credits');

            // This conversation's process first, then what waits for an answer, then the rest; the late ones lead (22/12).
            list.todo = [
                { id: 'later', due_at: 200, metadata: {} }, { id: 'none', metadata: {} }, { id: 'late', due_at: 100, metadata: {} },
                { id: 'pick', metadata: { process_run: 'r2', process_node: 'n', process_kind: 'approval' } },
                { id: 'step', metadata: { process_run: 'r1', process_node: 'n', process_kind: 'task' } },
            ];
            const ids = group => list.tasksOf(group, ['r1']).map(task => task.id);
            expect([ids('here'), ids('yours'), ids('todo')]).toEqual([['step'], ['pick'], ['late', 'later', 'none']]);
        });
    });
});

describe('what an approval bears on (18/12)', () => {
  it('names the document first, when the server found one in the address', () => {
    const rows = operationFields({ arguments: { folder: '3. Budget' }, context: { subject: 'devis-baobab.md' } });
    expect(rows[0].value).toBe('devis-baobab.md');
    expect(rows.some((row) => row.value === '3. Budget')).toBe(true);
  });
});
