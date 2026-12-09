// @vitest-environment jsdom

import { existsSync, readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), confirm: vi.fn() }));

vi.mock('../../resources/assets/js/app/api', () => ({ default: { get: mocks.get, post: mocks.post } }));
vi.mock('../../resources/assets/js/base/toast', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock('../../resources/assets/js/base/confirm', () => ({ confirmWindow: mocks.confirm }));
vi.mock('../../resources/assets/js/base/translate', () => ({
  __: (text, vars) => Object.entries(vars || {}).reduce((acc, [k, v]) => acc.replaceAll(k, String(v)), text),
  p__: (_ctx, text) => text,
}));

import { folderProcesses } from '../../resources/assets/js/app/process-runs.js';
import { waitingStore } from '../../resources/assets/js/app/chat-home.js';

const readTemplate = (rel) => readFileSync(resolve(process.cwd(), 'resources/views', rel), 'utf8');

const branchedRun = {
  id: 'run-42',
  status: 'active',
  name: 'Introduction d’un nouveau prospect',
  folder_id: 'f-1',
  launcher_id: 'yves',
  conversation_id: 'conv-1',
  project: { id: 'f-1', name: 'Maison Kora' },
  client_waiting: true,
  waits_for_me: true,
  nodes: [
    { id: 'start', type: 'start' },
    { id: 'brief_in', type: 'if', label: 'Brief déjà reçu = oui', config: { phase: '1. Accueillir' } },
    { id: 'send_mail', type: 'task', label: 'Envoyer le mail', config: { phase: '1. Accueillir' } },
    { id: 'read_brief', type: 'agent', label: 'Lire le brief', config: { phase: '1. Accueillir' } },
    { id: 'client_wait', type: 'client', label: 'Réponse du client', config: { phase: '2. Suivi', from: 'le prospect' } },
    { id: 'end', type: 'end' },
  ],
  edges: [
    { from: 'start', to: 'brief_in', port: 'next' },
    { from: 'brief_in', to: 'read_brief', port: 'yes' },
    { from: 'brief_in', to: 'send_mail', port: 'no' },
    { from: 'send_mail', to: 'read_brief', port: 'next' },
    { from: 'read_brief', to: 'client_wait', port: 'next' },
    { from: 'client_wait', to: 'end', port: 'yes' },
  ],
  steps: {
    brief_in: { status: 'done', port: 'yes' },
    read_brief: { status: 'done', port: 'next' },
    client_wait: { status: 'active', assignee: 'yves', assignee_name: 'Yves Sieni', task_id: 't-client' },
  },
};

describe('UX PR 3 — Unified Project Banner & Projects Landing Page', () => {
  beforeEach(() => {
    mocks.get.mockReset();
    mocks.post.mockReset();
  });

  describe('Project banner helpers on folderProcesses', () => {
    it('detects accurately when a run waits for the current reader vs an autonomous Agent or colleague', () => {
      const proc = folderProcesses('f-1');
      proc.me = 'yves';

      expect(typeof proc.runWaitsForMe).toBe('function');
      expect(typeof proc.bannerStepLine).toBe('function');

      // Active client step assigned to Yves -> waits for me.
      expect(proc.runWaitsForMe(branchedRun)).toBe(true);
      expect(proc.bannerStepLine(branchedRun)).toContain('2. Suivi');
      expect(proc.bannerStepLine(branchedRun)).toContain('Réponse du client');

      // Autonomous Agent working for Yves (not asking) -> does NOT wait for me.
      const agentWorking = {
        ...branchedRun,
        steps: {
          brief_in: { status: 'done', port: 'yes' },
          read_brief: { status: 'active', assignee: 'yves', assignee_name: 'Yves Sieni' },
        },
      };
      expect(proc.runWaitsForMe(agentWorking)).toBe(false);
      expect(proc.bannerStepLine(agentWorking)).toContain('1. Accueillir');
      expect(proc.bannerStepLine(agentWorking)).toContain('Lire le brief');
      expect(proc.bannerStepLine(agentWorking)).toContain('The Agent is working');

      // Agent asking a question to Yves -> waits for me.
      const agentAsking = {
        ...branchedRun,
        steps: {
          brief_in: { status: 'done', port: 'yes' },
          read_brief: { status: 'active', asking: true, assignee: 'yves', assignee_name: 'Yves Sieni' },
        },
      };
      expect(proc.runWaitsForMe(agentAsking)).toBe(true);

      // Step on someone else -> does NOT wait for me.
      const onOther = {
        ...branchedRun,
        steps: {
          brief_in: { status: 'done', port: 'no' },
          send_mail: { status: 'active', assignee: 'koffi', assignee_name: 'Koffi Mensah' },
        },
      };
      expect(proc.runWaitsForMe(onOther)).toBe(false);
      expect(proc.bannerStepLine(onOther)).toContain('Koffi Mensah');
    });
  });

  describe('waitingStore (Projects landing page): client deduplication, on-path progress & inline button scoping', () => {
    it('deduplicates clientWaits when a client task already exists for the same run, and computes accurate on-path progress', async () => {
      mocks.get.mockImplementation((url) => Promise.resolve({
        data: url === '/work-folder-tasks/mine'
          ? {
            data: [
              { id: 't-client', title: 'Réponse du client', folder_id: 'f-1', folder_name: 'Maison Kora', status: 'todo', metadata: { process_run: 'run-42', process_kind: 'client', process_name: branchedRun.name } },
              { id: 't-access', title: 'Accès manquant', folder_id: 'f-1', folder_name: 'Maison Kora', status: 'todo', metadata: { process_run: 'run-42', process_kind: 'access', process_name: branchedRun.name } },
              { id: 't-approve', title: 'Valider', folder_id: 'f-1', folder_name: 'Maison Kora', status: 'todo', metadata: { process_run: 'run-42', process_kind: 'approval', process_name: branchedRun.name } },
            ],
          }
          : url === '/processes/runs/mine'
            ? { me: 'yves', runs: [branchedRun], suggested: [] }
            : { data: [] },
      }));

      const store = waitingStore();
      await store.load();

      // Client response is already in store.tasks -> clientWaits() MUST NOT duplicate it!
      expect(store.clientWaits()).toEqual([]);
      expect(store.count()).toBe(3);

      // On-path progress excludes skipped send_mail (3 on-path steps: brief_in done, read_brief done, client_wait active).
      const prog = store.progress(branchedRun);
      expect(prog.done).toBe(2);
      expect(prog.total).toBe(3);
      expect(prog.percent).toBe(67);

      // Only approval/choice/designate answer inline; client & access get primary Open CTA.
      expect(store.answersHere(store.tasks[0])).toBe(false);
      expect(store.answersHere(store.tasks[1])).toBe(false);
      expect(store.answersHere(store.tasks[2])).toBe(true);
      expect(store.taskIcon(store.tasks[0])).toBe('ti-mail');
      expect(store.taskIcon(store.tasks[1])).toBe('ti-user-plus');
    });
  });

  describe('Template contracts: Project banner on Tout + À faire, continuous V5 bars (zero 44-dash overflow)', () => {
    it('renders active-work.twig on both All and To do tabs in work-folder.twig without 44-dash bars in todo.twig', () => {
      const folderTpl = readTemplate('templates/app/work-folder.twig');
      const todoTpl = readTemplate('snippets/project/todo.twig');
      const activeWorkPath = resolve(process.cwd(), 'resources/views/snippets/project/active-work.twig');

      expect(existsSync(activeWorkPath)).toBe(true);
      const activeWorkTpl = readTemplate('snippets/project/active-work.twig');

      expect(folderTpl).toContain('snippets/project/active-work.twig');
      expect(activeWorkTpl).toContain("activePanel === 'all' || activePanel === 'todo'");
      expect(activeWorkTpl).toContain('data-testid="folder-overview-run"');
      expect(activeWorkTpl).toContain('data-testid="project-agent-line"');
      expect(activeWorkTpl).toContain('Follow in Chat');
      expect(activeWorkTpl).toContain('percent');
      expect(activeWorkTpl).not.toContain('w-3.5 h-1');

      // todo.twig no longer duplicates the run strip or renders 44-dash bars.
      expect(todoTpl).not.toContain('folder-overview-run');
      expect(todoTpl).not.toContain('w-3.5 h-1');
    });

    it('replaces 44-dash progress segments in projects/at-a-glance.twig with a continuous V5 progress bar', () => {
      const glanceTpl = readTemplate('snippets/projects/at-a-glance.twig');

      expect(glanceTpl).not.toContain('w-3.5 h-1');
      expect(glanceTpl).not.toContain('w-36');
      expect(glanceTpl).toContain('percent');
      expect(glanceTpl).toContain('data-testid="projects-run-row"');
      // Critical status (Blocked / waits for you) stays shrink-0 so long project names never truncate it away.
      expect(glanceTpl).toContain('shrink-0 font-medium text-failure');
      expect(glanceTpl).toContain(':title="run.name"');
    });
  });
});
