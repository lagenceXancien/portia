import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: { get: vi.fn(), post: vi.fn() },
}));
vi.mock('alpinejs', () => ({ default: { reactive: value => value, magic: vi.fn() } }));
vi.mock('../../resources/assets/js/base/toast.js', () => ({
    toast: { show: vi.fn(), error: vi.fn() },
}));

import Alpine from 'alpinejs';
import api from '../../resources/assets/js/app/api.js';
import { toast } from '../../resources/assets/js/base/toast.js';
import {
    askNoticePermission,
    formatElapsed,
    initGenerationClock,
    noticeGenerationEnd,
    resetGenerationNotice,
    watchGenerations,
} from '../../resources/assets/js/app/generation-notice.js';
import { toolTemplates } from '../../resources/assets/js/app/templates.js';
import { studioBatchBindings } from '../../resources/assets/js/app/studio-batch.js';

const DONE = 3;
const FAILED = 4;
const RUNNING = 2;

let doc;
let listeners;
let notifications;
let beeps;
let store;

function setup({ hidden, permission, answer = 'denied' }) {
    listeners = {};
    notifications = [];
    beeps = 0;
    store = {};
    doc = {
        visibilityState: hidden ? 'hidden' : 'visible',
        title: 'Imagine',
        addEventListener: (name, fn) => { listeners[name] = fn; },
    };

    class FakeNotification {
        static permission = permission;
        static requestPermission = vi.fn(() => Promise.resolve(answer));

        constructor(title, options) {
            this.title = title;
            this.options = options;
            notifications.push(this);
        }

        close() {}
    }

    class FakeAudio {
        constructor() {
            beeps++;
            this.currentTime = 0;
            this.destination = {};
        }

        createOscillator() {
            return { frequency: {}, connect() {}, start() {}, stop() {} };
        }

        createGain() {
            const param = { setValueAtTime() {}, exponentialRampToValueAtTime() {} };
            return { gain: param, connect() {} };
        }
    }

    const win = {
        AudioContext: FakeAudio,
        isSecureContext: true,
        focus: vi.fn(),
        location: { pathname: '/app/imagine/', href: '' },
    };
    win.top = win;
    win.self = win;

    vi.stubGlobal('document', doc);
    vi.stubGlobal('window', win);
    vi.stubGlobal('Notification', FakeNotification);
    vi.stubGlobal('localStorage', {
        getItem: key => store[key] ?? null,
        setItem: (key, value) => { store[key] = value; },
    });

    return win;
}

beforeEach(() => {
    resetGenerationNotice();
    toast.show.mockClear();
    api.get.mockReset();
});

afterEach(() => {
    vi.unstubAllGlobals();
    vi.useRealTimers();
});

describe('the end of a generation', () => {
    it('notifies a hidden tab when allowed, and marks the title until the return', () => {
        setup({ hidden: true, permission: 'granted' });

        noticeGenerationEnd({ id: 'a', object: 'image', state: DONE });

        expect(notifications.map(n => n.title)).toEqual(['Image ready']);
        expect(beeps).toBe(0);
        expect(doc.title).toBe('Image ready - Imagine');

        doc.visibilityState = 'visible';
        listeners.visibilitychange();

        expect(doc.title).toBe('Imagine');
    });

    it('sounds instead when the browser notification is not allowed', () => {
        setup({ hidden: true, permission: 'denied' });

        noticeGenerationEnd({ id: 'a', object: 'video', state: DONE });

        expect(notifications).toEqual([]);
        expect(beeps).toBe(1);
        expect(doc.title).toBe('Video ready - Imagine');
    });

    it('only shows a toast on a visible tab', () => {
        setup({ hidden: false, permission: 'granted' });

        noticeGenerationEnd({ id: 'a', object: 'image', state: DONE });

        expect(toast.show).toHaveBeenCalledWith('Image ready', expect.any(String));
        expect(notifications).toEqual([]);
        expect(beeps).toBe(0);
        expect(doc.title).toBe('Imagine');
    });

    it('shows no toast on a visible tab that already shows the creation', () => {
        const win = setup({ hidden: false, permission: 'granted' });
        win.location.pathname = '/app/imagine/a';

        noticeGenerationEnd({ id: 'a', object: 'image', state: DONE });

        expect(toast.show).not.toHaveBeenCalled();
        expect(notifications).toEqual([]);
    });

    it('stops the elapsed clock once no template reads it any more', () => {
        vi.useFakeTimers();
        setup({ hidden: false, permission: 'granted' });
        Alpine.magic.mockClear();
        initGenerationClock();
        const elapsed = Alpine.magic.mock.calls[0][1]();

        elapsed(Date.now() / 1000);
        expect(vi.getTimerCount()).toBe(1);

        // Nothing reads it for more than two seconds: the interval clears itself.
        vi.advanceTimersByTime(4000);
        expect(vi.getTimerCount()).toBe(0);

        // A template showing it again starts it again.
        elapsed(Date.now() / 1000);
        expect(vi.getTimerCount()).toBe(1);

        // The clock registered here must not be the one a later test finds.
        vi.clearAllTimers();
        Alpine.magic.mockClear();
    });

    it('says a failure did not complete', () => {
        setup({ hidden: true, permission: 'granted' });

        noticeGenerationEnd({ id: 'a', object: 'image', state: FAILED });

        expect(notifications.map(n => n.title)).toEqual(['Image did not complete']);
    });

    it('notices each item once, and nothing while it still runs', () => {
        setup({ hidden: true, permission: 'granted' });

        noticeGenerationEnd({ id: 'a', object: 'image', state: RUNNING });
        noticeGenerationEnd({ id: 'a', object: 'image', state: DONE });
        noticeGenerationEnd({ id: 'a', object: 'image', state: DONE });
        noticeGenerationEnd({ id: 'b', object: 'image', state: DONE });

        expect(notifications.map(n => n.options.tag)).toEqual(['generation-a', 'generation-b']);
    });

    it('brings the person back to the creation on a click', () => {
        const win = setup({ hidden: true, permission: 'granted' });

        noticeGenerationEnd({ id: 'v1', object: 'video', state: DONE });
        notifications[0].onclick();

        expect(win.focus).toHaveBeenCalled();
        expect(win.location.href).toBe('/app/video/v1');
    });
});

describe('the permission', () => {
    const flush = () => new Promise(resolve => setTimeout(resolve, 0));

    it('is asked once, and a refusal is remembered', async () => {
        setup({ hidden: false, permission: 'default', answer: 'denied' });

        askNoticePermission();
        await flush();
        askNoticePermission();
        await flush();

        expect(Notification.requestPermission).toHaveBeenCalledTimes(1);
        expect(store['generation-notice.asked']).toBe('1');
    });

    it('is asked again after a dismissed prompt, never after an answer', async () => {
        setup({ hidden: false, permission: 'default', answer: 'default' });

        askNoticePermission();
        await flush();
        expect(store['generation-notice.asked']).toBeUndefined();

        askNoticePermission();
        await flush();
        expect(Notification.requestPermission).toHaveBeenCalledTimes(2);
    });

    it('asks once for two clicks before the answer', () => {
        setup({ hidden: false, permission: 'default', answer: 'granted' });

        askNoticePermission();
        askNoticePermission();

        expect(Notification.requestPermission).toHaveBeenCalledTimes(1);
    });

    // Each "not asked" case is paired with the same call that does ask.
    it('is not asked once refused before', () => {
        setup({ hidden: false, permission: 'default' });
        askNoticePermission();
        expect(Notification.requestPermission).toHaveBeenCalledTimes(1);

        setup({ hidden: false, permission: 'default' });
        store['generation-notice.asked'] = '1';
        askNoticePermission();
        expect(Notification.requestPermission).not.toHaveBeenCalled();
    });

    it('is not asked when the browser already decided', () => {
        for (const permission of ['denied', 'granted']) {
            setup({ hidden: false, permission });
            askNoticePermission();
            expect(Notification.requestPermission).not.toHaveBeenCalled();
        }
    });

    it('is not asked from a frame, nor without HTTPS', () => {
        setup({ hidden: false, permission: 'default' }).top = {};
        askNoticePermission();
        expect(Notification.requestPermission).not.toHaveBeenCalled();

        setup({ hidden: false, permission: 'default' }).isSecureContext = false;
        askNoticePermission();
        expect(Notification.requestPermission).not.toHaveBeenCalled();
    });

    it('still works when the storage is unavailable', async () => {
        setup({ hidden: false, permission: 'default', answer: 'denied' });
        vi.stubGlobal('localStorage', {
            getItem: () => { throw new Error('blocked'); },
            setItem: () => { throw new Error('blocked'); },
        });

        expect(() => askNoticePermission()).not.toThrow();
        await flush();
        expect(Notification.requestPermission).toHaveBeenCalledTimes(1);
    });
});

describe('when the browser refuses a notification', () => {
    it('falls back to the sound', () => {
        setup({ hidden: true, permission: 'granted' });
        vi.stubGlobal('Notification', Object.assign(function () {
            throw new TypeError('Illegal constructor');
        }, { permission: 'granted' }));

        noticeGenerationEnd({ id: 'a', object: 'image', state: DONE });

        expect(beeps).toBe(1);
    });

    it('opens an id with odd characters safely', () => {
        const win = setup({ hidden: true, permission: 'granted' });

        noticeGenerationEnd({ id: 'a/b?c', object: 'image', state: DONE });
        notifications[0].onclick();

        expect(win.location.href).toBe('/app/imagine/a%2Fb%3Fc');
    });
});

describe('the elapsed clock', () => {
    it('counts seconds from the start, and ticks', () => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date('2026-11-18T10:00:00Z'));
        initGenerationClock();
        const elapsed = Alpine.magic.mock.calls.find(call => call[0] === 'elapsed')[1]();
        const started = Date.now() / 1000 - 185;

        expect(elapsed(started)).toBe('Elapsed: 3:05');
        expect(elapsed(null)).toBe('');

        vi.advanceTimersByTime(1000);
        expect(elapsed(started)).toBe('Elapsed: 3:06');
    });
});

describe('following a generation with no tab open', () => {
    it('notifies when the item ends, once', async () => {
        vi.useFakeTimers();
        setup({ hidden: true, permission: 'granted' });
        api.get
            .mockResolvedValueOnce({ json: () => Promise.resolve({ id: 'a', object: 'image', state: RUNNING }) })
            .mockResolvedValue({ json: () => Promise.resolve({ id: 'a', object: 'image', state: DONE }) });

        watchGenerations([{ id: 'a', object: 'image', state: RUNNING }]);
        watchGenerations([{ id: 'a', object: 'image', state: RUNNING }]);

        await vi.advanceTimersByTimeAsync(10000);
        expect(notifications).toEqual([]);

        await vi.advanceTimersByTimeAsync(10000);
        expect(api.get).toHaveBeenCalledWith('/library/images/a', {}, { errorHandler: false });
        expect(notifications.map(n => n.title)).toEqual(['Image ready']);

        await vi.advanceTimersByTimeAsync(60000);
        expect(api.get).toHaveBeenCalledTimes(2);
    });
});

describe('the Créations feed', () => {
    it('notifies once when a running row has finished', async () => {
        vi.useFakeTimers();
        setup({ hidden: true, permission: 'granted' });
        api.get.mockResolvedValue({ json: () => Promise.resolve({ id: 'a', object: 'image', state: DONE }) });

        const studio = {
            ...toolTemplates,
            ...studioBatchBindings(),
            activeTab: 'creations',
            creations: [{ id: 'a', object: 'image', state: RUNNING }],
            creationsKind: 'images',
            $itemState: { inFlight: state => state === RUNNING },
        };

        studio.followCreations();
        await vi.advanceTimersByTimeAsync(5000);
        await vi.advanceTimersByTimeAsync(5000);
        studio.stopFollowingCreations();

        expect(studio.creations[0].state).toBe(DONE);
        expect(notifications.map(n => n.title)).toEqual(['Image ready']);
    });
});

describe('the elapsed time', () => {
    it('reads minutes and seconds', () => {
        expect(formatElapsed(5)).toBe('0:05');
        expect(formatElapsed(185)).toBe('3:05');
        expect(formatElapsed(-4)).toBe('0:00');
    });
});
