import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { beforeEach, describe, expect, it, vi } from 'vitest';

// 10/11 — Wan 3.0 / Wan 3.0 Prime: references go to reference-to-video, which
// has no start or end frame; the studio refuses both together before the
// request leaves (VideoService::assertMediaInputsFit says the same server side).
vi.mock('alpinejs', () => ({ default: { data: vi.fn(), store: vi.fn(() => undefined) } }));
vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: { get: vi.fn(), post: vi.fn(), delete: vi.fn() },
}));
vi.mock('../../resources/assets/js/base/toast.js', () => ({
    toast: { show: vi.fn(), success: vi.fn(), error: vi.fn() },
}));
vi.mock('../../resources/assets/js/app/last-used.js', () => ({
    lastUsed: { getLastUsed: vi.fn(() => null), setLastUsed: vi.fn() },
}));
// Analytics beacon: a network side effect, not what is tested here.
vi.mock('../../resources/assets/js/app/product-events.js', async importOriginal => ({
    ...(await importOriginal()),
    trackProductEvent: vi.fn(),
    trackGenerationOutcome: vi.fn(),
}));

import Alpine from 'alpinejs';
import api from '../../resources/assets/js/app/api.js';
import { toast } from '../../resources/assets/js/base/toast.js';
import { videoView } from '../../resources/assets/js/app/video.js';

// The real cards, so the registry entries are part of what is tested.
function registryCard(key) {
    const registry = JSON.parse(readFileSync(resolve(__dirname, '../../config/registry/base.json'), 'utf8'));
    for (const service of registry.directory) {
        if (service.key !== 'falai') {
            continue;
        }
        const model = (service.models || []).find(item => item.key === key);
        if (model) {
            return model;
        }
    }
    throw new Error(`fal.ai model ${key} not found`);
}

function studioOn(key) {
    Alpine.data.mockClear();
    videoView();

    const [, factory] = Alpine.data.mock.calls.at(-1);
    const studio = factory(null, [], null);
    const card = registryCard(key);
    studio.workflow = 'all';
    studio.adapter = { model: { key, name: key, granted: true, config: card.config } };
    studio.adapters = [studio.adapter];
    studio.$nextTick = callback => callback();
    // What happens once the server answered is not under test.
    studio.showBatch = vi.fn();
    studio.prompt = 'A parade';

    return studio;
}

const files = (count, type, prefix) => Array.from(
    { length: count },
    (_, i) => new File(['x'], `${prefix}-${i}`, { type }),
);

function withReferences(studio, { images = 0, videos = 0, audios = 0 }) {
    studio.media = {
        reference_images: files(images, 'image/png', 'img'),
        reference_videos: files(videos, 'video/mp4', 'vid'),
        reference_audios: files(audios, 'audio/mpeg', 'snd'),
    };
}

const frame = () => ({ source: 'file', file: new File(['x'], 'dawn.png', { type: 'image/png' }) });

/** The FormData the real submit() handed to api.post, or null when nothing left. */
async function sent(studio) {
    studio.submit();
    await new Promise(done => setTimeout(done, 0));

    if (api.post.mock.calls.length === 0) {
        return null;
    }

    expect(api.post).toHaveBeenCalledTimes(1);
    const [url, body] = api.post.mock.calls[0];
    expect(url).toBe('/ai/videos');

    return body;
}

describe.each(['alibaba/wan-3.0', 'alibaba/wan-3.0-prime'])('%s references', key => {
    beforeEach(() => {
        vi.clearAllMocks();
        api.post.mockResolvedValue({ json: async () => ({ id: 'video-1' }) });
    });

    it('offers reference pictures, clips and sounds', () => {
        const studio = studioOn(key);
        const inputs = studio.activeModelConfig().media_inputs.map(input => [input.key, input.limit]);

        expect(inputs).toEqual([['reference_images', 10], ['reference_videos', 5], ['reference_audios', 5]]);
    });

    it('a key frame next to a reference blocks, either alone goes', () => {
        const studio = studioOn(key);

        studio.frameItems = [frame(), frame()];
        withReferences(studio, {});
        expect(studio.canSubmit()).toBe(true);

        studio.frameItems = [];
        withReferences(studio, { images: 10, videos: 5, audios: 5 });
        expect(studio.referenceConflicts()).toEqual([]);
        expect(studio.canSubmit()).toBe(true);

        studio.frameItems = [frame()];
        expect(studio.referenceConflicts()).toEqual(['Use key frames or references, not both']);
        expect(studio.canSubmit()).toBe(false);
        expect(studio.submitHint()).toBe('Use key frames or references, not both');
    });

    it('references leave as the media fields; with a key frame nothing leaves', async () => {
        const studio = studioOn(key);
        studio.frameItems = [frame()];
        withReferences(studio, { videos: 1 });

        expect(await sent(studio)).toBeNull();
        expect(toast.error).toHaveBeenCalledWith('Use key frames or references, not both');
        expect(studio.isProcessing).toBe(false);

        toast.error.mockClear();
        studio.frameItems = [];
        withReferences(studio, { images: 2, videos: 1, audios: 1 });
        const body = await sent(studio);

        expect(body).not.toBeNull();
        expect(body.get('model')).toBe(key);
        expect(body.getAll('media_reference_images[]')).toHaveLength(2);
        expect(body.getAll('media_reference_videos[]')).toHaveLength(1);
        expect(body.getAll('media_reference_audios[]')).toHaveLength(1);
        expect(body.getAll('frames[]')).toHaveLength(0);
        expect(toast.error).not.toHaveBeenCalled();
    });
});
