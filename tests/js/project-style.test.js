// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';

const mocks = vi.hoisted(() => ({
  data: vi.fn(),
  get: vi.fn(),
  post: vi.fn(),
  patch: vi.fn(),
}));

vi.mock('alpinejs', () => ({
  default: { data: mocks.data, store: () => {} },
}));

vi.mock('../../resources/assets/js/app/api.js', () => ({
  default: { get: mocks.get, post: mocks.post, patch: mocks.patch },
}));

vi.mock('../../resources/assets/js/base/toast.js', () => ({
  toast: { success: vi.fn(), error: vi.fn() },
}));

vi.mock('../../resources/assets/js/base/translate.js', () => ({
  __: (message) => message,
  p__: (context, message) => message,
}));

import { workFolderView } from '../../resources/assets/js/app/work-folder.js';

const kit = (extra = {}) => ({ colors: [], fonts: [], tagline: '', tone: '', legal: '', instructions: '', files: [], loras: [], ...extra });

const component = (brandKit = kit()) => {
  workFolderView();
  const registration = mocks.data.mock.calls.find(([name]) => name === 'workFolderDetail');
  return registration[1]({ id: 'p1', type: 'project', name: 'Promo', client_profile: { brand_kit: brandKit } }, { visualStudioEnabled: true });
};

describe('« Style » of a project (lot 8 of « Projets »)', () => {
  beforeEach(() => {
    Object.values(mocks).forEach((mock) => mock.mockReset());
    window.modal = { open: vi.fn(), close: vi.fn() };
    mocks.get.mockResolvedValue({ data: { data: [] } });
  });

  it('says there is no style until the kit holds something', () => {
    expect(component().hasStyle()).toBe(false);
    expect(component(kit({ tone: 'Chaleureux' })).hasStyle()).toBe(true);
    expect(component(kit({ colors: [{ name: 'Rouge', hex: '#B3262E' }] })).hasStyle()).toBe(true);
  });

  it('imports a logo into the project, keeps one logo only, and saves the style', async () => {
    const state = component(kit({ files: [{ id: 'old-logo', role: 'logo' }, { id: 'photo-1', role: 'photo' }] }));
    state.openStyle();
    expect(window.modal.open).toHaveBeenCalledWith('project-style');
    expect(state.styleLogoId()).toBe('old-logo');

    mocks.post.mockResolvedValue({ data: { id: 'new-logo', output_file: { url: 'https://cdn/logo.png' } } });
    const file = new File(['png'], 'logo.png', { type: 'image/png' });
    await state.uploadLogo({ target: { files: [file], value: 'C:\\fakepath\\logo.png' } });

    const [url, body] = mocks.post.mock.calls[0];
    expect(url).toBe('/library/images');
    expect(body.get('work_folder_id')).toBe('p1');
    expect(state.styleLogoId()).toBe('new-logo');
    expect(state.styleLogoUrl).toBe('https://cdn/logo.png');

    state.brandKitModel.tone = 'Chaleureux, simple';
    mocks.patch.mockResolvedValue({ data: { id: 'p1', type: 'project', name: 'Promo', client_profile: { brand_kit: kit() } } });
    await state.saveStyle();
    const [, sent] = mocks.patch.mock.calls[0];
    expect(sent.brand_kit.tone).toBe('Chaleureux, simple');
    expect(sent.brand_kit.files).toEqual([{ id: 'photo-1', role: 'photo' }, { id: 'new-logo', role: 'logo' }]);
  });

  it('no longer sends the kit when the project context is saved', async () => {
    const state = component(kit({ tone: 'Chaleureux' }));
    state.openEditFolderProfile();
    mocks.patch.mockResolvedValue({ data: { id: 'p1', type: 'project', name: 'Promo' } });
    await state.saveFolderProfile();

    expect(mocks.patch.mock.calls[0][1]).not.toHaveProperty('brand_kit');
  });
});
