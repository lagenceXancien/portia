// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, describe, expect, it, vi } from 'vitest';

// #440 (recette 02/11, feedback 5): references loaded in a tool whose zones
// the next tool does not have used to stay in memory, out of sight. Here the
// real Studio Video, mounted by the real Alpine with the real cards of Kling
// O1 Pro and Seedance 2.5, goes from « Modifier » to « Créer » and back: the
// files follow to a zone of the same kind, the prompt stays, and each file
// is back in its own zone with the first tool. Only the network and the last
// model remembered are stubbed.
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

const KLING = 'fal-ai/kling-video/o1/image-to-video';
const SEEDANCE = 'bytedance/seedance-2.5';
const KLING4_EDIT = 'kling/v4/video-to-video/edit';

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

async function mount(keys = [KLING, SEEDANCE]) {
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

    /** The tool then the model, as the tool menu and the model picker do it. */
    const use = async (workflow, key) => {
        studio.selectWorkflow(workflow);
        studio.selectModel(key, { keepWorkflow: true });
        await settle();
        expect(studio.workflow).toBe(workflow);
        expect(studio.adapter.model.key).toBe(key);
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

/** A zone as shown: its label, its files, the ones marked « Not sent ». */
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

describe('Modifier with Kling O1 Pro, then Créer with Seedance 2.5, then back (feedback 5)', () => {
    async function editWithKling() {
        const bench = await mount();
        await bench.use('video.edit', KLING);
        bench.studio.prompt = 'Make the sky stormy';
        bench.studio.media = { video: [mp4('clip.mp4')], references_v2v: [png('a.png'), png('b.png')] };
        await settle();

        return bench;
    }

    it('shows the video and the 2 images in Créer, and sends them', async () => {
        const { host, studio, use, send } = await editWithKling();
        expect(zones(studio)).toEqual([
            { key: 'media:video', sent: ['clip.mp4'], held: [] },
            { key: 'media:references_v2v', sent: ['a.png', 'b.png'], held: [] },
        ]);

        await use('video.create', SEEDANCE);

        // The images are key frames, the video a reference video: all visible, none held.
        expect(zones(studio)).toEqual([
            { key: 'frames', sent: ['a.png', 'b.png'], held: [] },
            { key: 'media:reference_videos', sent: ['clip.mp4'], held: [] },
        ]);
        expect(lines(host)).toEqual(expect.arrayContaining([
            '2 images are used in “Images de référence”.',
            '1 video is used in “Vidéos de référence”.',
        ]));
        // Nothing is left to say it stays home.
        expect(lines(host).filter(text => /will not be sent|kept for another/.test(text))).toEqual([]);

        const body = await send();
        expect(names(body, 'frames[]')).toEqual(['a.png', 'b.png']);
        expect(names(body, 'media_reference_videos[]')).toEqual(['clip.mp4']);
        expect(body.getAll('media_video[]')).toEqual([]);
        expect(body.get('prompt')).toBe('Make the sky stormy');
        expect(body.get('model')).toBe(SEEDANCE);
    });

    it('puts every file back in its own zone with Modifier, and sends them as before', async () => {
        const { host, studio, use, send } = await editWithKling();
        const before = await send();

        await use('video.create', SEEDANCE);
        await use('video.edit', KLING);

        expect(zones(studio)).toEqual([
            { key: 'media:video', sent: ['clip.mp4'], held: [] },
            { key: 'media:references_v2v', sent: ['a.png', 'b.png'], held: [] },
        ]);
        // Memory never moved: the home of each file is the zone it was loaded in.
        expect(studio.media.video.map(file => file.name)).toEqual(['clip.mp4']);
        expect(studio.media.references_v2v.map(file => file.name)).toEqual(['a.png', 'b.png']);
        expect(studio.frameItems).toEqual([]);
        expect(lines(host).filter(text => /is used in|are used in/.test(text))).toEqual([]);

        const after = await send();
        expect(names(after, 'media_video[]')).toEqual(names(before, 'media_video[]'));
        expect(names(after, 'media_references_v2v[]')).toEqual(['a.png', 'b.png']);
        expect(after.getAll('frames[]')).toEqual([]);
        expect(after.get('prompt')).toBe('Make the sky stormy');
    });

    it('keeps the prompt along the whole path', async () => {
        const { studio, use } = await editWithKling();

        await use('video.create', SEEDANCE);
        expect(studio.prompt).toBe('Make the sky stormy');
        await use('video.edit', KLING);
        expect(studio.prompt).toBe('Make the sky stormy');
        await use('video.reference', SEEDANCE);
        expect(studio.prompt).toBe('Make the sky stormy');
    });

    it('removes a moved file from the zone it was loaded in', async () => {
        const { studio, use } = await editWithKling();
        await use('video.create', SEEDANCE);

        const [videoSlot] = studio.referenceSlots().filter(slot => slot.key === 'media:reference_videos');
        studio.removeReferenceItem(videoSlot, videoSlot.items[0]);
        const framesSlot = studio.framesSlot();
        studio.removeReferenceItem(framesSlot, framesSlot.items[0]);
        await settle();

        expect(studio.media.video).toEqual([]);
        expect(studio.media.references_v2v.map(file => file.name)).toEqual(['b.png']);
    });

    it('counts the moved images for a tool that requires key frames', async () => {
        const { studio, use } = await editWithKling();
        await use('video.create', KLING);

        // Kling O1 Pro's Créer asks for key frames, which the Modifier images fill.
        expect(studio.missingRequiredInputs()).toEqual([]);
        expect(studio.canSubmit()).toBe(true);
    });
});

describe('what the target zone does not take stays held', () => {
    it('sends no more than the key frames take: the others are marked « Not sent »', async () => {
        const { studio, use, send } = await mount();
        await use('video.edit', KLING);
        studio.media = { references_v2v: [1, 2, 3, 4].map(n => png(`r${n}.png`)) };
        await settle();

        // Kling O1 Pro's Créer takes a start and an end frame.
        await use('video.create', KLING);

        expect(zones(studio)).toEqual([{ key: 'frames', sent: ['r1.png', 'r2.png'], held: ['r3.png', 'r4.png'] }]);
        expect(studio.referenceZoneNotice(studio.framesSlot())).toBe('This model accepts 2 references: only the first 2 will be sent.');
        const body = await send();
        expect(names(body, 'frames[]')).toEqual(['r1.png', 'r2.png']);
    });

    it('a moved file never displaces one of the zone: it comes after', async () => {
        const { studio, use, send } = await mount();
        await use('video.create', SEEDANCE);
        studio.frameItems = [1, 2, 3, 4, 5, 6, 7, 8, 9].map(n => ({ source: 'file', file: png(`own${n}.png`) }));
        studio.media = { references_v2v: [png('moved.png')] };
        await settle();

        // Nine of its own fill the key frames: the moved one is the one held.
        expect(zones(studio)[0].sent).toHaveLength(9);
        expect(zones(studio)[0].held).toEqual(['moved.png']);

        const body = await send();

        expect(names(body, 'frames[]')).toEqual([1, 2, 3, 4, 5, 6, 7, 8, 9].map(n => `own${n}.png`));
        expect(studio.referencePlan().frames.held.map(item => item.name)).toEqual(['moved.png']);
    });

    it('a file the target does not accept stays held, with the missing-zone notice', async () => {
        const { host, studio, use, send } = await mount();
        await use('video.edit', KLING);
        // Kling takes avif, Seedance 2.5 key frames do not; a webm is no reference video there either.
        studio.media = {
            video: [new File(['x'], 'clip.webm', { type: 'video/webm' })],
            references_v2v: [new File(['x'], 'a.avif', { type: 'image/avif' }), png('b.png')],
        };
        await settle();

        await use('video.create', SEEDANCE);

        expect(zones(studio)).toEqual([{ key: 'frames', sent: ['b.png'], held: [] }]);
        expect(lines(host)).toEqual(expect.arrayContaining([
            '1 image is used in “Images de référence”.',
            '1 image will not be sent with this model.',
            '1 video will not be sent with this model.',
        ]));
        const body = await send();
        expect(names(body, 'frames[]')).toEqual(['b.png']);
        expect(body.getAll('media_reference_videos[]')).toEqual([]);
    });

    it('a Library frame cannot move to a zone of files: it stays held, its files move', async () => {
        const { host, studio, use, send } = await mount([SEEDANCE, KLING4_EDIT]);
        await use('video.create', SEEDANCE);
        studio.frameItems = [
            { source: 'file', file: png('own.png') },
            { source: 'library', resource: { id: 'lib-1', title: 'Lib', output_file: { url: '/lib-1.png' } } },
        ];
        await settle();

        await use('video.edit', KLING4_EDIT);

        // Kling 4.0 Retouche vidéo: « Images de référence » takes files only.
        expect(zones(studio)).toEqual([{ key: 'media:references', sent: ['own.png'], held: [] }]);
        expect(lines(host)).toEqual(expect.arrayContaining([
            '1 image is used in “Images de référence”.',
            '1 image will not be sent with this model.',
        ]));
        const body = await send();
        expect(names(body, 'media_references[]')).toEqual(['own.png']);
        expect(body.getAll('frame_library_item_ids[]')).toEqual([]);

        await use('video.create', SEEDANCE);
        expect(studio.referencePlan().frames.sent.map(item => item.name)).toEqual(['own.png', 'Lib']);
    });
});

describe('the other way: reference videos to the video to edit', () => {
    it('the first reference video is the video to edit, the others are held', async () => {
        const { studio, use, send } = await mount();
        await use('video.create', SEEDANCE);
        studio.media = { reference_videos: [mp4('one.mp4'), mp4('two.mp4')] };
        studio.frameItems = [{ source: 'file', file: png('a.png') }];
        await settle();

        await use('video.edit', KLING);

        expect(zones(studio)).toEqual([{ key: 'media:video', sent: ['one.mp4'], held: ['two.mp4'] }, { key: 'media:references_v2v', sent: ['a.png'], held: [] }]);
        const body = await send();
        expect(names(body, 'media_video[]')).toEqual(['one.mp4']);
        expect(names(body, 'media_references_v2v[]')).toEqual(['a.png']);

        // Kling's Modifier needs its video: the moved one is enough.
        expect(studio.missingRequiredInputs()).toEqual([]);
    });
});

describe('a video of the Library that an edit worked on', () => {
    const source = { id: 'vid-1', url: 'https://cdn.test/v.mp4', title: 'Library clip', origin: 'library' };

    it('leaves by id, aimed at the reference videos of Créer, and is back as the video to edit', async () => {
        const { studio, use, send } = await mount();
        await use('video.edit', KLING);
        studio.sourceVideo = source;
        studio.prompt = 'Keep it';
        await settle();

        await use('video.create', SEEDANCE);

        expect(zones(studio)).toEqual([{ key: 'media:reference_videos', sent: ['Library clip'], held: [] }]);
        expect(studio.sourceVideoSent()).toBe(true);
        let body = await send();
        expect(body.get('source_video_id')).toBe('vid-1');
        expect(body.get('source_video_target')).toBe('media:reference_videos');
        expect(body.get('prompt')).toBe('Keep it');

        await use('video.edit', KLING);
        body = await send();
        expect(body.get('source_video_id')).toBe('vid-1');
        expect(body.get('source_video_target')).toBe('media:video');
        expect(studio.sourceVideo).toEqual(source);
    });

    it('stays where it is, not sent, with a tool that has no video zone', async () => {
        const { studio, use, send } = await mount();
        await use('video.edit', KLING);
        studio.sourceVideo = source;

        await use('video.create', KLING);

        expect(studio.sourceVideoSent()).toBe(false);
        const body = await send();
        expect(body.get('source_video_id')).toBeNull();
    });
});

describe('in French', () => {
    it('says what moved, with the right agreement', async () => {
        globalThis.locale = { messages: JSON.parse(readFileSync(resolve(process.cwd(), 'resources/assets/locales/generated/fr-FR.json'), 'utf8')) };
        const { host, studio, use } = await mount();
        await use('video.edit', KLING);
        studio.media = { video: [mp4('clip.mp4')], references_v2v: [png('a.png'), png('b.png')] };
        await settle();

        await use('video.create', SEEDANCE);

        expect(lines(host)).toEqual(expect.arrayContaining([
            '2 images sont utilisées dans « Images de référence ».',
            '1 vidéo est utilisée dans « Vidéos de référence ».',
        ]));
    });
});
