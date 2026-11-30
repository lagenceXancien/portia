// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, describe, expect, it, vi } from 'vitest';

// #440, independent check: what the first tests left open, on a change of
// model (no tool any more, #689). The real Studio Video (and Image), mounted by
// the real Alpine on the real templates, with the real registry cards; only the
// network and the last model remembered are stubbed. The price figures are the
// ones StudioModels sends with a card.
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

const KLING_O1_REF = 'fal-ai/kling-video/o1/reference-to-video';
const SEEDANCE = 'bytedance/seedance-2.5';
const H3 = 'minimax/h3';
const H3MAX = 'minimax/h3-max';

const strip = twig => twig
    .replace(/\{#[\s\S]*?#\}/g, '')
    .replace(/\{\{\s*p?__\((?:'[^']*',\s*)?'([^']*)'\)(?:\|e\('js'\))?\s*\}\}/g, '$1')
    .replace(/\{%[\s\S]*?%\}/g, '');

/** The references part of the options panel, as the browser gets it. */
function markup() {
    let options = readFileSync(resolve(process.cwd(), 'resources/views/snippets/studio-options-fields.twig'), 'utf8');
    const from = '{% if references|default(false) %}';
    options = options.slice(options.indexOf(from) + from.length);
    options = options.slice(0, options.indexOf('{% endif %}'));

    return strip(options);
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
    host.innerHTML = markup();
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
    it('an image moved to the key frames of H3 Max costs what the same image loaded there costs', async () => {
        // H3 Max prices its key frames by their canvas once a reference leaves (CostCalculator::referenceExtra).
        const { studio, use } = await mount('video', [KLING_O1_REF, H3MAX]);
        await use(H3MAX);
        studio.media = { reference_videos: [mp4('clip.mp4')] };
        await settle();
        const clipAlone = studio.generationEstimate();
        studio.frameItems = [{ source: 'file', file: png('a.png') }];
        await settle();
        const loadedThere = studio.generationEstimate();
        expect(loadedThere).toBeGreaterThan(clipAlone);

        // The clip loaded on H3 Max, the image on Kling O1 Reference, then back to H3 Max.
        studio.frameItems = [];
        await use(KLING_O1_REF);
        studio.media = { ...studio.media, references: [png('a.png')] };
        await settle();
        await use(H3MAX);

        expect(studio.referencePlan().frames.sent.map(item => item.name)).toEqual(['a.png']);
        expect(studio.generationEstimate()).toBeCloseTo(loadedThere, 6);
    });
});

describe('the arrows reorder the frames loaded in the zone, never a moved one', () => {
    const arrows = host => [...host.querySelectorAll('[aria-label="Move back"]')];

    it('shows no arrow on a moved image, and the last own frame cannot go behind it', async () => {
        const { host, studio, use } = await mount('video', [KLING_O1_REF, SEEDANCE]);
        await use(KLING_O1_REF);
        studio.media = { references: [png('a.png'), png('b.png')] };
        await settle();
        await use(SEEDANCE);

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
    it('H3 refuses key frames beside references: a moved image counts as a key frame', async () => {
        const { studio, use } = await mount('video', [KLING_O1_REF, H3]);
        await use(H3);
        studio.media = { reference_videos: [mp4('clip.mp4')] };
        await use(KLING_O1_REF);
        studio.media = { ...studio.media, references: [png('a.png')] };
        await settle();
        await use(H3);

        expect(studio.frameItems).toEqual([]);
        expect(studio.referencePlan().frames.sent.map(item => item.name)).toEqual(['a.png']);
        expect(studio.referencePlan()['media:reference_videos'].sent.map(item => item.name)).toEqual(['clip.mp4']);
        expect(studio.referenceConflicts()).toContain('Use key frames or references, not both');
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
