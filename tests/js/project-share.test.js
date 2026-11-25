// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';

const mocks = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn(), delete: vi.fn(), post: vi.fn(), show: vi.fn() }));

vi.mock('../../resources/assets/js/app/api.js', () => ({ default: { get: mocks.get, put: mocks.put, delete: mocks.delete, post: mocks.post } }));
vi.mock('../../resources/assets/js/base/toast.js', () => ({ toast: { success: vi.fn(), error: vi.fn(), show: mocks.show } }));
vi.mock('../../resources/assets/js/base/translate.js', () => ({
  __: (message) => message,
  p__: (context, message) => message,
}));

import { projectShare } from '../../resources/assets/js/app/project-share.js';

const me = { id: 'me', name: 'Yves Sieni', email: 'yves@example.test' };
const awa = { id: 'awa', name: 'Awa Mensah', email: 'awa@example.test' };
const ben = { id: 'ben', name: 'Ben Diallo', email: 'ben@example.test' };
const access = (members = [], extra = {}) => ({
  owner: me,
  access: { capabilities: { share: true, move: true } },
  grants: { workspace: null, members },
  workspace_members: [me, awa, ben],
  ...extra,
});

describe('« Partager » (lot 5 of « Projets »)', () => {
  beforeEach(() => {
    Object.values(mocks).forEach((mock) => mock.mockReset());
    window.modal = { open: vi.fn(), close: vi.fn() };
    window.Alpine = { store: () => ({ id: 'me' }) };
    mocks.put.mockResolvedValue({});
    mocks.delete.mockResolvedValue({});
  });

  it('invites a chosen member to a project, able to change it unless told otherwise', async () => {
    mocks.get.mockImplementation((url) => Promise.resolve({
      data: url.startsWith('/work-folders') ? { data: [] } : access([{ user: awa, role: 'VIEWER' }]),
    }));
    const share = projectShare();
    await share.openFor({ kind: 'project', id: 'p1', name: 'Promo' });

    expect(share.title()).toBe('Share « :name »'.replace(':name', 'Promo'));
    expect(share.roleChoices()).toEqual(['VIEWER', 'EDITOR']);
    expect(share.grants().map((grant) => grant.user.id)).toEqual(['awa']);
    expect(share.available().map((member) => member.id)).toEqual(['ben']);

    share.query = 'ben';
    share.pick(share.matches()[0]);
    await share.invite();

    expect(mocks.put).toHaveBeenCalledWith('/access/work_folder/p1/members/ben', { role: 'editor' }, { errorHandler: false });
    expect(share.picked).toEqual([]);
    // No e-mail leaves: the window says who now has access.
    expect(share.notice).toBe(':name now has access.'.replace(':name', 'Ben Diallo'));
    expect(share.ownerEmail()).toBe('yves@example.test');
  });

  it('takes an access away at once, with « Undo » in the window giving it back', async () => {
    mocks.get.mockResolvedValue({ data: access([{ user: awa, role: 'VIEWER' }]) });
    const share = projectShare();
    await share.openFor({ kind: 'project', id: 'p1', name: 'Promo', team: { id: 't1', name: 'Lucioles' } });

    await share.remove(share.grants()[0]);

    expect(mocks.delete).toHaveBeenCalledWith('/access/work_folder/p1/members/awa');
    expect(share.removedText()).toBe(':name no longer has access.'.replace(':name', 'Awa Mensah'));
    await share.undoRemove();
    expect(mocks.put).toHaveBeenCalledWith('/access/work_folder/p1/members/awa', { role: 'viewer' });
    expect(share.removed).toBe(null);
    // In a team, the project is not offered to another one.
    expect(share.canEntrust()).toBe(false);
  });

  it('says someone outside the workspace must join it first', async () => {
    mocks.get.mockImplementation((url) => Promise.resolve({ data: url.startsWith('/work-folders') ? { data: [] } : access() }));
    const share = projectShare();
    await share.openFor({ kind: 'project', id: 'p1', name: 'Promo' });

    share.query = 'stranger@example.test';
    expect(share.outsider()).toBe(true);
    share.query = 'awa@example.test';
    expect(share.outsider()).toBe(false);
  });

  it('shows a guest who may not share the creator and themself, with what they may do', async () => {
    window.Alpine = { store: () => ({ id: 'ben', name: 'Ben Diallo', email: 'ben@example.test' }) };
    mocks.get.mockImplementation((url) => Promise.resolve({
      data: url.startsWith('/work-folders') ? { data: [] } : { owner: me, access: { effective_role: 'VIEWER', capabilities: { share: false } } },
    }));
    const share = projectShare();
    await share.openFor({ kind: 'project', id: 'p1', name: 'Promo' });

    expect(share.canShare()).toBe(false);
    expect(share.subtitle()).toBe('The people you invite see the whole project, except the reserved folders.');
    expect(share.grants()).toEqual([{ user: { id: 'ben', name: 'Ben Diallo', email: 'ben@example.test' }, role: 'VIEWER' }]);
  });

  it('invites someone outside the workspace when the reader may, and lists them until they join', async () => {
    mocks.get.mockResolvedValue({ data: access([], { can_invite: true, pending: [{ id: 'inv1', email: 'zoe@example.test', role: 'EDITOR' }] }) });
    mocks.post.mockResolvedValue({});
    const share = projectShare();
    await share.openFor({ kind: 'project', id: 'p1', name: 'Promo' });

    expect(share.pending().map((invitation) => invitation.email)).toEqual(['zoe@example.test']);
    share.query = 'Lea@Example.test';
    expect(share.outsider()).toBe(true);
    await share.inviteOutside();
    expect(mocks.post).toHaveBeenCalledWith('/access/work_folder/p1/invitations', { email: 'lea@example.test', role: 'editor' }, { errorHandler: false });

    await share.withdraw(share.pending()[0]);
    expect(mocks.delete).toHaveBeenCalledWith('/access/work_folder/p1/invitations/inv1', { errorHandler: false });
  });

  it('reserves a folder to the people ticked once saved, then opens it to its project again', async () => {
    let restricted = false;
    mocks.get.mockImplementation((url) => Promise.resolve({
      data: url === '/access/work_folder/p1'
        ? access([{ user: awa, role: 'EDITOR' }, { user: ben, role: 'VIEWER' }])
        : access([], { restricted }),
    }));
    mocks.put.mockImplementation((url, body) => {
      if (url.endsWith('/restriction')) restricted = body.restricted;
      return Promise.resolve({});
    });
    const share = projectShare();
    await share.openFor({ kind: 'folder', id: 'f1', name: 'Contrats', project: { id: 'p1', name: 'Promo' } });

    expect(share.restrictedView()).toBe(false);
    share.chooseRestricted();
    expect(share.projectPeopleWithRoles().map((person) => [person.id, person.owner])).toEqual([['me', true], ['awa', false], ['ben', false]]);
    expect(share.keeps(share.projectPeopleWithRoles()[0])).toBe(true);
    share.toggleKeep(share.projectPeopleWithRoles()[2]);
    // A draft (mockup « Qui voit… »): nothing is saved before « Enregistrer ».
    expect(mocks.put).not.toHaveBeenCalled();
    await share.saveFolder();

    expect(mocks.put).toHaveBeenCalledWith('/access/work_folder/f1/restriction', { restricted: true, members: [{ id: 'ben', role: 'viewer' }] }, { errorHandler: false });
    expect(window.modal.close).toHaveBeenCalled();

    await share.openFor({ kind: 'folder', id: 'f1', name: 'Contrats', project: { id: 'p1', name: 'Promo' } });
    expect(share.restrictedView()).toBe(true);
    share.openToProject();
    await share.saveFolder();
    expect(mocks.put).toHaveBeenLastCalledWith('/access/work_folder/f1/restriction', { restricted: false }, { errorHandler: false });
  });

  it('shows who sees a folder with its project, and invites to the folder alone', async () => {
    mocks.get.mockImplementation((url) => Promise.resolve({
      data: url === '/access/work_folder/p1' ? access([{ user: awa, role: 'EDITOR' }]) : access(),
    }));
    const share = projectShare();
    await share.openFor({ kind: 'folder', id: 'f1', name: 'Visuels', project: { id: 'p1', name: 'Promo' }, team: { id: 't1', name: 'Lucioles' } });

    expect(share.projectPeopleText()).toBe(':list and :last'.replace(':list', 'You, Awa Mensah').replace(':last', 'team « :name »'.replace(':name', 'Lucioles')));
    // Awa already sees it with the project: only Ben is left to invite to the folder.
    expect(share.available().map((member) => member.id)).toEqual(['ben']);
    expect(share.role).toBe('VIEWER');
  });

  it('adds a team’s members able to change its projects, without a choice', async () => {
    mocks.get.mockResolvedValue({ data: access() });
    const share = projectShare();
    await share.openFor({ kind: 'team', id: 't1', name: 'Lucioles' });

    expect(share.roleChoices()).toEqual([]);
    share.pick(awa);
    share.role = 'VIEWER';
    await share.invite();

    expect(mocks.put).toHaveBeenCalledWith('/access/work_folder/t1/members/awa', { role: 'editor' }, { errorHandler: false });
  });
});
