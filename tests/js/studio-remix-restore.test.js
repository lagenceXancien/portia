import { readFileSync } from 'node:fs';
import { beforeEach, describe, expect, it, vi } from 'vitest';

// Recette 02/11, A2: Remix gave back the prompt and the settings, but not
// every file the generation was made from nor the source it worked on. These
// tests run a real generation in a mounted studio, store it the way the
// server does (params + input_files with their slot), Remix it in a fresh
// studio, submit, and compare the two requests.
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
import api from '../../resources/assets/js/app/api.js';
import { toast } from '../../resources/assets/js/base/toast.js';
import { imagineView } from '../../resources/assets/js/app/imagine.js';
import { videoView } from '../../resources/assets/js/app/video.js';

const NOT_KEPT = 'The references of this generation were not kept.';

function adapter(key, config) {
    return { model: { key, name: key, granted: true, config } };
}

function mount(view, current, others = []) {
    Alpine.data.mockClear();
    view();

    const [, factory] = Alpine.data.mock.calls.at(-1);
    const studio = factory(null, [], null, { embedded: true });
    studio.adapter = current;
    studio.adapters = [current, ...others];
    studio.$nextTick = callback => callback();
    studio.$refs = {};
    studio.postBatch = vi.fn(() => new Promise(() => {}));
    studio.rememberModel = vi.fn();

    return studio;
}

async function sent(studio) {
    studio.isProcessing = false;
    await studio.submit();
    const [, body] = studio.postBatch.mock.calls.at(-1);

    return body;
}

/** Lets any fetch, blob read or library lookup still on its way land. */
async function settle() {
    for (let i = 0; i < 10; i++) {
        await new Promise(resolve => setTimeout(resolve, 0));
    }
}

/** A request, key by key, each file by what it is. */
function snapshot(body) {
    const out = {};
    for (const [key, value] of body.entries()) {
        out[key] = out[key] || [];
        out[key].push(typeof value === 'string' ? value : `file:${value.name}:${value.type}:${value.size}`);
    }

    return out;
}

// Each file a generation sent, served back from the CDN as the server keeps it.
let cdn = {};

/**
 * What the server records of a request: its fields, plus what it resolved
 * from them, and every uploaded file as an input file marked with its zone.
 */
async function storedGeneration(body, model, resolved = {}) {
    const params = { ...resolved };
    const inputFiles = [];

    for (const [key, value] of body.entries()) {
        if (typeof value === 'string') {
            params[key] = value;
            continue;
        }

        const url = `https://cdn.test/${inputFiles.length}-${value.name}`;
        cdn[url] = { bytes: await value.arrayBuffer(), type: value.type };
        inputFiles.push({
            object: value.type.startsWith('image/') ? 'image_file' : 'file',
            url,
            meta: { name: value.name, mime: value.type, slot: key.replace(/\[\]$/, ''), position: inputFiles.length },
        });
    }

    return { id: 'gen-1', model, state: 'completed', params, input_files: inputFiles };
}

const file = (name, type, size = 3) => new File(['x'.repeat(size)], name, { type });

beforeEach(() => {
    vi.clearAllMocks();
    // Product events flush on a timer, whichever test is running then.
    api.post.mockResolvedValue({});
    cdn = {};
    globalThis.fetch = vi.fn(async (url) => {
        const entry = cdn[url];
        if (!entry) throw new Error(`gone: ${url}`);

        return { blob: async () => new Blob([entry.bytes], { type: entry.type }) };
    });
});

describe('Remix in the image studio sends again what the generation sent', () => {
    const editor = adapter('image/editor', {
        product: { workflows: ['image.edit'] },
        images: { limit: 3 },
        media_inputs: [
            { key: 'style', mime: ['image/png'], limit: 2 },
            { key: 'mask', mime: ['image/png'], limit: 1 },
        ],
    });
    const plain = adapter('image/plain', { product: { workflows: ['image.edit'] } });
    const SOURCE = { id: 'src-1', title: 'Harbour', output_file: { id: 'file-src-1', url: 'https://cdn.test/harbour.png' } };

    beforeEach(() => {
        api.get.mockImplementation(async url => (url === '/library/images/src-1'
            ? { data: SOURCE }
            : Promise.reject(new Error('not found'))));
    });

    async function original() {
        const studio = mount(imagineView, editor, [plain]);
        studio.workflow = 'image.edit';
        studio.prompt = 'the same harbour at dawn';
        studio.params = { aspect_ratio: '16:9' };
        studio.images = [file('a.png', 'image/png', 4), file('b.png', 'image/png', 5)];
        studio.media = { style: [file('s1.png', 'image/png', 6), file('s2.png', 'image/png', 7)] };
        studio.sourceImage = studio.createSourceImage(SOURCE);

        return sent(studio);
    }

    it('every file back in its zone, in order, and the edited image as source', async () => {
        const first = await original();
        // The edit source and the references all went with the first request.
        expect(first.get('source_image_id')).toBe('src-1');
        expect(first.getAll('images[]')).toHaveLength(2);

        const stored = await storedGeneration(first, 'image/editor', {
            source_image_url: 'https://cdn.test/harbour.png',
            source_image_object_key: 'harbour.png',
        });

        // Opened from another model: Remix switches back to the generation's.
        const studio = mount(imagineView, plain, [editor]);
        studio.workflow = 'image.edit';
        studio.preview = stored;
        await studio.actionRemix();
        await settle();

        expect(studio.adapter).toBe(editor);
        expect(studio.sourceImage).toMatchObject({ id: 'src-1', fileId: 'file-src-1' });
        expect(snapshot(await sent(studio))).toEqual(snapshot(first));
        expect(toast.show).not.toHaveBeenCalledWith(NOT_KEPT, expect.anything());
        // The opened generation keeps its recipe.
        expect(stored.params.source_image_id).toBe('src-1');
    });

    it('puts the files back in the order they were sent, whatever order they are read in', async () => {
        const first = await original();
        const stored = await storedGeneration(first, 'image/editor', {});
        stored.input_files.reverse();

        const studio = mount(imagineView, editor, [plain]);
        studio.workflow = 'image.edit';
        studio.preview = stored;
        await studio.actionRemix();
        await settle();

        const again = await sent(studio);
        expect(again.getAll('images[]').map(item => item.name)).toEqual(['a.png', 'b.png']);
        expect(again.getAll('media_style[]').map(item => item.name)).toEqual(['s1.png', 's2.png']);
    });

    it('the source goes back to the zone it went to, as the very picture of its batch', async () => {
        const studio1 = mount(imagineView, editor, [plain]);
        studio1.workflow = 'image.edit';
        studio1.prompt = 'the harbour as a style';
        // The second picture of a batch, sent as a style reference.
        studio1.sourceImage = { ...studio1.createSourceImage(SOURCE, 'media:style'), fileId: 'file-src-2' };
        const first = await sent(studio1);
        expect(first.get('source_image_target')).toBe('media:style');
        expect(first.get('source_image_file_id')).toBe('file-src-2');

        const studio = mount(imagineView, plain, [editor]);
        studio.workflow = 'image.edit';
        studio.preview = await storedGeneration(first, 'image/editor', {});
        await studio.actionRemix();
        await settle();

        expect(snapshot(await sent(studio))).toEqual(snapshot(first));
    });

    it('a generation made without a source does not keep the one on the box', async () => {
        const first = mount(imagineView, editor, [plain]);
        first.workflow = 'image.edit';
        first.prompt = 'a harbour from nothing';
        const body = await sent(first);
        expect(body.get('source_image_id')).toBeNull();

        const studio = mount(imagineView, editor, [plain]);
        studio.workflow = 'image.edit';
        studio.sourceImage = studio.createSourceImage(SOURCE);
        studio.preview = await storedGeneration(body, 'image/editor', {});
        await studio.actionRemix();
        await settle();

        expect(studio.sourceImage).toBeNull();
        expect(snapshot(await sent(studio))).toEqual(snapshot(body));
    });

    it('the mask put back is held, not sent, by a model that takes none', async () => {
        const first = await original();
        first.append('media_mask[]', file('mask.png', 'image/png', 9));

        const studio = mount(imagineView, editor, [plain]);
        studio.workflow = 'image.edit';
        studio.preview = await storedGeneration(first, 'image/editor', {});
        await studio.actionRemix();
        await settle();

        studio.adapter = plain;
        expect((await sent(studio)).getAll('media_mask[]')).toEqual([]);

        studio.adapter = editor;
        expect((await sent(studio)).getAll('media_mask[]').map(item => item.name)).toEqual(['mask.png']);
    });

    it('a mask drawn after the Remix is sent instead of the one put back', async () => {
        const first = await original();
        first.append('media_mask[]', file('mask.png', 'image/png', 9));

        const studio = mount(imagineView, editor, [plain]);
        studio.workflow = 'image.edit';
        studio.preview = await storedGeneration(first, 'image/editor', {});
        await studio.actionRemix();
        await settle();
        // The canvas the brush draws on is the browser's; its export is not.
        studio.targetEditMaskFile = async () => file('drawn.png', 'image/png', 2);

        expect((await sent(studio)).getAll('media_mask[]').map(item => item.name)).toEqual(['drawn.png']);
    });

    it('the mask put back goes with the image it was drawn on', async () => {
        const first = await original();
        first.append('media_mask[]', file('mask.png', 'image/png', 9));

        const studio = mount(imagineView, editor, [plain]);
        studio.workflow = 'image.edit';
        studio.preview = await storedGeneration(first, 'image/editor', {});
        await studio.actionRemix();
        await settle();
        expect(studio.sourceImage).toMatchObject({ id: 'src-1' });

        // Another picture to edit: the old selection does not fit it.
        studio.removeSourceImage();
        studio.images = [...studio.images, file('other.png', 'image/png', 8)];

        expect((await sent(studio)).getAll('media_mask[]')).toEqual([]);
    });

    it('keeps the files of a zone the current model lacks, for when it comes back', async () => {
        const stored = await storedGeneration(await original(), 'image/retired', {});

        const studio = mount(imagineView, plain, [editor]);
        studio.workflow = 'image.edit';
        studio.preview = stored;
        await studio.actionRemix();
        await settle();

        // Unknown model: the current one stays and gets nothing it cannot take.
        expect(studio.adapter).toBe(plain);
        const meanwhile = await sent(studio);
        expect(meanwhile.getAll('images[]')).toEqual([]);
        expect(meanwhile.getAll('media_style[]')).toEqual([]);

        studio.adapter = editor;
        const later = await sent(studio);
        expect(later.getAll('images[]').map(item => item.name)).toEqual(['a.png', 'b.png']);
        expect(later.getAll('media_style[]').map(item => item.name)).toEqual(['s1.png', 's2.png']);
    });

    it('sends the brush mask again with the image it was drawn on', async () => {
        const first = await original();
        first.append('media_mask[]', file('mask.png', 'image/png', 9));
        const stored = await storedGeneration(first, 'image/editor', {});

        const studio = mount(imagineView, editor, [plain]);
        studio.workflow = 'image.edit';
        studio.preview = stored;
        await studio.actionRemix();
        await settle();

        const again = await sent(studio);
        expect(again.getAll('media_mask[]').map(item => item.name)).toEqual(['mask.png']);
        expect(snapshot(again)).toEqual(snapshot(first));
    });

    it('leaves nothing of what was on the box before', async () => {
        const body = await sent((() => {
            const first = mount(imagineView, editor, [plain]);
            first.workflow = 'image.edit';
            first.prompt = 'a harbour from nothing';
            return first;
        })());

        const studio = mount(imagineView, editor, [plain]);
        studio.workflow = 'image.edit';
        studio.images = [file('left.png', 'image/png')];
        studio.media = { style: [file('left-style.png', 'image/png')] };
        studio.libraryReferences = { images: [studio.createSourceImage({ id: 'lib-left', output_file: { url: 'https://cdn.test/l.png' } }, 'images')] };
        studio.preview = await storedGeneration(body, 'image/editor', {});
        await studio.actionRemix();
        await settle();

        expect(snapshot(await sent(studio))).toEqual(snapshot(body));
    });

    it('library picks the server turned into files come back, and nothing is said lost', async () => {
        const first = mount(imagineView, editor, [plain]);
        first.workflow = 'image.edit';
        first.prompt = 'the harbour, as these';
        first.libraryReferences = { 'media:style': [first.createSourceImage({ id: 'lib-1', title: 'Pick', output_file: { url: 'https://cdn.test/pick.png' } }, 'media:style')] };
        first.media = { style: [file('s1.png', 'image/png', 6)] };
        const body = await sent(first);
        expect(body.getAll('source_image_ids[]')).toEqual(['lib-1']);

        // ImagesApi resolves the pick into an upload of its zone, ahead of
        // the files; the recipe keeps the ids as lists.
        const stored = await storedGeneration(body, 'image/editor', {});
        delete stored.params['source_image_ids[]'];
        delete stored.params['source_image_targets[]'];
        stored.params.source_image_ids = ['lib-1'];
        stored.params.source_image_targets = ['media:style'];
        cdn['https://cdn.test/pick.png'] = { bytes: new ArrayBuffer(5), type: 'image/png' };
        stored.input_files.unshift({ object: 'image_file', url: 'https://cdn.test/pick.png', meta: { name: 'pick.png', mime: 'image/png', slot: 'media_style' } });

        const studio = mount(imagineView, plain, [editor]);
        studio.workflow = 'image.edit';
        studio.preview = stored;
        await studio.actionRemix();
        await settle();

        expect((await sent(studio)).getAll('media_style[]').map(item => item.name)).toEqual(['pick.png', 's1.png']);
        expect(toast.show).not.toHaveBeenCalledWith(NOT_KEPT, expect.anything());
    });

    it('an old recipe whose references were only guessed gets the pictures back as references', async () => {
        const studio = mount(imagineView, editor, [plain]);
        studio.workflow = 'image.edit';
        studio.preview = {
            id: 'old', model: 'image/editor', state: 'completed',
            params: { prompt: 'old', images: ['https://cdn.test/legacy.png'] },
            // InputFilesResource::legacy: a URL, no meta, no zone; one is not a picture.
            input_files: [
                { object: 'image_file', url: 'https://cdn.test/legacy.png', meta: null },
                { object: 'image_file', url: 'https://cdn.test/legacy.mp4', meta: null },
            ],
        };
        cdn['https://cdn.test/legacy.png'] = { bytes: new ArrayBuffer(2), type: 'image/png' };
        cdn['https://cdn.test/legacy.mp4'] = { bytes: new ArrayBuffer(2), type: 'video/mp4' };
        await studio.actionRemix();
        await settle();

        expect((await sent(studio)).getAll('images[]').map(item => item.type)).toEqual(['image/png']);
        expect(toast.show).not.toHaveBeenCalledWith(NOT_KEPT, expect.anything());
    });

    it('says so when an old recipe only left its uploads as empty objects', async () => {
        const studio = mount(imagineView, editor, [plain]);
        studio.preview = {
            id: 'old', model: 'image/editor', state: 'completed',
            params: { prompt: 'old', media_style: [{}] },
            input_files: [],
        };
        await studio.actionRemix();
        await settle();

        expect(toast.show).toHaveBeenCalledWith(NOT_KEPT, expect.any(String));
    });

    it('says so when the recipe names references the server did not keep', async () => {
        const studio = mount(imagineView, editor, [plain]);
        studio.preview = {
            id: 'old', model: 'image/editor', state: 'completed',
            params: { prompt: 'old', source_image_ids: ['lib-1'], source_image_targets: ['images'] },
            input_files: [],
        };
        await studio.actionRemix();
        await settle();

        expect(toast.show).toHaveBeenCalledWith(NOT_KEPT, expect.any(String));
        expect(studio.images).toEqual([]);
    });
});

describe('Remix in the video studio sends again what the generation sent', () => {
    const seedance = adapter('video/seedance', {
        product: { workflows: ['video.edit'] },
        frames: { limit: 2 },
        media_inputs: [
            { key: 'video', mime: ['video/mp4'], limit: 1 },
            { key: 'reference_videos', mime: ['video/mp4'], limit: 3 },
            { key: 'reference_audios', mime: ['audio/wav'], limit: 2 },
        ],
    });
    const lipsync = adapter('video/lipsync', {
        product: { workflows: ['video.lipsync'] },
        media_inputs: [
            { key: 'video', mime: ['video/mp4'], limit: 1 },
            { key: 'audio', mime: ['audio/wav'], limit: 1 },
        ],
    });
    const bare = adapter('video/bare', { product: { workflows: ['video.create'] } });
    const LIBRARY = {
        '/library/videos/vid-1': { id: 'vid-1', title: 'Take one', output_file: { url: 'https://cdn.test/take.mp4' } },
        '/library/compositions/aud-1': { id: 'aud-1', title: 'Voice', output_file: { url: 'https://cdn.test/voice.wav' } },
    };

    beforeEach(() => {
        api.get.mockImplementation(async url => (LIBRARY[url]
            ? { data: LIBRARY[url] }
            : Promise.reject(new Error('not found'))));
    });

    it('frames, reference videos and sounds back in their zones, and the source video', async () => {
        const first = mount(videoView, seedance, [bare]);
        first.workflow = 'video.edit';
        first.prompt = 'the take, slower';
        first.params = { duration: '5' };
        first.frameItems = [
            { source: 'file', file: file('f1.png', 'image/png', 4) },
            { source: 'file', file: file('f2.png', 'image/png', 5) },
        ];
        first.media = {
            reference_videos: [file('r1.mp4', 'video/mp4', 6), file('r2.mp4', 'video/mp4', 7)],
            reference_audios: [file('v1.wav', 'audio/wav', 8)],
        };
        first.sourceVideo = first.createSourceVideo(LIBRARY['/library/videos/vid-1']);
        const body = await sent(first);
        expect(body.get('source_video_id')).toBe('vid-1');
        expect(body.getAll('media_reference_videos[]')).toHaveLength(2);

        const stored = await storedGeneration(body, 'video/seedance', { source_video_url: 'https://cdn.test/take.mp4' });

        const studio = mount(videoView, bare, [seedance]);
        studio.preview = stored;
        await studio.actionRemix();
        await settle();

        expect(studio.adapter).toBe(seedance);
        expect(studio.sourceVideo).toMatchObject({ id: 'vid-1' });
        expect(snapshot(await sent(studio))).toEqual(snapshot(body));
        expect(toast.show).not.toHaveBeenCalledWith(NOT_KEPT, expect.anything());
    });

    it('a lip sync comes back with its video and its voice', async () => {
        const first = mount(videoView, lipsync, [bare]);
        first.workflow = 'video.lipsync';
        first.prompt = 'sing it';
        first.sourceVideo = first.createSourceVideo(LIBRARY['/library/videos/vid-1']);
        first.sourceAudio = { id: 'aud-1', title: 'Voice', url: 'https://cdn.test/voice.wav' };
        const body = await sent(first);
        expect(body.get('source_audio_id')).toBe('aud-1');

        const studio = mount(videoView, bare, [lipsync]);
        studio.preview = await storedGeneration(body, 'video/lipsync', {});
        await studio.actionRemix();
        await settle();

        expect(studio.sourceAudio).toMatchObject({ id: 'aud-1', url: 'https://cdn.test/voice.wav' });
        expect(snapshot(await sent(studio))).toEqual(snapshot(body));
    });

    it('a Remix without a video or a voice drops the ones left on the box', async () => {
        const first = mount(videoView, lipsync, [bare]);
        first.workflow = 'video.lipsync';
        first.prompt = 'sing it';
        const body = await sent(first);
        expect(body.get('source_video_id')).toBeNull();

        const studio = mount(videoView, lipsync, [bare]);
        studio.workflow = 'video.lipsync';
        studio.sourceVideo = studio.createSourceVideo(LIBRARY['/library/videos/vid-1']);
        studio.sourceAudio = { id: 'aud-1', title: 'Voice', url: 'https://cdn.test/voice.wav' };
        studio.preview = await storedGeneration(body, 'video/lipsync', {});
        await studio.actionRemix();
        await settle();

        expect([studio.sourceVideo, studio.sourceAudio]).toEqual([null, null]);
        expect(snapshot(await sent(studio))).toEqual(snapshot(body));
    });

    it('an old recipe whose frames were only guessed gets them back as frames', async () => {
        const studio = mount(videoView, seedance, [bare]);
        studio.preview = {
            id: 'old', model: 'video/seedance', state: 'completed',
            params: { prompt: 'old', frames: ['https://cdn.test/legacy.png'] },
            // InputFilesResource::legacy: a URL, no meta, no zone.
            input_files: [{ object: 'image_file', url: 'https://cdn.test/legacy.png', meta: null }],
        };
        cdn['https://cdn.test/legacy.png'] = { bytes: new ArrayBuffer(2), type: 'image/png' };
        await studio.actionRemix();
        await settle();

        expect((await sent(studio)).getAll('frames[]').map(item => item.type)).toEqual(['image/png']);
        expect(toast.show).not.toHaveBeenCalledWith(NOT_KEPT, expect.anything());
    });

    // The message is for a generation that kept none (step 6); one file of
    // several no longer fetched is the known limit of A2 (R-C5).
    it('a kept file that can no longer be fetched is left out, the others come back', async () => {
        cdn['https://cdn.test/r2.mp4'] = { bytes: new ArrayBuffer(4), type: 'video/mp4' };
        const studio = mount(videoView, seedance, [bare]);
        studio.preview = {
            id: 'gen', model: 'video/seedance', state: 'completed',
            params: { prompt: 'p' },
            input_files: [
                { object: 'file', url: 'https://cdn.test/expired.mp4', meta: { name: 'r1.mp4', slot: 'media_reference_videos' } },
                { object: 'file', url: 'https://cdn.test/r2.mp4', meta: { name: 'r2.mp4', slot: 'media_reference_videos' } },
            ],
        };
        await studio.actionRemix();
        await settle();

        expect(studio.media.reference_videos.map(item => item.name)).toEqual(['r2.mp4']);
        expect(toast.show).not.toHaveBeenCalledWith(NOT_KEPT, expect.anything());
    });
});

// #723: POST /ai/videos refuses text on a file input of the model. An item an API client made with `audio=<url>`
// on a lipsync card stored it; Remix must not send it back. On Wan 3.0 `audio` is a setting, and stays.
describe('Remix drops a stored bare name that is a file input of the model, and keeps a setting of that name', () => {
    const registry = JSON.parse(readFileSync(new URL('../../config/registry/base.json', import.meta.url), 'utf8'));
    const card = key => registry.directory.flatMap(service => service.models).find(model => model.key === key);

    async function remixed(modelKey, params) {
        const current = adapter(modelKey, card(modelKey).config);
        const studio = mount(videoView, current, []);
        studio.preview = { id: 'gen', model: modelKey, state: 'completed', params, input_files: [] };
        await studio.actionRemix();
        await settle();

        return studio.params;
    }

    it('audio=<url> on a lipsync card is not sent back', async () => {
        expect(card('fal-ai/latentsync').config.media_inputs.some(input => input.key === 'audio')).toBe(true);

        const params = await remixed('fal-ai/latentsync', { prompt: 'p', audio: 'https://cdn.test/a.mp3', loop_mode: 'pingpong' });

        expect(params.audio).toBeUndefined();
    });

    it('audio on Wan 3.0 is a setting and comes back', async () => {
        expect(card('alibaba/wan-3.0').config.params.some(field => field.key === 'audio')).toBe(true);

        const params = await remixed('alibaba/wan-3.0', { prompt: 'p', audio: true });

        expect(params.audio).toBe(true);
    });

    // The studio is on another model when Remix is clicked: the inputs read are the restored model's, not the
    // one on screen before (restoreGeneration selects the model first, then reads its inputs).
    async function remixedFrom(onScreen, modelKey, params) {
        const restored = adapter(modelKey, card(modelKey).config);
        const studio = mount(videoView, adapter(onScreen, card(onScreen).config), [restored]);
        studio.preview = { id: 'gen', model: modelKey, state: 'completed', params, input_files: [] };
        await studio.actionRemix();
        await settle();

        expect(studio.adapter.model.key).toBe(modelKey);

        return studio.params;
    }

    it('a lipsync recipe remixed while Wan 3.0 is on screen does not send its audio back', async () => {
        const params = await remixedFrom('alibaba/wan-3.0', 'fal-ai/latentsync', { prompt: 'p', audio: 'https://cdn.test/a.mp3' });

        expect(params.audio).toBeUndefined();
    });

    it('a Wan 3.0 recipe remixed while a lipsync model is on screen keeps its audio setting', async () => {
        const params = await remixedFrom('fal-ai/latentsync', 'alibaba/wan-3.0', { prompt: 'p', audio: true });

        expect(params.audio).toBe(true);
    });

    // The model of the recipe is not offered: the studio stays on the one it was on (Kling v4, which has no
    // `audio` at all), and what it sends must be what POST /ai/videos takes there.
    async function remixedOnAModelThatIsNotOffered(modelKey, params) {
        const kling = adapter('kling/v4', card('kling/v4').config);
        const lipsync = adapter('fal-ai/latentsync', card('fal-ai/latentsync').config);
        const studio = mount(videoView, kling, [lipsync]);
        studio.preview = { id: 'gen', model: modelKey, state: 'completed', params, input_files: [] };
        await studio.actionRemix();
        await settle();

        expect(studio.adapter.model.key).toBe('kling/v4');

        return studio.params;
    }

    it('a Wan 3.0 recipe on a studio that cannot select it does not send audio=true to a model without it', async () => {
        const params = await remixedOnAModelThatIsNotOffered('alibaba/wan-3.0', { prompt: 'p', audio: true });

        expect(params.audio).toBeUndefined();
    });

    it('a lipsync recipe on a studio that cannot select it does not send its audio address', async () => {
        const params = await remixedOnAModelThatIsNotOffered('fal-ai/sync-lipsync/v2', {
            prompt: 'p',
            audio: 'https://cdn.test/a.mp3',
        });

        expect(params.audio).toBeUndefined();
    });
});
