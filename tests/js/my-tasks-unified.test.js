// @vitest-environment jsdom

import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const mocks = vi.hoisted(() => ({
  get: vi.fn(),
  post: vi.fn(),
  patch: vi.fn(),
  confirmWindow: vi.fn(),
  toastSuccess: vi.fn(),
  toastError: vi.fn(),
  toastShow: vi.fn(),
  alpineComponents: {},
  alpineStores: {},
}));

vi.mock('alpinejs', () => ({
  default: {
    data: (name, factory) => {
      mocks.alpineComponents[name] = factory;
    },
    store: (name) => mocks.alpineStores[name] || {},
  },
}));
vi.mock('../../resources/assets/js/app/api', () => ({
  default: { get: mocks.get, post: mocks.post, patch: mocks.patch },
}));
vi.mock('../../resources/assets/js/base/toast', () => ({
  toast: { success: mocks.toastSuccess, error: mocks.toastError, show: mocks.toastShow },
}));
vi.mock('../../resources/assets/js/base/confirm', () => ({
  confirmWindow: mocks.confirmWindow,
}));
vi.mock('../../resources/assets/js/base/translate', () => ({
  __: (text, vars) => Object.entries(vars || {}).reduce((acc, [k, v]) => acc.replaceAll(k, String(v)), text),
  p__: (_ctx, text) => text,
}));

import * as taskPaneModule from '../../resources/assets/js/app/task-pane.js';
import * as myTasksModule from '../../resources/assets/js/app/my-tasks.js';

const readTemplate = (rel) => readFileSync(resolve(process.cwd(), 'resources/views', rel), 'utf8');

describe('UX PR 4 — Unified My tasks list, Project To do rows & single right task pane', () => {
  beforeEach(() => {
    mocks.get.mockReset();
    mocks.post.mockReset();
    mocks.patch.mockReset();
    mocks.confirmWindow.mockReset().mockResolvedValue(true);
    mocks.toastSuccess.mockReset();
    mocks.toastError.mockReset();
    mocks.toastShow.mockReset();
    mocks.alpineComponents = {};
    mocks.alpineStores = { workspace: { credit_balance: 500 }, user: { first_name: 'Yves', last_name: 'Sieni' } };
    window.sidebar = { open: vi.fn(), close: vi.fn(), isOpen: vi.fn(() => false) };
  });

  describe('Shared subtle task icon grammar (taskIconSpec)', () => {
    it('differentiates task kinds solely by clean subtle icons while leaving plain tasks checkable', () => {
      expect(typeof taskPaneModule.taskIconSpec).toBe('function');

      expect(taskPaneModule.taskIconSpec({ is_agent_mission: true })).toEqual({ icon: 'ti-sparkles', tone: 'text-content-dimmed' });
      expect(taskPaneModule.taskIconSpec({ status: 'todo', metadata: { agent_question: { fingerprint: 'fp' } } })).toEqual({ icon: 'ti-sparkles', tone: 'text-content-dimmed' });
      expect(taskPaneModule.taskIconSpec({ status: 'todo', metadata: { process_run: 'r1', process_kind: 'incident', process_incident: { blocked: true } } })).toEqual({ icon: 'ti-alert-circle', tone: 'text-failure' });
      expect(taskPaneModule.taskIconSpec({ status: 'todo', metadata: { process_run: 'r1', process_kind: 'client' } })).toEqual({ icon: 'ti-mail', tone: 'text-content-dimmed' });
      expect(taskPaneModule.taskIconSpec({ status: 'todo', metadata: { process_run: 'r1', process_kind: 'access' } })).toEqual({ icon: 'ti-user-plus', tone: 'text-content-dimmed' });
      expect(taskPaneModule.taskIconSpec({ status: 'todo', metadata: { process_run: 'r1', process_kind: 'present' } })).toEqual({ icon: 'ti-presentation', tone: 'text-content-dimmed' });
      expect(taskPaneModule.taskIconSpec({ status: 'todo', metadata: { process_run: 'r1', process_kind: 'approval' } })).toEqual({ icon: 'ti-circle-check', tone: 'text-content-dimmed' });
      expect(taskPaneModule.taskIconSpec({ status: 'todo', metadata: {} })).toBeNull();
    });
  });

  describe('Unified My tasks list (waiting Agents as first-class task rows)', () => {
    it('adapts waiting Agents into unified task items, includes them in todo count/search/attention group, and opens them in the right task pane', async () => {
      expect(typeof myTasksModule.agentAsTask).toBe('function');

      const mission = {
        id: 'm-video',
        agent_label: 'Studio vidéo',
        status: 'waiting_budget',
        prompt: 'Générer une image verticale au format 9:16',
        folder: 'Chaîne vidéo cuisine',
        conversation_id: 'conv-vid',
        created_at: 1796800000,
      };
      const adapted = myTasksModule.agentAsTask(mission);
      expect(adapted.id).toBe('mission:m-video');
      expect(adapted.is_agent_mission).toBe(true);
      expect(adapted.mission_id).toBe('m-video');
      expect(adapted.title).toBe('Studio vidéo');
      expect(adapted.folder_name).toBe('Chaîne vidéo cuisine');

      mocks.get.mockImplementation((url) => {
        if (url === '/work-folder-tasks/mine') {
          return Promise.resolve({
            data: {
              data: [
                { id: 't-approve', title: 'Valider le devis', status: 'todo', folder_id: 'f1', folder_name: 'test', metadata: { process_run: 'r1', process_kind: 'approval', process_name: 'Nouveau prospect' } },
                { id: 't-plain', title: 'Appeler le fournisseur', status: 'todo', folder_id: 'f2', folder_name: 'Personnel', metadata: {} },
              ],
            },
          });
        }
        if (url === '/missions') {
          return Promise.resolve({ data: { data: [mission] } });
        }
        return Promise.resolve({ data: { data: [] } });
      });

      myTasksModule.myTasksView();
      const vm = mocks.alpineComponents.myTasks();
      await vm.load('todo');

      // Count includes waiting Agents + tasks (3 total).
      expect(vm.count('todo')).toBe(3);

      // Search filters waiting Agents seamlessly alongside tasks.
      vm.query = 'studio';
      expect(vm.shown().map((t) => t.id)).toEqual(['mission:m-video']);
      vm.query = '';

      // Top collapsible group ('attention' / To decide) holds waiting Agents + decisions; plain tasks stay in date groups.
      const groups = vm.groups();
      expect(groups[0].key).toBe('attention');
      expect(groups[0].tasks.map((t) => t.id)).toEqual(['mission:m-video', 't-approve']);
      expect(groups.find((g) => g.key === 'none').tasks.map((t) => t.id)).toEqual(['t-plain']);

      // Clicking a waiting Agent row opens the shared right task pane (NOT a hard redirect).
      const opened = [];
      const listener = (e) => opened.push(e.detail);
      window.addEventListener('task-open', listener);
      vm.openTask(adapted);
      window.removeEventListener('task-open', listener);

      expect(vm.openTaskId).toBe('mission:m-video');
      expect(opened[0]).toEqual(expect.objectContaining({ missionId: 'm-video', mission }));
    });
  });

  describe('Unified right task pane (tasks + waiting Agents + collapsible More details)', () => {
    it('folds secondary metadata under More details for process/decision tasks and keeps it open for plain tasks', async () => {
      taskPaneModule.taskPaneView();
      const pane = mocks.alpineComponents.taskPane();
      pane.$watch = vi.fn();

      const decisionTask = {
        id: 't-approve',
        title: 'Valider le devis',
        status: 'todo',
        folder_id: 'f1',
        folder_name: 'test',
        metadata: { process_run: 'r1', process_kind: 'approval', process_name: 'Nouveau prospect' },
      };
      const plainTask = {
        id: 't-plain',
        title: 'Appeler le fournisseur',
        status: 'todo',
        folder_id: 'f2',
        folder_name: 'Personnel',
        metadata: {},
      };

      mocks.get.mockImplementation((url) => {
        if (url === '/work-folder-tasks/t-approve') return Promise.resolve({ data: decisionTask });
        if (url === '/work-folder-tasks/t-plain') return Promise.resolve({ data: plainTask });
        return Promise.resolve({ data: { data: [] } });
      });

      await pane.open({ id: 't-approve', task: decisionTask });
      expect(pane.detailsOpen).toBe(false);

      await pane.open({ id: 't-plain', task: plainTask });
      expect(pane.detailsOpen).toBe(true);
    });

    it('stops asking for an answer already given, even when the card cannot be reloaded (20/12)', async () => {
      taskPaneModule.taskPaneView();
      const pane = mocks.alpineComponents.taskPane();
      pane.$watch = vi.fn();
      const task = { id: 't-approve', title: 'Valider le devis', status: 'todo', folder_id: 'f1', metadata: { process_run: 'r1', process_node: 'check', process_kind: 'approval' } };
      mocks.get.mockImplementation((url) => (url === '/work-folder-tasks/t-approve' ? Promise.resolve({ data: task }) : Promise.resolve({ data: { data: [] } })));
      await pane.open({ id: 't-approve', task });

      mocks.post.mockResolvedValueOnce({ data: { status: 'done' } });
      mocks.get.mockImplementation((url) => (url === '/work-folder-tasks/t-approve' ? Promise.reject(new Error('502')) : Promise.resolve({ data: { data: [] } })));
      await pane.answer('approve');
      await new Promise((done) => setTimeout(done));

      expect(mocks.post).toHaveBeenCalledWith('/processes/runs/r1/approve', expect.objectContaining({ node: 'check' }), expect.anything());
      expect(pane.task.status).toBe('done');
    });

    it('opens a waiting Agent mission in the same right task pane and handles budget continue, approval decision, and stop', async () => {
      taskPaneModule.taskPaneView();
      const pane = mocks.alpineComponents.taskPane();
      pane.$watch = vi.fn();

      const budgetMission = {
        id: 'm-video',
        agent_label: 'Studio vidéo',
        status: 'waiting_budget',
        prompt: 'Générer une image verticale au format 9:16',
        conversation_id: 'conv-vid',
        committed_credits: 200,
        credit_cap: 200,
        budget_missing: 336,
        auto_budget: false,
        operations: [],
      };
      mocks.get.mockResolvedValueOnce({ data: budgetMission });
      await pane.open({ missionId: 'm-video', mission: budgetMission });

      expect(window.sidebar.open).toHaveBeenCalledWith('task');
      expect(pane.agentMission?.id).toBe('m-video');
      expect(pane.task).toBeNull();
      expect(pane.agentHref()).toBe('/app/chat/conv-vid');
      // Signed budget top-up pre-fills a smart default so « Add and continue » is immediately enabled in 1 click.
      expect(pane.agentExtraBudget).toBe('800');

      // Continue budget posts to /missions/:id/budget with the pre-filled amount and dispatches task-changed.
      mocks.post.mockResolvedValueOnce({ data: { ...budgetMission, status: 'running' } });
      const changed = [];
      const onChanged = (e) => changed.push(e.detail);
      window.addEventListener('task-changed', onChanged);
      await pane.continueAgentBudget();
      window.removeEventListener('task-changed', onChanged);

      expect(mocks.post).toHaveBeenCalledWith(
        '/missions/m-video/budget',
        expect.objectContaining({ additional_credits: 800, accept_credit_cap: true }),
        expect.objectContaining({ errorHandler: false }),
      );
      expect(changed.length).toBe(1);

      // Stop waiting mission asks for confirmation first: cancelling the modal does NOT call /cancel.
      mocks.confirmWindow.mockResolvedValueOnce(false);
      await pane.stopAgentMission();
      expect(mocks.confirmWindow).toHaveBeenCalledTimes(1);
      expect(mocks.post).toHaveBeenCalledTimes(1);

      // Confirming the sober modal posts to /missions/:id/cancel.
      mocks.confirmWindow.mockResolvedValueOnce(true);
      mocks.post.mockResolvedValueOnce({ data: { ...budgetMission, status: 'cancelled' } });
      await pane.stopAgentMission();
      expect(mocks.post).toHaveBeenCalledWith(
        '/missions/m-video/cancel',
        {},
        expect.objectContaining({ errorHandler: false }),
      );
    });
  });

  describe('Template contracts — Radical minimalism & strict component invariance', () => {
    it('removes boxed Agents waiting and To decide containers plus inline inputs/buttons from my-tasks.twig', () => {
      const tpl = readTemplate('templates/app/my-tasks.twig');

      expect(tpl).not.toContain('agents-waiting.twig');
      expect(tpl).not.toContain('data-testid="my-tasks-decisions"');
      expect(tpl).not.toContain('Reason if refused');
      expect(tpl).not.toContain('See incident');
      expect(tpl).not.toContain('The client said yes');
      expect(tpl).not.toContain('Share project');
      expect(tpl).not.toContain('box hover:border-line');
      expect(tpl).toContain('rowIcon(task)');
      // Wide secondary columns tuck away when the right task pane is open so titles stay readable at 1280px+.
      expect(tpl).toContain('x-show="!openTaskId"');
    });

    it('renders waiting Agent actions and collapsible More details inside the unified task-pane.twig', () => {
      const tpl = readTemplate('snippets/task-pane.twig');

      expect(tpl).toContain('data-testid="task-pane-agent-mission"');
      expect(tpl).toContain('data-testid="task-pane-more-details"');
      expect(tpl).toContain('data-testid="task-pane-mark-done"');
      expect(tpl).toContain('detailsOpen');
    });

    it('strips redundant inline Answer in the Chat buttons from Project To do rows (snippets/project/task-row.twig)', () => {
      const tpl = readTemplate('snippets/project/task-row.twig');

      expect(tpl).not.toContain('data-testid="project-task-chat"');
      expect(tpl).not.toContain('Answer in the Chat');
      expect(tpl).not.toContain('opacity-50');
      expect(tpl).toContain('taskIcon(task)');
    });
  });

  describe('PR B — Unified operational alerts in My tasks & right task pane', () => {
    it('adapts webhook_failed alerts into unified task rows, counts them, and opens them in the right task pane', async () => {
      expect(typeof myTasksModule.alertAsTask).toBe('function');

      const alert = {
        id: 'alert-1',
        type: 'webhook_failed',
        subject_id: 'proc-1',
        status: 'open',
        title: 'Nouveau prospect : un appel externe a échoué',
        summary: 'Réponses manquantes : Nom du prospect.',
        href: '/app/processes',
        action_label: 'Open',
        meta: {
          process_id: 'proc-1',
          process_name: 'Nouveau prospect',
          delivery_id: 'del-99',
          failed_count: 3,
          error_code: 'missing_answers',
          missing: ['Nom du prospect'],
          mapped_answers: { Email: 'contact@atelier.ci' },
          source: 'Typeform',
        },
        created_at: 1796800100,
        updated_at: 1796800200,
      };

      const adapted = myTasksModule.alertAsTask(alert);
      expect(adapted.id).toBe('alert:alert-1');
      expect(adapted.is_operational_alert).toBe(true);
      expect(adapted.alert_id).toBe('alert-1');
      expect(adapted.title).toBe(alert.title);
      expect(taskPaneModule.taskIconSpec(adapted)).toEqual({ icon: 'ti-alert-triangle', tone: 'text-failure' });
      expect(taskPaneModule.taskIconSpec({ is_operational_alert: true, metadata: { alert_type: 'connector_disconnected' } })).toEqual({ icon: 'ti-plug-off', tone: 'text-failure' });
      expect(taskPaneModule.taskIconSpec({ is_operational_alert: true, metadata: { alert_type: 'credits_low' } })).toEqual({ icon: 'ti-coins', tone: 'text-failure' });

      mocks.get.mockImplementation((url) => {
        if (url === '/operational-alerts') {
          return Promise.resolve({ data: { data: [alert] } });
        }
        return Promise.resolve({ data: { data: [] } });
      });

      myTasksModule.myTasksView();
      const vm = mocks.alpineComponents.myTasks();
      await vm.load('todo');

      expect(vm.count('todo')).toBe(1);
      expect(vm.groups()[0].key).toBe('attention');
      expect(vm.groups()[0].tasks[0].id).toBe('alert:alert-1');
      expect(vm.stateLabel(adapted)).toContain('3');
      expect(vm.stateTone(adapted)).toContain('text-failure');

      // Open the alert in the unified right task pane, fill the missing answer, and replay it.
      taskPaneModule.taskPaneView();
      const pane = mocks.alpineComponents.taskPane();
      await pane.open({ id: adapted.id, alertId: alert.id, alert });

      expect(pane.operationalAlert?.id).toBe('alert-1');
      expect(pane.alertMissingFields()).toEqual(['Nom du prospect']);
      expect(pane.alertHasReplay()).toBe(true);
      // Must NOT render a duplicate Replay/Open link when replay is available or href is /app/tasks.
      expect(pane.alertHasExternalLink()).toBe(false);

      // External destinations (e.g. PR D connector reconnect) DO render their link cleanly.
      await pane.open({
        id: 'alert:conn-1',
        alertId: 'conn-1',
        alert: { id: 'conn-1', type: 'connector_disconnected', title: 'Gmail', summary: 'Disconnected', href: '/app/settings/connectors', action_label: 'Reconnect', meta: {} },
      });
      expect(pane.alertHasReplay()).toBe(false);
      expect(pane.alertHasExternalLink()).toBe(true);

      // Re-open the webhook_failed alert to test replay & dismiss.
      await pane.open({ id: adapted.id, alertId: alert.id, alert });

      pane.alertAnswers['Nom du prospect'] = 'Atelier Baoulé';
      mocks.post.mockResolvedValueOnce({ data: { id: 'del-99', status: 'started', run_id: 'run-7' } });

      const changed = [];
      const onChanged = (e) => changed.push(e.detail);
      window.addEventListener('task-changed', onChanged);
      await pane.replayOperationalAlert();
      window.removeEventListener('task-changed', onChanged);

      expect(mocks.post).toHaveBeenCalledWith(
        '/processes/proc-1/webhook/deliveries/del-99/replay',
        { answers: { Email: 'contact@atelier.ci', 'Nom du prospect': 'Atelier Baoulé' } },
        expect.objectContaining({ errorHandler: false }),
      );
      expect(changed.length).toBe(1);
      expect(window.sidebar.close).toHaveBeenCalled();

      // Dismissing an alert calls POST /operational-alerts/:id/dismiss and dispatches task-changed.
      await pane.open({ id: adapted.id, alertId: alert.id, alert });
      mocks.post.mockResolvedValueOnce({ data: { ok: true } });
      await pane.dismissOperationalAlert();
      expect(mocks.post).toHaveBeenCalledWith(
        '/operational-alerts/alert-1/dismiss',
        {},
        expect.objectContaining({ errorHandler: false }),
      );
    });

    it('renders operational alert replay & dismiss controls inside snippets/task-pane.twig', () => {
      const tpl = readTemplate('snippets/task-pane.twig');
      expect(tpl).toContain('data-testid="task-pane-operational-alert"');
      expect(tpl).toContain('data-testid="task-pane-alert-replay"');
      expect(tpl).toContain('data-testid="task-pane-alert-dismiss"');
      expect(tpl).toContain('alertHasExternalLink()');
      expect(tpl).toContain('impacted_processes');

      // PR E: discrete credit-alert settings block on /app/billing.
      const billingTpl = readTemplate('templates/app/billing/overview.twig');
      expect(billingTpl).toContain('data-testid="billing-credit-alerts"');
    });
  });
});

it('loads every component of the Agents file by its name, on whichever page uses it', () => {
    const source = readFileSync('resources/assets/js/app/agents-waiting.js', 'utf8');
    const loader = readFileSync('resources/assets/js/app/index.js', 'utf8').match(/names: \[(.*)\],\s*load: \(\) => import\('\.\/agents-waiting\.js'\)/)[1];
    for (const [, name] of source.matchAll(/Alpine\.data\('(\w+)'/g)) expect(loader).toContain(`'${name}'`);
});
