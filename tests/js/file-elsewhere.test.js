// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));

vi.mock('../../resources/assets/js/app/api.js', () => ({ default: { get: mocks.get, post: mocks.post } }));
vi.mock('../../resources/assets/js/base/toast.js', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock('../../resources/assets/js/base/translate.js', () => ({ __: (message) => message }));
vi.mock('../../resources/assets/js/app/access-summary.js', () => ({ accessSummary: () => 'No one gains or loses access.' }));

import { libraryWorkFolderLinkBindings } from '../../resources/assets/js/app/library-work-folder-link.js';

describe('« Ranger ailleurs » under what a chat message made (mockup « Chat », lot 2 of « Projets »)', () => {
  beforeEach(() => {
    mocks.get.mockReset().mockResolvedValue({ data: { data: [] } });
    mocks.post.mockReset().mockImplementation((url) => Promise.resolve({
      data: url.endsWith('/move-preview') ? { from_folder_id: 'p1', to_folder_id: 'p2', fingerprint: `fp-${url.split('/')[3]}` } : {},
    }));
    window.modal = { open: vi.fn(), close: vi.fn() };
  });

  it('files every creation of the message in the project chosen, each after its own preview', async () => {
    const filing = libraryWorkFolderLinkBindings();
    const images = [{ id: 'img-1', object: 'image' }, { id: 'img-2', object: 'image' }];

    filing.openWorkFolderLinkModal(images[0], images);
    expect(filing.otherResources.map((item) => item.id)).toEqual(['img-2']);

    await filing.chooseFolderForLink({ id: 'p2', name: 'Promo' });
    await filing.linkCurrentResourceToWorkFolder();

    const moves = mocks.post.mock.calls.filter(([url]) => url.endsWith('/move')).map(([url, body]) => [url, body.fingerprint]);
    expect(moves).toEqual([
      ['/access/library_item/img-1/move', 'fp-img-1'],
      ['/access/library_item/img-2/move', 'fp-img-2'],
    ]);
    expect(filing.otherResources).toEqual([]);
  });
});
