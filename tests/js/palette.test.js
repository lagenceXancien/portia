// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), data: {} }));

vi.mock('alpinejs', () => ({ default: { data: (name, factory) => { mocks.data[name] = factory; }, store: () => ({ id: 'me' }) } }));
vi.mock('../../resources/assets/js/app/api.js', () => ({ default: { get: mocks.get, post: mocks.post } }));
vi.mock('../../resources/assets/js/base/toast.js', () => ({ toast: { success: vi.fn(), error: vi.fn(), show: vi.fn() } }));
vi.mock('../../resources/assets/js/base/translate.js', () => ({
  __: (message) => message,
  p__: (context, message) => message,
}));

import { creationRows, paletteView, projectRows, recentProjects } from '../../resources/assets/js/app/palette.js';
import { projectPicker } from '../../resources/assets/js/app/project-picker.js';

const page = (data) => ({ data: { data } });

describe('⌘K and the recent projects (lot 7 of « Projets »)', () => {
  beforeEach(() => {
    mocks.get.mockReset();
    mocks.post.mockReset();
    window.modal = { open: vi.fn(), close: vi.fn() };
    document.body.innerHTML = '';
  });

  it('leaves « Personnel » out of the recent projects', () => {
    const list = [
      { id: 'p1', name: 'Promo', owner: { id: 'me' } },
      { id: 'p2', name: 'Personal', owner: { id: 'me' } },
      { id: 'p3', name: 'Personal', owner: { id: 'awa' } },
    ];

    expect(recentProjects(list, 'me').map((project) => project.id)).toEqual(['p1', 'p3']);
  });

  it('says a folder with its project, and opens a creation where it was made', () => {
    expect(projectRows([
      { id: 'p1', type: 'project', name: 'Promo', owner: { id: 'me' } },
      { id: 'f1', type: 'project', name: 'Visuels', parent: { type: 'project', name: 'Promo' } },
      { id: 't1', type: 'team', name: 'Lucioles' },
    ], 'me').map((row) => [row.title, row.sub, row.href])).toEqual([
      // Mockup « Recherche rapide »: what the project is to its reader.
      ['Promo', 'Mine', 'app/work-folders/p1'],
      ['Visuels', 'Folder of « :name »'.replace(':name', 'Promo'), 'app/work-folders/f1'],
    ]);
    expect(creationRows([
      { object: 'image', id: 'i1', title: 'Affiche' },
      { object: 'preset', id: 'x1', title: 'A template' },
      { object: 'conversation', id: 'c1', title: '' },
      { object: 'conversation', id: 'c2', title: 'Fournisseurs', excerpt: '…retenu est Topinambour et fils' },
    ]).map((row) => [row.title, row.sub, row.href])).toEqual([
      ['Affiche', 'Image', 'app/imagine/i1'],
      ['Untitled', 'Conversation', 'app/chat/c1'],
      ['Fournisseurs', '…retenu est Topinambour et fils', 'app/chat/c2'],
    ]);
  });

  it('finds projects and creations, then offers what the open project can make', async () => {
    paletteView();
    document.body.innerHTML = '<script type="application/json" id="palette-project">{"name":"Promo","create":[{"label":"Image","icon":"photo","href":"/app/imagine?work_folder_id=p1"}]}</script>';
    mocks.get.mockImplementation((url) => Promise.resolve(url === '/search'
      ? page([{ object: 'video', id: 'v1', title: 'Clip promo' }])
      : page([{ id: 'p1', type: 'project', name: 'Promo' }])));
    const palette = { ...mocks.data.palette(), $nextTick: (fn) => fn(), $refs: {}, $root: document.body };

    palette.query = 'promo';
    await palette.search();

    expect(mocks.get).toHaveBeenCalledWith('/search', { query: 'promo' }, { errorHandler: false });
    expect(palette.rows().map((row) => row.title)).toEqual(['Promo', 'Clip promo', ':action in :name'.replace(':action', 'Image').replace(':name', 'Promo')]);
    // The searched words in bold, the project's name otherwise (mockup « Recherche rapide »).
    expect(palette.parts(palette.rows()[0]).map((part) => [part.text, part.bold])).toEqual([['Promo', true]]);
    palette.move(1);
    expect(palette.active).toBe(1);
    palette.move(-2);
    expect(palette.active).toBe(2);
  });
});

describe('« Des créations déjà faites » (lot 7 of « Projets »)', () => {
  beforeEach(() => {
    mocks.get.mockReset();
    mocks.post.mockReset();
    window.modal = { open: vi.fn(), close: vi.fn() };
  });

  it('files several creations here with one gesture, those already here left out', async () => {
    mocks.get.mockResolvedValue(page([
      { object: 'image', id: 'i1', title: 'Affiche' },
      { object: 'video', id: 'v1', title: 'Clip' },
      { object: 'image', id: 'here', title: 'Already here' },
      { object: 'memory', id: 'm1', title: 'A note' },
    ]));
    mocks.post.mockResolvedValue({ data: { fingerprint: 'fp' } });
    const picker = { ...projectPicker(), folder: { id: 'p1', name: 'Promo' }, filedItems: [{ id: 'here' }], fetchFiledItems: vi.fn(() => Promise.resolve()) };

    await picker.openPicker();
    expect(mocks.get).toHaveBeenCalledWith('/library', { limit: 48, sort: 'updated_at:desc', work_folder: 'none' }, { errorHandler: false });
    expect(picker.pickerItems.map((card) => card.id)).toEqual(['i1', 'v1']);

    picker.choose(picker.pickerItems[0]);
    picker.choose(picker.pickerItems[1]);
    expect(picker.pickerButton()).toBe('File :count creations'.replace(':count', 2));
    await picker.filePicked();

    const moves = mocks.post.mock.calls.filter(([url]) => url.endsWith('/move'));
    expect(moves.map(([url, body]) => [url, body.folder_id])).toEqual([
      ['/access/library_item/i1/move', 'p1'],
      ['/access/library_item/v1/move', 'p1'],
    ]);
    expect(picker.fetchFiledItems).toHaveBeenCalled();
    expect(window.modal.close).toHaveBeenCalledWith('project-picker');
  });
});
