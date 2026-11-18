// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';

const mocks = vi.hoisted(() => ({ get: vi.fn() }));

vi.mock('alpinejs', () => ({ default: { data: vi.fn(), store: () => {} } }));
vi.mock('../../resources/assets/js/app/api.js', () => ({ default: { get: mocks.get, post: vi.fn(), patch: vi.fn(), delete: vi.fn() } }));
vi.mock('../../resources/assets/js/base/toast.js', () => ({ toast: { success: vi.fn(), error: vi.fn(), show: vi.fn() } }));
vi.mock('../../resources/assets/js/base/translate.js', () => ({
  __: (message) => message,
  p__: (context, message) => message,
}));

import { coverOf, projectsList } from '../../resources/assets/js/app/projects-list.js';

const page = (data) => ({ data: { data } });

describe('« Projets » (lot 4 of « Projets »)', () => {
  beforeEach(() => {
    mocks.get.mockReset();
    window.Alpine = { store: () => ({ id: 'me' }) };
  });

  it('puts mine first, then what others share, then each team; « Personnel » stays out', async () => {
    mocks.get.mockImplementation((url, params) => {
      if (params?.type === 'team') return Promise.resolve(page([{ id: 'team-1', name: 'Lucioles' }]));
      if (params?.parent_id === 'team-1') return Promise.resolve(page([{ id: 'p-team', name: 'Fête' }]));
      return Promise.resolve(page([
        { id: 'p-mine', name: 'Promo', owner: { id: 'me' } },
        { id: 'p-personal', name: 'Personal', owner: { id: 'me' } },
        { id: 'p-shared', name: 'Mémoire', owner: { id: 'awa' } },
      ]));
    });
    const state = projectsList();

    await state.load();

    expect(state.mine.map((project) => project.id)).toEqual(['p-mine']);
    expect(state.shared.map((project) => project.id)).toEqual(['p-shared']);
    expect(state.teamShown(state.teams[0]).map((project) => project.id)).toEqual(['p-team']);

    state.query = 'fête';
    expect(state.mineShown()).toEqual([]);
    expect(state.teamShown(state.teams[0]).map((project) => project.id)).toEqual(['p-team']);
    expect(state.nothingFound()).toBe(false);
    state.query = 'nothing like it';
    expect(state.nothingFound()).toBe(true);
  });

  it('shows the top of what was deleted, not the folders that come back with it', async () => {
    mocks.get.mockResolvedValue(page([
      { id: 'promo', name: 'Promo' },
      { id: 'texts', name: 'Textes', parent: { id: 'promo' } },
      { id: 'party', name: 'Fête', parent: { id: 'team-1' } },
    ]));
    const state = projectsList();
    state.trash = true;

    await state.load();

    expect(mocks.get).toHaveBeenCalledWith('/work-folders', { view: 'trash', limit: 100 });
    expect(state.trashed.map((folder) => folder.id)).toEqual(['promo', 'party']);
  });

  it('covers a card with three creations, never a memory or an empty conversation', () => {
    const cover = coverOf([
      { id: 'mem', object: 'memory' },
      { id: 'chat', object: 'conversation', message_count: 0 },
      { id: 'img', object: 'image', output_file: { url: 'https://cdn/a.png' } },
      { id: 'vid', object: 'video', output_file: { url: 'https://cdn/b.mp4' } },
      { id: 'doc', object: 'document' },
      { id: 'more', object: 'image' },
    ]);

    expect(cover.map((tile) => tile.id)).toEqual(['img', 'vid', 'doc']);
    expect(cover[0].image).toBe('https://cdn/a.png');
    expect(cover[1].video).toBe('https://cdn/b.mp4');
  });

  it('says what a card holds and costs, once it knows', () => {
    const state = projectsList();
    state.cards = { p: { cover: [], count: 18, credits: 380 } };

    expect(state.cardMeta({ id: 'p' })).toMatch(/^18 creations · 380 credits$/);
    expect(state.cardMeta({ id: 'unknown' })).toBe('');
    expect(state.accessText({ access: { scope: 'RESTRICTED' } })).toBe('Shared');
    expect(state.accessText({ access: { scope: 'PRIVATE' } })).toBe('Only you');
  });
});

describe('a team project (lot 4 of « Projets »)', () => {
  it('is seen by its team, whatever its own share says', () => {
    const state = projectsList();

    expect(state.accessText({ parent: { type: 'team', name: 'Lucioles' }, access: { scope: 'PRIVATE' } })).toBe('The team');
    expect(state.accessIcon({ parent: { type: 'team' } })).toBe('ti-users');
  });
});
