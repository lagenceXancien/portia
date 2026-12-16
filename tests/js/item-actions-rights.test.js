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

  it('flips start-aligned menus to end-aligned when triggered near the right viewport edge', () => {
    Object.defineProperty(window, 'innerWidth', { value: 1440, configurable: true, writable: true });
    Object.defineProperty(window, 'innerHeight', { value: 900, configurable: true, writable: true });
    const actions = { ...itemActions(), config: {} };
    const item = { id: 'c1', title: 'analyse-marche-ia-video-2026.md' };

    // Inline "…" pushed near the right edge of the viewport by a long title.
    actions.toggleMenu(item, {
      currentTarget: { getBoundingClientRect: () => ({ left: 1356, right: 1384, top: 70, bottom: 98 }) },
    }, 'start');

    expect(actions.menuEnd).toBe(true);
    expect(actions.menuX).toBe(56);
    expect(actions.menuStyle()).toContain('right:56px;left:auto');
    expect(actions.menuStyle()).toContain('max-width:calc(100vw - 24px)');

    // Close and reopen with plenty of room on the right: stays start-aligned.
    actions.closeMenu();
    actions.toggleMenu(item, {
      currentTarget: { getBoundingClientRect: () => ({ left: 1080, right: 1108, top: 70, bottom: 98 }) },
    }, 'start');

    expect(actions.menuEnd).toBe(false);
    expect(actions.menuX).toBe(1080);
    expect(actions.menuStyle()).toContain('left:1080px;right:auto');
  });
});
