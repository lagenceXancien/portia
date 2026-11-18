// @vitest-environment jsdom

import { beforeEach, describe, expect, it, vi } from 'vitest';

const mocks = vi.hoisted(() => ({ get: vi.fn() }));

vi.mock('../../resources/assets/js/app/api.js', () => ({ default: { get: mocks.get } }));

import { studioProjectField, studioProjectStore } from '../../resources/assets/js/app/studio-project.js';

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
