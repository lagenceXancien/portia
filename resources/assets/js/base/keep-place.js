'use strict';

/**
 * A side pane opens or closes: the column changes width, the text wraps again and the line one was reading ends up
 * thousands of pixels away (audit 22/12). This holds, while the column settles, what was clicked in the thread; or the
 * line at the top of the screen; or the bottom, for whoever was reading there.
 */
const SETTLE_MS = 700;
let last = null;
let release = null;

const inView = (element, view) => {
    const box = element.getBoundingClientRect();
    return element.isConnected && box.height > 0 && box.bottom > view.top && box.top < view.bottom;
};

function held(scroller, event) {
    const target = event?.type === 'click' ? event.target?.closest?.('.message') && event.target : null;
    if (target && scroller.contains(target)) return target;
    if (scroller.scrollHeight - scroller.scrollTop - scroller.clientHeight < 8) return null;
    const view = scroller.getBoundingClientRect();
    if (last && inView(last, view)) return last;
    return document.elementsFromPoint?.(view.left + view.width / 2, view.top + 96).find(one => one.closest('.message')) || null;
}

export function keepPlace(change, event = window.event) {
    const scroller = document.getElementById('content');
    if (!scroller?.querySelector('.message') || scroller.scrollHeight <= scroller.clientHeight) return change();
    release?.();

    const element = held(scroller, event);
    const top = element?.getBoundingClientRect().top;
    last = element;
    change();

    const until = performance.now() + SETTLE_MS;
    let frame = null;
    const step = () => {
        if (!element) scroller.scrollTop = scroller.scrollHeight;
        else if (element.isConnected) {
            const moved = element.getBoundingClientRect().top - top;
            if (Math.abs(moved) >= 1) scroller.scrollTop += moved;
        }
        if (performance.now() < until) frame = requestAnimationFrame(step);
        else release?.();
    };
    // The person takes over: never fight a hand on the thread.
    const hands = ['wheel', 'touchstart', 'keydown', 'pointerdown'];
    release = () => {
        cancelAnimationFrame(frame);
        hands.forEach(name => window.removeEventListener(name, release, true));
        release = null;
    };
    hands.forEach(name => window.addEventListener(name, release, { capture: true, passive: true }));
    step();
}
