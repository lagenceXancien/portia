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


});

/** The reference files a request carries: the media fields, and a source sent into a reference zone. */
function referenceFiles(body) {
    const zones = ['images', 'videos', 'audios'];
    let count = zones.reduce((total, zone) => total + body.getAll(`media_reference_${zone}[]`).length, 0);
    for (const kind of ['video', 'audio']) {
        if (body.get(`source_${kind}_id`) && String(body.get(`source_${kind}_target`)).startsWith('media:reference_')) {
            count++;
        }
    }

    return count;
}

/**
 * B2 (#231): never more than 12 reference files leave, and more are refused
 * with a message before the generation. A1 (#227): a source the model does
 * not use stays on screen, is not sent, and so blocks nothing. What leaves is
 * read from the real request: with one image fewer the request goes in any
 * case, and shows whether the source leaves with it.
 */
async function sourceAgainstTheTwelve(key, references, setSource, idField) {
    const studio = studioOn(key);
    setSource(studio);

    withReferences(studio, references);
    const full = await sent(studio);
    const refused = toast.error.mock.calls.some(([text]) => text === 'Keep 12 references at most');

    vi.clearAllMocks();
    api.post.mockResolvedValue({ json: async () => ({ id: 'video-2' }) });
    studio.isProcessing = false;
    withReferences(studio, { ...references, images: references.images - 1 });
    const lighter = await sent(studio);

    expect(lighter, 'eleven references and the source never exceed twelve').not.toBeNull();
    expect(referenceFiles(lighter)).toBeLessThanOrEqual(12);

    if (lighter.get(idField)) {
        // The source leaves: with every reference it would have made thirteen.
        expect(full, 'thirteen files never leave').toBeNull();
        expect(refused, 'the studio says why').toBe(true);
        expect(referenceFiles(lighter)).toBe(12);
    } else {
        // The source stays on screen: the twelve references leave, nothing blocks.
        expect(refused).toBe(false);
        expect(full).not.toBeNull();
        expect(full.get(idField)).toBeNull();
        expect(referenceFiles(full)).toBe(12);
    }
}

describe('Hailuo H3 references: a source video or sound and the twelve', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        api.post.mockResolvedValue({ json: async () => ({ id: 'video-1' }) });
    });

    it('a source video: twelve files leave at most, and only one that leaves is counted', async () => {
        await sourceAgainstTheTwelve('minimax/h3', { images: 9, videos: 2, audios: 1 },
            studio => { studio.sourceVideo = { id: 'library-video-1' }; }, 'source_video_id');
    });

    it('a source sound: twelve files leave at most, and only one that leaves is counted', async () => {
        await sourceAgainstTheTwelve('minimax/h3-max', { images: 9, videos: 3 },
            studio => { studio.sourceAudio = { id: 'library-audio-1' }; }, 'source_audio_id');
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
