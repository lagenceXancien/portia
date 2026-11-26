// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';

// Recette 10/11 E1: opening a creation leaves the prompt bar and the work in
// progress alone. The bar shows under `form && adapter?.model`
// (snippets/media-composer.twig), so `form` must stay true and the model kept.
vi.mock('alpinejs', () => ({ default: { data: vi.fn() } }));

vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: { get: vi.fn(() => Promise.resolve({ json: () => Promise.resolve({}) })), post: vi.fn(), delete: vi.fn() },
}));
vi.mock('../../resources/assets/js/base/toast.js', () => ({
    toast: { show: vi.fn(), success: vi.fn(), error: vi.fn() },
}));
vi.mock('../../resources/assets/js/app/last-used.js', () => ({
    lastUsed: { getLastUsed: vi.fn(() => null), setLastUsed: vi.fn() },
}));

import Alpine from 'alpinejs';
import { videoView } from '../../resources/assets/js/app/video.js';
import { imagineView } from '../../resources/assets/js/app/imagine.js';

function studio(register) {
    Alpine.data.mockClear();
    register();
    const [, factory] = Alpine.data.mock.calls.at(-1);
    const instance = factory(null, [], null);
    instance.adapter = { model: { key: 'm', name: 'm', granted: true, config: {} } };
    instance.$nextTick = callback => callback();
    instance.loadGenerationFeedback = vi.fn();
    instance.checkProgress = vi.fn();
    instance.closeTab = vi.fn();

    return instance;
}

const barShown = s => !!(s.form && s.adapter?.model);

describe.each([
    ['video', videoView, s => { s.frameItems = [{ source: 'library', resource: { id: 'img-1' } }]; }],
    ['image', imagineView, s => { s.images = [{ id: 'img-1' }]; }],
])('%s studio: opening a creation', (_name, register, references) => {
    beforeEach(() => {
        window.history.replaceState({}, '', '/app/');
    });

    it('keeps the prompt bar and the work in progress', () => {
        const s = studio(register);
        s.prompt = 'a lighthouse';
        references(s);
        s.media = { reference_images: [{ id: 'ref-1' }] };
        s.params = { duration: 8, resolution: '1080p', aspect_ratio: '16:9' };
        const before = JSON.stringify([s.prompt, s.frameItems, s.images, s.media, s.params]);
        expect(barShown(s)).toBe(true);

        s.select({ id: 'abc', state: 3 });

        expect(s.preview.id).toBe('abc');
        expect(barShown(s)).toBe(true);
        expect(JSON.stringify([s.prompt, s.frameItems, s.images, s.media, s.params])).toBe(before);
    });

    it('keeps the bar over five successive opens', () => {
        const s = studio(register);
        for (let i = 0; i < 5; i++) {
            s.select({ id: 'v' + i, state: 3 });
            expect(barShown(s)).toBe(true);
        }
    });

    it('keeps the arrow keys stepping through creations while the bar is up', () => {
        const s = studio(register);
        s.stepCreation = vi.fn();
        s.select({ id: 'abc', state: 3 });

        s.stepCreationByKey({ key: 'ArrowRight', target: document.body, preventDefault: vi.fn() });

        expect(s.stepCreation).toHaveBeenCalledWith(1);
    });
});
