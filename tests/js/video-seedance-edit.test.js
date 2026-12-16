import { afterAll, beforeAll, describe, expect, it, vi } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';

// model-workflows.js sits next to modules that boot Alpine on import; the
// same stubs as the other registry tests keep the pure helpers testable.
vi.mock('alpinejs', () => ({ default: { data: vi.fn() } }));
vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: { get: vi.fn(), post: vi.fn(), delete: vi.fn() },
}));
vi.mock('../../resources/assets/js/base/toast.js', () => ({
    toast: { show: vi.fn(), success: vi.fn(), error: vi.fn() },
}));

import {
    activeModelConfig,
    adapterMatchesWorkflow,
    adapterWorkflows,
} from '../../resources/assets/js/app/model-workflows.js';

const root = path.resolve(__dirname, '../..');

function card(key) {
    const registry = JSON.parse(fs.readFileSync(path.join(root, 'config/registry/base.json'), 'utf8'));
    for (const service of registry.directory) {
        const found = (service.models || []).find(model => model.key === key);
        if (found) {
            return found;
        }
    }

    throw new Error(`${key} is missing from the registry`);
}

const adapter = { model: { ...card('bytedance/seedance-2.5'), granted: true } };

/**
 * #444 (recette 10/11, feedback 12): « Modifier » only offered Kling, so a
 * Seedance retouch went through « Créer » with a reference video, which
 * remakes the video. The card now joins the Edit tool with one zone of its
 * own, and the other tools see the card they always saw.
 */
describe('Seedance 2.5 in the Edit tool', () => {
    it('is offered by « Modifier », and still by « Créer » and « Référence »', () => {
        expect(adapterMatchesWorkflow(adapter, 'video.edit', 'video')).toBe(true);
        expect(adapterWorkflows(adapter, 'video')).toEqual(['video.create', 'video.reference', 'video.edit']);
    });

    it('shows a single required « Vidéo à modifier » zone, without format, duration or reference images', () => {
        const config = activeModelConfig(adapter, 'video.edit', 'video');

        expect(config.media_inputs.map(input => input.key)).toEqual(['video']);
        expect(config.media_inputs[0]).toMatchObject({
            label: 'Vidéo à modifier',
            required: true,
            limit: 1,
            endpoint: '/bytedance/seedance-2.5/reference-to-video',
            fixed: { task: 'editing' },
        });
        expect(config.params.map(param => param.key)).toEqual(['resolution', 'generate_audio']);
        expect(config.frames).toBeNull();
    });

    it.each(['video.create', 'video.reference'])('keeps its reference videos, pictures, format and duration in %s', (workflow) => {
        const config = activeModelConfig(adapter, workflow, 'video');

        expect(config.media_inputs.map(input => input.key)).toEqual(['reference_videos']);
        expect(config.media_inputs.some(input => input.fixed)).toBe(false);
        expect(config.params.map(param => param.key)).toEqual(['aspect_ratio', 'resolution', 'duration', 'generate_audio']);
        expect(config.frames).toBeTruthy();
    });
});

// The studio itself, for the Edit action of an open creation.
vi.mock('../../resources/assets/js/app/last-used.js', () => ({
    lastUsed: { getLastUsed: vi.fn(() => null), setLastUsed: vi.fn() },
}));

import Alpine from 'alpinejs';
import { videoView } from '../../resources/assets/js/app/video.js';

function studioOn(adapters, preview) {
    Alpine.data.mockClear();
    videoView();

    const [, factory] = Alpine.data.mock.calls.at(-1);
    const studio = factory(null, [], null);
    studio.workflow = 'all';
    studio.adapters = adapters;
    studio.adapter = adapters[0];
    studio.preview = preview;
    studio.$nextTick = callback => callback();
    studio.$refs = {};
    studio.selectModel = vi.fn(key => { studio.adapter = studio.findAdapter(key); });

    return studio;
}

const finished = { id: 'vid-1', model: 'some/other-model', state: 3, output_file: { url: 'https://cdn.test/v.mp4' } };
const kling = { model: { ...card('fal-ai/kling-video/o1/image-to-video'), granted: true } };

describe('the Edit action of an open creation', () => {
    beforeAll(() => {
        // The action puts the studio's address back: a bare window is enough.
        vi.stubGlobal('window', { location: { href: 'http://portia.test/app/video/vid-1' }, history: { pushState: vi.fn() } });
    });
    afterAll(() => vi.unstubAllGlobals());

    it('keeps Kling O1 Pro first when the plan gives it, without switching to a category', () => {
        const studio = studioOn([adapter, kling], finished);

        studio.actionEdit();

        expect(studio.workflow).toBe('all');
        expect(studio.selectModel).toHaveBeenCalledWith('fal-ai/kling-video/o1/image-to-video');
        expect(studio.sourceVideo?.id).toBe('vid-1');
    });

    it('falls back to Seedance 2.5 before another edit model when the plan gives no Kling O1', () => {
        // Bria (background removal) is granted and listed first: without the fallback, it would be picked.
        const bria = { model: { ...card('bria/video/background-removal/v3'), granted: true } };
        const studio = studioOn([bria, adapter, { model: { ...kling.model, granted: false } }], finished);

        studio.actionEdit();

        expect(studio.workflow).toBe('all');
        expect(studio.selectModel).toHaveBeenCalledWith('bytedance/seedance-2.5');
        expect(studio.sourceVideo?.id).toBe('vid-1');
    });
});

describe('the price shown for a Seedance 2.5 edit follows the video to edit', async () => {
    const { sourcePriced } = await import('../../resources/assets/js/app/model-params.js');
    const fs = await import('node:fs');
    const registry = JSON.parse(fs.readFileSync(new URL('../../config/registry/base.json', import.meta.url), 'utf8'));
    const card = registry.directory.flatMap(service => service.models || []).find(model => model.key === 'bytedance/seedance-2.5');
    const longest = Math.max(...card.config.params.find(field => field.key === 'duration').options.map(option => parseFloat(option.value)).filter(Number.isFinite));

    it('an 8 s source: (8 + 8) s at 0.6, not the longest length', () => {
        expect(sourcePriced(card, 'video.edit', longest * 10, 8)).toBeCloseTo(16 * 10 * 0.6);
    });

    it('a source of unknown length is held at the longest, billed twice, as the server reserves it', () => {
        expect(sourcePriced(card, 'video.edit', longest * 10, null)).toBeCloseTo(2 * longest * 10 * 0.6);
    });

    it('Create keeps its own price', () => {
        expect(sourcePriced(card, 'video.create', 123, 8)).toBe(123);
    });

    it('under category-free mode ("all"), applies edit pricing only when the edit video input is filled', () => {
        expect(sourcePriced(card, 'all', longest * 10, 8, false)).toBe(longest * 10);
        expect(sourcePriced(card, 'all', longest * 10, 8, input => input.key === 'video')).toBeCloseTo(16 * 10 * 0.6);
    });
});
