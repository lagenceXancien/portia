import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { beforeEach, describe, expect, it, vi } from 'vitest';

// 09/11 — Hailuo H3 / H3 Max: the studio refuses what the reference-to-video
// endpoint would refuse, before the request leaves (VideoService::assertMediaInputsFit
// says the same server side).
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

// The real cards, so the registry keys (media_inputs_limit,
// frames.excludes_media_inputs) are part of what is tested.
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

describe('Hailuo H3 references, refused before the request', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        api.post.mockResolvedValue({ json: async () => ({ id: 'video-1' }) });
    });

    it.each(['minimax/h3', 'minimax/h3-max'])('%s: twelve references go, a thirteenth blocks and says why', key => {
        const studio = studioOn(key);
        withReferences(studio, { images: 9, videos: 3 });

        expect(studio.referenceConflicts()).toEqual([]);
        expect(studio.canSubmit()).toBe(true);
        expect(studio.submitHint()).toBe('');

        withReferences(studio, { images: 9, videos: 3, audios: 1 });

        expect(studio.referenceConflicts()).toEqual(['Keep 12 references at most']);
        expect(studio.canSubmit()).toBe(false);
        expect(studio.submitBlockers()).toContain('Keep 12 references at most');
        expect(studio.submitHint()).toBe('Keep 12 references at most');
    });

    it('H3: a key frame next to a reference blocks, either alone goes', () => {
        const studio = studioOn('minimax/h3');

        studio.frameItems = [frame()];
        withReferences(studio, {});
        expect(studio.canSubmit()).toBe(true);

        studio.frameItems = [];
        withReferences(studio, { audios: 1 });
        expect(studio.canSubmit()).toBe(true);

        studio.frameItems = [frame()];
        expect(studio.referenceConflicts()).toEqual(['Use key frames or references, not both']);
        expect(studio.canSubmit()).toBe(false);
        expect(studio.submitHint()).toBe('Use key frames or references, not both');
    });

    it('H3 Max keeps its start frame next to references, the twelve still hold', () => {
        const studio = studioOn('minimax/h3-max');
        studio.frameItems = [frame(), frame()];
        withReferences(studio, { images: 9, videos: 3 });

        expect(studio.referenceConflicts()).toEqual([]);
        expect(studio.canSubmit()).toBe(true);

        // Frames do not count toward the twelve, and only the limit is said.
        withReferences(studio, { images: 9, videos: 3, audios: 1 });
        expect(studio.referenceConflicts()).toEqual(['Keep 12 references at most']);
        expect(studio.canSubmit()).toBe(false);
    });

    it('a source video routed into the clips counts toward the twelve', () => {
        const studio = studioOn('minimax/h3');
        withReferences(studio, { images: 9, videos: 2, audios: 1 });

        expect(studio.canSubmit()).toBe(true);

        studio.sourceVideo = { id: 'library-video-1' };
        expect(studio.sourceVideoTarget()).toBe('media:reference_videos');
        expect(studio.referenceConflicts()).toEqual(['Keep 12 references at most']);
        expect(studio.canSubmit()).toBe(false);
    });

    it('a source sound routed into the sounds counts toward the twelve', () => {
        const studio = studioOn('minimax/h3-max');
        withReferences(studio, { images: 9, videos: 3 });

        expect(studio.canSubmit()).toBe(true);

        studio.sourceAudio = { id: 'library-audio-1' };
        expect(studio.sourceAudioTarget()).toBe('media:reference_audios');
        expect(studio.referenceConflicts()).toEqual(['Keep 12 references at most']);
        expect(studio.canSubmit()).toBe(false);
    });
});

describe('Hailuo H3 references, through the real submit()', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        api.post.mockResolvedValue({ json: async () => ({ id: 'video-1' }) });
    });

    it('thirteen references never leave and the studio says why, twelve leave as the media fields', async () => {
        const studio = studioOn('minimax/h3');
        withReferences(studio, { images: 9, videos: 3, audios: 1 });

        expect(await sent(studio)).toBeNull();
        expect(toast.error).toHaveBeenCalledWith('Keep 12 references at most');
        expect(studio.isProcessing).toBe(false);

        toast.error.mockClear();
        withReferences(studio, { images: 9, videos: 3 });
        const body = await sent(studio);

        expect(body).not.toBeNull();
        expect(body.get('model')).toBe('minimax/h3');
        expect(body.getAll('media_reference_images[]')).toHaveLength(9);
        expect(body.getAll('media_reference_videos[]')).toHaveLength(3);
        expect(body.getAll('media_reference_audios[]')).toHaveLength(0);
        expect(toast.error).not.toHaveBeenCalled();
    });

    it('key frames with a reference never leave on H3, leave together on H3 Max', async () => {
        const h3 = studioOn('minimax/h3');
        h3.frameItems = [frame()];
        withReferences(h3, { images: 1 });

        expect(await sent(h3)).toBeNull();
        expect(toast.error).toHaveBeenCalledWith('Use key frames or references, not both');

        const max = studioOn('minimax/h3-max');
        max.frameItems = [frame(), frame()];
        withReferences(max, { images: 1 });

        const body = await sent(max);

        expect(body).not.toBeNull();
        expect(body.get('model')).toBe('minimax/h3-max');
        expect(body.getAll('frames[]')).toHaveLength(2);
        expect(body.getAll('media_reference_images[]')).toHaveLength(1);
    });
});
