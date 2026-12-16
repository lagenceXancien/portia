'use strict';

/**
 * A side panel the person sizes with the handle on its edge (the Canvas's handle):
 * the montage editor's right panel (t24), the document editor's chat (02/10),
 * the left navigation menu (`side: 'start'`), and the Work pane (`data-pane="work"`).
 *
 * The width goes in a CSS variable, is kept per browser, stays within `[min, max]`,
 * and always leaves at least `free` pixels for the rest of the page so no layout
 * component breaks. Arrow keys nudge by 32 px; double-click resets to `initial`.
 * `active` says whether this controller owns the shared handle and CSS variable.
 */
export function resizablePanel({
    handle,
    property,
    key,
    min = 320,
    max = Infinity,
    free = 560,
    initial = null,
    side = 'end',
    root = document.documentElement,
    active = () => true,
}) {
    const freeSpace = () => (typeof free === 'function' ? free() : free);
    const maxWidth = () => Math.max(min, Math.min(max, window.innerWidth - freeSpace()));
    const clamp = (w) => Math.round(Math.min(Math.max(w, min), maxWidth()));
    const paint = (w) => {
        const value = clamp(w);
        root.style.setProperty(property, `${value}px`);
        return value;
    };
    let wanted = initial;
    try { wanted = parseInt(localStorage.getItem(key), 10) || initial; } catch { /* no storage */ }
    const sync = () => {
        if (!active()) return;
        if (wanted) {
            paint(wanted);
        } else {
            root.style.removeProperty(property);
        }
    };
    if (wanted && active()) paint(wanted);
    window.addEventListener('resize', () => { if (wanted && active()) paint(wanted); });
    window.addEventListener('sidebar-change', () => sync());
    const keep = () => {
        try {
            if (wanted == null) {
                localStorage.removeItem(key);
            } else {
                localStorage.setItem(key, String(wanted));
            }
        } catch { /* no storage */ }
    };
    // Measured from the panel's anchored edge, so another pane beside it changes nothing.
    const panel = () => handle.parentElement.getBoundingClientRect();
    const widthFromPointer = (x, rect, rtl) => {
        const growRight = side === 'start' ? !rtl : rtl;
        return growRight ? x - rect.left : rect.right - x;
    };
    const start = (event) => {
        if (!active()) return;
        event.preventDefault();
        root.dataset.sidebarResizing = 'true';
        const rtl = root.dir === 'rtl';
        const rect = panel();
        const move = (e) => {
            const x = e.touches ? e.touches[0].clientX : e.clientX;
            wanted = paint(widthFromPointer(x, rect, rtl));
        };
        const stop = () => {
            delete root.dataset.sidebarResizing;
            keep();
            ['mousemove', 'touchmove'].forEach((n) => window.removeEventListener(n, move));
            ['mouseup', 'touchend'].forEach((n) => window.removeEventListener(n, stop));
            window.dispatchEvent(new CustomEvent('panel-resized', { detail: { property, width: wanted } }));
        };
        ['mousemove', 'touchmove'].forEach((n) => window.addEventListener(n, move));
        ['mouseup', 'touchend'].forEach((n) => window.addEventListener(n, stop));
    };
    handle?.addEventListener('mousedown', start);
    handle?.addEventListener('touchstart', start, { passive: false });
    handle?.addEventListener('dblclick', (event) => {
        if (!active()) return;
        event.preventDefault();
        wanted = initial;
        if (initial) {
            paint(initial);
        } else {
            root.style.removeProperty(property);
        }
        try { localStorage.removeItem(key); } catch { /* no storage */ }
        window.dispatchEvent(new CustomEvent('panel-resized', { detail: { property, width: wanted } }));
    });
    handle?.addEventListener('keydown', (e) => {
        if ((e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') || !active()) return;
        e.preventDefault();
        const rtl = root.dir === 'rtl';
        const growRight = side === 'start' ? !rtl : rtl;
        const delta = (e.key === 'ArrowRight' ? 32 : -32) * (growRight ? 1 : -1);
        wanted = paint((wanted || panel().width) + delta);
        keep();
        window.dispatchEvent(new CustomEvent('panel-resized', { detail: { property, width: wanted } }));
    });
    window.addEventListener('panel-resized', (e) => {
        if (e.detail?.property !== property && wanted && active()) {
            paint(wanted);
        }
    });
    return { sync };
}
