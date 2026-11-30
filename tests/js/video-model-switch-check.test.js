// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, describe, expect, it, vi } from 'vitest';

// #440, independent check: what the first tests left open. The real Studio
// Video (and Image), mounted by the real Alpine on the real templates, with the
// real registry cards; only the network and the last model remembered are
// stubbed. The price figures are the ones StudioModels sends with a card.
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
import { imagineView } from '../../resources/assets/js/app/imagine.js';
import { videoView } from '../../resources/assets/js/app/video.js';

const registry = JSON.parse(readFileSync(resolve(process.cwd(), 'config/registry/base.json'), 'utf8'));
const cards = registry.directory.flatMap(service => service.models || []);
// As StudioModels sends a card: its base price and, for H3 Max, the price of 1,000 reference tokens.
const card = key => ({ ...cards.find(model => model.key === key), granted: true, estimation: 150, reference_rate: 22 });

const KLING = 'fal-ai/kling-video/o1/image-to-video';
const SEEDANCE = 'bytedance/seedance-2.5';
const H3 = 'minimax/h3';
const H3MAX = 'minimax/h3-max';

const strip = twig => twig
    .replace(/\{#[\s\S]*?#\}/g, '')
    .replace(/\{\{\s*p?__\((?:'[^']*',\s*)?'([^']*)'\)(?:\|e\('js'\))?\s*\}\}/g, '$1')
    .replace(/\{%[\s\S]*?%\}/g, '');

/** The references part of the options panel and the source strip of video.twig, as the browser gets them. */
function markup(withStrip = true) {
    let options = readFileSync(resolve(process.cwd(), 'resources/views/snippets/studio-options-fields.twig'), 'utf8');
    const from = '{% if references|default(false) %}';
    options = options.slice(options.indexOf(from) + from.length);
    options = options.slice(0, options.indexOf('{% endif %}'));

    let page = readFileSync(resolve(process.cwd(), 'resources/views/templates/app/video.twig'), 'utf8');
    page = page.slice(page.indexOf('<template x-if="sourceVideo || sourceAudio">'));
    page = page.slice(0, page.indexOf('{% include "/snippets/media-composer.twig"'));

    return `${withStrip ? `<div data-strip>${strip(page)}</div>` : ''}${strip(options)}`;
}

let started = false;
const settle = () => new Promise(done => setTimeout(done, 0));

async function mount(studioName, keys) {
    if (!started) {
        window.Alpine = Alpine;
        Alpine.plugin(Tooltip);
        Alpine.store('studioProject', studioProjectStore());
        imagineView();
        videoView();
        Alpine.start();
        started = true;
    }

    window.__services = [{ key: 'fal', name: 'Fal', models: keys.map(card) }];
    const host = document.createElement('div');
    host.setAttribute('x-data', `${studioName}(null, window.__services, null, {})`);
    host.innerHTML = markup(studioName === 'video');
    document.body.appendChild(host);
    await settle();

    const studio = Alpine.$data(host);
    studio.postBatch = vi.fn(() => new Promise(() => {}));
    studio.rememberModel = vi.fn();

    const use = async (workflow, key) => {
        studio.selectWorkflow(workflow);
        studio.selectModel(key, { keepWorkflow: true });
        await settle();
        expect(studio.workflow).toBe(workflow);
        expect(studio.adapter.model.key).toBe(key);
    };

    return { host, studio, use };
}

const png = name => new File(['x'], name, { type: 'image/png' });
const mp4 = name => new File(['x'], name, { type: 'video/mp4' });

afterEach(() => {
    document.body.innerHTML = '';
    storage.clear();
    vi.restoreAllMocks();
});

describe('the price counts what moved, as the server reserves it', () => {
    it('a clip moved to the reference videos of H3 Max costs what the same clip loaded there costs', async () => {
        const { studio, use } = await mount('video', [KLING, H3MAX]);
        await use('video.create', H3MAX);
        const alone = studio.generationEstimate();
        studio.media = { reference_videos: [mp4('clip.mp4')] };
        await settle();
        const loadedThere = studio.generationEstimate();
        // CostCalculator::referenceExtra: a clip, unchosen, is 15 s at 6,451.2 tokens, past the 4,096 included.
        expect(loadedThere).toBeCloseTo(alone + (15 * 6451.2 - 4096) / 1000 * 22, 6);

        studio.media = {};
        await use('video.edit', KLING);
        studio.media = { video: [mp4('clip.mp4')] };
        await settle();
        await use('video.create', H3MAX);

        expect(studio.referencePlan()['media:reference_videos'].sent.map(item => item.name)).toEqual(['clip.mp4']);
        expect(studio.generationEstimate()).toBeCloseTo(loadedThere, 6);
    });
});

describe('the arrows reorder the frames loaded in the zone, never a moved one', () => {
    const arrows = host => [...host.querySelectorAll('[aria-label="Move back"]')];

    it('shows no arrow on a moved image, and the last own frame cannot go behind it', async () => {
        const { host, studio, use } = await mount('video', [KLING, SEEDANCE]);
        await use('video.edit', KLING);
        studio.media = { references_v2v: [png('a.png'), png('b.png')] };
        await settle();
        await use('video.create', SEEDANCE);

        // Only moved images: nothing to reorder, no dead control.
        expect(studio.framesSlot().items.map(item => item.name)).toEqual(['a.png', 'b.png']);
        expect(arrows(host)).toEqual([]);

        studio.frameItems = [{ source: 'file', file: png('own1.png') }, { source: 'file', file: png('own2.png') }];
        await settle();
        expect(studio.framesSlot().items.map(item => item.name)).toEqual(['own1.png', 'own2.png', 'a.png', 'b.png']);

        // One pair of arrows per own frame; the second own frame is the last one they can reach.
        expect(arrows(host).map(button => button.disabled)).toEqual([false, true]);
        arrows(host)[0].click();
        await settle();
        expect(studio.framesSlot().items.map(item => item.name)).toEqual(['own2.png', 'own1.png', 'a.png', 'b.png']);
    });
});

describe('what the request may carry is checked on what is sent', () => {
    it('H3 refuses key frames beside references: moved ones count on both sides', async () => {
        const { studio, use } = await mount('video', [KLING, H3]);
        await use('video.edit', KLING);
        studio.media = { video: [mp4('clip.mp4')], references_v2v: [png('a.png')] };
        await settle();
        await use('video.create', H3);

        expect(studio.referencePlan().frames.sent.map(item => item.name)).toEqual(['a.png']);
        expect(studio.referencePlan()['media:reference_videos'].sent.map(item => item.name)).toEqual(['clip.mp4']);
        expect(studio.referenceConflicts()).toContain('Use key frames or references, not both');
    });
});

describe('the video of the Library, moved to a reference video', () => {
    const source = { id: 'vid-1', url: 'https://cdn.test/v.mp4', title: 'Library clip', origin: 'library' };

    it('is not greyed above the composer while it is sent, and greyed when it is not', async () => {
        const { host, studio, use } = await mount('video', [KLING, SEEDANCE]);
        await use('video.edit', KLING);
        studio.sourceVideo = source;
        await settle();
        const row = () => host.querySelector('[data-strip] .ti-video').parentElement;
        expect(row().classList.contains('opacity-50')).toBe(false);

        await use('video.create', SEEDANCE);
        expect(row().textContent).toContain('Library clip');
        expect(row().classList.contains('opacity-50')).toBe(false);

        // Kling O1 Pro's Créer has no video zone: kept, not sent.
        await use('video.create', KLING);
        expect(row().classList.contains('opacity-50')).toBe(true);
    });

    it('removed from the reference videos, it is gone and nothing else changes', async () => {
        const { studio, use } = await mount('video', [KLING, SEEDANCE]);
        await use('video.edit', KLING);
        studio.sourceVideo = source;
        studio.media = { references_v2v: [png('a.png')] };
        await use('video.create', SEEDANCE);

        const slot = studio.referenceSlots().find(item => item.key === 'media:reference_videos');
        studio.removeReferenceItem(slot, slot.items[0]);
        await settle();

        expect(studio.sourceVideo).toBeNull();
        expect(Object.keys(studio.media)).toEqual(['references_v2v']);
        expect(studio.media.references_v2v.map(file => file.name)).toEqual(['a.png']);
    });
});

describe('the video of the Library and a zone priced per reference', () => {
    const source = { id: 'vid-1', url: 'https://cdn.test/v.mp4', title: 'Library clip', origin: 'library' };
    const send = async (studio) => {
        studio.isProcessing = false;
        await studio.submit();

        return studio.postBatch.mock.calls.at(-1)[1];
    };
    const lines = host => [...host.querySelectorAll('p')].map(p => p.textContent.trim()).filter(Boolean);

    it('stays held with H3 Max: not sent, not priced, and the missing-zone notice says so', async () => {
        const { host, studio, use } = await mount('video', [KLING, H3MAX]);
        await use('video.create', H3MAX);
        const alone = studio.generationEstimate();

        await use('video.edit', KLING);
        studio.sourceVideo = source;
        await use('video.create', H3MAX);

        expect(studio.referencePlan()['media:reference_videos']).toBeUndefined();
        expect(studio.sourceVideoSent()).toBe(false);
        expect(studio.referenceMovedNotices()).toEqual([]);
        expect(lines(host)).toContain('1 video will not be sent with this model.');
        expect(studio.generationEstimate()).toBeCloseTo(alone, 6);

        const body = await send(studio);
        expect(body.get('source_video_id')).toBeNull();
        expect(body.get('source_video_target')).toBeNull();
        expect(body.getAll('media_reference_videos[]')).toEqual([]);

        // Back in « Modifier », it is the video to edit again.
        await use('video.edit', KLING);
        expect(lines(host)).not.toContain('1 video will not be sent with this model.');
        expect((await send(studio)).get('source_video_target')).toBe('media:video');
    });

    it('still moves to Seedance 2.5, whose reference videos are not priced per reference', async () => {
        const { host, studio, use } = await mount('video', [KLING, SEEDANCE]);
        await use('video.edit', KLING);
        studio.sourceVideo = source;
        await use('video.create', SEEDANCE);

        expect(lines(host)).toContain('1 video is used in “Vidéos de référence”.');
        expect(lines(host)).not.toContain('1 video will not be sent with this model.');
        const body = await send(studio);
        expect(body.get('source_video_id')).toBe('vid-1');
        expect(body.get('source_video_target')).toBe('media:reference_videos');
    });

    it('an uploaded clip still moves to H3 Max, sent and priced', async () => {
        const { studio, use } = await mount('video', [KLING, H3MAX]);
        await use('video.create', H3MAX);
        const alone = studio.generationEstimate();
        await use('video.edit', KLING);
        studio.media = { video: [mp4('clip.mp4')] };
        await use('video.create', H3MAX);

        expect(studio.generationEstimate()).toBeGreaterThan(alone);
        const body = await send(studio);
        expect(body.getAll('media_reference_videos[]').map(file => file.name)).toEqual(['clip.mp4']);
    });
});

describe('Image Studio', () => {
    it('renders the options panel with no moved-file sentence and no expression error', async () => {
        const warn = vi.spyOn(console, 'warn');
        const { host, studio } = await mount('imagine', ['fal-ai/flux-pro/kontext']);

        expect(studio.referenceMovedNotices()).toEqual([]);
        expect([...host.querySelectorAll('p')].map(p => p.textContent.trim()).filter(text => /used in/.test(text))).toEqual([]);
        expect(warn.mock.calls.filter(call => String(call[0]).includes('referenceMovedNotices'))).toEqual([]);
    });
});
