import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

// The callers of the notice module, and the watcher's stop rules (#452 audit).
vi.mock('alpinejs', () => ({ default: { data: vi.fn(), store: vi.fn(() => ({})), reactive: v => v, magic: vi.fn() } }));
const get = vi.fn();
vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: { get: (...args) => get(...args), post: vi.fn(() => new Promise(() => {})), delete: vi.fn() },
}));
vi.mock('../../resources/assets/js/base/toast.js', () => ({ toast: { show: vi.fn(), success: vi.fn(), error: vi.fn() } }));
vi.mock('../../resources/assets/js/app/last-used.js', () => ({
    lastUsed: { getLastUsed: vi.fn(() => null), setLastUsed: vi.fn() },
}));

import Alpine from 'alpinejs';
import * as notice from '../../resources/assets/js/app/generation-notice.js';
import { studioBatchBindings } from '../../resources/assets/js/app/studio-batch.js';
import { videoView } from '../../resources/assets/js/app/video.js';
import { imagineView } from '../../resources/assets/js/app/imagine.js';

const RUNNING = 2;
const DONE = 3;
let notifications;

function hiddenGranted() {
    notifications = [];
    class FakeNotification {
        static permission = 'granted';
        static requestPermission = vi.fn(() => Promise.resolve('granted'));
        constructor(title) { this.title = title; notifications.push(this); }
        close() {}
    }
    vi.stubGlobal('Notification', FakeNotification);
    vi.stubGlobal('document', { visibilityState: 'hidden', title: 'T', addEventListener() {} });
}

function respond(resource) {
    return { json: () => Promise.resolve(resource) };
}

function studio(view) {
    Alpine.data.mockClear();
    view();
    const [, factory] = Alpine.data.mock.calls.at(-1);
    const component = factory(null, [], null);
    component.$nextTick = cb => cb?.();
    return component;
}

beforeEach(() => {
    notice.resetGenerationNotice();
    get.mockReset();
    hiddenGranted();
});

afterEach(() => {
    vi.unstubAllGlobals();
    vi.useRealTimers();
});

describe('the watcher stops', () => {
    it('after five failed reads in a row', async () => {
        vi.useFakeTimers();
        get.mockRejectedValue(new Error('down'));

        notice.watchGenerations([{ id: 'f', object: 'image', state: RUNNING }]);
        await vi.advanceTimersByTimeAsync(10 * 60 * 1000);

        expect(get).toHaveBeenCalledTimes(5);
    });

    it('after one hour of a generation that never ends', async () => {
        vi.useFakeTimers();
        get.mockResolvedValue(respond({ id: 'h', object: 'image', state: RUNNING }));

        notice.watchGenerations([{ id: 'h', object: 'image', state: RUNNING }]);
        await vi.advanceTimersByTimeAsync(3 * 60 * 60 * 1000);

        // One read every 10 s for an hour, then nothing.
        expect(get.mock.calls.length).toBeLessThanOrEqual(361);
        expect(get.mock.calls.length).toBeGreaterThan(350);
    });

    it('as soon as another follower has noticed the end', async () => {
        vi.useFakeTimers();
        get.mockResolvedValue(respond({ id: 'n', object: 'image', state: RUNNING }));

        notice.watchGenerations([{ id: 'n', object: 'image', state: RUNNING }]);
        await vi.advanceTimersByTimeAsync(10000);
        notice.noticeGenerationEnd({ id: 'n', object: 'image', state: DONE });
        await vi.advanceTimersByTimeAsync(60000);

        expect(get).toHaveBeenCalledTimes(1);
        expect(notifications).toHaveLength(1);
    });

    it('a failure streak broken by a good read starts over', async () => {
        vi.useFakeTimers();
        const bad = () => Promise.reject(new Error('down'));
        const running = () => Promise.resolve(respond({ id: 'r', object: 'image', state: RUNNING }));
        [bad, bad, bad, bad, running, bad, bad, bad, bad].forEach(fn => get.mockImplementationOnce(fn));
        get.mockImplementation(() => Promise.resolve(respond({ id: 'r', object: 'image', state: DONE })));

        notice.watchGenerations([{ id: 'r', object: 'image', state: RUNNING }]);
        await vi.advanceTimersByTimeAsync(5 * 60 * 1000);

        expect(notifications.map(n => n.title)).toEqual(['Image ready']);
    });
});

describe('the watcher reads the right library', () => {
    it('follows a video on the videos endpoint, and says the video is ready', async () => {
        vi.useFakeTimers();
        get.mockResolvedValue(respond({ id: 'v9', object: 'video', state: DONE }));

        notice.watchGenerations([{ id: 'v9', object: 'video', state: RUNNING }]);
        await vi.advanceTimersByTimeAsync(10000);

        expect(get).toHaveBeenCalledWith('/library/videos/v9', {}, { errorHandler: false });
        expect(notifications.map(n => n.title)).toEqual(['Video ready']);
    });
});

describe('a batch is followed with the Créations tab closed', () => {
    it('showBatch hands the running items to the watcher', async () => {
        vi.useFakeTimers();
        get.mockResolvedValue(respond({ id: 'b1', object: 'image', state: DONE }));
        const page = { ...studioBatchBindings(), onGenerated: vi.fn() };

        page.showBatch([{ id: 'b1', object: 'image', state: RUNNING }]);
        await vi.advanceTimersByTimeAsync(10000);

        expect(get).toHaveBeenCalledWith('/library/images/b1', {}, { errorHandler: false });
        expect(notifications.map(n => n.title)).toEqual(['Image ready']);
    });
});

describe('the open generation in each studio', () => {
    for (const [name, view, kind, object, text] of [
        ['imagine', imagineView, 'images', 'image', 'Image ready'],
        ['video', videoView, 'videos', 'video', 'Video ready'],
    ]) {
        it(`${name}: checkProgress notifies when the preview ends`, async () => {
            const component = studio(view);
            component.preview = { id: 'p1', object, state: RUNNING };
            get.mockResolvedValue(respond({ id: 'p1', object, state: DONE }));

            component.checkProgress();
            await vi.waitFor(() => expect(notifications).toHaveLength(1));

            expect(get).toHaveBeenCalledWith(`/library/${kind}/p1`, {}, { errorHandler: false });
            expect(notifications[0].title).toBe(text);
        });

        it(`${name}: submit asks the permission synchronously, inside the click`, () => {
            Notification.permission = 'default';
            vi.stubGlobal('localStorage', { getItem: () => null, setItem() {} });
            vi.stubGlobal('window', Object.assign(globalThis.window || {}, { isSecureContext: true }));
            const component = studio(view);
            component.isProcessing = false;

            try {
                const pending = component.submit();
                pending?.catch?.(() => {});
            } catch {
                // The rest of submit needs a full page; only the first step matters.
            }

            // Checked before any await could run.
            expect(Notification.requestPermission).toHaveBeenCalledTimes(1);
        });
    }
});

describe('a batch whose items come back finished', () => {
    it('showBatch notices them at once, once each', () => {
        const page = { ...studioBatchBindings(), onGenerated: vi.fn() };

        page.showBatch([
            { id: 'q1', object: 'image', state: DONE },
            { id: 'q2', object: 'image', state: RUNNING },
        ]);
        page.showBatch([{ id: 'q1', object: 'image', state: DONE }]);

        expect(notifications.map(n => n.title)).toEqual(['Image ready']);
    });
});

describe('opening a studio', () => {
    it('never asks for the permission before a click on Generate', () => {
        Notification.permission = 'default';

        for (const view of [imagineView, videoView]) {
            const component = studio(view);
            try {
                component.init?.();
            } catch {
                // A full page is needed for the rest of init().
            }
        }

        expect(Notification.requestPermission).not.toHaveBeenCalled();
    });
});
