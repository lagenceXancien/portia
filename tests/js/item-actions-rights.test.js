// @vitest-environment jsdom
import { describe, expect, it, vi } from 'vitest';

vi.mock('../../resources/assets/js/app/api.js', () => ({ default: { post: vi.fn(), delete: vi.fn() } }));
vi.mock('../../resources/assets/js/base/toast.js', () => ({ toast: { show: vi.fn(), error: vi.fn(), success: vi.fn() } }));
vi.mock('../../resources/assets/js/base/translate.js', () => ({ __: (message) => message }));

import { itemActions } from '../../resources/assets/js/app/item-actions.js';

describe('rename and delete of the head bar and the Recents (the guest’s view, 18/11)', () => {
  it('starts neither on an item its reader may only see, as before on the others', () => {
    window.modal = { open: vi.fn() };
    const actions = { ...itemActions(), config: {} };
    const seen = { id: 'f1', title: 'Photos', access: { capabilities: { edit: false, trash: false } } };
    const mine = { id: 'd1', title: 'Plan' };

    actions.startRename(seen);
    actions.confirmRemove(seen);
    expect(actions.renamingId).toBe(null);
    expect(window.modal.open).not.toHaveBeenCalled();

    actions.startRename(mine);
    actions.confirmRemove(mine);
    expect(actions.renamingId).toBe('d1');
    expect(window.modal.open).toHaveBeenCalledOnce();
  });
});
