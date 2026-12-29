// @vitest-environment jsdom

import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), confirm: vi.fn() }));

vi.mock('../../resources/assets/js/app/api', () => ({ default: { get: mocks.get, post: mocks.post } }));
vi.mock('../../resources/assets/js/base/toast', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock('../../resources/assets/js/base/confirm', () => ({ confirmWindow: mocks.confirm }));
vi.mock('../../resources/assets/js/base/translate', () => ({ __: (text, vars) => Object.entries(vars || {}).reduce((acc, [k, v]) => acc.replaceAll(k, String(v)), text), p__: (_ctx, text) => text }));

import * as processRuns from '../../resources/assets/js/app/process-runs.js';
import * as agentMessage from '../../resources/assets/js/app/agent-message.js';

const readTemplate = (rel) => readFileSync(resolve(process.cwd(), 'resources/views', rel), 'utf8');

const branchedRun = {
  id: 'run-44',
  status: 'active',
  name: 'Introduction d’un nouveau prospect',
  folder_id: 'folder-1',
  launcher_id: 'yves',
  started_at: 1733700000,
  answers: [],
  asked: [],
  nodes: [
    { id: 'start', type: 'start' },
    { id: 'brief', type: 'task', label: 'Lire le brief', config: { phase: 'Cadrage' } },
    { id: 'check_fit', type: 'if', label: 'Prospect qualifié ?', config: { phase: 'Cadrage' } },
    { id: 'reject_mail', type: 'task', label: 'Envoyer un refus poli', config: { phase: 'Clôture refus' } },
    { id: 'proposal', type: 'agent', label: 'Rédiger la recommandation', config: { phase: 'Proposition' } },
    { id: 'fallback_human', type: 'task', label: 'Reprendre à la main', config: { phase: 'Proposition' } },
    { id: 'validate', type: 'approval', label: 'Valider la recommandation', config: { phase: 'Proposition' } },
    { id: 'present', type: 'present', label: 'Présenter au client', config: { phase: 'Présentation' } },
    { id: 'end', type: 'end' },
  ],
  edges: [
    { from: 'start', to: 'brief', port: 'next' },
    { from: 'brief', to: 'check_fit', port: 'next' },
    { from: 'check_fit', to: 'proposal', port: 'yes' },
    { from: 'check_fit', to: 'reject_mail', port: 'no' },
    { from: 'reject_mail', to: 'end', port: 'next' },
    { from: 'proposal', to: 'validate', port: 'next' },
    { from: 'proposal', to: 'fallback_human', port: 'failed' },
    { from: 'fallback_human', to: 'validate', port: 'next' },
    { from: 'validate', to: 'present', port: 'yes' },
    { from: 'validate', to: 'proposal', port: 'no' },
    { from: 'present', to: 'end', port: 'next' },
  ],
  steps: {
    brief: { status: 'done', port: 'next' },
    check_fit: { status: 'done', port: 'yes' },
    proposal: { status: 'done', port: 'next' },
    validate: { status: 'active', assignee: 'yves', assignee_name: 'Yves Sieni', task_id: 't-val' },
  },
};

describe('UX PR 2 — Unified Process in Chat & Dedicated Side Pane', () => {
  beforeEach(() => {
    mocks.get.mockReset().mockResolvedValue({ data: { runs: [branchedRun], me: 'yves', agents: [] } });
    mocks.post.mockReset().mockResolvedValue({ data: {} });
  });

  describe('reachableNodeIds, runPhases, and accurate on-path progress', () => {
    it('excludes untaken decision branches and untriggered failure fallbacks from reachable steps and progress', () => {
      expect(typeof processRuns.reachableNodeIds).toBe('function');
      expect(typeof processRuns.runPhases).toBe('function');

      const reachable = processRuns.reachableNodeIds(branchedRun);
      expect(reachable.has('brief')).toBe(true);
      expect(reachable.has('check_fit')).toBe(true);
      expect(reachable.has('proposal')).toBe(true);
      expect(reachable.has('validate')).toBe(true);
      expect(reachable.has('present')).toBe(true);
      // Untaken "no" branch and untriggered "failed" branch stay off-path.
      expect(reachable.has('reject_mail')).toBe(false);
      expect(reachable.has('fallback_human')).toBe(false);

      const card = processRuns.workflowCard({
        result: JSON.stringify({ status: 'launched', run: { id: 'run-44', folder_id: 'folder-1', name: branchedRun.name } }),
      });
      const items = card.steps(branchedRun);
      const progress = card.progress(branchedRun);

      // 5 on-path steps: brief, check_fit, proposal (done=3) + validate (active) + present (todo).
      expect(progress.done).toBe(3);
      expect(progress.total).toBe(5);
      expect(progress.percent).toBe(60);

      const grouped = processRuns.runPhases(items, branchedRun);
      expect(grouped.hiddenCount).toBe(2);
      expect(grouped.offPath.map((i) => i.node.id).sort()).toEqual(['fallback_human', 'reject_mail']);
      expect(grouped.phases.map((p) => p.title)).toEqual(['Cadrage', 'Proposition', 'Présentation']);
      // Completed and future phases start collapsed; active phase starts open.
      expect(grouped.phases[0].status).toBe('done');
      expect(grouped.phases[0].defaultOpen).toBe(false);
      expect(grouped.phases[1].status).toBe('active');
      expect(grouped.phases[1].defaultOpen).toBe(true);
      expect(grouped.phases[2].status).toBe('todo');
      expect(grouped.phases[2].defaultOpen).toBe(false);
    });

    it('reaches 100% on completion even when untaken branches exist', () => {
      const finished = {
        ...branchedRun,
        status: 'done',
        steps: {
          brief: { status: 'done', port: 'next' },
          check_fit: { status: 'done', port: 'yes' },
          proposal: { status: 'done', port: 'next' },
          validate: { status: 'done', port: 'yes' },
          present: { status: 'done', port: 'next' },
        },
      };
      const card = processRuns.workflowCard({ result: JSON.stringify({ status: 'launched', run: { id: 'run-44', folder_id: 'folder-1' } }) });
      const progress = card.progress(finished);

      expect(progress.done).toBe(5);
      expect(progress.total).toBe(5);
      expect(progress.percent).toBe(100);
    });

    it('brings the failed fallback branch on-path if the step actually takes port failed', () => {
      const recovered = {
        ...branchedRun,
        steps: {
          brief: { status: 'done', port: 'next' },
          check_fit: { status: 'done', port: 'yes' },
          proposal: { status: 'done', port: 'failed', reason: 'agent_failed' },
          fallback_human: { status: 'active', assignee: 'yves' },
        },
      };
      const reachable = processRuns.reachableNodeIds(recovered);
      expect(reachable.has('fallback_human')).toBe(true);
      expect(reachable.has('reject_mail')).toBe(false);
    });

    it('orders convergence diamonds chronologically along live edges (e.g. Brief déjà reçu = Non -> Envoyer le mail -> Le brief -> Lire le brief -> Complet ?)', () => {
      const diamondRun = {
        id: 'run-diamond',
        status: 'active',
        name: 'Introduction d’un nouveau prospect',
        nodes: [
          { id: 'start', type: 'start' },
          { id: 's0', type: 'task', label: 'Écouter le besoin', config: { phase: '1. Accueillir' } },
          { id: 's1', type: 'folder', label: 'Ouvrir le dossier', config: { phase: '1. Accueillir' } },
          { id: 's2', type: 'if', label: 'Brief déjà reçu = oui', config: { phase: '1. Accueillir' } },
          { id: 's3', type: 'task', label: 'Envoyer le mail', config: { phase: '1. Accueillir' } },
          { id: 's4', type: 'document', label: 'Le brief du prospect', config: { phase: '1. Accueillir' } },
          { id: 's5', type: 'agent', label: 'Lire le brief', config: { phase: '1. Accueillir' } },
          { id: 's6', type: 'choice', label: 'Le brief est-il complet ?', config: { phase: '1. Accueillir' } },
          { id: 'end', type: 'end' },
        ],
        edges: [
          { from: 'start', to: 's0', port: 'next' },
          { from: 's0', to: 's1', port: 'next' },
          { from: 's1', to: 's2', port: 'next' },
          // Note: "yes" edge listed FIRST in template (as in the real process), converging at s5.
          { from: 's2', to: 's5', port: 'yes' },
          { from: 's2', to: 's3', port: 'no' },
          { from: 's3', to: 's4', port: 'next' },
          { from: 's4', to: 's5', port: 'next' },
          { from: 's5', to: 's6', port: 'next' },
          // Refusal/back loop to an earlier on-path step should never break topological order.
          { from: 's6', to: 's5', port: 'no' },
          { from: 's6', to: 'end', port: 'yes' },
        ],
        steps: {
          s0: { status: 'done', port: 'next' },
          s1: { status: 'done', port: 'next' },
          s2: { status: 'done', port: 'no' },
          s3: { status: 'active', assignee: 'yves' },
        },
      };

      const card = processRuns.workflowCard({ result: JSON.stringify({ status: 'launched', run: { id: 'run-diamond', folder_id: 'f-1' } }) });
      const ordered = card.phasesInfo(diamondRun).onPath.map((item) => item.node.id);
      expect(ordered).toEqual(['s0', 's1', 's2', 's3', 's4', 's5', 's6']);

      // When Brief déjà reçu = oui -> s3 & s4 move to offPath and total drops from 7 to 5!
      const briefAlreadyIn = {
        ...diamondRun,
        steps: {
          s0: { status: 'done', port: 'next' },
          s1: { status: 'done', port: 'next' },
          s2: { status: 'done', port: 'yes' },
          s5: { status: 'active', assignee: 'yves' },
        },
      };
      const groupedYes = card.phasesInfo(briefAlreadyIn);
      expect(groupedYes.onPath.map((item) => item.node.id)).toEqual(['s0', 's1', 's2', 's5', 's6']);
      expect(groupedYes.offPath.map((item) => item.node.id).sort()).toEqual(['s3', 's4']);
      expect(groupedYes.hiddenCount).toBe(2);
      expect(card.progress(briefAlreadyIn).total).toBe(5);
    });
  });

  it('names the phase, foresees an answered « If », and keeps blocks without a phase in the one they follow (22/12)', () => {
    const view = processRuns.folderProcesses('');
    view.me = 'yves';
    const run = {
      ...branchedRun,
      nodes: branchedRun.nodes.map((node) => (node.id === 'check_fit' ? { ...node, config: {}, expects: 'yes' } : node)),
      steps: { brief: { status: 'active', assignee: 'yves', task_id: 't' } },
    };
    const info = view.phasesInfo(run);
    expect(info.phases.map((phase) => phase.title)).toEqual(['Cadrage', 'Proposition', 'Présentation']);
    expect(info.onPath.map((item) => item.node.id)).not.toContain('reject_mail');
    expect(view.phaseName(run)).toBe('Cadrage');
    expect(view.cardLine(run)).toBe('Cadrage');
    // What was picked is kept, « Done » forgot it.
    expect(view.stepLabel({ node: { type: 'choice', config: { options: ['Reco', 'Projet créa'] } }, step: { status: 'done', port: 'option-1' } })).toBe('Answer: Projet créa');
    expect(view.stepLabel({ node: { type: 'designate', config: {} }, step: { status: 'done', designated: 'Awa' } })).toBe('Assigned to Awa');
  });

  it('lists what the earlier steps produced, without the report already shown (22/12)', () => {
    const view = processRuns.folderProcesses('');
    const run = {
      nodes: [{ id: 'a', type: 'agent', label: 'Devis' }, { id: 'd', type: 'document', label: 'Brief' }],
      history: [{ node: 'd' }, { node: 'a' }],
      steps: { a: { report: { deliverables: [{ id: 'r', title: 'Compte rendu' }, { id: 'q', title: 'Devis.docx' }] } }, d: { document_id: 'b' } },
    };
    expect(view.stepDocuments(run, { step: { prior_report: { id: 'r' } } }).map((one) => one.id)).toEqual(['q', 'b']);
  });

  it('reads a run at rest once a minute, and a run whose Agent works at its own rhythm (22/12)', async () => {
    vi.useFakeTimers();
    const rest = branchedRun;
    const moving = { ...branchedRun, steps: { proposal: { status: 'active' } } };
    for (const [run, reads] of [[rest, 2], [moving, 12]]) {
      mocks.get.mockReset().mockResolvedValue({ data: { runs: [run], me: 'yves', processes: [] } });
      const card = processRuns.workflowCard({ result: JSON.stringify({ status: 'launched', run: { id: 'run-44', folder_id: 'folder-1' } }) });
      card.init();
      await vi.advanceTimersByTimeAsync(1);
      mocks.get.mockClear();
      await vi.advanceTimersByTimeAsync(120000);
      expect(mocks.get.mock.calls.length).toBe(reads);
      card.destroy();
    }
    vi.useRealTimers();
  });

  it('offers to allow or refuse an action that waits for its yes, to that person only (29/12)', () => {
    const card = processRuns.workflowCard({ result: '{}' });
    const run = {
      status: 'active', nodes: [{ id: 'start', type: 'start' }, { id: 'a', type: 'action', label: 'Préparer le brouillon' }],
      edges: [{ from: 'start', to: 'a' }], steps: { a: { status: 'active', assignee: 'yves', details: ['Objet : Devis'] } },
    };
    Object.assign(card, { runs: [{ ...run, id: 'r' }], runId: 'r' });
    card.me = 'yves';
    expect(card.yourTurnItems(run).map((item) => card.canAnswer(run, item))).toEqual([true]);
    card.me = 'fanta';
    expect(card.yourTurnItems(run)).toEqual([]);
  });

  it('says who an answer is awaited from instead of « Your turn », and still lets it be noted (22/12)', () => {
    const card = processRuns.workflowCard({ result: '{}' });
    card.me = 'yves';
    const run = {
      status: 'active', nodes: [{ id: 'start', type: 'start' }, { id: 'c', type: 'client', config: { from: 'le prospect' } }],
      edges: [{ from: 'start', to: 'c' }], steps: { c: { status: 'active', assignee: 'yves', started_at: 1 } },
    };
    Object.assign(card, { runs: [{ ...run, id: 'r' }], runId: 'r' });
    expect(card.waitsOutside(run)).toBe(true);
    expect(card.yourTurnItems(run)).toHaveLength(1);
    expect(card.actionable(card.yourTurnItems(run)[0])).toBe(true);
    expect(card.mine(card.yourTurnItems(run)[0])).toBe(false);
    expect(card.turnLabel(run)).toContain('le prospect');
  });

  describe('linkProcessMentions (@Nom du processus clickable in Chat prose)', () => {
    it('links the launched process name as a clickable @mention without breaking markdown links', () => {
      expect(typeof agentMessage.linkProcessMentions).toBe('function');
      const message = {
        parts: [
          {
            name: 'workflow',
            result: JSON.stringify({
              status: 'launched',
              run: { id: 'run-44', folder_id: 'folder-1', name: 'Introduction d’un nouveau prospect' },
            }),
          },
        ],
      };

      expect(agentMessage.linkProcessMentions('Je lance **Introduction d’un nouveau prospect**, vous pouvez suivre ici.', message))
        .toBe('Je lance [@Introduction d’un nouveau prospect](#open:process), vous pouvez suivre ici.');

      expect(agentMessage.linkProcessMentions('Le processus @Introduction d’un nouveau prospect est lancé.', message))
        .toBe('Le processus [@Introduction d’un nouveau prospect](#open:process) est lancé.');

      expect(agentMessage.linkProcessMentions('Voir [Introduction d’un nouveau prospect](https://example.test).', message))
        .toBe('Voir [Introduction d’un nouveau prospect](https://example.test).');
    });

    it('finds the launched workflow part even after earlier workflow list/status tool calls and matches straight/curly apostrophes', () => {
      const message = {
        parts: [
          { name: 'workflow', result: JSON.stringify({ processes: [{ id: 'p-1', name: "Introduction d'un nouveau prospect" }] }) },
          {
            name: 'workflow',
            result: JSON.stringify({
              status: 'launched',
              run: { id: 'run-44', folder_id: 'folder-1', name: "Introduction d'un nouveau prospect" },
            }),
          },
        ],
      };

      expect(agentMessage.launchedWorkflowRun(message)?.id).toBe('run-44');
      expect(agentMessage.linkProcessMentions('Le processus **Introduction d’un nouveau prospect** est lancé.', message))
        .toBe('Le processus [@Introduction d’un nouveau prospect](#open:process) est lancé.');
    });
  });

  describe('workflowCard summary, calm live line, task actionability, and candidate cache reset', () => {
    it('produces compact phase summary and calm live line when waiting on someone else', async () => {
      const waitingOther = {
        ...branchedRun,
        steps: {
          brief: { status: 'done', port: 'next' },
          check_fit: { status: 'done', port: 'yes' },
          proposal: { status: 'active', assignee: 'koffi', assignee_name: 'Koffi Mensah' },
        },
      };
      mocks.get.mockReset().mockResolvedValue({ data: { runs: [waitingOther], me: 'yves', agents: [] } });
      const card = processRuns.workflowCard({
        result: JSON.stringify({ status: 'launched', run: { id: 'run-44', folder_id: 'folder-1', name: branchedRun.name } }),
      });
      await card.load();

      expect(card.summaryLine(card.run)).toContain('2');
      expect(card.summaryLine(card.run)).toContain('5');
      expect(card.liveSummary(card.run)).toContain('Rédiger la recommandation');
      expect(card.liveSummary(card.run)).toContain('Koffi Mensah');
      expect(card.yourTurnItems(card.run)).toEqual([]);

      // When an Agent step is actively working for the reader (not asking a question), do NOT falsely claim "Yours, now".
      const myWorkingAgent = {
        ...branchedRun,
        steps: {
          brief: { status: 'done', port: 'next' },
          check_fit: { status: 'done', port: 'yes' },
          proposal: { status: 'active', assignee: 'yves', assignee_name: 'Yves Sieni' },
        },
      };
      expect(card.liveSummary(myWorkingAgent)).not.toContain('Yours, now');
      expect(card.liveSummary(myWorkingAgent)).toContain('The Agent is working');
    });

    it('surfaces an active plain task assigned to the reader in yourTurnItems', async () => {
      const myTaskRun = {
        ...branchedRun,
        steps: {
          brief: { status: 'active', assignee: 'yves', assignee_name: 'Yves Sieni', task_id: 't-brief' },
        },
      };
      mocks.get.mockReset().mockResolvedValue({ data: { runs: [myTaskRun], me: 'yves', agents: [] } });
      const card = processRuns.workflowCard({
        result: JSON.stringify({ status: 'launched', run: { id: 'run-44', folder_id: 'folder-1', name: branchedRun.name } }),
      });
      await card.load();

      expect(card.yourTurnItems(card.run).map((item) => item.node.id)).toEqual(['brief']);
    });

    it('resets cached candidates and dispatches process-run-updated on grantStepAccess', async () => {
      const dispatched = [];
      const handler = (event) => dispatched.push(event.detail);
      window.addEventListener('process-run-updated', handler);

      const card = processRuns.workflowCard({
        result: JSON.stringify({ status: 'launched', run: { id: 'run-44', folder_id: 'folder-1' } }),
      });
      await card.load();
      card.candidatesLoaded = true;
      card.candidates = [{ id: 'koffi', name: 'Koffi' }];

      await card.grantStepAccess(card.run, {
        node: { id: 'validate' },
        step: { missing_access: [{ id: 'aminata', name: 'Aminata' }] },
      });

      window.removeEventListener('process-run-updated', handler);
      expect(card.candidatesLoaded).toBe(false);
      expect(card.candidates).toEqual([]);
      expect(dispatched).toEqual([expect.objectContaining({ runId: 'run-44', folderId: 'folder-1' })]);
    });

    it('asks again for a process whose read was lost on the way, and stops at a refusal', async () => {
      vi.useFakeTimers();
      try {
        const target = { runId: 'run-44', folderId: 'folder-1', name: branchedRun.name };
        for (const lost of [
          () => mocks.get.mockRejectedValueOnce({ response: { status: 502, data: {} } }),
          () => mocks.get.mockResolvedValueOnce({ data: {} }),
        ]) {
          lost();
          const pane = processRuns.processSidePane(target);
          await pane.load();
          expect(pane.run).toBeNull();
          expect(pane.loading).toBe(true);
          await vi.advanceTimersByTimeAsync(1000);
          expect(pane.run.id).toBe('run-44');
          expect(pane.loading).toBe(false);
        }

        mocks.get.mockReset().mockRejectedValue({ response: { status: 404, data: {} } });
        const refused = processRuns.processSidePane(target);
        await refused.load();
        expect(refused.loading).toBe(false);

        mocks.get.mockReset().mockRejectedValue({ response: { status: 502, data: {} } });
        const down = processRuns.processSidePane(target);
        await down.load();
        await vi.advanceTimersByTimeAsync(60000);
        expect(mocks.get).toHaveBeenCalledTimes(4);
        expect(down.loading).toBe(false);
      } finally {
        vi.useRealTimers();
      }
    });

    it('exposes processSidePane Alpine component with collapsible phase toggle and target sync', async () => {
      expect(typeof processRuns.processSidePane).toBe('function');
      const pane = processRuns.processSidePane({ runId: 'run-44', folderId: 'folder-1', name: branchedRun.name });
      await pane.load();

      const phases = pane.phasesInfo(pane.run).phases;
      expect(pane.isPhaseOpen(phases[0])).toBe(false);
      expect(pane.isPhaseOpen(phases[1])).toBe(true);

      pane.togglePhase(phases[0].key, false);
      expect(pane.isPhaseOpen(phases[0])).toBe(true);

      pane.togglePhase(phases[1].key, true);
      expect(pane.isPhaseOpen(phases[1])).toBe(false);

      // Switching target resets toggles and reloads cleanly.
      pane.syncTarget({ runId: 'run-99', folderId: 'folder-2', name: 'Autre processus' });
      expect(pane.runId).toBe('run-99');
      expect(pane.folderId).toBe('folder-2');
      expect(pane.toggledPhases).toEqual({});
      expect(pane.showOffPath).toBe(false);

      // Stopping a process uses a sober confirmation without the red delete trash icon.
      mocks.confirm.mockReset().mockResolvedValue(false);
      await pane.stop();
      expect(mocks.confirm).toHaveBeenCalledWith(expect.objectContaining({ danger: false }));
    });
  });

  describe('WhatsApp-style & zero-new-component template contracts', () => {
    it('renders workflow-card.twig with the waiting step\'s gestures and without a 44-step wall, 44-dash bar, or floating Stop', () => {
      const tpl = readTemplate('snippets/chat/workflow-card.twig');

      // Peer WhatsApp participant geometry aligned flush with Chat & Agents.
      expect(tpl).toContain('-ms-8');
      expect(tpl).toContain('data-testid="workflow-card"');
      expect(tpl).toContain('data-testid="workflow-unified-card"');
      expect(tpl).toContain('focusProcessRun(');
      expect(tpl).toContain('progress(run).percent');
      // The waiting step keeps its gestures here: no other screen shows a choice step (16/12).
      expect(tpl).toContain('process-step-actions.twig');
      expect(tpl).toContain('data-testid="workflow-step-yours"');
      expect(tpl).toContain('data-testid="workflow-compact-toggle"');
      // No 44-dash segments, no full inline <ol> wall, no floating Stop.
      expect(tpl).not.toContain('w-5 h-1');
      expect(tpl).not.toContain('workflow-card-stop');
      expect(tpl).not.toContain('workflow-card-menu');
      expect(tpl).not.toContain('<ol ');
      expect(tpl).not.toContain('border border-line-dimmed bg-main');
    });

    it('keeps downstream phases visible when a decision loops back to an earlier step while active', () => {
      const loopedRun = {
        status: 'active',
        nodes: [
          { id: 's', type: 'start' },
          { id: 'ask', type: 'task', label: 'Poser les questions', config: { phase: '1. Qualifier' } },
          { id: 'decide', type: 'choice', label: 'Poursuit-on ?', config: { phase: '1. Qualifier', options: ['Lead qualifié', 'À clarifier'] } },
          { id: 'prop', type: 'task', label: 'Rédiger proposition', config: { phase: '2. Recommandation' } },
          { id: 'e', type: 'end' },
        ],
        edges: [
          { from: 's', to: 'ask', port: 'next' },
          { from: 'ask', to: 'decide', port: 'next' },
          { from: 'decide', to: 'ask', port: 'choice:1' },
          { from: 'decide', to: 'prop', port: 'choice:0' },
          { from: 'prop', to: 'e', port: 'next' },
        ],
        steps: {
          ask: { status: 'active' },
          decide: { status: 'done', port: 'choice:1' },
        },
      };

      const reachable = processRuns.reachableNodeIds(loopedRun);
      expect(reachable.has('ask')).toBe(true);
      expect(reachable.has('decide')).toBe(true);
      expect(reachable.has('prop')).toBe(true);
    });

    it('renders dedicated null-safe Process view inside the existing right side pane with collapsible phases and off-path toggle', () => {
      const tpl = readTemplate('snippets/chat/side-panel.twig');
      const msgTpl = readTemplate('snippets/cards/message.twig');
      const taskPaneTpl = readTemplate('snippets/task-pane.twig');
      const chatJs = readFileSync(resolve(process.cwd(), 'resources/assets/js/app/chat.js'), 'utf8');

      expect(tpl).toContain('!focusedProcess');
      expect(tpl).toContain('data-testid="work-process"');
      expect(tpl).toContain('processSidePane(');
      expect(tpl).toContain('clearAgentFocus()');
      expect(tpl).toContain('showOffPath');
      expect(tpl).toContain('togglePhase(');
      // Full readable title (not truncated) and discrete footer Stop button.
      expect(tpl).toContain('leading-snug break-words');
      expect(tpl).toContain('ti-player-stop');
      // Avoid repeating "Pas encore atteinte" under every future step.
      expect(tpl).toContain('item.step || item.node.config?.on_demand || item.node.added');
      // Place workflow participant after AW - Chat prose so reasoning merges and Chat speaks first.
      expect(msgTpl).toContain("result.filter(g => g.type === 'workflow')");
      // Mount the existing task-pane in chat.twig with a Return button back to Process and reactive sidebar state.
      const chatTpl = readTemplate('templates/app/chat.twig');
      expect(chatTpl).toContain('snippets/task-pane.twig');
      expect(taskPaneTpl).toContain('data-testid="task-pane-back"');
      expect(chatJs).toContain('this.sidebarVersion += 1');
    });

    it('styles #open:process identically to #open:agent in input.css with flush punctuation', () => {
      const css = readFileSync(resolve(process.cwd(), 'resources/assets/css/input.css'), 'utf8');
      const openBlock = css.slice(css.indexOf('x-markdown a[href^="#open:"]'), css.indexOf('/* ---- Avatawork'));

      expect(openBlock).toContain('&[href="#open:process"]');
      expect(openBlock).not.toContain('mx-0.5');
    });
  });
});
