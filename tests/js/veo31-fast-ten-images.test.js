// @vitest-environment jsdom
import { describe, expect, it, vi } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';

// Veo 3.1 Fast: fal.ai's endpoints take one image, or a start and an end frame.
// The Studio offered ten ("Images") and the server cut the surplus silently.
vi.mock('alpinejs', () => ({ default: { data: vi.fn() } }));
vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: { get: vi.fn(), post: vi.fn(), delete: vi.fn() },
}));
const show = vi.fn();
vi.mock('../../resources/assets/js/base/toast.js', () => ({
    toast: { show: (...args) => show(...args), success: vi.fn(), error: vi.fn() },
}));
vi.mock('../../resources/assets/js/app/last-used.js', () => ({
    lastUsed: { getLastUsed: vi.fn(() => null), setLastUsed: vi.fn() },
}));

import Alpine from 'alpinejs';
import { videoView } from '../../resources/assets/js/app/video.js';

const registry = JSON.parse(fs.readFileSync(
    path.resolve(__dirname, '../../config/registry/base.json'),
    'utf8',
));
const card = registry.directory
    .flatMap(service => service.models || [])
    .find(model => model.key === 'fal-ai/veo3.1/fast');

function studio() {
    Alpine.data.mockClear();
    videoView();
    const [, factory] = Alpine.data.mock.calls.at(-1);
    const component = factory(null, [], null);
    component.workflow = 'all';
    component.adapter = { model: { key: card.key, name: card.name, granted: true, config: card.config } };
    component.adapters = [component.adapter];

    return component;
}

const files = count => Array.from({ length: count }, (_, i) => ({ name: `f${i}.png`, type: 'image/png' }));

describe('Veo 3.1 Fast takes up to ten images, like Veo 3.1', () => {
    // fal still serves fast/reference-to-video (checked 26/11): the card keeps 10.
    it('announces ten images', () => {
        const [slot] = studio().referenceSlots();

        expect(slot.limit).toBe(10);
    });

    // The references zone's file input (composer-attachments.twig) calls
    // addReferenceFiles(slot, $event); addFrame has no caller in the views.
    it('the references zone takes ten of eleven files, then refuses more', () => {
        const component = studio();

        const [first] = component.referenceSlots();
        component.addReferenceFiles(first, { target: { files: files(11), value: '' } });

        const [slot] = component.referenceSlots();
        expect(slot.items).toHaveLength(10);
        expect(slot.canAdd).toBe(false);

        component.addReferenceFiles(slot, { target: { files: files(1), value: '' } });
        expect(component.frameCount()).toBe(10);
    });
});

describe('remixing an old Veo 3.1 Fast generation made with twelve images', () => {
    it('restores the ten the card takes and says how many were left out', async () => {
        const component = studio();
        component.$nextTick = callback => callback();
        component.selectModel = vi.fn();
        component.$refs = {};
        vi.stubGlobal('fetch', vi.fn(() => Promise.resolve({
            blob: () => Promise.resolve(new Blob(['x'], { type: 'image/png' })),
        })));
        component.preview = {
            model: card.key,
            params: { prompt: 'A slow dolly in' },
            input_files: Array.from({ length: 12 }, (_, i) => ({ url: `https://example.test/${i + 1}.png`, meta: { name: `old${i + 1}.png` } })),
        };
        show.mockClear();

        component.actionRemix();
        await new Promise(resolve => setTimeout(resolve, 0));

        expect(component.frameItems.map(entry => entry.file.name)).toEqual(Array.from({ length: 10 }, (_, i) => `old${i + 1}.png`));
        expect(show.mock.calls.map(call => call[0]).join(' ')).toContain('2 were left out');
        vi.unstubAllGlobals();
    });
});
