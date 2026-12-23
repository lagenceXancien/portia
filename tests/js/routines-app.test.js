import { beforeEach, describe, expect, it, vi } from 'vitest';

const mocks = vi.hoisted(() => ({
  data: vi.fn(),
  get: vi.fn(),
  post: vi.fn(),
  patch: vi.fn(),
}));

vi.mock('alpinejs', () => ({
  default: { data: mocks.data },
}));

vi.mock('../../resources/assets/js/app/api.js', () => ({
  default: { get: mocks.get, post: mocks.post, patch: mocks.patch },
}));

import { routinesView } from '../../resources/assets/js/app/routines.js';

const folder = { id: 'folder-1', name: 'Conformité' };
const list = (data, meta = {}) => ({ data: { data, meta } });

const component = (initialFolderId = '', initialProposalId = '') => {
  routinesView();
  const registration = mocks.data.mock.calls.find(([name]) => name === 'routinesApp');
  const state = registration[1](initialFolderId, initialProposalId);
  state.$nextTick = (callback) => callback();
  return state;
};

beforeEach(() => {
  mocks.get.mockReset();
  mocks.post.mockReset();
});

describe('routine budget advice', () => {
  // 24/09 : une routine signée à 54 coûtait 43 dès qu'elle lisait Gmail ; le budget signé ne monte jamais seul.
  it('offers to raise a signed budget the recent runs come close to, never above the Agent maximum', () => {
    const state = component();
    state.routineForm = { credit_cap: 54 };
    state.routineAgent = () => ({ automation: { max_credits: 60 } });
    state.routineRuns = [{ outcome: 'delivered', charged_credits: 43.7 }, { outcome: 'running', charged_credits: 90 }, { outcome: 'delivered', charged_credits: 42.4 }];

    expect(state.budgetAdvice()).toEqual({ highest: 44, cap: 54, suggested: 60 });

    state.routineForm.credit_cap = 60;
    expect(state.budgetAdvice()).toBeNull();
    state.routineForm.credit_cap = 200;
    expect(state.budgetAdvice()).toBeNull();
  });
});

describe('routines application', () => {
  it('pauses every running routine in one gesture, and only those', async () => {
    mocks.get.mockResolvedValue(list([]));
    mocks.post.mockResolvedValue({});
    const state = component();
    state.agentRoutines = [{ id: 'a', status: 'active' }, { id: 'b', status: 'disabled' }, { id: 'c', status: 'active' }];
    await state.pauseAllRoutines();
    expect(mocks.post.mock.calls.map(([path]) => path)).toEqual(['/missions/triggers/a/pause', '/missions/triggers/c/pause']);
    expect(state.routineBusy).toBe(false);
  });

  it('calls only the Agent engine, never the old watch', async () => {
    mocks.get.mockImplementation(() => Promise.resolve(list([])));
    const state = component();
    await state.init();

    const paths = mocks.get.mock.calls.map(([path]) => path);
    expect(paths).toEqual(expect.arrayContaining(['/missions/triggers', '/missions/routine-templates']));
    expect(paths.filter((path) => /watch/.test(path))).toEqual([]);
    expect(state.listState()).toBe('empty');
  });

  it('opens the Agent routine form from « + › Routine » and on a folder from its link', async () => {
    mocks.get.mockImplementation((path) => Promise.resolve(
      path === '/missions/catalogue' ? { data: { agents: [{ id: 'agent-alone', name: 'Rapports', modes: ['bypass'] }] } } : list([]),
    ));
    const replaceState = vi.fn();
    vi.stubGlobal('location', new URL('https://app.example.test/app/routines?folder_id=folder-1'));
    vi.stubGlobal('history', { state: null, replaceState });
    try {
      const state = component(folder.id);
      await state.init();

      expect(state.routineForm).toMatchObject({ id: null, folder_id: folder.id, agent_id: 'agent-alone' });
      expect(String(replaceState.mock.calls[0][2])).toBe('https://app.example.test/app/routines');
    } finally {
      vi.unstubAllGlobals();
    }
  });

  it('lists the Agent routines under the page search and state filter', async () => {
    const daily = {
      id: 'routine-1', status: 'active', next_at: 1_900_000_000,
      payload: { type: 'schedule', interval_seconds: 86400, wall_time: '09:00:00', label: 'Actualité du café', agent: 'Rapports',
        mission: { prompt: 'Trois lignes sur le café', conversation_id: 'conv-1' } },
    };
    const paused = {
      id: 'routine-2', status: 'disabled', next_at: 1_900_000_000,
      payload: { type: 'event', event_type: 'folder.document_added', label: 'Compte rendu', agent: 'Rapports', mission: { prompt: 'Résumer' } },
    };
    mocks.get.mockImplementation((path) => Promise.resolve(
      path === '/missions/triggers' ? { data: { data: [daily, paused] } } : list([]),
    ));
    const state = component();
    await state.init();

    expect(state.listState()).toBe('list');
    expect(state.visibleAgentRoutines().map((routine) => routine.id)).toEqual(['routine-1', 'routine-2']);
    expect(state.routineRhythm(daily)).toBe('Every day at 09:00');
    expect(state.routineRhythm(paused)).toBe('When a document arrives in the folder');
    expect(state.routineConversation(daily)).toBe('app/chat/conv-1');
    expect(state.routineConversation(paused)).toBe('');
    expect(state.routineNextLabel(paused)).toBe('—');
    // Started by events only: each named for what it is, not always « a document added » (26/10).
    const onTask = { id: 'routine-3', status: 'active', next_at: null, payload: { events: ['task.completed'] } };
    expect(state.routineNextLabel(onTask)).toBe('A task is completed');
    const onTwo = { ...onTask, payload: { events: ['meeting.transcribed', 'task.completed'], api: { token_hash: 'x' } } };
    expect(state.routineNextLabel(onTwo)).toBe(`${state.eventLabel('meeting.transcribed')} · A task is completed · On call`);

    state.statusFilter = 'paused';
    expect(state.visibleAgentRoutines().map((routine) => routine.id)).toEqual(['routine-2']);
    // A state the filter does not offer shows nothing.
    state.statusFilter = 'archived';
    expect(state.visibleAgentRoutines()).toEqual([]);
    state.statusFilter = 'all';
    state.query = 'café';
    expect(state.visibleAgentRoutines().map((routine) => routine.id)).toEqual(['routine-1']);
  });

  it('opens a chat-born routine in the form and sends what the form describes', async () => {
    mocks.get.mockReset();
    mocks.post.mockReset();
    mocks.get.mockImplementation((path) => Promise.resolve(
      path === '/missions/catalogue'
        ? { data: { agents: [
          { id: 'agent-watcher', name: 'Assistant attentif', modes: ['manual'] },
          { id: 'agent-alone', name: 'Rapports', modes: ['manual', 'bypass'] },
        ] } }
        : list([]),
    ));
    mocks.post.mockResolvedValue({ data: {} });
    const state = component();
    const fromChat = {
      id: 'routine-9', status: 'active', next_at: Date.UTC(2030, 0, 7, 8) / 1000,
      payload: { type: 'schedule', interval_seconds: 604800, wall_time: '09:00:00', label: 'Rapport du lundi', notify: true,
        mission: { agent_id: 'agent-alone', prompt: 'Rapport IA.', credit_cap: 42.5, conversation_id: 'conv-1',
          sources: [{ type: 'work_folder', id: folder.id }] } },
    };

    await state.openRoutineForm(fromChat);

    // Only an Agent allowed to work alone can run a routine.
    expect(state.routineAgents.map((agent) => agent.id)).toEqual(['agent-alone']);
    expect(state.routineForm).toMatchObject({ id: 'routine-9', name: 'Rapport du lundi', task: 'Rapport IA.', agent_id: 'agent-alone',
      folder_id: folder.id, every: 'week', time: '09:00', credit_cap: 42, notify: true });
    expect(state.routineFormValid()).toBe(true);

    state.routineForm.every = 'weekdays';
    state.routineForm.time = '08:30';
    expect(state.routineFormSummary()).toBe('Weekdays at 08:30');
    state.routineForm.credit_cap = '';
    state.routineForm.notify = false;
    await state.saveRoutineForm();

    const [path, body, options] = mocks.post.mock.calls[0];
    expect(path).toBe('/missions/routines/routine-9');
    expect(body).toMatchObject({ name: 'Rapport du lundi', task: 'Rapport IA.', agent_id: 'agent-alone', folder_id: folder.id,
      schedule: { every: 'weekdays', time: '08:30' }, credit_cap: null, notify: false, notify_only_when: false });
    expect(options.headers['Idempotency-Key']).toBeTruthy();
    expect(state.routineForm).toBe(null);
  });

  it('starts a new routine on working days at nine with the first Agent allowed to work alone', async () => {
    mocks.get.mockReset();
    mocks.get.mockImplementation((path) => Promise.resolve(
      path === '/missions/catalogue' ? { data: { agents: [{ id: 'agent-alone', name: 'Rapports', modes: ['bypass'] }] } } : list([]),
    ));
    const state = component();

    await state.openRoutineForm();

    expect(state.routineForm).toMatchObject({ id: null, every: 'weekdays', time: '09:00', agent_id: 'agent-alone', credit_cap: '', notify: true });
    expect(state.routineFormValid()).toBe(false);
    state.routineForm.name = 'Briefing';
    state.routineForm.task = 'Résume mes sujets.';
    expect(state.routineFormValid()).toBe(true);
  });

  it('shows what each run of an open routine really did, with its conversation', async () => {
    mocks.get.mockReset();
    mocks.get.mockImplementation((path) => Promise.resolve(
      path === '/missions/triggers/routine-3/runs' ? { data: { data: [
        { id: 'run-2', outcome: 'budget', created_at: 1_900_000_000, charged_credits: 30, conversation_id: 'conv-2' },
        { id: 'run-1', outcome: 'delivered', created_at: 1_899_900_000, charged_credits: 19.4, conversation_id: 'conv-1' },
      ] } }
        : path === '/missions/catalogue' ? { data: { agents: [] } } : list([]),
    ));
    const state = component();

    await state.openRoutineForm({ id: 'routine-3', status: 'active', payload: { type: 'schedule', interval_seconds: 86400, label: 'Café', mission: { prompt: 'x' } } });
    await Promise.resolve();

    expect(state.routineRuns.map((run) => state.runOutcomeLabel(run))).toEqual(['Stopped at the cap', 'Delivered']);
    expect(state.runOutcomeClass(state.routineRuns[1])).toBe('badge-success');
    // A new routine has no history to load.
    await state.openRoutineForm();
    expect(state.routineRuns).toBe(null);
  });

  it('offers only the connectors the chosen Agent may use, and sends those kept', async () => {
    mocks.get.mockReset();
    mocks.post.mockReset();
    mocks.get.mockImplementation((path) => Promise.resolve(
      path === '/missions/catalogue' ? { data: { agents: [
        { id: 'agent-mail', name: 'Courrier', modes: ['bypass'], connectors: ['gmail', 'googlecalendar'] },
        { id: 'agent-video', name: 'Vidéo', modes: ['bypass'], connectors: [] },
      ] } }
        : path === '/missions/connectors' ? { data: { data: [
          { toolkit: 'gmail', label: 'Gmail', connected: true },
          { toolkit: 'googlecalendar', label: 'Googlecalendar', connected: false },
          { toolkit: 'slack', label: 'Slack', connected: true },
        ] } }
        : list([]),
    ));
    mocks.post.mockResolvedValue({ data: {} });
    const state = component();

    await state.openRoutineForm();
    expect(state.routineFormTab).toBe('connectors');
    expect(state.connectorChoices().map((c) => c.toolkit)).toEqual(['gmail', 'googlecalendar']);
    expect(state.unconnectedConnectors().map((c) => c.toolkit)).toEqual(['googlecalendar']);

    state.routineForm.connectors = ['gmail']; // what the picker does
    expect(state.selectedConnectors().map((c) => c.toolkit)).toEqual(['gmail']);
    // Another Agent without connectors: nothing chosen is sent for it.
    state.routineForm.agent_id = 'agent-video';
    expect(state.selectedConnectors()).toEqual([]);
    state.routineForm.agent_id = 'agent-mail';
    state.routineForm.name = 'Tri';
    state.routineForm.task = 'Trie mes e-mails.';
    await state.saveRoutineForm();
    expect(mocks.post.mock.calls[0][1].connectors).toEqual(['gmail']);
  });

  it('adds a folder event only once a folder is chosen, and shows the API token once after saving', async () => {
    mocks.get.mockReset();
    mocks.post.mockReset();
    mocks.get.mockImplementation((path) => Promise.resolve(
      path === '/missions/catalogue' ? { data: { agents: [{ id: 'agent-alone', name: 'Rapports', modes: ['bypass'] }] } }
        : path === '/missions/connectors' ? { data: { data: [] } } : list([]),
    ));
    mocks.post.mockResolvedValue({ data: { id: 'routine-new', api_token: 'awr_secret' } });
    globalThis.modal = { open: vi.fn(), close: vi.fn() };
    const state = component();

    await state.openRoutineForm();
    Object.assign(state.routineForm, { name: 'Relance', task: 'Prépare la relance.', every: 'none' });
    expect(state.routineFormValid()).toBe(false);
    // « Créer » greyed says why (lot 4): the first missing piece, here the trigger.
    expect(state.routineFormMissing()).toBe('Choose a schedule, or add another trigger.');
    state.routineForm.agent_id = '';
    expect(state.routineFormMissing()).toBe('Choose an Agent.');
    state.routineForm.agent_id = 'agent-alone';

    const choice = (id) => state.triggerChoices().find((item) => item.id === id);
    const [added, api] = [choice('folder.document_added'), choice('api')];
    state.addTrigger(added);
    expect(state.routineForm.events).toEqual([]);
    state.routineForm.folder_id = folder.id;
    state.addTrigger(added);
    state.addTrigger(api);
    expect(state.routineForm.events).toEqual(['folder.document_added']);
    // Trou n°12: the folder's other events stay offered; the added one and the API are gone.
    expect(state.triggerChoices().map((item) => item.id)).toEqual(['sharepoint.document_ready', 'meeting.transcribed', 'task.completed', 'project.created', 'folder.created']);
    expect(state.routineFormValid()).toBe(true);

    await state.saveRoutineForm();
    expect(mocks.post.mock.calls[0][1]).toMatchObject({ schedule: { every: 'none' }, events: ['folder.document_added'], api: true });
    expect(state.routineApiToken.token).toBe('awr_secret');
    expect(state.routineCurl()).toContain('Authorization: Bearer awr_secret');
    expect(globalThis.modal.open).toHaveBeenCalledWith('routine-token-modal');
    expect(state.routineRhythm({ payload: { schedule: { every: 'none' }, events: ['folder.document_added'], api: { token_hash: 'x' } } }))
      .toBe('Document added to the folder · API call');
  });

  it('opens a template in the form, ready to read and save', async () => {
    mocks.get.mockReset();
    mocks.get.mockImplementation((path) => Promise.resolve(
      path === '/missions/catalogue' ? { data: { agents: [
        { id: 'agent-other', name: 'Autre', automation: { enabled: true } },
        { id: 'agent-mail', name: 'Courrier', automation: { enabled: true }, connectors: ['gmail'] },
      ] } }
        : path === '/missions/connectors' ? { data: { data: [{ toolkit: 'gmail', label: 'Gmail', connected: true }] } } : list([]),
    ));
    const state = component();
    const template = { id: 't1', name: 'Morning briefing', task: 'Résume ma matinée.', icon: 'sun', agent_id: 'agent-mail',
      schedule: { every: 'weekdays', time: '08:30' }, connectors: ['gmail'], notify_only_when: true };

    expect(state.templateScheduleLabel(template)).toBe('Weekdays at 08:30');
    await state.openRoutineForm(null, template);

    expect(state.routineForm).toMatchObject({ id: null, name: 'Morning briefing', task: 'Résume ma matinée.', agent_id: 'agent-mail',
      every: 'weekdays', time: '08:30', connectors: ['gmail'], notify_only_when: true });
    expect(state.selectedConnectors().map((c) => c.toolkit)).toEqual(['gmail']);
  });

  it('reopens a chat proposal in the form and sends it with the proposal', async () => {
    mocks.get.mockReset();
    mocks.post.mockReset();
    mocks.get.mockImplementation((path) => Promise.resolve(
      path === '/missions/schedules/prop-1' ? { data: { id: 'prop-1', status: 'active', label: 'Rapport du lundi', task: 'Rapport IA.',
        agent_id: 'agent-alone', every: 'week', first_run: '2030-01-07T09:00', credit_cap: 16.5 } }
        : path === '/missions/catalogue' ? { data: { agents: [{ id: 'agent-alone', name: 'Rapports', automation: { enabled: true } }] } }
          : path === '/missions/connectors' ? { data: { data: [] } } : list([]),
    ));
    mocks.post.mockResolvedValue({ data: { id: 'routine-1' } });
    const state = component();

    await state.openProposal('prop-1');
    expect(state.routineForm).toMatchObject({ name: 'Rapport du lundi', task: 'Rapport IA.', agent_id: 'agent-alone', every: 'week',
      time: '09:00', weekday: 1, credit_cap: 16, proposal_id: 'prop-1' });
    await state.saveRoutineForm();
    expect(mocks.post.mock.calls[0][1]).toMatchObject({ proposal_id: 'prop-1', schedule: { every: 'week', time: '09:00', weekday: 1 } });
  });
});
