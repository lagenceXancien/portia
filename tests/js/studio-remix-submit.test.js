import { beforeEach, describe, expect, it, vi } from 'vitest';

// 02/11: after a Remix the next submit sent the stored library ids back as one
// JSON string the server refused, and an edit source nobody could see. These
// tests drive the real studios: actionRemix() then submit(), and read the body.
vi.mock('alpinejs', () => ({ default: { data: vi.fn(), store: vi.fn(() => undefined) } }));
vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: {
        get: vi.fn(() => Promise.resolve({ json: () => Promise.resolve({}) })),
        post: vi.fn(),
        delete: vi.fn(),
    },
}));
vi.mock('../../resources/assets/js/base/toast.js', () => ({
    toast: { show: vi.fn(), success: vi.fn(), error: vi.fn() },
}));
vi.mock('../../resources/assets/js/app/last-used.js', () => ({
    lastUsed: { getLastUsed: vi.fn(() => null), setLastUsed: vi.fn() },
}));

import Alpine from 'alpinejs';
import { imagineView } from '../../resources/assets/js/app/imagine.js';
import { videoView } from '../../resources/assets/js/app/video.js';

// What a stored generation's params look like once the server has resolved
// its files: library picks, the edit source, frames and uploaded media.
const STORED = {
    prompt: 'a lighthouse in a storm',
    negative_prompt: 'blur',
    aspect_ratio: '16:9',
    num_images: 2,
    batch: 'b-1',
    images: ['https://cdn.test/ref.png'],
    frames: [],
    media_style_reference: ['https://cdn.test/style.png'],
    source_image_id: 'edit-source',
    source_image_url: 'https://cdn.test/old.png',
    source_image_target: 'images',
    source_image_ids: ['library-pick-1', 'library-pick-2'],
    source_image_targets: ['images', 'images'],
    source_video_id: 'v-1',
    source_video_url: 'https://cdn.test/old.mp4',
    source_audio_id: 'a-1',
    frame_library_item_ids: ['f-1'],
    frame_library_item_positions: [0],
};

const FILE_KEY = /^(images|frames|batch|media_|source_image_|source_video_|source_audio_|frame_library_item_)/;

function mount(view, name, modelKey) {
    Alpine.data.mockClear();
    view();

    const [registered, factory] = Alpine.data.mock.calls.at(-1);
    expect(registered).toBe(name);

    const studio = factory(null, [], null, { embedded: true });
    const adapter = { model: { key: modelKey, name: modelKey, granted: true, config: { params: [] } } };
    studio.adapter = adapter;
    studio.adapters = [adapter];
    studio.$nextTick = callback => callback();
    studio.$refs = {};
    // Model switching and file refetching are covered elsewhere; only the
    // params that reach the next submit matter here.
    studio.selectModel = vi.fn();
    studio.restoreInputFiles = vi.fn(() => Promise.resolve([]));
    studio.fileFromUrl = vi.fn();
    studio.postBatch = vi.fn(() => new Promise(() => {}));

    return studio;
}

async function remixThenSubmit(studio, modelKey) {
    studio.preview = { id: 'gen-1', model: modelKey, params: structuredClone(STORED), input_files: [] };
    studio.actionRemix();

    // The opened generation keeps its recipe: Remix works on a copy of it.
    expect(studio.preview.params).toEqual(STORED);

    await studio.submit();

    expect(studio.postBatch).toHaveBeenCalledTimes(1);
    const [, body] = studio.postBatch.mock.calls[0];
    return body;
}

describe('Remix, then submit: the files of the old generation stay behind', () => {
    beforeEach(() => vi.clearAllMocks());

    it('image studio keeps the settings and sends no stored file key', async () => {
        const studio = mount(imagineView, 'imagine', 'image/model');

        const body = await remixThenSubmit(studio, 'image/model');
        const keys = [...body.keys()];

        expect(keys.filter(key => FILE_KEY.test(key))).toEqual([]);
        expect(body.get('aspect_ratio')).toBe('16:9');
        expect(body.get('num_images')).toBe('2');
        expect(body.get('prompt')).toBe('a lighthouse in a storm');
        expect(body.get('model')).toBe('image/model');
    });

    it('video studio keeps the settings and sends no stored file key', async () => {
        const studio = mount(videoView, 'video', 'video/model');

        const body = await remixThenSubmit(studio, 'video/model');
        const keys = [...body.keys()];

        expect(keys.filter(key => FILE_KEY.test(key))).toEqual([]);
        expect(body.get('aspect_ratio')).toBe('16:9');
        expect(body.get('num_images')).toBe('2');
        expect(body.get('prompt')).toBe('a lighthouse in a storm');
        expect(body.get('model')).toBe('video/model');
    });
});
