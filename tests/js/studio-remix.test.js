import { describe, expect, it, vi } from 'vitest';

vi.mock('../../resources/assets/js/app/api.js', () => ({ default: { get: vi.fn(), post: vi.fn() } }));
vi.mock('../../resources/assets/js/base/toast.js', () => ({ toast: { show: vi.fn(), error: vi.fn() } }));

import { remixParams } from '../../resources/assets/js/app/model-params.js';

// 27/10: putting each reference back in its zone is driven through the
// mounted studios in studio-remix-restore.test.js.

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

    // #723: an item an API client made with `video=<url>` stored it; POST /ai/videos now answers 422 to that key.
    it('drops a raw video key an API client stored', () => {
        expect(remixParams({ prompt: 'a cat', video: 'https://cdn.test/any.mp4', duration: '5' }))
            .toEqual({ duration: '5' });
    });

    it('drops a bare name that is an input of an offered model unless it is a setting of the selected one', () => {
        const stored = { audio: 'https://cdn.test/a.mp3', duration: '5' };

        expect(remixParams(stored, ['audio'], [])).toEqual({ duration: '5' });
        expect(remixParams(stored, ['audio'], ['audio'])).toEqual(stored);
        expect(remixParams(stored)).toEqual(stored);
    });

    // The same for the other file inputs of the video cards, stored as text by an API client; a setting that
    // merely shares a name with an input of another card (Wan 3.0 `audio`) stays.
    it('drops file inputs stored as text and keeps the settings', () => {
        expect(remixParams({
            reference_videos: 'https://cdn.test/a.mp4',
            reference_audios: ['https://cdn.test/a.mp3'],
            reference_images: 'https://cdn.test/a.png',
            references: 'https://cdn.test/b.png',
            references_v2v: 'https://cdn.test/c.png',
            image: 'https://cdn.test/d.png',
            audio: true,
            duration: '5',
        })).toEqual({ audio: true, duration: '5' });
    });
});
