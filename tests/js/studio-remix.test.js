import { describe, expect, it, vi } from 'vitest';

vi.mock('../../resources/assets/js/app/api.js', () => ({ default: { get: vi.fn(), post: vi.fn() } }));
vi.mock('../../resources/assets/js/base/toast.js', () => ({ toast: { show: vi.fn(), error: vi.fn() } }));

import { modelParamBindings, remixParams } from '../../resources/assets/js/app/model-params.js';

// 27/10: Remix gave back the prompt alone; each reference picture now goes back to its zone.
describe('Remix puts every reference back where it was', () => {
    it('fills the model\'s own zones and hands the main references to the studio', async () => {
        globalThis.fetch = vi.fn(async url => ({ blob: async () => new Blob(['x'], { type: url.endsWith('.mp4') ? 'video/mp4' : 'image/png' }) }));
        const studio = { ...modelParamBindings(), media: {}, activeMediaInputs: () => [{ key: 'style_reference' }] };

        const rest = await studio.restoreInputFiles({
            input_files: [
                { url: 'https://cdn.test/main.png', meta: { name: 'main.png', slot: 'images' } },
                { url: 'https://cdn.test/style.png', meta: { name: 'style.png', slot: 'media_style_reference' } },
                { url: 'https://cdn.test/gone.png', meta: { name: 'gone.png', slot: 'media_other_model_zone' } },
                { url: 'https://cdn.test/old.png', meta: { name: 'old.png' } },
            ],
        });

        expect(studio.media.style_reference.map(file => file.name)).toEqual(['style.png']);
        expect(rest.map(file => file.name)).toEqual(['main.png', 'gone.png', 'old.png']);
    });
});

// 02/11: the stored recipe went back out with its library ids, as one JSON string the server refused.
describe('Remix keeps the settings, not the files', () => {
    it('drops what names a file, whatever the studio stored', () => {
        const params = remixParams({
            prompt: 'a cat',
            negative_prompt: 'blur',
            aspect_ratio: '16:9',
            num_images: 2,
            batch: 'b1',
            images: ['x'],
            frames: ['y'],
            media_style_reference: ['z'],
            source_image_id: 'edit-source',
            source_image_url: 'https://cdn.test/old.png',
            source_image_object_key: 'old.png',
            source_image_target: 'images',
            source_image_ids: ['library-pick'],
            source_image_targets: ['images'],
            source_video_id: 'v1',
            source_video_url: 'https://cdn.test/old.mp4',
            source_audio_id: 'a1',
            frame_library_item_ids: ['f1'],
            frame_library_item_positions: [0],
        });

        expect(params).toEqual({ aspect_ratio: '16:9', num_images: 2 });
    });

    it('leaves the stored recipe as it was', () => {
        const stored = { prompt: 'a cat', source_image_ids: ['library-pick'] };
        remixParams(stored);

        expect(stored).toEqual({ prompt: 'a cat', source_image_ids: ['library-pick'] });
    });
});
