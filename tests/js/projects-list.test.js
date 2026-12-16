// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), delete: vi.fn() }));

vi.mock('alpinejs', () => ({ default: { data: vi.fn(), store: () => {} } }));
vi.mock('../../resources/assets/js/app/api.js', () => ({ default: { get: mocks.get, post: mocks.post, patch: vi.fn(), delete: mocks.delete } }));
vi.mock('../../resources/assets/js/base/toast.js', () => ({ toast: { success: vi.fn(), error: vi.fn(), show: vi.fn() } }));
vi.mock('../../resources/assets/js/base/translate.js', () => ({
  __: (message) => message,
  p__: (context, message) => message,
}));

import { coverOf, projectsList } from '../../resources/assets/js/app/projects-list.js';

const page = (data) => ({ data: { data } });

describe('« Projets » (lot 4 of « Projets »)', () => {
  beforeEach(() => {
    Object.values(mocks).forEach((mock) => mock.mockReset());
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
    // Someone else's project says who shared it, never « Only you » (24/11).
    expect(state.accessText({ owner: { id: 'awa', name: 'Awa Diop' }, access: { scope: 'PRIVATE' } })).toBe('Shared by Awa Diop');
    expect(state.accessIcon({ owner: { id: 'awa', name: 'Awa Diop' } })).toBe('ti-user-share');
    expect(state.accessText({ owner: { id: 'me', name: 'Moi' }, access: { scope: 'PRIVATE' } })).toBe('Only you');
  });
});

describe('a team project (lot 4 of « Projets »)', () => {
  it('is seen by its team, whatever its own share says', () => {
    const state = projectsList();

    expect(state.accessText({ parent: { type: 'team', name: 'Lucioles' }, access: { scope: 'PRIVATE' } })).toBe('The team');
    expect(state.accessIcon({ parent: { type: 'team' } })).toBe('ti-users');
  });

  it('prepares a new project with the AI, then leaves out what is unticked (lot 9)', async () => {
    Object.values(mocks).forEach((mock) => mock.mockReset());
    window.modal = { open: vi.fn(), close: vi.fn() };
    window.history.replaceState({}, '', '/app/work-folders');
    mocks.post.mockImplementation((url) => Promise.resolve(url === '/work-folders'
      ? { data: { id: 'p1', href: '#p1' } }
      : { data: { credits: 5, text: { id: 'doc', title: 'Annonce', excerpt: 'Du 1er au 24 décembre' }, tasks: [{ id: 'k1', title: 'Choisir' }, { id: 'k2', title: 'Relancer' }] } }));
    mocks.delete.mockResolvedValue({});
    const state = projectsList();
    state.$refs = { prepareOption: {} };

    state.openNewProject();
    expect(state.projectModel.prepare).toBe(true);
    state.projectModel.name = 'Promo de Noël';
    await state.createProject();

    expect(mocks.post).toHaveBeenLastCalledWith('/work-folders/p1/preparation', {}, { errorHandler: false });
    expect(state.preparation.state).toBe('ready');
    expect(state.preparation.tasks.every((task) => task.keep)).toBe(true);

    state.preparation.tasks[1].keep = false;
    state.preparation.text.keep = false;
    await state.openPrepared();

    expect(mocks.delete.mock.calls).toEqual([['/work-folder-tasks/k2', { errorHandler: false }], ['/library/doc', { errorHandler: false }]]);
    expect(window.location.hash).toBe('#p1');
  });

  it('opens a new project at once when the option is off or not offered', async () => {
    Object.values(mocks).forEach((mock) => mock.mockReset());
    window.modal = { open: vi.fn(), close: vi.fn() };
    window.history.replaceState({}, '', '/app/work-folders');
    mocks.post.mockResolvedValue({ data: { id: 'p2', href: '#p2' } });
    const state = projectsList();

    state.openNewProject();
    expect(state.projectModel.prepare).toBe(false);
    state.projectModel.name = 'Fête';
    await state.createProject();

    expect(mocks.post).toHaveBeenCalledTimes(1);
    expect(state.preparation).toBe(null);
    expect(window.location.hash).toBe('#p2');
  });

  it('says why the AI could not prepare, the project being made', async () => {
    Object.values(mocks).forEach((mock) => mock.mockReset());
    window.modal = { open: vi.fn(), close: vi.fn() };
    mocks.post.mockImplementation((url) => url === '/work-folders'
      ? Promise.resolve({ data: { id: 'p3', href: '#p3' } })
      : Promise.reject(Object.assign(new Error('Forbidden'), { response: { data: { message: 'Not enough credits left to prepare the project.' } } })));
    const state = projectsList();
    state.$refs = { prepareOption: {} };

    state.openNewProject();
    state.projectModel.name = 'Fête';
    await state.createProject();

    expect(state.preparation).toMatchObject({ state: 'failed', message: 'Not enough credits left to prepare the project.' });
  });
});

describe('Claude-like Projects & Teams tabs and compact cards', () => {
  beforeEach(() => {
    Object.values(mocks).forEach((mock) => mock.mockReset());
    window.Alpine = { store: () => ({ id: 'me' }) };
    window.history.replaceState({}, '', '/app/work-folders');
  });

  it('defaults to unified All tab with direct team tabs (<=4 teams), supports #team- hash, and hides scope badge inside the team tab', async () => {
    mocks.get.mockImplementation((_url, params) => {
      if (params?.type === 'team') return Promise.resolve(page([{ id: 't1', name: 'BU ENOSIS' }, { id: 't2', name: 'BU Essai' }]));
      if (params?.parent_id === 't1') return Promise.resolve(page([]));
      if (params?.parent_id === 't2') return Promise.resolve(page([{ id: 'p-team', name: 'Atelier Nordique', updated_at: 300 }]));
      return Promise.resolve(page([
        { id: 'p-mine', name: 'Mon projet', owner: { id: 'me' }, updated_at: 200 },
        { id: 'p-shared', name: 'Partagé', owner: { id: 'awa', name: 'Awa' }, updated_at: 100 },
      ]));
    });

    const state = projectsList();
    await state.load();

    expect(state.activeTab).toBe('all');
    expect(state.useDirectTeamTabs()).toBe(true);
    expect(state.allShown().map((p) => p.id)).toEqual(['p-team', 'p-mine', 'p-shared']);
    // Team project gets its team name badge in « All », omitted once inside its own team tab.
    const teamProj = state.allShown()[0];
    expect(state.cardScopeBadge(teamProj)).toBe('BU Essai');
    expect(state.cardScopeBadge(state.allShown()[2])).toBe('Shared');
    expect(state.cardScopeBadge(state.allShown()[1])).toBe('');

    state.setTab('team:t2');
    expect(state.activeTeam()?.id).toBe('t2');
    expect(state.activeTeamId()).toBe('t2');
    expect(state.currentProjects().map((p) => p.id)).toEqual(['p-team']);
    expect(state.cardScopeBadge(teamProj)).toBe('');

    // Deep-link #team-t1 activates that team's tab directly on load.
    window.history.replaceState({}, '', '/app/work-folders#team-t1');
    const deep = projectsList();
    await deep.load();
    expect(deep.activeTab).toBe('team:t1');
    expect(deep.activeTeam()?.name).toBe('BU ENOSIS');
  });

  it('falls back cleanly to Mine for a solo member and groups into Teams tab when a user has >4 teams', async () => {
    mocks.get.mockImplementation((_url, params) => {
      if (params?.type === 'team') return Promise.resolve(page([]));
      return Promise.resolve(page([{ id: 'p-1', name: 'Solo', owner: { id: 'me' } }]));
    });
    const solo = projectsList();
    await solo.load();
    expect(solo.hasTabsBeyondMine()).toBe(false);
    expect(solo.activeTab).toBe('mine');

    const fiveTeams = Array.from({ length: 5 }, (_, i) => ({ id: `t-${i + 1}`, name: `BU ${i + 1}` }));
    mocks.get.mockImplementation((_url, params) => {
      if (params?.type === 'team') return Promise.resolve(page(fiveTeams));
      if (params?.parent_id) return Promise.resolve(page([]));
      return Promise.resolve(page([{ id: 'p-1', name: 'Solo', owner: { id: 'me' } }]));
    });
    const many = projectsList();
    await many.load();
    expect(many.useDirectTeamTabs()).toBe(false);
    many.selectTeamTab('t-3');
    expect(many.activeTab).toBe('teams');
    expect(many.activeTeam()?.id).toBe('t-3');
  });

  it('keeps Claude-like Projects templates concise, permission-gated for simple members, and with discreet Trash', () => {
    const foldersTpl = readFileSync(resolve(process.cwd(), 'resources/views/templates/app/work-folders.twig'), 'utf8');
    const cardTpl = readFileSync(resolve(process.cwd(), 'resources/views/snippets/projects/card.twig'), 'utf8');

    expect(foldersTpl).toContain('data-testid="projects-tabs"');
    expect(foldersTpl).toContain('data-testid="projects-search-toggle"');
    expect(foldersTpl).toContain('data-testid="projects-sort-toggle"');
    expect(foldersTpl).toContain('data-testid="projects-trash-link"');
    expect(foldersTpl).toContain('x-if="canManage"');
    expect(foldersTpl).toContain('x-if="canTrash"');
    expect(cardTpl).not.toContain('h-36');
    expect(cardTpl).toContain('cardScopeBadge(project)');
  });
});
