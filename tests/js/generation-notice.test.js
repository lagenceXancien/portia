import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: { get: vi.fn(), post: vi.fn() },
}));
vi.mock('alpinejs', () => ({ default: { reactive: value => value, magic: vi.fn() } }));
vi.mock('../../resources/assets/js/base/toast.js', () => ({
    toast: { show: vi.fn(), error: vi.fn() },
}));

import api from '../../resources/assets/js/app/api.js';
import { toast } from '../../resources/assets/js/base/toast.js';
import {
    askNoticePermission,
    formatElapsed,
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

function setup({ hidden, permission }) {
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
        static requestPermission = vi.fn(() => Promise.resolve('denied'));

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
    it('is asked once, then never again after any answer', () => {
        setup({ hidden: false, permission: 'default' });

        askNoticePermission();
        askNoticePermission();

        expect(Notification.requestPermission).toHaveBeenCalledTimes(1);
        expect(store['generation-notice.asked']).toBe('1');
    });

    it('is not asked once refused, or when already decided', () => {
        setup({ hidden: false, permission: 'default' });
        store['generation-notice.asked'] = '1';
        askNoticePermission();
        expect(Notification.requestPermission).not.toHaveBeenCalled();

        setup({ hidden: false, permission: 'denied' });
        askNoticePermission();
        expect(Notification.requestPermission).not.toHaveBeenCalled();
    });

    it('is not asked from a frame', () => {
        const win = setup({ hidden: false, permission: 'default' });
        win.top = {};

        askNoticePermission();

        expect(Notification.requestPermission).not.toHaveBeenCalled();
    });

    it('is never asked by merely loading the module', () => {
        setup({ hidden: false, permission: 'default' });

        expect(Notification.requestPermission).not.toHaveBeenCalled();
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
