// @vitest-environment jsdom

import { beforeEach, describe, expect, it, vi } from 'vitest';

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));

vi.mock('../../resources/assets/js/app/api', () => ({ default: { get: mocks.get, post: mocks.post } }));

import { workflowCard } from '../../resources/assets/js/app/process-runs.js';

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
});
