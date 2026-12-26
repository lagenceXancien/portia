// @vitest-environment jsdom

import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const mocks = vi.hoisted(() => ({
  post: vi.fn(),
  delete: vi.fn(),
  confirm: vi.fn(),
  toastSuccess: vi.fn(),
  toastError: vi.fn(),
}));

vi.mock('../../resources/assets/js/app/api', () => ({
  default: { post: mocks.post, delete: mocks.delete },
}));
vi.mock('../../resources/assets/js/base/confirm', () => ({
  confirmWindow: mocks.confirm,
}));
vi.mock('../../resources/assets/js/base/toast', () => ({
  toast: { success: mocks.toastSuccess, error: mocks.toastError },
}));
vi.mock('../../resources/assets/js/base/translate', () => ({
  __: (text, vars) => Object.entries(vars || {}).reduce((acc, [k, v]) => acc.replaceAll(k, String(v)), text),
  p__: (_ctx, text) => text,
}));

const readTemplate = (rel) => readFileSync(resolve(process.cwd(), 'resources/views', rel), 'utf8');

describe('LLM-generated, server-verified dynamic follow-up actions (↳ ...)', () => {
  beforeEach(() => {
    mocks.post.mockReset().mockResolvedValue({ data: {} });
    mocks.delete.mockReset().mockResolvedValue({ data: {} });
    mocks.confirm.mockReset().mockResolvedValue(true);
    mocks.toastSuccess.mockReset();
    mocks.toastError.mockReset();
  });

  it('parses server-verified items and executes prompt, reply, open_task, open_process, process_adapt, stop_process, and delete_item', async () => {
    const mod = await import('../../resources/assets/js/app/chat-follow-ups.js');

    const part = {
      name: 'suggest_follow_ups',
      result: JSON.stringify({
        items: [
          { id: 'fu-1', label: 'Préparer un WhatsApp', kind: 'prompt', prompt: 'Rédige un WhatsApp court pour Maison Solène', primary: true },
          { id: 'fu-2', label: 'Coller le brief', kind: 'reply', prefill: 'Voici le brief : ' },
          { id: 'fu-3', label: 'Ouvrir la tâche', kind: 'open_task', task_id: 'task-1' },
          { id: 'fu-4', label: 'Voir les phases', kind: 'open_process', run_id: 'run-1', folder_id: 'wf-1', name: 'Intro prospect' },
          { id: 'fu-5', label: 'Réessayer l’analyse', kind: 'process_adapt', action: 'retry', run_id: 'run-1', node_id: 'n-3', folder_id: 'wf-1' },
          { id: 'fu-6', label: 'Arrêter le processus', kind: 'stop_process', run_id: 'run-1', folder_id: 'wf-1', name: 'Intro prospect' },
          { id: 'fu-7', label: 'Supprimer le brouillon', kind: 'delete_item', target_type: 'document', target_id: 'doc-9', target_title: 'Brouillon' },
          { id: 'fu-8', label: 'Complet', kind: 'process_choose', run_id: 'run-1', node_id: 'n-4', option: 0, folder_id: 'wf-1', primary: true },
        ],
      }),
    };

    const items = mod.parseFollowUpItems(part);
    expect(items).toHaveLength(8);

    const host = {
      prompt: '',
      isProcessing: false,
      hasActiveGeneration: false,
      canContinueConversation: true,
      selectedWorkFolderId: 'wf-1',
      tree: [{ index: 0, children: [{ id: 'm-1' }] }, { index: 0, children: [{ id: 'm-2' }] }],
      $nextTick: (cb) => cb(),
      submit: vi.fn(),
      focusProcessRun: vi.fn(),
      ...mod.followUpsMixin(),
    };

    expect(host.isLatestMessage({ id: 'm-1' })).toBe(false);
    expect(host.isLatestMessage({ id: 'm-2' })).toBe(true);

    // 1. prompt -> sends what the button says, not the hidden prompt
    await host.executeFollowUp(items[0]);
    expect(host.prompt).toBe('Préparer un WhatsApp');
    expect(host.submit).toHaveBeenCalledTimes(1);

    // The Agent an answer named without calling it: the button hands it the work.
    host.chooseAgent = vi.fn();
    await host.executeFollowUp({ id: 'fu-9', label: 'Oui, confiez-le à Studio vidéo', kind: 'prompt', agent_id: 'studio' });
    expect(host.chooseAgent).toHaveBeenCalledWith('studio');
    expect(host.submit).toHaveBeenCalledTimes(2);
    host.submit.mockClear();

    // 2. reply -> prefills and dispatches chat-reply-step
    const replySpy = vi.fn();
    window.addEventListener('chat-reply-step', replySpy, { once: true });
    await host.executeFollowUp(items[1]);
    expect(host.prompt).toBe('Voici le brief : ');
    expect(replySpy).toHaveBeenCalledTimes(1);

    // 3. open_task -> dispatches task-open
    const taskSpy = vi.fn();
    window.addEventListener('task-open', taskSpy, { once: true });
    await host.executeFollowUp(items[2]);
    expect(taskSpy).toHaveBeenCalledTimes(1);
    expect(taskSpy.mock.calls[0][0].detail).toEqual({ id: 'task-1' });

    // 4. open_process -> focuses right side pane
    await host.executeFollowUp(items[3]);
    expect(host.focusProcessRun).toHaveBeenCalledWith({ runId: 'run-1', folderId: 'wf-1', name: 'Intro prospect' });

    // 5. process_adapt (retry) -> posts to /processes/runs/:id/retry
    await host.executeFollowUp(items[4]);
    expect(mocks.post).toHaveBeenCalledWith('/processes/runs/run-1/retry', { node: 'n-3' }, { errorHandler: false });
    expect(mocks.toastSuccess).toHaveBeenCalled();

    // 6. stop_process -> confirms and cancels
    await host.executeFollowUp(items[5]);
    expect(mocks.confirm).toHaveBeenCalled();
    expect(mocks.post).toHaveBeenCalledWith('/processes/runs/run-1/cancel', { node: '' }, { errorHandler: false });

    // 7. delete_item -> confirms with danger:true and deletes /library/:id
    await host.executeFollowUp(items[6]);
    expect(mocks.confirm).toHaveBeenLastCalledWith(expect.objectContaining({ danger: true }));
    expect(mocks.delete).toHaveBeenCalledWith('/library/doc-9', { errorHandler: false });

    // 8. process_choose -> posts choice option to /processes/runs/:id/choose and syncs run
    const chooseSpy = vi.fn();
    window.addEventListener('process-run-updated', chooseSpy, { once: true });
    await host.executeFollowUp(items[7]);
    expect(mocks.post).toHaveBeenCalledWith('/processes/runs/run-1/choose', { node: 'n-4', option: 0 }, { errorHandler: false });
    expect(chooseSpy).toHaveBeenCalledTimes(1);
    expect(mocks.toastSuccess).not.toHaveBeenCalledWith('Answer recorded.');
  });

  it('wires follow-ups above the message footer, shows Agent report previews, and renders choice options as follow-up rows', () => {
    const msgTpl = readTemplate('snippets/cards/message.twig');
    const followUpsTpl = readTemplate('snippets/chat/follow-ups.twig');
    const workflowTpl = readTemplate('snippets/chat/workflow-card.twig');
    const stepActionsTpl = readTemplate('snippets/process-step-actions.twig');
    const sidePanelTpl = readTemplate('snippets/chat/side-panel.twig');

    expect(msgTpl).toContain("part.name === 'suggest_follow_ups'");
    expect(msgTpl).toContain('snippets/chat/follow-ups.twig');
    expect(msgTpl).toContain('.process_handoff');
    expect(msgTpl).toContain('.process_user_action');
    // Follow-up rows belong to the answer: above its action bar (Yves, 17/12).
    expect(msgTpl.indexOf('snippets/chat/follow-ups.twig')).toBeLessThan(msgTpl.lastIndexOf('avata-message-footer'));

    expect(followUpsTpl).toContain('data-testid="chat-follow-ups"');
    expect(followUpsTpl).toContain('data-testid="chat-follow-up-item"');
    // The cleaner thread (18/12): follow-ups are the buttons of an action card, the main one in full.
    expect(followUpsTpl).toContain('chat-card-actions');
    expect(followUpsTpl).toContain(`:class="!item.primary && 'button-outline'"`);
    expect(followUpsTpl).not.toContain('ti-corner-down-right');
    expect(followUpsTpl).toContain('executeFollowUp(item)');

    // Agent report opens in right Canvas Artifact pane from message deliverable cards, follow-ups, and Phases pane.
    expect(sidePanelTpl).toContain('data-testid="work-process-step-report"');
    expect(sidePanelTpl).toContain('$store.canvas.openDocument(');
    expect(followUpsTpl).toContain('$store.canvas.openDocument(');
    expect(msgTpl).toContain('$store.canvas.openDocument(');

    // Choice options in step-actions render as calm Claude-style follow-up rows (↳), not boxy bordered buttons.
    expect(stepActionsTpl).toContain('data-testid="process-choice-followup"');
    expect(stepActionsTpl).toContain('data-testid="process-step-choices"');

    // Bottom progress strip is fixed directly above the composer bar (outside the conversation) and carries the waiting step's gestures again (43f12b912 had removed them, 16/12).
    const chatTpl = readTemplate('templates/app/chat.twig');
    const canvasTpl = readTemplate('snippets/canvas.twig');
    expect(canvasTpl).toContain('data-testid="canvas-open-editor"');
    expect(chatTpl).toContain('data-testid="workflow-bottom-dock"');
    expect(chatTpl.indexOf('data-testid="workflow-bottom-dock"')).toBeGreaterThan(chatTpl.indexOf('{% block footer %}'));
    expect(chatTpl.indexOf('data-testid="workflow-bottom-dock"')).toBeLessThan(chatTpl.indexOf('snippets/chat/composer.twig'));
    expect(chatTpl).toContain('docked: true');
    expect(msgTpl).toContain('data-testid="workflow-launch-marker"');
    expect(workflowTpl).toContain('process-step-actions.twig');
    expect(workflowTpl).toContain('data-testid="workflow-compact-toggle"');
    expect(workflowTpl).toContain('data-testid="workflow-step-yours"');

    // Named Agent speaker identity, in-thread Claude Artifact deliverable cards, and timeline events.
    expect(msgTpl).toContain('data-testid="message-agent-speaker"');
    expect(msgTpl).toContain('data-testid="agent-deliverable-card"');
    expect(msgTpl).toContain('data-testid="chat-timeline-event"');

    // Live task-completion sync in chat.js.
    const chatJs = readFileSync(resolve(process.cwd(), 'resources/assets/js/app/chat.js'), 'utf8');
    expect(chatJs).toContain('_onTaskChangedSync');
  });
});
