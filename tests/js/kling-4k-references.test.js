import { describe, expect, it, vi } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';

// B3: Kling 3 4K takes elements and Kling O3 4K its reference endpoint, like
// their Pro siblings. The video studio is mounted on the real registry cards to
// check what the user is offered: the Reference tab, and the tag the composer
// names.
vi.mock('alpinejs', () => ({ default: { data: vi.fn() } }));
vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: { get: vi.fn(), post: vi.fn(), delete: vi.fn() },
}));
vi.mock('../../resources/assets/js/base/toast.js', () => ({
    toast: { show: vi.fn(), success: vi.fn(), error: vi.fn() },
}));
vi.mock('../../resources/assets/js/app/last-used.js', () => ({
    lastUsed: { getLastUsed: vi.fn(() => null), setLastUsed: vi.fn() },
}));

import Alpine from 'alpinejs';
import { videoView } from '../../resources/assets/js/app/video.js';

const root = path.resolve(__dirname, '../..');
const registry = JSON.parse(fs.readFileSync(path.join(root, 'config/registry/base.json'), 'utf8'));

function adapter(key) {
    for (const service of registry.directory) {
        for (const card of service.models || []) {
            if (card.key === key) {
                return { model: { ...card, granted: true } };
            }
        }
    }

    throw new Error(`${key} is missing from the registry`);
}

function studioOn(current, workflow) {
    Alpine.data.mockClear();
    videoView();

    const [, factory] = Alpine.data.mock.calls.at(-1);
    const studio = factory(null, [], null);
    studio.workflow = workflow;
    studio.adapter = current;
    studio.adapters = [current];

    return studio;
}

describe('Kling 4K references in the video studio', () => {
    const o34k = adapter('fal-ai/kling-video/o3/4k');
    const v34k = adapter('fal-ai/kling-video/v3/4k');

    it('lists Kling O3 4K under Reference, and tells the user it takes @image and @element', () => {
        const studio = studioOn(o34k, 'video.reference');

        expect(studio.grantedWorkflowAdapters('video.reference')).toEqual([o34k]);
        expect(studio.tagNames()).toEqual(['image', 'element']);
        expect(studio.promptPlaceholder()).toBe('Use @image1 or @element1 to reference the added images');
        expect(studio.activeFramesConfig()).toMatchObject({ limit: 4, required: true, mode: 'reference' });
    });

    it('names @element1 for Kling 3 4K, whose pictures beyond the frames become elements', () => {
        const studio = studioOn(v34k, 'video.create');

        expect(studio.tagNames()).toEqual(['element', 'image']);
        expect(studio.promptPlaceholder()).toBe('Use @element1 to reference the added images');
        expect(studio.activeFramesConfig()).toMatchObject({ limit: 4, mode: 'auto' });
    });
});
