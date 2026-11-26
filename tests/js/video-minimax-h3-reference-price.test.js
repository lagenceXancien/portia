import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { beforeEach, describe, expect, it, vi } from 'vitest';

// 10/11 — B2 step 5: the studio's price adds what MiniMax H3 and H3 Max bill for the
// references past those they include (CostCalculator::referenceExtra server side).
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
vi.mock('../../resources/assets/js/app/product-events.js', async importOriginal => ({
    ...(await importOriginal()),
    trackProductEvent: vi.fn(),
    trackGenerationOutcome: vi.fn(),
}));

import Alpine from 'alpinejs';
import { videoView } from '../../resources/assets/js/app/video.js';

// The real cards: reference_pricing is part of what is tested.
function registryCard(key) {
    const registry = JSON.parse(readFileSync(resolve(__dirname, '../../config/registry/base.json'), 'utf8'));
    for (const service of registry.directory) {
        const model = (service.models || []).find(item => item.key === key);
        if (service.key === 'falai' && model) {
            return model;
        }
    }
    throw new Error(`fal.ai model ${key} not found`);
}

/** The real video studio, with the model as StudioModels sends it: its base price and the price of a reference. */
function studioOn(key, referenceRate) {
    Alpine.data.mockClear();
    videoView();

    const [, factory] = Alpine.data.mock.calls.at(-1);
    const studio = factory(null, [], null);
    studio.workflow = 'all';
    studio.adapter = { model: { key, name: key, granted: true, config: registryCard(key).config, estimation: 150, reference_rate: referenceRate } };
    studio.adapters = [studio.adapter];
    studio.$nextTick = callback => callback();
    studio.prompt = 'A parade';

    return studio;
}

const files = (count, type) => Array.from({ length: count }, (_, i) => new File(['x'], `f-${i}`, { type }));

function withReferences(studio, { images = 0, videos = 0, audios = 0 }) {
    studio.media = {
        reference_images: files(images, 'image/png'),
        reference_videos: files(videos, 'video/mp4'),
        reference_audios: files(audios, 'audio/mpeg'),
    };
}

const frame = () => ({ source: 'file', file: new File(['x'], 'dawn.png', { type: 'image/png' }) });

describe('Hailuo H3 references in the studio price', () => {
    beforeEach(() => vi.clearAllMocks());

    it('H3: each picture past the fifth adds its price', () => {
        const studio = studioOn('minimax/h3', 88);

        // Past the zone's nine, a picture is not sent, so not billed.
        for (const [images, extras] of [[0, 0], [5, 0], [6, 1], [9, 4], [11, 4]]) {
            withReferences(studio, { images });
            expect(studio.generationEstimate()).toBeCloseTo(150 + extras * 88, 6);
        }

        // Clips and sounds are no pictures.
        withReferences(studio, { images: 5, videos: 3, audios: 3 });
        expect(studio.generationEstimate()).toBeCloseTo(150, 6);
    });

    it('H3 Max: the reference tokens past 4,096, prorated', () => {
        const studio = studioOn('minimax/h3-max', 22);

        withReferences(studio, { images: 4 });
        expect(studio.generationEstimate()).toBeCloseTo(150, 6);

        withReferences(studio, { images: 9 });
        expect(studio.generationEstimate()).toBeCloseTo(150 + 5.12 * 22, 6);

        // A sound counts fal's longest, 15 s at 80 tokens.
        withReferences(studio, { images: 4, audios: 1 });
        expect(studio.generationEstimate()).toBeCloseTo(150 + 1.2 * 22, 6);

        // A frame beside the references adds the canvas: 480P 1:1 is 15 x 15; unchosen, 1080P 16:9.
        withReferences(studio, { images: 4 });
        studio.frameItems = [frame()];
        studio.params = { ...studio.params, resolution: '480P', aspect_ratio: '1:1' };
        expect(studio.generationEstimate()).toBeCloseTo(150 + 0.225 * 22, 6);
        studio.params = {};
        expect(studio.generationEstimate()).toBeCloseTo(150 + 2.025 * 22, 6);

        // A clip counts fal's 16:9 24 fps figure for the whole output: 5 s at 480P is 12,480 tokens;
        // unchosen, 15 s at 6,451.2 a second.
        studio.frameItems = [];
        withReferences(studio, { videos: 1 });
        studio.params = { resolution: '480P', duration: 5 };
        expect(studio.generationEstimate()).toBeCloseTo(150 + (12480 - 4096) / 1000 * 22, 6);
        studio.params = {};
        expect(studio.generationEstimate()).toBeCloseTo(150 + (15 * 6451.2 - 4096) / 1000 * 22, 6);

        // Frames alone go to image-to-video: no reference token, even when two 1080P 21:9
        // canvases (5,316 tokens) would pass the 4,096.
        studio.frameItems = [frame(), frame()];
        studio.params = { resolution: '1080P', aspect_ratio: '21:9' };
        withReferences(studio, {});
        expect(studio.generationEstimate()).toBeCloseTo(150, 6);
    });

    it('a model the server sends no reference price for keeps its price', () => {
        const studio = studioOn('minimax/h3', undefined);
        withReferences(studio, { images: 9 });

        expect(studio.generationEstimate()).toBeCloseTo(150, 6);
    });
});
