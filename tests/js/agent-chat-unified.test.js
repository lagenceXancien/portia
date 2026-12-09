import { readFileSync } from 'node:fs';
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';

const mocks = vi.hoisted(() => ({ data: vi.fn(), post: vi.fn(), get: vi.fn(), store: vi.fn() }));
vi.mock('alpinejs', () => ({ default: { data: mocks.data, store: mocks.store } }));
vi.mock('../../resources/assets/js/app/api.js', () => ({ default: { post: mocks.post, get: mocks.get } }));
vi.mock('../../resources/assets/js/app/api', () => ({ default: { post: mocks.post, get: mocks.get } }));
vi.mock('../../resources/assets/js/base/translate', () => ({ __: text => text, p__: (_ctx, text) => text }));

import { agentThread } from '../../resources/assets/js/app/agent-thread.js';
import * as agentMessage from '../../resources/assets/js/app/agent-message.js';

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
        it('removes nested box chrome, internal brief leak, MCP line, plug icon, stopwatch and robotic closing from agent-call.twig', () => {
            const tpl = readTemplate('snippets/chat/agent-call.twig');

            expect(tpl).not.toContain('p-3.5 rounded-2xl border bg-main border-line');
            expect(tpl).not.toContain('My brief for :name');
            expect(tpl).not.toContain(':name is on it');
            expect(tpl).not.toContain('Uses: :names');
            expect(tpl).not.toContain('ti-plug-connected');
            expect(tpl).not.toContain('elapsedLabel()');
            expect(tpl).not.toContain('That’s done: :name has finished');
            expect(tpl).toContain('focusAgentThread(');
            expect(tpl).toContain("'@' + agentName");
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

        it('opens focused Agent detail in the existing right side pane in plain language', () => {
            const tpl = readTemplate('snippets/chat/side-panel.twig');

            expect(tpl).toContain('agentStepsOf(');
            expect(tpl).toContain('agentBudgetOf(');
            expect(tpl).toContain("p__('label', 'Request')");
            expect(tpl).not.toContain('ti-plug-connected');
        });

        it('hides empty work-actions container so completed Agent turns have no phantom vertical gap', () => {
            const view = threadController();
            view.mission = { execution_status: 'succeeded', cleanup_status: 'retained', can_steer: true, artifacts: [] };
            expect(view.hasVisibleActions({ suppressStoppedReason: true, shareInMenu: true, hasContent: true })).toBe(false);

            view.error = 'Erreur réseau';
            expect(view.hasVisibleActions({ suppressStoppedReason: true, shareInMenu: true, hasContent: true })).toBe(true);
        });
    });
});
