import { describe, expect, it, vi } from 'vitest';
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
