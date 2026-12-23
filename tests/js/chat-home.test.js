// @vitest-environment jsdom

import { beforeEach, describe, expect, it, vi } from 'vitest';

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));

vi.mock('../../resources/assets/js/app/api', () => ({ default: { get: mocks.get, post: mocks.post } }));
vi.mock('../../resources/assets/js/base/toast', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));

import { waitingStore } from '../../resources/assets/js/app/chat-home.js';

const task = (id, metadata, extra = {}) => ({ id, title: id, folder_id: 'p-1', folder_name: 'Promo', status: 'todo', metadata, ...extra });

describe('what waits for me, on the Chat\'s home (lot 11.3 of « Projets »)', () => {
  beforeEach(() => {
    mocks.get.mockReset().mockImplementation((url) => Promise.resolve({
      data: url === '/work-folder-tasks/mine'
        ? { data: [
          task('approve', { process_run: 'r1', process_kind: 'approval', process_name: 'Devis' }),
          task('mail', { process_run: 'r1', process_kind: 'approval', process_mail: { to: 'a@b.c' } }),
          task('agent', { agent_mission: 'm1', process_kind: 'approval' }),
          task('plain', {}),
        ] }
        : { me: 'me', suggested: [{ id: 'p', name: 'Devis' }], runs: [
          { id: 'r1', name: 'Devis', status: 'active', launcher_id: 'me', conversation_id: 'c1', project: { id: 'p-1', name: 'Promo' }, client_waiting: true, nodes: [], edges: [], steps: {} },
        ] },
    }));
    mocks.post.mockReset().mockResolvedValue({ data: {} });
  });

  it('counts the decisions and the client answers, answers here what can be, and opens the rest where it is answered', async () => {
    const store = waitingStore();
    await store.load();

    expect(store.tasks.map((one) => one.id)).toEqual(['approve', 'mail', 'agent']);
    expect(store.count()).toBe(4);
    expect(store.shown()).toBe(true);
    expect(store.answersHere(store.tasks[0])).toBe(true);
    // A mail to read first is answered where it shows.
    expect(store.answersHere(store.tasks[1])).toBe(false);
    expect(store.href(store.tasks[0])).toBe('/app/chat/c1');
    expect(store.href(store.tasks[2])).toBe('/app/work-folders/p-1?tab=todo');
    // Launched by someone else: followed in a conversation of my own (20/11).
    expect(store.runHref({ ...store.runs[0], id: 'r2', launcher_id: 'awa' })).toBe('/app/processes/runs/r2/chat');

    // One number for the home, the header and the Tasks panel; an Agent that waits counts once, not with its task too.
    expect(store.attention()).toBe(3);
    const answers = mocks.get.getMockImplementation();
    mocks.get.mockImplementation((url) => (url === '/missions' ? Promise.resolve({ data: { data: [{ id: 'm1' }] } }) : answers(url)));
    await store.load();
    expect([store.tasks.map((one) => one.id), store.attention()]).toEqual([['approve', 'mail'], 3]);

    // A refusal asks for its word first, then goes.
    store.refuse(store.tasks[0]);
    expect(mocks.post).not.toHaveBeenCalled();
    store.reasons.approve = 'Trop cher';
    await store.refuse(store.tasks[0]);
    expect(mocks.post).toHaveBeenCalledWith('/processes/runs/r1/refuse', { node: undefined, reason: 'Trop cher' }, { errorHandler: false });
  });
});
