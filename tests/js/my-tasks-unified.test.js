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
        committed_credits: 242,
        credit_cap: 200,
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
      expect(pane.agentExtraBudget).toBe('250');

      // Continue budget posts to /missions/:id/budget with the pre-filled amount and dispatches task-changed.
      mocks.post.mockResolvedValueOnce({ data: { ...budgetMission, status: 'running' } });
      const changed = [];
      const onChanged = (e) => changed.push(e.detail);
      window.addEventListener('task-changed', onChanged);
      await pane.continueAgentBudget();
      window.removeEventListener('task-changed', onChanged);

      expect(mocks.post).toHaveBeenCalledWith(
        '/missions/m-video/budget',
        expect.objectContaining({ additional_credits: 250, accept_credit_cap: true }),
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
});
