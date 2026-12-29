// @vitest-environment jsdom

import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const mocks = vi.hoisted(() => ({ get: vi.fn() }));

vi.mock('../../resources/assets/js/app/api', () => ({ default: { get: mocks.get } }));
vi.mock('../../resources/assets/js/base/translate', () => ({
  __: (text, vars) => Object.entries(vars || {}).reduce((acc, [k, v]) => acc.replaceAll(k, String(v)), text),
  p__: (_ctx, text) => text,
}));

const readTemplate = (rel) => readFileSync(resolve(process.cwd(), 'resources/views', rel), 'utf8');

describe('UX PR 5 — Launch a process from Chat (+ menu, max 3 chips, instant search modal for 100+ processes)', () => {
  beforeEach(() => {
    mocks.get.mockReset();
    window.modal = { open: vi.fn(), close: vi.fn() };
  });

  it('exports processLaunchMixin and launchProcessPrompt for clean elicitation handoff without custom forms', async () => {
    const mod = await import('../../resources/assets/js/app/chat-process-launch.js');
    expect(typeof mod.launchProcessPrompt).toBe('function');
    expect(typeof mod.processLaunchMixin).toBe('function');

    expect(mod.launchProcessPrompt({ name: 'Introduction d’un nouveau prospect' }))
      .toBe('Launch the process « Introduction d’un nouveau prospect »');

    // Simulate 120 launchable processes (page 1 = 30, page 2 = 30).
    mocks.get.mockImplementation((_url, params = {}) => {
      const q = String(params.q || '').toLowerCase();
      const offset = Number(params.offset || 0);
      if (q === 'prospect') {
        return Promise.resolve({
          data: {
            total: 120,
            filtered_total: 1,
            has_more: false,
            data: [{ id: 'p-prospect', name: 'Introduction d’un nouveau prospect', description: 'Qualification', step_count: 42 }],
          },
        });
      }
      return Promise.resolve({
        data: {
          total: 120,
          filtered_total: 120,
          has_more: offset === 0,
          data: offset === 0
            ? [
              { id: 'p-1', name: 'Introduction d’un nouveau prospect', description: 'Qualification', step_count: 42 },
              { id: 'p-2', name: 'Onboarding client', description: 'Accueil', step_count: 10 },
              { id: 'p-3', name: 'Validation facture', description: 'Compta', step_count: 5 },
              { id: 'p-4', name: 'Audit SEO', description: 'Technique', step_count: 8 },
            ]
            : [{ id: 'p-5', name: 'Processus #31', description: '', step_count: 4 }],
        },
      });
    });

    const host = {
      prompt: '',
      isProcessing: false,
      modalName: (name) => `chat-${name}`,
      $nextTick: (cb) => cb(),
      submit: vi.fn(),
      ...mod.processLaunchMixin(),
    };

    await host.loadLaunchableProcesses(true);
    expect(host.launchableProcessesTotal).toBe(120);
    expect(host.launchableProcesses.length).toBe(4);
    expect(host.processLaunchHasMore).toBe(true);

    // Load more appends next page cleanly.
    await host.loadMoreLaunchableProcesses();
    expect(host.processLaunchResults.map((p) => p.id)).toContain('p-5');
    expect(host.processLaunchHasMore).toBe(false);

    // Search filters cleanly on server.
    host.processLaunchQuery = 'prospect';
    await host.searchLaunchableProcesses(true);
    expect(host.processLaunchResults.map((p) => p.id)).toEqual(['p-prospect']);

    // Keyboard navigation and launch closes modal, sets prompt, and submits to trigger existing elicitation card.
    host.moveProcessLaunch(1);
    expect(host.processLaunchActive).toBe(0);
    host.launchProcessInChat(host.processLaunchResults[0]);

    expect(window.modal.close).toHaveBeenCalled();
    expect(host.prompt).toBe('Launch the process « Introduction d’un nouveau prospect »');
    expect(host.submit).toHaveBeenCalledTimes(1);
  });

  it('wires + > Launch a process in composer.twig, max 3 discrete chips in chat.twig, and ⌘K-style modal in modals.twig', () => {
    const composerTpl = readTemplate('snippets/chat/composer.twig');
    const chatTpl = readTemplate('templates/app/chat.twig');
    const modalsTpl = readTemplate('snippets/chat/modals.twig');

    expect(composerTpl).toContain('-process-launch-open');
    expect(composerTpl).toContain('openProcessLauncher()');

    // Empty Chat: max 3 discrete chips + All processes… (never renders 100 forms!).
    expect(chatTpl).toContain('data-testid="chat-process-chips"');
    expect(chatTpl).toContain('.slice(0, 3)');
    expect(chatTpl).toContain('data-testid="chat-process-all"');
    expect(chatTpl).toContain('launchableProcessesTotal > 3');

    // ⌘K-style instant search modal with keyboard hints, clear & close buttons, backdrop dismiss, and pagination.
    expect(modalsTpl).toContain('data-testid="process-launch-modal"');
    expect(modalsTpl).toContain('data-testid="process-launch-search"');
    expect(modalsTpl).toContain('data-testid="process-launch-clear"');
    expect(modalsTpl).toContain('data-testid="process-launch-close"');
    expect(modalsTpl).toContain("if ($event.target === $el) window.modal?.close()");
    expect(modalsTpl).toContain('data-testid="process-launch-load-more"');
    expect(modalsTpl).toContain('role="listbox"');

    // Step 2 UX: Project picker stays visible in composer whenever no project is linked,
    // and work-folder-context modal supports contextual pending process + inline quick-create.
    expect(composerTpl).toContain('data-testid="chat-project-picker"');
    expect(composerTpl).not.toContain('x-if="!conversation && !$data.selectedWorkFolderId');
    expect(modalsTpl).toContain('data-testid="work-folder-pending-process"');
    expect(modalsTpl).toContain('data-testid="work-folder-quick-create-toggle"');
    expect(modalsTpl).toContain('data-testid="work-folder-quick-create-form"');
    expect(modalsTpl).toContain('data-testid="work-folder-tabs"');
    expect(modalsTpl).toContain('data-testid="work-folder-tab-projects"');
    expect(modalsTpl).toContain('data-testid="work-folder-tab-subfolders"');
    expect(modalsTpl).toContain('data-testid="work-folder-tab-teams"');
  });

  it('takes the process the Processes page hands over, once', async () => {
    const mod = await import('../../resources/assets/js/app/chat-process-launch.js');
    expect(mod.takeProcessLaunch()).toBeNull();
    sessionStorage.setItem('avatawork:process-launch', JSON.stringify({ id: 'p-1', name: 'Onboarding' }));
    expect(mod.takeProcessLaunch()).toEqual({ id: 'p-1', name: 'Onboarding' });
    expect(mod.takeProcessLaunch()).toBeNull();
  });

  it('intercepts process launch without a linked project, opens the project picker, and resumes once linked', async () => {
    const mod = await import('../../resources/assets/js/app/chat-process-launch.js');
    const proc = { id: 'p-1', name: 'Introduction d’un nouveau prospect' };
    const host = {
      prompt: '',
      isProcessing: false,
      selectedWorkFolderId: null,
      openWorkFolderPicker: vi.fn(),
      $nextTick: (cb) => cb(),
      submit: vi.fn(),
      ...mod.processLaunchMixin(),
    };

    // Without a project: stores pendingProcessLaunch, opens work-folder picker, does NOT submit prematurely.
    host.launchProcessInChat(proc);
    expect(host.pendingProcessLaunch).toEqual(proc);
    expect(host.openWorkFolderPicker).toHaveBeenCalledWith({ keepPending: true });
    expect(host.submit).not.toHaveBeenCalled();

    // Once a project is linked, re-invoking launches immediately.
    host.selectedWorkFolderId = 'wf-123';
    host.launchProcessInChat(proc);
    expect(host.pendingProcessLaunch).toBeNull();
    // The very process pressed goes with the message: another may bear its name (29/12).
    expect(host.launchingProcess.id).toBe(proc.id);
    expect(readFileSync(resolve(process.cwd(), 'resources/assets/js/app/chat.js'), 'utf8')).toContain("data.append('process_id', this.launchingProcess.id)");
    expect(host.prompt).toBe('Launch the process « Introduction d’un nouveau prospect »');
    expect(host.submit).toHaveBeenCalledTimes(1);
  });
});
