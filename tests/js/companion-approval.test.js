// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const get = vi.fn();
let listens = true;
vi.mock('../../resources/assets/js/app/api.js', () => ({ default: { get: (...args) => get(...args), post: vi.fn() } }));
vi.mock('../../resources/assets/js/app/realtime.js', () => ({ listening: () => listens }));

import { companionApproval } from '../../resources/assets/js/app/companion-approval.js';

const answers = url => {
    if (url === '/companion/pending') return Promise.resolve({ data: { data: [] } });
    if (url.startsWith('/companion/messages/')) return Promise.resolve({ data: { id: 'a1', kind: 'write_file', status: 'claimed', decision: 'approved' } });
    return Promise.resolve({ data: { status: 'pending' } });
};

describe('the card while Portia waits for the computer', () => {
    let card;

    beforeEach(() => {
        vi.useFakeTimers();
        get.mockReset();
        get.mockImplementation(answers);
        listens = true;
    });

    afterEach(() => {
        card?.destroy();
        vi.useRealTimers();
    });

    it('reads Portia when it appears and when rung, never on a timer', async () => {
        card = companionApproval();
        card.init();
        await vi.advanceTimersByTimeAsync(0);
        expect(get).toHaveBeenCalledTimes(1);

        get.mockClear();
        const before = card.now;
        await vi.advanceTimersByTimeAsync(60_000);
        expect(get).not.toHaveBeenCalled();
        expect(card.now).toBeGreaterThan(before); // the countdown still moves, on this browser's clock

        window.dispatchEvent(new Event('realtime:jobs'));
        await vi.advanceTimersByTimeAsync(0);
        expect(get).toHaveBeenCalledTimes(1);
        expect(get.mock.calls[0][0]).toBe('/companion/pending');

        window.dispatchEvent(new Event('realtime:connected'));
        await vi.advanceTimersByTimeAsync(0);
        expect(get).toHaveBeenCalledTimes(2);
    });

    it('keeps reading every 1.5 s on a page that does not listen, as before', async () => {
        listens = false;
        card = companionApproval();
        card.init();
        await vi.advanceTimersByTimeAsync(0);
        get.mockClear();

        await vi.advanceTimersByTimeAsync(4_500);
        expect(get).toHaveBeenCalledTimes(3);
    });

    it('switches to reading on rings once the page listens, and back to the timer once it stops for good', async () => {
        listens = false;
        card = companionApproval();
        card.init();
        await vi.advanceTimersByTimeAsync(0);

        window.dispatchEvent(new Event('realtime:connected'));
        await vi.advanceTimersByTimeAsync(0);
        get.mockClear();
        await vi.advanceTimersByTimeAsync(6_000);
        expect(get).not.toHaveBeenCalled();

        window.dispatchEvent(new Event('realtime:stopped'));
        await vi.advanceTimersByTimeAsync(4_500);
        expect(get).toHaveBeenCalledTimes(3);

        window.dispatchEvent(new Event('realtime:stopped'));
        get.mockClear();
        await vi.advanceTimersByTimeAsync(1_500);
        expect(get).toHaveBeenCalledTimes(1); // one timer, not two
    });

    it('stops listening once gone', async () => {
        card = companionApproval();
        card.init();
        card.destroy();
        await vi.advanceTimersByTimeAsync(0);
        get.mockClear();

        window.dispatchEvent(new Event('realtime:jobs'));
        await vi.advanceTimersByTimeAsync(0);
        expect(get).not.toHaveBeenCalled();
        card = null;
    });

    it('parked: shows the change running once allowed, and no longer offers to stop waiting', async () => {
        card = companionApproval({ messageId: 'm1' });
        expect(card.stoppable).toBe(true);
        card.init();
        await vi.advanceTimersByTimeAsync(0);

        expect(get.mock.calls.map(call => call[0])).toEqual(['/companion/messages/m1/action', '/companion/pending']);
        expect(card.running).toBe(true);
        expect(card.stoppable).toBe(false);
    });

    it('parked: a change taken with no decision (a rule covers it) runs, and cannot be stopped', async () => {
        get.mockImplementation(url => url.startsWith('/companion/messages/')
            ? Promise.resolve({ data: { id: 'a1', kind: 'write_file', status: 'claimed', decision: null } })
            : answers(url));
        card = companionApproval({ messageId: 'm1' });
        card.init();
        await vi.advanceTimersByTimeAsync(0);

        expect(card.running).toBe(true);
        expect(card.stoppable).toBe(false);
    });

    it('parked: offers to stop waiting until the computer takes it, or once it was refused', async () => {
        let action = { id: 'a1', kind: 'run_command', status: 'pending', decision: null };
        get.mockImplementation(url => url.startsWith('/companion/messages/') ? Promise.resolve({ data: action }) : answers(url));
        card = companionApproval({ messageId: 'm1' });
        card.init();
        await vi.advanceTimersByTimeAsync(0);
        expect([card.running, card.stoppable]).toEqual([false, true]);

        action = { ...action, status: 'claimed', decision: 'refused' };
        window.dispatchEvent(new Event('realtime:jobs'));
        await vi.advanceTimersByTimeAsync(0);
        expect([card.running, card.stoppable]).toEqual([false, true]);
    });

    it('parked on a page that stopped listening: tells the Chat once that the action is over, so the turn resumes', async () => {
        let action = { id: 'a1', kind: 'write_file', status: 'claimed', decision: 'approved' };
        get.mockImplementation(url => url.startsWith('/companion/messages/') ? Promise.resolve({ data: action }) : answers(url));
        const told = vi.fn();
        window.addEventListener('companion:parked-over', told);
        try {
            card = companionApproval({ messageId: 'm1' });
            card.init();
            await vi.advanceTimersByTimeAsync(0);
            window.dispatchEvent(new Event('realtime:stopped'));
            await vi.advanceTimersByTimeAsync(1_500);
            expect(told).not.toHaveBeenCalled(); // still running

            action = { ...action, status: 'done' };
            await vi.advanceTimersByTimeAsync(4_500);
            expect(told).toHaveBeenCalledTimes(1);
            expect(told.mock.calls[0][0].detail).toEqual({ messageId: 'm1' });
        } finally {
            window.removeEventListener('companion:parked-over', told);
        }
    });

    it('parked on a page that listens: tells the Chat nothing, the ring resumes it', async () => {
        get.mockImplementation(url => url.startsWith('/companion/messages/')
            ? Promise.resolve({ data: { id: 'a1', kind: 'write_file', status: 'done', decision: 'approved' } })
            : answers(url));
        const told = vi.fn();
        window.addEventListener('companion:parked-over', told);
        try {
            card = companionApproval({ messageId: 'm1' });
            card.init();
            window.dispatchEvent(new Event('realtime:jobs'));
            await vi.advanceTimersByTimeAsync(0);
            expect(told).not.toHaveBeenCalled();
        } finally {
            window.removeEventListener('companion:parked-over', told);
        }
    });
});
