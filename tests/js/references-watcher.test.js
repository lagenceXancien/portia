// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';

// Recette 09/11 : épingler le modèle courant n'est pas un changement de
// modèle. Ici le vrai Alpine monte le vrai studio, et le vrai togglePin()
// passe par la réactivité d'Alpine : rien de ce que l'utilisateur a posé
// (références, réglages) ne doit sauter. Seuls le réseau et le dernier
// modèle mémorisé sont bouchés.
vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: { get: vi.fn(() => new Promise(() => {})), post: vi.fn(() => new Promise(() => {})), delete: vi.fn() },
}));
vi.mock('../../resources/assets/js/base/toast.js', () => ({
    toast: { show: vi.fn(), success: vi.fn(), error: vi.fn() },
}));
vi.mock('../../resources/assets/js/app/last-used.js', () => ({
    lastUsed: { getLastUsed: vi.fn(() => null), setLastUsed: vi.fn() },
}));

// Pins are kept in localStorage, which Node's own global shadows under jsdom.
const storage = new Map();
vi.stubGlobal('localStorage', {
    getItem: key => (storage.has(key) ? storage.get(key) : null),
    setItem: (key, value) => storage.set(key, String(value)),
    removeItem: key => storage.delete(key),
    clear: () => storage.clear(),
});

import Alpine from 'alpinejs';
import { imagineView } from '../../resources/assets/js/app/imagine.js';
import { videoView } from '../../resources/assets/js/app/video.js';

let started = false;

function start() {
    if (!started) {
        window.Alpine = Alpine;
        imagineView();
        videoView();
        Alpine.start();
        started = true;
    }
}

async function mount(name, services) {
    start();
    window.__services = services;
    const host = document.createElement('div');
    host.setAttribute('x-data', `${name}(null, window.__services, null, {})`);
    document.body.appendChild(host);
    await Promise.resolve();
    await new Promise(resolve => setTimeout(resolve, 0));

    return { host, studio: Alpine.$data(host) };
}

const settle = () => new Promise(resolve => setTimeout(resolve, 0));
const png = name => new File(['x'], name, { type: 'image/png' });

afterEach(() => {
    document.body.innerHTML = '';
    storage.clear();
});

describe('a pin toggle on the current model is no model switch', () => {
    it('imagine keeps its references and settings', async () => {
        const { studio } = await mount('imagine', [{
            key: 'svc',
            name: 'Svc',
            models: [
                { key: 'image/a', name: 'A', granted: true, config: { images: { limit: 3 } } },
            ],
        }]);
        expect(studio.adapter?.model?.key).toBe('image/a');

        studio.images = [png('a.png')];
        studio.libraryReferences = { images: [{ id: 'lib-1', title: 'Lib' }] };
        studio.params.seed = 42;
        await settle();

        studio.togglePin(studio.adapter);
        await settle();

        expect(studio.adapter.pinned).toBe(true);
        expect(studio.images).toHaveLength(1);
        expect(studio.libraryReferences.images).toHaveLength(1);
        expect(studio.params.seed).toBe(42);
    });

    it('video keeps its frames and settings', async () => {
        const { studio } = await mount('video', [{
            key: 'svc',
            name: 'Svc',
            models: [
                { key: 'video/a', name: 'A', granted: true, config: { frames: { limit: 2 } } },
            ],
        }]);
        expect(studio.adapter?.model?.key).toBe('video/a');

        studio.frameItems = [{ source: 'file', file: png('start.png') }];
        studio.params.seed = 42;
        await settle();

        studio.togglePin(studio.adapter);
        await settle();

        expect(studio.adapter.pinned).toBe(true);
        expect(studio.frameItems).toHaveLength(1);
        expect(studio.params.seed).toBe(42);
    });
});

describe('a real model switch, through the watcher', () => {
    const imageServices = () => [{
        key: 'svc',
        name: 'Svc',
        models: [
            { key: 'image/a', name: 'A', granted: true, config: { images: { limit: 3 } } },
            { key: 'image/b', name: 'B', granted: true, config: { images: { limit: 1 } } },
        ],
    }];

    it('imagine resets the settings, keeps the references and shows no toast', async () => {
        const toast = { show: vi.fn(), success: vi.fn(), error: vi.fn() };
        globalThis.toast = toast;
        const { studio } = await mount('imagine', imageServices());
        expect(studio.adapter?.model?.key).toBe('image/a');

        studio.images = [png('a.png'), png('b.png')];
        studio.params.seed = 42;
        await settle();

        studio.adapter = studio.findAdapter('image/b');
        await settle();

        // The watcher ran: the settings of the old model are gone.
        expect(studio.params.seed).toBeUndefined();
        expect(studio.images).toHaveLength(2);
        expect(toast.error).not.toHaveBeenCalled();
        expect(toast.show).not.toHaveBeenCalled();
        expect(studio.referenceZoneNotice(studio.referenceSlots()[0])).toContain('accepts 1 references');
        delete globalThis.toast;
    });

    it('video resets the settings and keeps the frames', async () => {
        const { studio } = await mount('video', [{
            key: 'svc',
            name: 'Svc',
            models: [
                { key: 'video/a', name: 'A', granted: true, config: { frames: { limit: 2 } } },
                { key: 'video/b', name: 'B', granted: true, config: { frames: { limit: 1 } } },
            ],
        }]);
        expect(studio.adapter?.model?.key).toBe('video/a');

        studio.frameItems = [{ source: 'file', file: png('start.png') }, { source: 'file', file: png('end.png') }];
        studio.params.seed = 42;
        await settle();

        studio.adapter = studio.findAdapter('video/b');
        await settle();

        expect(studio.params.seed).toBeUndefined();
        expect(studio.frameItems).toHaveLength(2);
        expect(studio.inputCount()).toBe(1);
    });
});
