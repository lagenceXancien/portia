import { beforeEach, describe, expect, it, vi } from 'vitest';

const mocks = vi.hoisted(() => ({
  data: vi.fn(),
  get: vi.fn(),
}));

vi.mock('alpinejs', () => ({
  default: { data: mocks.data, store: () => {} },
}));

vi.mock('../../resources/assets/js/app/api.js', () => ({
  default: { get: mocks.get },
}));

vi.mock('../../resources/assets/js/base/toast.js', () => ({
  toast: { success: vi.fn(), error: vi.fn() },
}));

vi.mock('../../resources/assets/js/base/translate.js', () => ({
  __: (message) => message,
  p__: (context, message) => message,
}));

import { workFolderView } from '../../resources/assets/js/app/work-folder.js';

const folder = { id: 'folder-1', type: 'project', name: 'Launch' };

const response = (taskTitle) => ({
  data: {
    collections: {
      items: { data: [], has_more: false, next_cursor: null },
      folder_links: { data: [], has_more: false, next_cursor: null },
      children: { data: [], has_more: false, next_cursor: null },
      child_open_tasks: { data: [], has_more: false, next_cursor: null },
      siblings: { data: [folder], has_more: false, next_cursor: null },
      contacts: { data: [], has_more: false, next_cursor: null },
      tasks: {
        data: [{ id: `task-${taskTitle}`, title: taskTitle, links: [{ id: 'link-1' }] }],
        has_more: true,
        next_cursor: 'opaque',
      },
      visual_studio_projects: { data: [], has_more: false, next_cursor: null },
    },
  },
});

const component = () => {
  workFolderView();
  const registration = mocks.data.mock.calls.find(([name]) => name === 'workFolderDetail');
  return registration[1](folder, { visualStudioEnabled: true });
};

describe('work folder overview loading', () => {
  beforeEach(() => {
    mocks.data.mockClear();
    mocks.get.mockReset();
  });

  it('hydrates the first screen and task links with one request', async () => {
    mocks.get.mockResolvedValue(response('Current'));
    const state = component();

    await state.fetchOverview();

    expect(mocks.get).toHaveBeenCalledTimes(1);
    expect(mocks.get).toHaveBeenCalledWith(
      '/work-folders/folder-1/overview',
      { limit: 20 },
      expect.objectContaining({ signal: expect.any(AbortSignal) }),
    );
    expect(state.tasks[0].title).toBe('Current');
    expect(state.taskLinks['task-Current']).toEqual([{ id: 'link-1' }]);
    expect(state.collectionMeta.tasks).toEqual({ hasMore: true, nextCursor: 'opaque' });
  });

  it('aborts and ignores an older response', async () => {
    const pending = [];
    mocks.get.mockImplementation(() => new Promise((resolve) => pending.push(resolve)));
    const state = component();

    const first = state.fetchOverview();
    const firstSignal = mocks.get.mock.calls[0][2].signal;
    const second = state.fetchOverview();

    expect(firstSignal.aborted).toBe(true);

    pending[1](response('Newest'));
    await second;
    pending[0](response('Stale'));
    await first;

    expect(state.tasks[0].title).toBe('Newest');
  });
});

describe('what is filed in the folder (lot 2 of « Projets »)', () => {
  beforeEach(() => {
    mocks.data.mockClear();
    mocks.get.mockReset();
  });

  it('lists a filed creation or conversation once, beside the links, and leaves pages and memories to their sections', async () => {
    mocks.get.mockResolvedValue({
      data: {
        data: [
          { id: 'img-1', object: 'image', title: 'Poster' },
          { id: 'chat-1', object: 'conversation', title: 'Brief' },
          { id: 'linked-1', object: 'video', title: 'Teaser' },
          { id: 'page-1', object: 'document', title: 'Plan' },
          { id: 'mem-1', object: 'memory', title: '' },
        ],
      },
    });
    const state = component();
    state.links = [{ id: 'link-9', type: 'library_item', resource_id: 'linked-1', resolved_object: 'video' }];
    state.documents = [{ id: 'page-1' }];

    await state.fetchFiledItems();

    expect(mocks.get).toHaveBeenCalledWith('/library', { work_folder: 'folder-1', sort: 'updated_at:desc', limit: 50 });
    const contents = state.folderContents();
    expect(contents.map((content) => content.resource_id)).toEqual(['linked-1', 'img-1', 'chat-1']);
    expect(contents[1]).toMatchObject({ filed: true, type: 'library_item', href: '/app/imagine/img-1' });
    expect(contents[2]).toMatchObject({ filed: true, type: 'conversation', href: '/app/chat/chat-1' });
    expect(state.linkCategoryLinks('conversations').map((content) => content.resource_id)).toEqual(['chat-1']);
    expect(state.linkCategoryLinks('images').map((content) => content.resource_id)).toEqual(['img-1']);
  });
});

describe('« Tout », « À faire » (lot 3 of « Projets »)', () => {
  beforeEach(() => {
    mocks.data.mockClear();
    mocks.get.mockReset();
  });

  it('shows each thing once, the latest first, with what a filter keeps', () => {
    const state = component();
    state.filedItems = [
      { id: 'img-1', object: 'image', title: 'Poster', updated_at: 300, output_file: { url: 'https://cdn/poster.png' } },
      { id: 'page-1', object: 'document', title: 'Plan', updated_at: 200 },
      { id: 'mem-1', object: 'memory', title: 'Kept', updated_at: 500 },
      { id: 'song-1', object: 'composition', title: 'Jingle', updated_at: 100 },
    ];
    state.links = [
      { id: 'link-1', type: 'library_item', resource_id: 'img-1', resolved_object: 'image', updated_at: 50 },
      { id: 'link-2', type: 'source', resource_id: 'src-1', resolved_object: 'source', resolved_title: 'Site', updated_at: 400 },
    ];

    expect(state.projectCards().map((card) => card.id)).toEqual(['src-1', 'img-1', 'page-1', 'song-1']);
    expect(state.projectCards()[1]).toMatchObject({ image: 'https://cdn/poster.png', href: '/app/imagine/img-1', movable: true });
    expect(state.projectCards()[0]).toMatchObject({ movable: false, kind: 'other' });

    state.contentFilter = 'text';
    expect(state.visibleCards().map((card) => card.id)).toEqual(['page-1']);
    state.contentFilter = 'sound';
    expect(state.visibleCards().map((card) => card.id)).toEqual(['song-1']);
  });

  it('lets only who may change the folder pick or drag its creations (the guest’s view)', () => {
    const state = component();
    state.filedItems = [{ id: 'img-1', object: 'image', title: 'Poster', updated_at: 300 }];
    state.folder = { ...state.folder, access: { capabilities: { edit: false, create_child: false } } };

    expect(state.projectCards()[0].movable).toBe(false);
  });

  it('puts the open tasks under their date, the done ones apart', async () => {
    const { taskGroupOf } = await import('../../resources/assets/js/app/project-page.js');
    const now = new Date(2026, 10, 18, 10);
    const day = (offset) => Math.floor(new Date(2026, 10, 18 + offset, 12).getTime() / 1000);

    expect(taskGroupOf({ status: 'todo', due_at: day(-2) }, now)).toBe('late');
    expect(taskGroupOf({ status: 'todo', due_at: day(0) }, now)).toBe('today');
    expect(taskGroupOf({ status: 'todo', due_at: day(3) }, now)).toBe('week');
    expect(taskGroupOf({ status: 'todo', due_at: day(10) }, now)).toBe('later');
    expect(taskGroupOf({ status: 'todo' }, now)).toBe('none');

    const state = component();
    state.tasks = [
      { id: 't1', status: 'todo', title: 'Undated' },
      { id: 't2', status: 'done', title: 'Shipped' },
    ];
    expect(state.taskGroups().map((group) => group.key)).toEqual(['none']);
    expect(state.doneTasks().map((task) => task.id)).toEqual(['t2']);
  });

  it('gives a folder of the project the project for its tabs and its path', () => {
    workFolderView();
    const registration = mocks.data.mock.calls.find(([name]) => name === 'workFolderDetail');
    const state = registration[1]({
      id: 'sub-2',
      type: 'project',
      name: 'Social',
      root_project: { id: 'root-1', name: 'Launch' },
      ancestors: [{ id: 'team-1', name: 'Team' }, { id: 'root-1', name: 'Launch' }, { id: 'sub-1', name: 'Visuals' }],
    }, {});

    expect(state.inSubfolder()).toBe(true);
    expect(state.projectTrail().map((folder) => folder.id)).toEqual(['sub-1']);
    expect(state.projectTabHref('todo')).toBe('/app/work-folders/root-1?tab=todo');
  });
});

describe('the mockup’s details (lot 3 of « Projets »)', () => {
  beforeEach(() => {
    mocks.data.mockClear();
    mocks.get.mockReset();
  });

  it('says a task’s day as the mockup does, and a clip’s length', async () => {
    const { clipLength, taskDayText } = await import('../../resources/assets/js/app/project-page.js');
    const now = new Date(2026, 10, 18, 10);
    const at = (y, m, d) => Math.floor(new Date(y, m, d, 12).getTime() / 1000);

    expect(taskDayText(at(2026, 10, 20), now, 'fr-FR')).toBe('Ven. 20 nov.');
    expect(taskDayText(at(2026, 10, 14), now, 'fr-FR')).toBe('14 nov.');
    expect(taskDayText(at(2027, 0, 9), now, 'fr-FR')).toBe('9 janv. 2027');
    expect(clipLength(15)).toBe('0:15');
    expect(clipLength(0)).toBe('');
  });

  it('picks several creations with ⇧, and only creations that can move', () => {
    const state = component();
    state.filedItems = [{ id: 'img-1', object: 'image', title: 'Poster', updated_at: 2 }];
    state.links = [{ id: 'link-2', type: 'source', resource_id: 'src-1', resolved_object: 'source', updated_at: 1 }];
    const [image, source] = state.projectCards();
    const event = (shiftKey) => ({ shiftKey, preventDefault: vi.fn() });

    const plain = event(false);
    state.clickCard(image, plain);
    expect(plain.preventDefault).not.toHaveBeenCalled();
    expect(state.selected).toEqual([]);

    state.clickCard(image, event(true));
    state.clickCard(source, event(true));
    expect(state.selected).toEqual(['item-img-1']);
    expect(state.selectedCards().map((card) => card.id)).toEqual(['img-1']);

    state.clickCard(image, event(false));
    expect(state.selected).toEqual([]);
  });
});

describe('what the usage test of 18/11 asked (lot 3 of « Projets »)', () => {
  beforeEach(() => {
    mocks.data.mockClear();
    mocks.get.mockReset();
  });

  it('leaves out the empty conversations the Editor opens, and says who sees the project, not the folder', () => {
    const state = component();
    state.filedItems = [
      { id: 'chat-1', object: 'conversation', title: 'Editor - Plan', message_count: 0, updated_at: 3 },
      { id: 'chat-2', object: 'conversation', title: 'Brief', message_count: 4, updated_at: 2 },
    ];
    expect(state.projectCards().map((card) => card.id)).toEqual(['chat-2']);

    state.folder = { ...state.folder, access: { scope: 'PRIVATE', inherited_from: [{ id: 'root' }] } };
    expect(state.accessText()).toBe('Only you');
    state.folder = { ...state.folder, access: { scope: 'WORKSPACE' } };
    expect(state.accessText()).toBe('The whole workspace');
  });
});
