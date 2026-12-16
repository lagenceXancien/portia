// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { resizablePanel } from '../../resources/assets/js/base/panel-resize.js';

function createMemoryStorage() {
    const map = new Map();
    return {
        getItem: (k) => (map.has(k) ? map.get(k) : null),
        setItem: (k, v) => map.set(k, String(v)),
        removeItem: (k) => map.delete(k),
        clear: () => map.clear(),
    };
}

describe('bounded resizable panels (menu sidebar & Work panel)', () => {
    beforeEach(() => {
        Object.defineProperty(window, 'localStorage', { value: createMemoryStorage(), configurable: true, writable: true });
        Object.defineProperty(window, 'innerWidth', { value: 1440, configurable: true, writable: true });
        document.documentElement.removeAttribute('style');
        document.documentElement.dir = 'ltr';
        delete document.documentElement.dataset.sidebarResizing;
        document.body.innerHTML = '';
    });

    afterEach(() => {
        document.body.innerHTML = '';
        document.documentElement.removeAttribute('style');
    });

    it('clamps the left menu sidebar (side: start) strictly within [228, 360] and resets on double-click', () => {
        const aside = document.createElement('aside');
        aside.getBoundingClientRect = () => ({ left: 0, right: 256, width: 256 });
        const handle = document.createElement('button');
        aside.appendChild(handle);
        document.body.appendChild(aside);

        resizablePanel({
            handle,
            property: '--nav-width',
            key: 'avatawork:nav:width',
            min: 228,
            max: 360,
            initial: 256,
            side: 'start',
            free: 480,
        });

        expect(document.documentElement.style.getPropertyValue('--nav-width')).toBe('256px');

        // Drag far right -> capped at max (360px)
        handle.dispatchEvent(new MouseEvent('mousedown', { clientX: 256, bubbles: true }));
        window.dispatchEvent(new MouseEvent('mousemove', { clientX: 700 }));
        window.dispatchEvent(new MouseEvent('mouseup'));
        expect(document.documentElement.style.getPropertyValue('--nav-width')).toBe('360px');
        expect(localStorage.getItem('avatawork:nav:width')).toBe('360');

        // Drag far left -> floored at min (228px)
        handle.dispatchEvent(new MouseEvent('mousedown', { clientX: 360, bubbles: true }));
        window.dispatchEvent(new MouseEvent('mousemove', { clientX: 80 }));
        window.dispatchEvent(new MouseEvent('mouseup'));
        expect(document.documentElement.style.getPropertyValue('--nav-width')).toBe('228px');

        // Keyboard ArrowRight widens by 32px on start-side panels
        handle.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true }));
        expect(document.documentElement.style.getPropertyValue('--nav-width')).toBe('260px');

        // Double-click resets to initial (256px) and clears stored preference
        handle.dispatchEvent(new MouseEvent('dblclick', { bubbles: true }));
        expect(document.documentElement.style.getPropertyValue('--nav-width')).toBe('256px');
        expect(localStorage.getItem('avatawork:nav:width')).toBeNull();
    });

    it('clamps the right Work panel (side: end) within [300, 560], respects dynamic free space, and restores on sidebar-change', () => {
        const panel = document.createElement('aside');
        panel.getBoundingClientRect = () => ({ left: 1080, right: 1440, width: 360 });
        const handle = document.createElement('button');
        panel.appendChild(handle);
        document.body.appendChild(panel);

        let workActive = true;
        resizablePanel({
            handle,
            property: '--sidebar-width',
            key: 'avatawork:work-panel:width',
            min: 300,
            max: 560,
            initial: 360,
            side: 'end',
            free: () => 480 + 256,
            active: () => workActive,
        });

        expect(document.documentElement.style.getPropertyValue('--sidebar-width')).toBe('360px');

        // Drag far left -> capped at 560px
        handle.dispatchEvent(new MouseEvent('mousedown', { clientX: 1080, bubbles: true }));
        window.dispatchEvent(new MouseEvent('mousemove', { clientX: 400 }));
        window.dispatchEvent(new MouseEvent('mouseup'));
        expect(document.documentElement.style.getPropertyValue('--sidebar-width')).toBe('560px');

        // Drag far right -> floored at 300px
        handle.dispatchEvent(new MouseEvent('mousedown', { clientX: 880, bubbles: true }));
        window.dispatchEvent(new MouseEvent('mousemove', { clientX: 1350 }));
        window.dispatchEvent(new MouseEvent('mouseup'));
        expect(document.documentElement.style.getPropertyValue('--sidebar-width')).toBe('300px');

        // Simulate Canvas temporarily changing --sidebar-width to 720px, then returning to Work pane
        workActive = false;
        document.documentElement.style.setProperty('--sidebar-width', '720px');
        workActive = true;
        window.dispatchEvent(new CustomEvent('sidebar-change', { detail: { key: 'work', open: true } }));
        expect(document.documentElement.style.getPropertyValue('--sidebar-width')).toBe('300px');
    });

    it('wires the resize handles in aside.twig and chat.twig', () => {
        const asideTpl = readFileSync(resolve(process.cwd(), 'resources/views/sections/aside.twig'), 'utf8');
        const chatTpl = readFileSync(resolve(process.cwd(), 'resources/views/templates/app/chat.twig'), 'utf8');
        expect(asideTpl).toContain('id="nav-sidebar"');
        expect(asideTpl).toContain('id="nav-sidebar-resizer"');
        expect(asideTpl).toContain('sidebar-resizer-end');
        expect(chatTpl).toContain('data-pane="work" data-resizable');
    });

    it('keeps adaptive safe inline margins in 1-, 2-, and 3-pane splits and neutralizes -ms-8 overhang on default chat cards', () => {
        const canvasCss = readFileSync(resolve(process.cwd(), 'resources/assets/css/canvas.css'), 'utf8');
        const messageCss = readFileSync(resolve(process.cwd(), 'resources/assets/css/message.css'), 'utf8');

        expect(canvasCss).toContain('html:not([data-embedded]) #content > .container');
        expect(canvasCss).toContain('padding-inline-start: clamp(');
        expect(canvasCss).toContain('padding-inline-end: clamp(');

        expect(messageCss).toContain(".message:not([data-named-speaker]) [data-testid='agent-card']");
        expect(messageCss).toContain(".message:not([data-named-speaker]) [data-testid='workflow']");
        expect(messageCss).toContain('margin-inline-start: 0 !important;');
    });
});
