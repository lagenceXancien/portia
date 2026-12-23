// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { keepPlace } from '../../resources/assets/js/base/keep-place.js';

describe('a side pane never loses the reader (audit 22/12)', () => {
    let top; let scroller; let card;
    beforeEach(() => {
        vi.useFakeTimers({ toFake: ['requestAnimationFrame', 'cancelAnimationFrame', 'performance'] });
        document.body.innerHTML = '<div id="content"><div class="message"><button id="card"></button></div></div>';
        scroller = document.getElementById('content');
        card = document.getElementById('card');
        top = 300;
        let scrolled = 1000;
        Object.defineProperty(scroller, 'scrollHeight', { value: 9000 });
        Object.defineProperty(scroller, 'clientHeight', { value: 800 });
        Object.defineProperty(scroller, 'scrollTop', { get: () => scrolled, set: value => { top -= value - scrolled; scrolled = value; } });
        scroller.getBoundingClientRect = () => ({ top: 0, bottom: 800, left: 0, width: 700 });
        card.getBoundingClientRect = () => ({ top, bottom: top + 40, height: 40 });
    });

    it('holds the clicked card where it was while the text wraps again', () => {
        keepPlace(() => { top += 3466; }, { type: 'click', target: card });
        expect(top).toBe(300);
        top += 120;
        vi.advanceTimersByTime(64);
        expect(top).toBe(300);
    });

    it('lets go as soon as the person scrolls', () => {
        keepPlace(() => {}, { type: 'click', target: card });
        window.dispatchEvent(new Event('wheel'));
        top += 50;
        vi.advanceTimersByTime(64);
        expect(top).toBe(350);
    });
});
