// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, describe, expect, it, vi } from 'vitest';

// #440 (recette 02/11, feedback 5): references loaded for a model whose zones
// the next model does not have used to stay in memory, out of sight. Here the
// real Studio Video, mounted by the real Alpine with the real registry cards,
// changes model as the model picker does (no tool any more, #689): the files
// follow to a zone of the same kind, or stay held « Not sent » with the
// notice; the prompt stays, and each file is back in its own zone with the
// first model. A video keeps its role: one loaded to be edited never becomes a
// reference video (main's rule, video-reference-tags.test.js), and a reference
// video never becomes the video to edit (owner's decision of 01/12). Only the
// network and the last model remembered are stubbed.
vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: { get: vi.fn(() => new Promise(() => {})), post: vi.fn(() => new Promise(() => {})), delete: vi.fn() },
}));
vi.mock('../../resources/assets/js/base/toast.js', () => ({
    toast: { show: vi.fn(), success: vi.fn(), error: vi.fn() },
}));
vi.mock('../../resources/assets/js/app/last-used.js', () => ({
    lastUsed: { getLastUsed: vi.fn(() => null), setLastUsed: vi.fn() },
}));

const storage = new Map();
vi.stubGlobal('localStorage', {
    getItem: key => (storage.has(key) ? storage.get(key) : null),
    setItem: (key, value) => storage.set(key, String(value)),
    removeItem: key => storage.delete(key),
    clear: () => storage.clear(),
});
URL.createObjectURL = vi.fn(file => `blob:${file.name}`);
URL.revokeObjectURL = vi.fn();

import Alpine from 'alpinejs';
import Tooltip from '@ryangjchandler/alpine-tooltip/dist/module.esm.js';
import { studioProjectStore } from '../../resources/assets/js/app/studio-project.js';
import { videoView } from '../../resources/assets/js/app/video.js';

const registry = JSON.parse(readFileSync(resolve(process.cwd(), 'config/registry/base.json'), 'utf8'));
const cards = registry.directory.flatMap(service => service.models || []);
const card = key => ({ ...cards.find(model => model.key === key), granted: true });

// Kling O1 Pro: key frames, « Références ou image de départ » (references), a video to edit.
const KLING_O1 = 'fal-ai/kling-video/o1/image-to-video';
// Kling O1 Reference: one zone, references.
const KLING_O1_REF = 'fal-ai/kling-video/o1/reference-to-video';
// Seedance 2.5: key frames, reference videos, a video to edit.
const SEEDANCE = 'bytedance/seedance-2.5';
// Kling 4.0 Edit: a video to edit (required) and reference images, no key frames.
const KLING4_EDIT = 'kling/v4/video-to-video/edit';
// Kling 4.0: key frames, reference images, reference videos, no video to edit.
const KLING4 = 'kling/v4';
// Seedance 2.0 Image to Video: 2 key frames, required.
const SEEDANCE2_I2V = 'bytedance/seedance-2.0/image-to-video';
// Veo 3.1 Lite: 2 key frames.
const VEO_LITE = 'fal-ai/veo3.1/lite';
// Topaz: a video to upscale, no image zone.
const TOPAZ = 'fal-ai/topaz/upscale/video';
// LatentSync: a source video and an audio track, both required.
const LATENTSYNC = 'fal-ai/latentsync';

/** The references part of the options panel, as the browser gets it, in English. */
function options() {
    let twig = readFileSync(resolve(process.cwd(), 'resources/views/snippets/studio-options-fields.twig'), 'utf8');
    const from = '{% if references|default(false) %}';
    twig = twig.slice(twig.indexOf(from) + from.length);
    twig = twig.slice(0, twig.indexOf('{% endif %}'));

    return twig
        .replace(/\{#[\s\S]*?#\}/g, '')
        .replace(/\{\{\s*p?__\((?:'[^']*',\s*)?'([^']*)'\)(?:\|e\('js'\))?\s*\}\}/g, '$1')
        .replace(/\{%[\s\S]*?%\}/g, '');
}

let started = false;
const settle = () => new Promise(done => setTimeout(done, 0));

async function mount(keys) {
    if (!started) {
        window.Alpine = Alpine;
        Alpine.plugin(Tooltip);
        Alpine.store('studioProject', studioProjectStore());
        videoView();
        Alpine.start();
        started = true;
    }

    window.__services = [{ key: 'fal', name: 'Fal', models: keys.map(card) }];
    const host = document.createElement('div');
    host.setAttribute('x-data', 'video(null, window.__services, null, {})');
    host.innerHTML = options();
    document.body.appendChild(host);
    await settle();

    const studio = Alpine.$data(host);
    studio.postBatch = vi.fn(() => new Promise(() => {}));
    studio.rememberModel = vi.fn();

    /** The model, as the model picker sets it. */
    const use = async (key) => {
        studio.selectModel(key);
        await settle();
        expect(studio.adapter.model.key).toBe(key);
        expect(studio.workflow).toBe('all');
    };

    const send = async () => {
        studio.isProcessing = false;
        await studio.submit();

        return studio.postBatch.mock.calls.at(-1)[1];
    };

    return { host, studio, use, send };
}

const png = name => new File(['x'], name, { type: 'image/png' });
const mp4 = name => new File(['x'], name, { type: 'video/mp4' });
const names = (body, key) => body.getAll(key).map(file => file.name);

/** The zones shown with something in them: their files, the ones marked « Not sent ». */
const zones = studio => studio.referenceSlots().filter(slot => slot.items.length > 0).map(slot => ({
    key: slot.key,
    sent: slot.items.filter(item => !item.held).map(item => item.name),
    held: slot.items.filter(item => item.held).map(item => item.name),
}));

const lines = host => [...host.querySelectorAll('p')].map(p => p.textContent.trim()).filter(Boolean);

afterEach(() => {
    document.body.innerHTML = '';
    storage.clear();
    delete globalThis.locale;
});

describe('Kling O1 Pro, then Seedance 2.5, then back (feedback 5)', () => {
    async function onKling() {
        const bench = await mount([KLING_O1, SEEDANCE]);
        await bench.use(KLING_O1);
        bench.studio.prompt = 'Make the sky stormy';
        bench.studio.media = { video: [mp4('clip.mp4')], references: [png('a.png'), png('b.png')] };
        await settle();

        return bench;
    }

    it('shows the images in the key frames of Seedance 2.5, the video still to edit, and sends them', async () => {
        const { host, studio, use, send } = await onKling();
        expect(zones(studio)).toEqual([
            { key: 'media:references', sent: ['a.png', 'b.png'], held: [] },
            { key: 'media:video', sent: ['clip.mp4'], held: [] },
        ]);

        await use(SEEDANCE);

        // The images are key frames; the video keeps its own zone, which Seedance 2.5 has.
        expect(zones(studio)).toEqual([
            { key: 'frames', sent: ['a.png', 'b.png'], held: [] },
            { key: 'media:video', sent: ['clip.mp4'], held: [] },
        ]);
        expect(lines(host)).toContain('2 images are used in “Images de référence”.');
        expect(lines(host).filter(text => /video.* used in|will not be sent|kept for another/.test(text))).toEqual([]);

        const body = await send();
        expect(names(body, 'frames[]')).toEqual(['a.png', 'b.png']);
        expect(names(body, 'media_video[]')).toEqual(['clip.mp4']);
        expect(body.getAll('media_reference_videos[]')).toEqual([]);
        expect(body.get('prompt')).toBe('Make the sky stormy');
        expect(body.get('model')).toBe(SEEDANCE);
    });

    it('puts every file back in its own zone with Kling O1 Pro, and sends them as before', async () => {
        const { host, studio, use, send } = await onKling();
        const before = await send();

        await use(SEEDANCE);
        await use(KLING_O1);

        expect(zones(studio)).toEqual([
            { key: 'media:references', sent: ['a.png', 'b.png'], held: [] },
            { key: 'media:video', sent: ['clip.mp4'], held: [] },
        ]);
        // Memory never moved: the home of each file is the zone it was loaded in.
        expect(studio.media.video.map(file => file.name)).toEqual(['clip.mp4']);
        expect(studio.media.references.map(file => file.name)).toEqual(['a.png', 'b.png']);
        expect(studio.frameItems).toEqual([]);
        expect(lines(host).filter(text => /is used in|are used in/.test(text))).toEqual([]);

        const after = await send();
        expect(names(after, 'media_video[]')).toEqual(names(before, 'media_video[]'));
        expect(names(after, 'media_references[]')).toEqual(['a.png', 'b.png']);
        expect(after.getAll('frames[]')).toEqual([]);
        expect(after.get('prompt')).toBe('Make the sky stormy');
    });

    it('keeps the prompt along the whole path', async () => {
        const { studio, use } = await mount([KLING_O1, SEEDANCE, KLING4_EDIT, KLING4]);
        await use(KLING_O1);
        studio.prompt = 'Make the sky stormy';
        studio.media = { video: [mp4('clip.mp4')], references: [png('a.png')] };

        for (const key of [SEEDANCE, KLING4_EDIT, KLING4, KLING_O1]) {
            await use(key);
            expect(studio.prompt, key).toBe('Make the sky stormy');
        }
    });

    it('removes a moved file from the zone it was loaded in', async () => {
        const { studio, use } = await onKling();
        await use(SEEDANCE);

        const framesSlot = studio.framesSlot();
        studio.removeReferenceItem(framesSlot, framesSlot.items[0]);
        await settle();

        expect(studio.media.references.map(file => file.name)).toEqual(['b.png']);
        expect(studio.media.video.map(file => file.name)).toEqual(['clip.mp4']);
        expect(studio.frameItems).toEqual([]);
    });
});

describe('a model that requires a zone counts what moved into it', () => {
    it('Seedance 2.0 Image to Video asks for key frames: images moved from Kling O1 Reference fill them', async () => {
        const { studio, use, send } = await mount([KLING_O1_REF, SEEDANCE2_I2V]);
        await use(KLING_O1_REF);
        studio.media = { references: [png('a.png')] };
        studio.prompt = 'A walk';
        await use(SEEDANCE2_I2V);

        expect(studio.activeFramesConfig().required).toBe(true);
        expect(studio.missingRequiredInputs()).toEqual([]);
        expect(studio.canSubmit()).toBe(true);
        expect(names(await send(), 'frames[]')).toEqual(['a.png']);
    });

    it('Kling 4.0 Edit asks for its video: a reference video of Seedance 2.5 is not it, the images move', async () => {
        const { host, studio, use, send } = await mount([SEEDANCE, KLING4_EDIT]);
        await use(SEEDANCE);
        studio.media = { reference_videos: [mp4('one.mp4'), mp4('two.mp4')] };
        studio.frameItems = [{ source: 'file', file: png('a.png') }];
        await settle();

        await use(KLING4_EDIT);

        expect(zones(studio)).toEqual([
            { key: 'media:references', sent: ['a.png'], held: [] },
        ]);
        expect(lines(host)).toEqual(expect.arrayContaining([
            '2 videos will not be sent with this model.',
            '1 image is used in “Images de référence”.',
        ]));
        expect(studio.missingRequiredInputs()).toEqual(['Vidéo']);
        expect(studio.canSubmit()).toBe(false);

        const body = await send();
        expect(body.getAll('media_video[]')).toEqual([]);
        expect(names(body, 'media_references[]')).toEqual(['a.png']);

        // Back on Seedance 2.5, they are reference videos again, both sent.
        await use(SEEDANCE);
        expect(zones(studio)).toEqual([
            { key: 'frames', sent: ['a.png'], held: [] },
            { key: 'media:reference_videos', sent: ['one.mp4', 'two.mp4'], held: [] },
        ]);
    });
});

describe('a video loaded to be edited never becomes a reference video', () => {
    it('Kling O1 Pro to Kling 4.0, which has reference videos and no video to edit: held, not sent', async () => {
        const { host, studio, use, send } = await mount([KLING_O1, KLING4]);
        await use(KLING_O1);
        studio.media = { video: [mp4('clip.mp4')] };
        await use(KLING4);

        expect(studio.referencePlan()['media:reference_videos']).toBeUndefined();
        expect(studio.referenceMovedNotices()).toEqual([]);
        expect(lines(host)).toContain('1 video will not be sent with this model.');
        let body = await send();
        expect(body.getAll('media_reference_videos[]')).toEqual([]);
        expect(body.getAll('media_video[]')).toEqual([]);

        // Back on Kling O1 Pro, it is the video to edit again.
        await use(KLING_O1);
        body = await send();
        expect(names(body, 'media_video[]')).toEqual(['clip.mp4']);
    });

    it('the same for the video of the Library: not sent with Kling 4.0, the video to edit again with Seedance 2.5', async () => {
        const { studio, use, send } = await mount([KLING_O1, KLING4, SEEDANCE]);
        const source = { id: 'vid-1', url: 'https://cdn.test/v.mp4', title: 'Library clip', origin: 'library' };
        await use(KLING_O1);
        studio.sourceVideo = source;
        studio.media = { reference_videos: [mp4('a.mp4')] };
        await use(KLING4);

        expect(zones(studio)).toEqual([{ key: 'media:reference_videos', sent: ['a.mp4'], held: [] }]);
        expect(studio.sourceVideoInUse()).toBe(false);
        let body = await send();
        expect(body.get('source_video_id')).toBeNull();
        expect(names(body, 'media_reference_videos[]')).toEqual(['a.mp4']);

        await use(SEEDANCE);
        body = await send();
        expect(body.get('source_video_id')).toBe('vid-1');
        expect(body.get('source_video_target')).toBe('media:video');
        // Seedance edits one video: the reference waits, kept (#706).
        expect(names(body, 'media_reference_videos[]')).toEqual([]);
        expect(studio.referencePlan()['media:reference_videos'].held.map(item => item.name)).toEqual(['a.mp4']);
        expect(studio.sourceVideo).toEqual(source);
    });
});

describe('a reference video never becomes the video to edit (decision of 01/12)', () => {
    // Each model with a video to edit and no reference-video zone, and what it requires besides.
    const models = [
        { key: KLING_O1, required: [] },
        { key: KLING4_EDIT, required: ['Vidéo'] },
        { key: TOPAZ, required: ['Vidéo'] },
        { key: LATENTSYNC, required: ['Source video', 'Audio track'] },
    ];

    for (const { key, required } of models) {
        it(`two reference videos of Seedance 2.5 on ${key}: « Not sent », with the notice, nothing to edit`, async () => {
            const { host, studio, use, send } = await mount([SEEDANCE, key]);
            await use(SEEDANCE);
            studio.prompt = 'Animate the character';
            studio.media = { reference_videos: [mp4('one.mp4'), mp4('two.mp4')] };
            await settle();

            await use(key);

            expect(zones(studio)).toEqual([]);
            expect(studio.referenceMovedNotices()).toEqual([]);
            expect(lines(host)).toContain('2 videos will not be sent with this model.');
            expect(lines(host).filter(text => /is used in|are used in|only the first/.test(text))).toEqual([]);
            expect(studio.missingRequiredInputs()).toEqual(required);
            // The send button reads canSubmit(): a paid edit or upscale cannot start without its video.
            expect(studio.canSubmit()).toBe(required.length === 0);
            expect((await send()).getAll('media_video[]')).toEqual([]);

            // Back on Seedance 2.5, both are reference videos again.
            await use(SEEDANCE);
            expect(zones(studio)).toEqual([{ key: 'media:reference_videos', sent: ['one.mp4', 'two.mp4'], held: [] }]);
        });
    }
});

describe('what the target zone does not take stays held', () => {
    it('sends no more than the key frames take: the others are marked « Not sent »', async () => {
        const { studio, use, send } = await mount([KLING_O1_REF, VEO_LITE]);
        await use(KLING_O1_REF);
        studio.media = { references: [1, 2, 3, 4].map(n => png(`r${n}.png`)) };
        await settle();

        // Veo 3.1 Lite takes a start and an end frame.
        await use(VEO_LITE);

        expect(zones(studio)).toEqual([{ key: 'frames', sent: ['r1.png', 'r2.png'], held: ['r3.png', 'r4.png'] }]);
        expect(studio.referenceZoneNotice(studio.framesSlot())).toBe('This model accepts 2 references: only the first 2 will be sent.');
        const body = await send();
        expect(names(body, 'frames[]')).toEqual(['r1.png', 'r2.png']);
    });

    it('a moved file never displaces one of the zone: it comes after', async () => {
        const { studio, use, send } = await mount([KLING_O1_REF, SEEDANCE]);
        await use(SEEDANCE);
        studio.frameItems = [1, 2, 3, 4, 5, 6, 7, 8, 9].map(n => ({ source: 'file', file: png(`own${n}.png`) }));
        studio.media = { references: [png('moved.png')] };
        await settle();

        // Nine of its own fill the key frames: the moved one is the one held.
        expect(zones(studio)[0].sent).toHaveLength(9);
        expect(zones(studio)[0].held).toEqual(['moved.png']);

        const body = await send();
        expect(names(body, 'frames[]')).toEqual([1, 2, 3, 4, 5, 6, 7, 8, 9].map(n => `own${n}.png`));
    });

    it('a file the target does not accept stays held, with the missing-zone notice', async () => {
        const { host, studio, use, send } = await mount([KLING_O1_REF, SEEDANCE]);
        await use(KLING_O1_REF);
        // Kling O1 takes avif, the key frames of Seedance 2.5 do not.
        studio.media = { references: [new File(['x'], 'a.avif', { type: 'image/avif' }), png('b.png')] };
        await settle();

        await use(SEEDANCE);

        expect(zones(studio)).toEqual([{ key: 'frames', sent: ['b.png'], held: [] }]);
        expect(lines(host)).toEqual(expect.arrayContaining([
            '1 image is used in “Images de référence”.',
            '1 image will not be sent with this model.',
        ]));
        expect(names(await send(), 'frames[]')).toEqual(['b.png']);
    });

    it('with no image zone at all (Topaz), the images stay held with the notice', async () => {
        const { host, studio, use, send } = await mount([SEEDANCE, TOPAZ]);
        await use(SEEDANCE);
        studio.frameItems = [{ source: 'file', file: png('a.png') }, { source: 'file', file: png('b.png') }];
        await use(TOPAZ);

        expect(zones(studio)).toEqual([]);
        expect(studio.referenceMovedNotices()).toEqual([]);
        expect(lines(host)).toContain('2 images will not be sent with this model.');
        const body = await send();
        expect(body.getAll('frames[]')).toEqual([]);
        expect(body.getAll('media_video[]')).toEqual([]);
    });

    it('a gif reference image never becomes the video to upscale, though Topaz takes a gif there', async () => {
        const { host, studio, use } = await mount([KLING_O1_REF, TOPAZ]);
        await use(KLING_O1_REF);
        studio.media = { references: [new File(['x'], 'loop.gif', { type: 'image/gif' })] };
        await settle();

        // Topaz's « Vidéo » lists video types first, then image/gif: a video zone, not an image one.
        await use(TOPAZ);

        expect(zones(studio)).toEqual([]);
        expect(studio.referencePlan()['media:video']).toBeUndefined();
        expect(studio.referenceMovedNotices()).toEqual([]);
        expect(lines(host)).toContain('1 image will not be sent with this model.');
        expect(studio.missingRequiredInputs()).toEqual(['Vidéo']);
    });

    it('a Library frame cannot move to a zone of files: it stays held, its files move (case of 18/11)', async () => {
        const { host, studio, use, send } = await mount([SEEDANCE, KLING4_EDIT]);
        await use(SEEDANCE);
        studio.frameItems = [
            { source: 'file', file: png('own.png') },
            { source: 'library', resource: { id: 'lib-1', title: 'Lib', output_file: { url: '/lib-1.png' } } },
        ];
        await settle();

        await use(KLING4_EDIT);

        // Kling 4.0 Edit: « Images de référence » takes files only.
        expect(zones(studio)).toEqual([{ key: 'media:references', sent: ['own.png'], held: [] }]);
        expect(lines(host)).toEqual(expect.arrayContaining([
            '1 image is used in “Images de référence”.',
            '1 image will not be sent with this model.',
        ]));
        const body = await send();
        expect(names(body, 'media_references[]')).toEqual(['own.png']);
        expect(body.getAll('frame_library_item_ids[]')).toEqual([]);

        await use(SEEDANCE);
        expect(studio.referencePlan().frames.sent.map(item => item.name)).toEqual(['own.png', 'Lib']);
    });
});

describe('in French', () => {
    it('says what moved, with the right agreement', async () => {
        globalThis.locale = { messages: JSON.parse(readFileSync(resolve(process.cwd(), 'resources/assets/locales/generated/fr-FR.json'), 'utf8')) };
        const { host, studio, use } = await mount([SEEDANCE, KLING4_EDIT]);
        await use(SEEDANCE);
        studio.media = { reference_videos: [mp4('one.mp4')] };
        studio.frameItems = [{ source: 'file', file: png('a.png') }, { source: 'file', file: png('b.png') }];
        await settle();

        await use(KLING4_EDIT);

        expect(lines(host)).toEqual(expect.arrayContaining([
            '2 images sont utilisées dans « Images de référence ».',
            '1 vidéo ne sera pas envoyée avec ce modèle.',
        ]));
        expect(lines(host)).not.toContain('1 vidéo est utilisée dans « Vidéo ».');
    });
});
