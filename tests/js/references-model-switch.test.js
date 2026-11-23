// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';

// Recette 02/11 : choisir un autre modèle remet ses réglages une seule fois,
// dans selectModel(), et garde les références. Ici le vrai Alpine monte le
// vrai studio : un réglage posé juste après le changement n'est pas défait
// un instant plus tard. Seuls le réseau et le dernier modèle mémorisé sont
// bouchés.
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
import { studioProjectStore } from '../../resources/assets/js/app/studio-project.js';
import { imagineView } from '../../resources/assets/js/app/imagine.js';
import { videoView } from '../../resources/assets/js/app/video.js';

let started = false;

function start() {
    if (!started) {
        window.Alpine = Alpine;
        // As app/index.js does: the studio reads the page's project when it sends.
        Alpine.store('studioProject', studioProjectStore());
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

describe('a model switch resets the settings once and keeps the references', () => {
    const imageServices = () => [{
        key: 'svc',
        name: 'Svc',
        models: [
            { key: 'image/a', name: 'A', granted: true, config: { images: { limit: 3 } } },
            { key: 'image/b', name: 'B', granted: true, config: { images: { limit: 1 } } },
        ],
    }];

    it('imagine keeps the references and shows no toast', async () => {
        const toast = { show: vi.fn(), success: vi.fn(), error: vi.fn() };
        globalThis.toast = toast;
        const { studio } = await mount('imagine', imageServices());
        expect(studio.adapter?.model?.key).toBe('image/a');

        studio.images = [png('a.png'), png('b.png')];
        studio.params.seed = 42;
        await settle();

        studio.selectModel('image/b');
        await settle();

        // The settings of the old model are gone, the references are not.
        expect(studio.adapter.model.key).toBe('image/b');
        expect(studio.params.seed).toBeUndefined();
        expect(studio.images).toHaveLength(2);
        expect(toast.error).not.toHaveBeenCalled();
        expect(toast.show).not.toHaveBeenCalled();
        delete globalThis.toast;
    });

    it('imagine does not undo a setting given right after the switch', async () => {
        const { studio } = await mount('imagine', imageServices());

        studio.selectModel('image/b');
        studio.params.seed = 7;
        await settle();

        expect(studio.params.seed).toBe(7);
    });

    const videoServices = () => [{
        key: 'svc',
        name: 'Svc',
        models: [
            { key: 'video/a', name: 'A', granted: true, config: { frames: { limit: 2 } } },
            { key: 'video/b', name: 'B', granted: true, config: { frames: { limit: 1 } } },
        ],
    }];

    it('video keeps the frames', async () => {
        const { studio } = await mount('video', videoServices());
        expect(studio.adapter?.model?.key).toBe('video/a');

        studio.frameItems = [{ source: 'file', file: png('start.png') }, { source: 'file', file: png('end.png') }];
        studio.params.seed = 42;
        await settle();

        studio.selectModel('video/b');
        await settle();

        expect(studio.adapter.model.key).toBe('video/b');
        expect(studio.params.seed).toBeUndefined();
        expect(studio.frameItems).toHaveLength(2);
        expect(studio.inputCount()).toBe(1);
    });

    it('video does not undo a setting given right after the switch', async () => {
        const { studio } = await mount('video', videoServices());

        studio.selectModel('video/b');
        studio.params.seed = 7;
        await settle();

        expect(studio.params.seed).toBe(7);
    });
});
