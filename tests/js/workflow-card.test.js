// @vitest-environment jsdom

import { beforeEach, describe, expect, it, vi } from 'vitest';

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), confirm: vi.fn() }));

vi.mock('../../resources/assets/js/app/api', () => ({ default: { get: mocks.get, post: mocks.post } }));
vi.mock('../../resources/assets/js/base/toast', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock('../../resources/assets/js/base/confirm', () => ({ confirmWindow: mocks.confirm }));

import { runsUnderTrash, workflowCard } from '../../resources/assets/js/app/process-runs.js';

const run = {
  id: 'run-1', status: 'active', name: 'Devis', launcher_id: 'me', started_at: 1, answers: [], asked: [],
  nodes: [
    { id: 'start', type: 'start' }, { id: 'brief', type: 'task', label: 'Lire le brief' },
    { id: 'check', type: 'approval', label: 'Valider le devis' }, { id: 'end', type: 'end' },
  ],
  edges: [{ from: 'start', to: 'brief' }, { from: 'brief', to: 'check' }, { from: 'check', to: 'end' }],
  steps: { brief: { status: 'done' }, check: { status: 'active', assignee: 'me' } },
};

describe('the workflow card of the Chat (lot 11.1 of « Projets »)', () => {
  beforeEach(() => {
    mocks.get.mockReset().mockResolvedValue({ data: { runs: [{ ...run, id: 'other' }, run], me: 'me', processes: [] } });
  });

  it('keeps a long form folded, since saying the answers does as well (essai 17/12)', async () => {
    const asking = { ...run, nodes: run.nodes.map((node) => (node.id === 'check' ? { ...node, type: 'ask', config: { questions: [] } } : node)) };
    for (const [shown, open] of [[asking, false], [run, true]]) {
      mocks.get.mockResolvedValue({ data: { runs: [shown], me: 'me', processes: [] } });
      const card = workflowCard({ result: JSON.stringify({ status: 'launched', run: { id: 'run-1', folder_id: 'p-1' } }) });
      await card.load();
      expect(card.yourTurnItems(card.run)).toHaveLength(1);
      expect(card.actionsOpen).toBe(open);
    }
  });

  it('says what a project in the trash pauses, and resumes a paused run by hand (18/12)', async () => {
    const agent = { ...run, nodes: [...run.nodes, { id: 'write', type: 'agent' }], steps: { ...run.steps, write: { status: 'active' } } };
    mocks.get.mockResolvedValue({ data: { runs: [agent], agents_at_work: 1, me: 'me' } });
    expect(await runsUnderTrash('p-1')).toEqual({ count: 1, name: 'Devis', done: 1, total: 3, mine: 1, agents: 1 });
    // An Agent whose step is open but who has finished its turn is not announced as stopping.
    mocks.get.mockResolvedValue({ data: { runs: [agent], agents_at_work: 0, me: 'me' } });
    expect((await runsUnderTrash('p-1')).agents).toBe(0);
    mocks.get.mockResolvedValue({ data: { runs: [agent], agents_at_work: 1, me: 'me' } });
    await runsUnderTrash('p-1');
    expect(mocks.get).toHaveBeenCalledWith('/work-folders/p-1/processes', { under: 1 }, { errorHandler: false });
    mocks.get.mockResolvedValue({ data: { runs: [], me: 'me' } });
    expect(await runsUnderTrash('p-1')).toBeNull();

    mocks.get.mockResolvedValue({ data: { runs: [{ ...run, status: 'paused' }], me: 'me', processes: [] } });
    const card = workflowCard({ result: JSON.stringify({ status: 'launched', run: { id: 'run-1', folder_id: 'p-1' } }) });
    await card.load();
    expect(card.pausedRuns()).toHaveLength(1);
    expect(card.yourTurnItems(card.run)).toHaveLength(0);
    expect(card.summaryLine(card.run)).toContain('Paused');
    mocks.post.mockReset().mockResolvedValue({ data: {} });
    await card.resumeRun(card.run);
    expect(mocks.post).toHaveBeenCalledWith('/processes/runs/run-1/resume', { node: '' }, { errorHandler: false });
  });

  it('reads the launched run of its project, says whose turn it is, and nothing without a run', async () => {
    const card = workflowCard({ result: JSON.stringify({ status: 'launched', run: { id: 'run-1', folder_id: 'p-1' } }) });
    await card.load();

    expect(mocks.get).toHaveBeenCalledWith('/work-folders/p-1/processes', {}, { errorHandler: false });
    expect(card.run.id).toBe('run-1');
    const items = card.steps(card.run);
    const check = items.find((item) => item.node.id === 'check');
    expect(card.dot(items.find((item) => item.node.id === 'brief'))).toBe('done');
    expect(card.dot(check)).toBe('now');
    expect(card.mine(check)).toBe(true);
    expect(card.progress(card.run).done).toBe(1);

    const broken = workflowCard({ result: 'not json' });
    expect(broken.runId).toBe('');
  });

  it('offers « À vous » for the steps that wait for the reader, and « Send » carries the mail as corrected (lot 11.2)', async () => {
    const mail = { to: 'mira@example.com', subject: 'Votre devis', body: 'Bonjour' };
    const waiting = { ...run, steps: { brief: { status: 'done' }, check: { status: 'active', assignee: 'me', mail } } };
    mocks.get.mockReset().mockResolvedValue({ data: { runs: [waiting], me: 'me', processes: [] } });
    mocks.post.mockReset().mockResolvedValue({ data: {} });
    const card = workflowCard({ result: JSON.stringify({ status: 'launched', run: { id: 'run-1', folder_id: 'p-1' } }) });
    await card.load();

    const items = card.steps(card.run);
    expect(items.filter((item) => card.actionable(item)).map((item) => item.node.id)).toEqual(['check']);
    card.mailFor(card.run, 'check').subject = 'Votre devis corrigé';
    await card.answer(card.run, 'check', 'approve');

    expect(mocks.post).toHaveBeenCalledWith('/processes/runs/run-1/approve',
      { node: 'check', reason: '', mail: { ...mail, subject: 'Votre devis corrigé' } }, { errorHandler: false });
    // Someone else's step: nothing to answer here.
    card.me = 'awa';
    expect(items.some((item) => card.actionable(item))).toBe(false);
  });

  it('offers a stopped step to try again or skip, whoever reads (verrou 6, 08/12)', async () => {
    const stopped = { ...run, status: 'blocked', steps: { brief: { status: 'blocked', reason: 'task_missing' } } };
    mocks.get.mockReset().mockResolvedValue({ data: { runs: [stopped], me: 'awa', processes: [] } });
    mocks.post.mockReset().mockResolvedValue({ data: {} });
    const card = workflowCard({ result: JSON.stringify({ status: 'launched', run: { id: 'run-1', folder_id: 'p-1' } }) });
    await card.load();

    expect(card.steps(card.run).filter((item) => card.actionable(item)).map((item) => item.node.id)).toEqual(['brief']);
    await card.adapt(card.run, 'brief', 'retry');
    expect(mocks.post).toHaveBeenCalledWith('/processes/runs/run-1/retry', { node: 'brief' }, { errorHandler: false });
  });

  it('says a step failed and went on its planned way, without the advice for a stopped step (08/12)', () => {
    const card = workflowCard({ result: JSON.stringify({ status: 'launched', run: { id: 'run-1', folder_id: 'p-1' } }) });
    const label = card.stepLabel({ node: { id: 'a', type: 'agent' }, step: { status: 'done', port: 'failed', reason: 'agent_failed' } });
    expect(label).toBe('Failed, went on by the way planned: The Agent could not finish.');
  });

  it('shows Agent failed with the explicit reason when an Agent reports failure or blockage', () => {
    const card = workflowCard({ result: JSON.stringify({ status: 'launched', run: { id: 'run-1', folder_id: 'p-1' } }) });
    const blocked = card.stepLabel({ node: { id: 'a', type: 'agent' }, step: { status: 'blocked', reason: 'agent_failed', reason_detail: 'Le brief est absent du dossier.' } });
    expect(blocked).toBe('Agent failed: Le brief est absent du dossier.');
    const routed = card.stepLabel({ node: { id: 'a', type: 'agent' }, step: { status: 'done', port: 'failed', reason: 'agent_failed', reason_detail: 'Le brief est absent du dossier.' } });
    expect(routed).toBe('Failed, went on by the way planned: Agent failed: Le brief est absent du dossier.');

    // Calm info-request presentation strips the alarming "Agent failed:" prefix when the Agent asks the user for missing details.
    const askStep = { status: 'blocked', reason: 'agent_failed', reason_detail: 'Le dossier « Maison Solène » est vide. Pouvez-vous ajouter le brief ?' };
    expect(card.isInfoRequest(askStep)).toBe(true);
    expect(card.blockedNotice(askStep)).toBe('Le dossier « Maison Solène » est vide. Pouvez-vous ajouter le brief ?');
    expect(card.isInfoRequest({ status: 'blocked', reason: 'agent_failed', reason_detail: 'timeout' })).toBe(false);
  });

  it('says whose answer it waits for, the client or anyone named (19/11)', () => {
    const card = workflowCard({ result: JSON.stringify({ status: 'launched', run: { id: 'run-1', folder_id: 'p-1' } }) });
    const step = { status: 'active' };
    expect(card.stateLabel({ node: { id: 'q', type: 'client', config: { from: 'l’assureur' } }, step })).toContain('l’assureur');
    expect(card.stateLabel({ node: { id: 'q', type: 'client', config: {} }, step })).toContain('Waiting for an answer');
  });

  it('shows when a presentation was delivered live in a meeting', () => {
    const card = workflowCard({ result: JSON.stringify({ status: 'launched', run: { id: 'run-1', folder_id: 'p-1' } }) });
    const label = card.stepLabel({
      node: { id: 'p', type: 'present' },
      step: { status: 'done', port: 'next', presented: { mode: 'live', date: '2026-12-09', note: 'DG présent', by: 'Koffi Mensah' } },
    });
    expect(label).toContain('Koffi Mensah');
    expect(label).toContain('09/12/2026');
  });

  it('surfaces missing project access alerts, allows sharing or reassigning, and lets any holder in assignees act', async () => {
    const shared = {
      ...run,
      steps: {
        brief: { status: 'active', task_id: 't1', assignee: 'koffi', assignees: ['koffi', 'aminata'], missing_access: [{ id: 'fatou', name: 'Fatou' }] },
        check: { status: 'active', task_id: 't2', assignee: 'koffi', assignees: ['koffi', 'aminata'] },
      },
      nodes: [
        { id: 'start', type: 'start' },
        { id: 'brief', type: 'task', label: 'Qualifier' },
        { id: 'check', type: 'designate', label: 'Désigner', config: {} },
        { id: 'end', type: 'end' },
      ],
    };
    mocks.get.mockReset().mockResolvedValue({ data: { runs: [shared], me: 'me', processes: [] } });
    mocks.post.mockReset().mockResolvedValue({ data: {} });
    const card = workflowCard({ result: JSON.stringify({ status: 'launched', run: { id: 'run-1', folder_id: 'p-1' } }) });
    await card.load();

    const items = card.steps(card.run);
    const brief = items.find((item) => item.node.id === 'brief');
    const check = items.find((item) => item.node.id === 'check');
    expect(card.actionable(brief)).toBe(true);
    expect(card.canReassign(card.run, brief)).toBe(true);
    expect(card.reason('no_folder_access')).toContain('cannot see this project');

    await card.grantStepAccess(card.run, brief);
    expect(mocks.post).toHaveBeenCalledWith('/processes/runs/run-1/grant', { node: 'brief', user_ids: ['fatou'] }, { errorHandler: false });

    card.reassignTo = 'aminata';
    await card.reassignStep(card.run, 'brief');
    expect(mocks.post).toHaveBeenCalledWith('/processes/runs/run-1/reassign', { node: 'brief', person: 'aminata' }, { errorHandler: false });

    // Second holder in assignees can answer designate steps.
    card.me = 'aminata';
    expect(card.canDesignate(card.run, check)).toBe(true);
  });

  it('shows the step owner on an Agent step while working or waiting for an answer', () => {
    const card = workflowCard({ result: JSON.stringify({ status: 'launched', run: { id: 'run-1', folder_id: 'p-1' } }) });
    expect(card.stepLabel({ node: { id: 'a', type: 'agent' }, step: { status: 'active', assignee_name: 'Koffi Mensah' } }))
      .toContain('Koffi Mensah');
    expect(card.stepLabel({ node: { id: 'a', type: 'agent' }, step: { status: 'active', asking: true, assignee_name: 'Koffi Mensah' } }))
      .toContain('Koffi Mensah');
  });

  it('puts what waits today before what is due another day, and says its date (essai 17/12)', () => {
    const card = workflowCard({ result: JSON.stringify({ status: 'launched', run: { id: 'run-1', folder_id: 'p-1' } }) });
    card.me = 'me';
    const later = Math.floor(Date.now() / 1000) + 5 * 86400;
    const items = card.yourTurnItems({
      id: 'run-1', status: 'active', history: [],
      nodes: [{ id: 'start', type: 'start' }, { id: 'plan', type: 'task', label: 'Plan' }, { id: 'ok', type: 'task', label: 'Ready' }, { id: 'end', type: 'end' }],
      edges: [{ from: 'start', to: 'plan' }, { from: 'plan', to: 'ok' }, { from: 'ok', to: 'end' }],
      steps: { plan: { status: 'active', task_id: 't1', assignee: 'me', due_at: later }, ok: { status: 'active', task_id: 't2', assignee: 'me' } },
    });
    expect(items.map((item) => item.node.id)).toEqual(['ok', 'plan']);
    expect(card.meta(items[1])).toContain('due on');
    expect(card.meta(items[1])).not.toContain('now');
  });

  it('tells the truth when stopping a process: open tasks are cancelled, and shows opened folder name', async () => {
    mocks.confirm.mockReset().mockResolvedValue(false);
    const card = workflowCard({ result: JSON.stringify({ status: 'launched', run: { id: 'run-1', folder_id: 'p-1' } }) });
    await card.stop();
    expect(mocks.confirm).toHaveBeenCalledWith(expect.objectContaining({
      message: expect.stringContaining('cancelled'),
    }));
    expect(card.stepLabel({ node: { id: 'f', type: 'folder' }, step: { status: 'done', folder_name: 'Maison Kora', made: ['Brief', 'Reco'] } }))
      .toContain('Maison Kora');
  });
});

describe('an Agent that has finished (18/12)', () => {
  it('is not said to be working, and the run is asked to go on once', async () => {
    const steps = { write: { status: 'active', count: 1, agent_state: 'done' } };
    const done = { id: 'run-9', status: 'active', name: 'Devis', nodes: [{ id: 'write', type: 'agent', label: 'Écrire' }], edges: [], steps };
    mocks.get.mockResolvedValue({ data: { runs: [done], me: 'me', processes: [] } });
    mocks.post.mockResolvedValue({ data: done });
    const card = workflowCard({ result: JSON.stringify({ status: 'launched', run: { id: 'run-9', folder_id: 'p-1' } }) });
    await card.load();
    await card.load();
    expect(mocks.post.mock.calls.filter(([url]) => url === '/processes/runs/run-9/advance')).toHaveLength(1);
  });
});

describe('a card docked under a later run (21/12)', () => {
  it('opens folded, and unfolds once it is alone again', async () => {
    mocks.get.mockReset().mockResolvedValue({ data: { runs: [run], me: 'me', processes: [] } });
    let folded = true;
    const card = workflowCard({ result: JSON.stringify({ status: 'launched', run: { id: 'run-1', folder_id: 'p-1' } }) }, () => folded);
    await card.load();
    expect(card.actionsOpen).toBe(false);
    folded = false;
    await card.load();
    expect(card.actionsOpen).toBe(true);
  });
});
