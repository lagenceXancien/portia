// @vitest-environment jsdom

import { beforeEach, describe, expect, it, vi } from 'vitest';

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));

vi.mock('../../resources/assets/js/app/api.js', () => ({ default: { get: mocks.get, post: mocks.post } }));

import { fileInProject, readProjectStyle, studioProjectField, studioProjectStore } from '../../resources/assets/js/app/studio-project.js';

const paths = [
  { id: 'team-1', name: 'Marketing', type: 'team', path: 'Marketing' },
  { id: 'p-1', name: 'Launch', type: 'project', path: 'Marketing / Launch' },
  { id: 'p-2', name: 'Visuals', type: 'project', path: 'Marketing / Launch / Visuals' },
];

describe('the project a Studio files in (lot 2 of « Projets »)', () => {
  beforeEach(() => {
    mocks.get.mockReset().mockResolvedValue({ data: { data: paths } });
    window.modal = { open: vi.fn(), close: vi.fn() };
    window.history.replaceState({}, '', '/app/imagine');
  });

  it('offers projects and their folders with their path, never a team', async () => {
    const store = studioProjectStore();
    await store.load();

    expect(mocks.get).toHaveBeenCalledWith('/work-folders/paths');
    expect(store.projects.map((project) => project.id)).toEqual(['p-1', 'p-2']);
    store.query = 'visu';
    expect(store.filtered().map((project) => project.id)).toEqual(['p-2']);
  });

  it('reads the project’s style and sends « Style du projet » only when turned on (lot 8)', async () => {
    mocks.get.mockImplementation((url) => Promise.resolve({
      data: url === '/work-folders/p-1'
        ? { client_profile: { brand_kit: { colors: [{ name: 'Rouge', hex: '#B3262E' }], files: [{ id: 'logo-1', role: 'logo' }] } } }
        : { data: paths },
    }));
    const store = studioProjectStore();
    await store.choose(paths[1]);

    expect(store.style).toEqual({ logo: 'logo-1' });
    expect(studioProjectField(store)).toEqual({ work_folder_id: 'p-1' });
    store.withStyle = true;
    expect(studioProjectField(store)).toEqual({ work_folder_id: 'p-1', project_style: 1 });

    // Opened from « Créer » with the switch on.
    window.history.replaceState({}, '', '/app/imagine?work_folder_id=p-1&project_style=1');
    const opened = studioProjectStore();
    opened.fromAddress();
    await vi.waitFor(() => expect(opened.withStyle).toBe(true));

    // A project without style offers nothing to turn on.
    mocks.get.mockImplementation((url) => Promise.resolve({ data: url === '/work-folders/p-2' ? { client_profile: { brand_kit: {} } } : { data: paths } }));
    await store.choose(paths[2]);
    expect(store.style).toBe(null);
    expect(studioProjectField(store)).toEqual({ work_folder_id: 'p-2' });
  });

  it('reads a folder’s style from its project', async () => {
    mocks.get.mockImplementation((url) => Promise.resolve({
      data: {
        '/work-folders/p-2': { id: 'p-2', root_project: { id: 'p-1' }, client_profile: null },
        '/work-folders/p-1': { id: 'p-1', root_project: { id: 'p-1' }, client_profile: { brand_kit: { tone: 'Chaleureux' } } },
      }[url] || { data: paths },
    }));

    expect(await readProjectStyle('p-2')).toEqual({ logo: null });
    expect(mocks.get).toHaveBeenCalledWith('/work-folders/p-1', {}, { errorHandler: false });
  });

  it('sends the chosen project, and nothing once it is removed', () => {
    const store = studioProjectStore();
    expect(studioProjectField(store)).toEqual({});

    store.choose(paths[1]);
    expect(studioProjectField(store)).toEqual({ work_folder_id: 'p-1' });

    store.clear();
    expect(studioProjectField(store)).toEqual({});
    expect(studioProjectField(undefined)).toEqual({});
  });

  it('opens with the project the address names', async () => {
    window.history.replaceState({}, '', '/app/imagine?work_folder_id=p-2');
    const store = studioProjectStore();

    store.fromAddress();
    await vi.waitFor(() => expect(store.id).toBe('p-2'));
    expect(store.path).toBe('Marketing / Launch / Visuals');
  });
});

describe('a creation made in the Editor or the Visual Studio (« Projets », 19/11)', () => {
  it('is filed in its project, the move previewed then confirmed, not just linked', async () => {
    mocks.post.mockReset().mockImplementation((url) => Promise.resolve({ data: url.endsWith('/move-preview') ? { fingerprint: 'fp-1' } : {} }));

    await fileInProject('img-1', 'p-1');

    expect(mocks.post.mock.calls.map(([url, body]) => [url, body])).toEqual([
      ['/access/library_item/img-1/move-preview', { folder_id: 'p-1' }],
      ['/access/library_item/img-1/move', { folder_id: 'p-1', fingerprint: 'fp-1' }],
    ]);
  });
});
