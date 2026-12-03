import { describe, expect, it, vi } from 'vitest';

vi.mock('alpinejs', () => ({
    default: new Proxy({ magic: vi.fn() }, { get: (target, key) => target[key] ?? vi.fn() }),
}));

vi.mock('@ryangjchandler/alpine-tooltip', () => ({ default: {} }));
vi.mock('@alpinejs/mask', () => ({ default: {} }));
vi.mock('@alpinejs/sort', () => ({ default: {} }));

vi.mock('../../resources/assets/js/base/toast.js', () => ({ toast: { show: vi.fn() } }));
vi.mock('../../resources/assets/js/app/api.js', () => ({ default: { get: vi.fn() } }));

vi.mock('../../resources/assets/js/base/sidebar.js', () => ({}));

describe('the app entry', () => {
    it('registers the elapsed-time clock and the download links without asking for any permission', async () => {
        vi.stubGlobal('localStorage', { getItem: () => null, setItem() {} });
        const requestPermission = vi.fn();
        vi.stubGlobal('Notification', { permission: 'default', requestPermission });
        vi.stubGlobal('window', { location: { pathname: '/app/imagine/', search: '', href: '' }, addEventListener() {} });
        vi.stubGlobal('document', { addEventListener() {}, querySelector: () => null, querySelectorAll: () => [], getElementById: () => null, body: { classList: { add() {}, remove() {}, toggle() {} } }, readyState: 'loading' });

        await import('../../resources/assets/js/app/index.js');
        const Alpine = (await import('alpinejs')).default;

        expect(Alpine.magic.mock.calls.map(call => call[0])).toContain('elapsed');
        // Every image and video download button reads its link from it (#449).
        expect(Alpine.magic.mock.calls.map(call => call[0])).toContain('mediaDownload');
        expect(requestPermission).not.toHaveBeenCalled();
    });
});
