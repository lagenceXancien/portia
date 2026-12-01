import { describe, expect, it, vi } from 'vitest';

// Recette 02/11 : changer de modèle garde les références ; seules celles que
// le modèle prend partent avec la requête. Ici, la requête réelle : le
// FormData que submit() remet à postBatch(), studio monté comme en page.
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

import Alpine from 'alpinejs';
import { imagineView } from '../../resources/assets/js/app/imagine.js';
import { videoView } from '../../resources/assets/js/app/video.js';

function adapter(key, config, extra = {}) {
    return { model: { key, name: key, granted: true, config }, ...extra };
}

function mount(view, current, others = []) {
    Alpine.data.mockClear();
    view();

    const [, factory] = Alpine.data.mock.calls.at(-1);
    const studio = factory(null, [], null);
    studio.workflow = 'all';
    studio.adapter = current;
    studio.adapters = [current, ...others];
    studio.$nextTick = callback => callback();
    studio.postBatch = vi.fn(() => new Promise(() => {}));
    studio.rememberModel = vi.fn();

    return studio;
}

async function sent(studio) {
    await studio.submit();
    const [, body] = studio.postBatch.mock.calls.at(-1);

    return body;
}

const names = (body, key) => body.getAll(key).map(file => file.name);
const png = name => new File(['x'], name, { type: 'image/png' });

describe('imagine: the request after a model switch', () => {
    const three = adapter('image/three', {
        images: { limit: 3 },
        media_inputs: [{ key: 'style', mime: ['image/png'] }],
    });
    const one = adapter('image/one', { images: { limit: 1 } });

    it('sends only what the current model takes, and everything once back', async () => {
        const studio = mount(imagineView, three, [one]);
        studio.libraryReferences = { images: [{ id: 'lib-1', title: 'Lib' }] };
        studio.images = [png('a.png'), png('b.png')];
        studio.media = { style: [png('s.png')] };

        studio.adapter = one;
        let body = await sent(studio);

        expect(body.getAll('source_image_ids[]')).toEqual(['lib-1']);
        expect(body.getAll('source_image_targets[]')).toEqual(['images']);
        expect(body.getAll('images[]')).toEqual([]);
        expect(body.getAll('media_style[]')).toEqual([]);
        // Kept in memory for another model.
        expect(studio.images).toHaveLength(2);
        expect(studio.media.style).toHaveLength(1);

        studio.isProcessing = false;
        studio.adapter = three;
        body = await sent(studio);

        expect(body.getAll('source_image_ids[]')).toEqual(['lib-1']);
        expect(names(body, 'images[]')).toEqual(['a.png', 'b.png']);
        expect(names(body, 'media_style[]')).toEqual(['s.png']);
    });

    it('sends every slot its own library picks, each up to its own limit', async () => {
        // Was a source-text check on imagine.js; now the request itself.
        const two = adapter('image/two', {
            images: { limit: 2 },
            media_inputs: [{ key: 'style', mime: ['image/png'], limit: 1 }],
        });
        const studio = mount(imagineView, three, [two]);
        studio.sourceImage = { id: 'src-1', title: 'Source', target: 'images' };
        studio.libraryReferences = {
            images: [{ id: 'lib-1', title: 'One' }, { id: 'lib-2', title: 'Two' }],
            'media:style': [{ id: 'lib-s1', title: 'S1' }, { id: 'lib-s2', title: 'S2' }],
        };

        studio.adapter = two;
        const body = await sent(studio);

        // The source image leaves by id and takes the first place of its zone.
        expect(body.get('source_image_id')).toBe('src-1');
        expect(body.getAll('source_image_ids[]')).toEqual(['lib-1', 'lib-s1']);
        expect(body.getAll('source_image_targets[]')).toEqual(['images', 'media:style']);
        expect(studio.libraryReferences.images).toHaveLength(2);
        expect(studio.libraryReferences['media:style']).toHaveLength(2);
    });

    it('marks the held items in the zone and says so', () => {
        const studio = mount(imagineView, three, [one]);
        studio.images = [png('a.png'), png('b.png')];

        studio.adapter = one;
        const [slot] = studio.referenceSlots();

        expect(slot.items.map(item => !!item.held)).toEqual([false, true]);
        expect(slot.heldCount).toBe(1);
        expect(studio.inputCount()).toBe(1);
        expect(studio.referenceZoneNotice(slot)).toBe('This model accepts 1 reference: only the first will be sent.');
        // Said once, under the zone: no second word for the same references.
        expect(studio.referenceNotice()).toBe('');
    });

    it('names the number of references the zone sends', () => {
        const two = adapter('image/two', { images: { limit: 2 } });
        const studio = mount(imagineView, three, [two]);
        studio.images = [png('a.png'), png('b.png'), png('c.png')];

        studio.adapter = two;
        const [slot] = studio.referenceSlots();

        expect(studio.referenceZoneNotice(slot)).toBe('This model accepts 2 references: only the first 2 will be sent.');
    });

    it('marks the held items of a media zone too', async () => {
        const studio = mount(imagineView, three);
        studio.media = { style: [png('s1.png'), png('s2.png')] };

        const style = studio.referenceSlots().find(slot => slot.key === 'media:style');

        expect(style.items.map(item => !!item.held)).toEqual([false, true]);
        expect(style.heldCount).toBe(1);
        expect(studio.referenceZoneNotice(style)).toBe('This model accepts 1 reference: only the first will be sent.');
        expect(names(await sent(studio), 'media_style[]')).toEqual(['s1.png']);
    });

    it('says nothing is kept when only the source image is there', () => {
        // A fal card: the source image leaves by id even with no zone.
        const bare = adapter('image/bare', { endpoint: 'fal-ai/bare' });
        const studio = mount(imagineView, bare);
        studio.sourceImage = { id: 'src-1', title: 'Source' };

        expect(studio.referenceSlots()).toEqual([]);
        expect(studio.referenceNotice()).toBe('');

        studio.libraryReferences = { images: [{ id: 'lib-1', title: 'Lib' }] };
        expect(studio.referenceNotice()).toContain('uses no reference');
    });

    it('says the source image is kept when the model cannot take it (#697)', () => {
        // Not fal, not an edit model: SD Ultra on main.
        const ultra = adapter('sd-ultra', { product: { workflows: ['image.create'] } });
        const studio = mount(imagineView, ultra);
        studio.sourceImage = { id: 'src-1', title: 'Source' };

        expect(studio.referenceSlots()).toEqual([]);
        expect(studio.referenceNotice()).toContain('uses no reference');
    });

    it('counts the source image as an input only when it leaves (#697)', () => {
        // A template's required inputs: an image that will not be sent must
        // not count, or the Studio lets the request go without it.
        const ultra = adapter('sd-ultra', { product: { workflows: ['image.create'] } });
        const fal = adapter('image/bare', { endpoint: 'fal-ai/bare' });
        const studio = mount(imagineView, ultra, [fal]);
        studio.sourceImage = { id: 'src-1', title: 'Source' };

        expect(studio.inputCount()).toBe(0);

        studio.adapter = fal;
        expect(studio.inputCount()).toBe(1);
    });

    it('sends the brushed mask, and only it, in the mask input', async () => {
        const brush = adapter('image/brush', {
            images: { limit: 1 },
            media_inputs: [{ key: 'mask', mime: ['image/png'], role: 'mask' }],
        });
        const studio = mount(imagineView, brush);
        // The canvas is the boundary: the brushed mask comes out as a file.
        studio.targetEditMaskFile = vi.fn(async () => png('brushed.png'));
        // b.png is kept from a model that took two: this one takes one.
        studio.images = [png('a.png'), png('b.png')];
        studio.media = { mask: [png('stale-mask.png')] };

        const body = await sent(studio);

        expect(names(body, 'media_mask[]')).toEqual(['brushed.png']);
        expect(names(body, 'images[]')).toEqual(['a.png']);
        expect(studio.images).toHaveLength(2);
    });

    it('keeps the references through reset()', () => {
        const studio = mount(imagineView, three);
        studio.libraryReferences = { images: [{ id: 'lib-1', title: 'Lib' }] };
        studio.images = [png('a.png')];
        studio.media = { style: [png('s.png')] };

        studio.reset();

        expect(studio.images).toHaveLength(1);
        expect(studio.media.style).toHaveLength(1);
        expect(studio.libraryReferences.images).toHaveLength(1);
    });

    it('drops the other references when it jumps to a brush model', () => {
        const brush = adapter('image/brush', {
            images: { limit: 1 },
            media_inputs: [{ key: 'mask', mime: ['image/png'], role: 'mask' }],
        });
        const studio = mount(imagineView, three, [brush]);
        studio.workflowAdaptersFor = () => [brush];
        studio.supportsTargetedEdit = candidate => candidate === brush;
        studio.selectModel = vi.fn(key => { studio.adapter = studio.findAdapter(key); });
        studio.attachReferenceFiles = vi.fn();
        studio.sourceImage = { id: 'src-1', title: 'Source' };
        studio.images = [png('a.png')];
        studio.media = { style: [png('s.png')] };
        studio.libraryReferences = { images: [{ id: 'lib-1', title: 'Lib' }] };

        studio.switchToMaskEditModel();

        expect(studio.images).toEqual([]);
        expect(studio.media).toEqual({});
        expect(studio.libraryReferences).toEqual({});
        expect(studio.sourceImage).toEqual({ id: 'src-1', title: 'Source' });
    });
});

describe('video: the request after a model switch', () => {
    const library = { id: 'lib-f', title: 'Frame', output_file: { url: 'https://example.test/f.png' } };

    it('sends the first frames the model takes, at their positions, nothing held', async () => {
        const three = adapter('video/three', { frames: { limit: 3 } });
        const two = adapter('video/two', { frames: { limit: 2 } });
        const studio = mount(videoView, three, [two]);
        studio.frameItems = [
            { source: 'file', file: png('start.png') },
            { source: 'library', resource: library },
            { source: 'file', file: png('end.png') },
        ];

        studio.adapter = two;
        const body = await sent(studio);

        expect(names(body, 'frames[]')).toEqual(['start.png']);
        expect(body.getAll('frame_library_item_ids[]')).toEqual(['lib-f']);
        expect(body.getAll('frame_library_item_positions[]')).toEqual(['1']);
        expect(studio.frameItems).toHaveLength(3);
    });

    it('sends library frames by id and position, never as a URL', async () => {
        // Was two source-text checks on video.js; now the request itself.
        const three = adapter('video/three', { frames: { limit: 3 } });
        const two = adapter('video/two', { frames: { limit: 2 } });
        const studio = mount(videoView, three, [two]);
        studio.frameItems = [
            { source: 'library', resource: { id: 'lib-a', title: 'A', output_file: { url: 'https://example.test/a.png' } } },
            { source: 'library', resource: { id: 'lib-b', title: 'B', output_file: { url: 'https://example.test/b.png' } } },
            { source: 'file', file: png('end.png') },
        ];

        studio.adapter = two;
        const body = await sent(studio);

        expect(body.getAll('frame_library_item_ids[]')).toEqual(['lib-a', 'lib-b']);
        expect(body.getAll('frame_library_item_positions[]')).toEqual(['0', '1']);
        expect(body.getAll('frames[]')).toEqual([]);
        const values = [...body.entries()].map(([, value]) => (typeof value === 'string' ? value : value.name));
        expect(values.some(value => value.includes('https://'))).toBe(false);
        expect(body.has('frame_urls[]')).toBe(false);
    });

    it('sends a media zone only up to its limit, the source video taking a place', async () => {
        const edit = adapter('video/edit', {
            media_inputs: [{ key: 'video', mime: ['video/mp4'], limit: 2 }],
        });
        const t2v = adapter('video/t2v', {});
        const studio = mount(videoView, edit, [t2v]);
        studio.workflow = 'video.edit';
        studio.sourceVideo = { id: 'v-1', title: 'Clip' };
        studio.media = { video: [new File(['x'], 'a.mp4', { type: 'video/mp4' }), new File(['x'], 'b.mp4', { type: 'video/mp4' })] };

        expect(studio.sourceVideoInUse()).toBe(true);
        let body = await sent(studio);
        expect(body.get('source_video_id')).toBe('v-1');
        expect(names(body, 'media_video[]')).toEqual(['a.mp4']);

        studio.isProcessing = false;
        studio.adapter = t2v;
        body = await sent(studio);
        expect(body.get('source_video_id')).toBeNull();
        expect(body.getAll('media_video[]')).toEqual([]);
        expect(studio.sourceVideo).toEqual({ id: 'v-1', title: 'Clip' });
    });

    it('sends the source video and voice whenever the selected model accepts them, without needing a category', async () => {
        const lipsync = adapter('video/lipsync', {
            media_inputs: [
                { key: 'video', mime: ['video/mp4'], limit: 1 },
                { key: 'audio', mime: ['audio/mpeg'], limit: 1 },
            ],
        });
        const videoOnly = adapter('video/edit', {
            media_inputs: [{ key: 'video', mime: ['video/mp4'], limit: 1 }],
        });
        const framesOnly = adapter('video/frames', {
            frames: { limit: 2 },
        });
        const studio = mount(videoView, lipsync, [videoOnly, framesOnly]);
        studio.sourceVideo = { id: 'v-1', title: 'Clip' };
        studio.sourceAudio = { id: 'a-1', title: 'Voice' };

        // Under category-free mode ("all"), a model with video + audio inputs receives both directly.
        studio.workflow = 'all';
        let body = await sent(studio);
        expect(body.get('source_video_id')).toBe('v-1');
        expect(body.get('source_audio_id')).toBe('a-1');

        // Switching to a video-only model sends only the video and holds the voice.
        studio.isProcessing = false;
        studio.adapter = videoOnly;
        body = await sent(studio);
        expect(body.get('source_video_id')).toBe('v-1');
        expect(body.get('source_audio_id')).toBeNull();

        // Switching to a frames-only model sends neither and keeps both in memory.
        studio.isProcessing = false;
        studio.adapter = framesOnly;
        body = await sent(studio);
        expect(body.get('source_video_id')).toBeNull();
        expect(body.get('source_audio_id')).toBeNull();
        expect(studio.sourceVideo).toEqual({ id: 'v-1', title: 'Clip' });
        expect(studio.sourceAudio).toEqual({ id: 'a-1', title: 'Voice' });
    });

    it('sends the source voice only to a model that has a voice input, and keeps it', async () => {
        const lipsync = adapter('video/lipsync', {
            media_inputs: [
                { key: 'video', mime: ['video/mp4'], limit: 1 },
                { key: 'audio', mime: ['audio/mpeg'], limit: 1 },
            ],
        });
        const muted = adapter('video/muted', {
            media_inputs: [{ key: 'video', mime: ['video/mp4'], limit: 1 }],
        });
        const studio = mount(videoView, lipsync, [muted]);
        studio.workflow = 'video.lipsync';
        studio.sourceVideo = { id: 'v-1', title: 'Clip' };
        studio.sourceAudio = { id: 'a-1', title: 'Voice' };
        studio.media = { audio: [new File(['x'], 'extra.mp3', { type: 'audio/mpeg' })] };

        let body = await sent(studio);
        expect(body.get('source_audio_id')).toBe('a-1');
        // The voice fills the only audio place: the extra file is held.
        expect(body.getAll('media_audio[]')).toEqual([]);

        studio.isProcessing = false;
        studio.adapter = muted;
        body = await sent(studio);
        expect(body.get('source_audio_id')).toBeNull();
        expect(body.get('source_video_id')).toBe('v-1');
        expect(studio.sourceAudio).toEqual({ id: 'a-1', title: 'Voice' });
        expect(studio.media.audio).toHaveLength(1);
    });
});
