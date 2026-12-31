// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, describe, expect, it, vi } from 'vitest';

// #701, owner's decision of 02/12: Luma Photon is back in « Edit ». Luma edits
// with `modify_image_ref`, the image to edit alone, and its adapter refuses any
// reference beside it. So, once Photon has an image to edit, the Image Studio
// holds the references « Not sent », says why, and does not send them; without
// an image to edit they go as usual. The real options panel (Twig) mounted by
// the real Alpine on the real Image Studio, with the request it sends.
//
// Cards: `luma/photon-1` as PR #675 makes it (references limit 4, in Create
// and Edit), not yet on this branch, as a test card; and the real Photon card
// of config/registry/base.json as it is on this branch (limit 1).
const toast = vi.hoisted(() => ({ show: vi.fn(), success: vi.fn(), error: vi.fn() }));
vi.mock('../../resources/assets/js/base/toast.js', () => ({ toast }));
vi.mock('../../resources/assets/js/base/toast', () => ({ toast }));
vi.mock('../../resources/assets/js/app/last-used.js', () => ({
    lastUsed: { getLastUsed: vi.fn(() => null), setLastUsed: vi.fn() },
}));

const storage = new Map();
const localStorageStub = {
    getItem: key => (storage.has(key) ? storage.get(key) : null),
    setItem: (key, value) => storage.set(key, String(value)),
    removeItem: key => storage.delete(key),
    clear: () => storage.clear(),
};
vi.stubGlobal('localStorage', localStorageStub);
URL.createObjectURL = vi.fn(file => `blob:${file.name}`);
URL.revokeObjectURL = vi.fn();
window.modal = { open: vi.fn(), close: vi.fn() };

import Alpine from 'alpinejs';
// The package's main entry is unbuilt source Node cannot resolve; the app gets the ESM build through Vite.
import Tooltip from '@ryangjchandler/alpine-tooltip/dist/module.esm.js';
import { imagineView } from '../../resources/assets/js/app/imagine.js';

const LUMA = 'This model edits the image without references: they are kept for another model.';
const LUMA_FR = 'Ce modèle modifie l’image sans les références : elles sont gardées pour un autre modèle.';

const EDIT = { workflows: ['image.create', 'image.edit'] };

/** The real Photon card of the registry. */
function registryCard(key) {
    const registry = JSON.parse(readFileSync(resolve(process.cwd(), 'config/registry/base.json'), 'utf8'));
    const card = findModel(registry, key);
    expect(card, key).toBeTruthy();
    // Four references in « Create »; « Edit » sends the image alone.
    expect(card.config.images.limit).toBe(4);

    return card.config;
}

function findModel(node, key) {
    if (Array.isArray(node)) {
        for (const child of node) {
            const found = findModel(child, key);
            if (found) return found;
        }
    } else if (node && typeof node === 'object') {
        if (node.type === 'image' && node.key === key && node.config) return node;
        for (const child of Object.values(node)) {
            const found = findModel(child, key);
            if (found) return found;
        }
    }

    return null;
}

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

const settle = () => new Promise(done => setTimeout(done, 0));
let started = false;

async function mount(models) {
    if (!started) {
        window.Alpine = Alpine;
        Alpine.store('studioProject', { id: null, withStyle: false });
        Alpine.plugin(Tooltip);
        imagineView();
        Alpine.start();
        started = true;
    }

    window.__services = [{
        key: 'svc',
        name: 'Svc',
        models: models.map(([key, config]) => ({ key, name: key, granted: true, type: 'image', config })),
    }];
    const host = document.createElement('div');
    host.setAttribute('x-data', 'imagine(null, window.__services, null, { embedded: true })');
    host.innerHTML = options();
    document.body.appendChild(host);
    await settle();

    return { host, studio: Alpine.$data(host) };
}

const BATCH = {
    id: 'gen-1',
    title: 'Lighthouse',
    state: 'completed',
    params: { prompt: 'a lighthouse' },
    output_files: [{ id: 'file-1', url: '/gen-1.png' }],
};

/** « Edit » on an image made with `model`, then references attached. */
async function edit(studio, model, files = []) {
    studio.preview = { ...BATCH, model, output_file: BATCH.output_files[0] };
    studio.actionEdit();
    studio.prompt = 'make it night';
    studio.images = files;
    await settle();
    expect(studio.adapter.model.key).toBe(model);
    expect(studio.sendsSourceImage()).toBe(true);
}

async function use(studio, model, files = []) {
    studio.selectModel(model);
    studio.prompt = 'a lighthouse';
    studio.images = files;
    await settle();
    expect(studio.adapter.model.key).toBe(model);
}

async function submit(studio) {
    const fetch = vi.fn(() => Promise.resolve(new Response(JSON.stringify({ message: 'stop' }), {
        status: 422,
        headers: { 'Content-Type': 'application/json' },
    })));
    vi.stubGlobal('fetch', fetch);
    await studio.submit();
    await settle();
    await settle();
    expect(fetch).toHaveBeenCalledTimes(1);

    return fetch.mock.calls[0][1].body;
}

const png = name => new File(['x'], name, { type: 'image/png' });
const names = (body, key) => body.getAll(key).map(file => file.name);

/** Each rendered « Not sent » mark, with the reason it gives a screen reader. */
const notSent = host => [...host.querySelectorAll('[role="note"]')]
    .filter(el => el.textContent.trim() === 'Not sent')
    .map(el => el.getAttribute('aria-label'));

/** The reason's tooltip on the thumbnail of `name`, or null when it is sent. */
const heldTooltip = (host, name) => host.querySelector(`img[src="blob:${name}"]`)
    .closest('div.w-28').querySelector(':scope > span')?.__x_tippy?.props.content ?? null;

/** The panel's sentence under a zone holding references back. */
const zoneNotices = host => [...host.querySelectorAll('p')].map(p => p.textContent.trim()).filter(Boolean);

afterEach(() => {
    document.body.innerHTML = '';
    storage.clear();
    delete globalThis.locale;
    vi.unstubAllGlobals();
    vi.stubGlobal('localStorage', localStorageStub);
    Alpine.store('studioProject', { id: null, withStyle: false });
});

describe('Image Studio: Luma Photon edits the image without references (#701)', () => {
    // Photon as PR #675 makes it: four references, in Create and Edit.
    const PHOTON = ['luma/photon-1', { images: { limit: 4 }, product: EDIT }];
    const GPT = ['gpt-image-2', { images: { limit: 16 }, product: EDIT }];

    it('with an image to edit, holds the references « Not sent », says why, and sends the image alone', async () => {
        const { host, studio } = await mount([PHOTON, GPT]);
        await edit(studio, 'luma/photon-1', [png('a.png'), png('b.png')]);

        const [slot] = studio.referenceSlots();
        expect(slot.items.map(item => [item.name, !!item.held])).toEqual([
            ['Lighthouse', false],
            ['a.png', true],
            ['b.png', true],
        ]);
        expect(notSent(host)).toEqual([LUMA, LUMA]);
        expect(heldTooltip(host, 'a.png')).toBe(LUMA);
        expect(heldTooltip(host, 'b.png')).toBe(LUMA);
        expect(zoneNotices(host)).toEqual([LUMA]);

        const body = await submit(studio);
        expect(body.get('source_image_id')).toBe('gen-1');
        expect(body.get('source_image_file_id')).toBe('file-1');
        expect(names(body, 'images[]')).toEqual([]);
        expect(body.getAll('source_image_ids[]')).toEqual([]);
    });

    it('holds a library reference too', async () => {
        const { host, studio } = await mount([PHOTON]);
        await edit(studio, 'luma/photon-1');
        studio.libraryReferences = {
            images: [studio.createSourceImage({ id: 'lib-9', title: 'Lib', output_file: { id: 'file-9', url: '/lib-9.png' } }, 'images')],
        };
        await settle();

        expect(notSent(host)).toEqual([LUMA]);
        const body = await submit(studio);
        expect(body.get('source_image_id')).toBe('gen-1');
        expect(body.getAll('source_image_ids[]')).toEqual([]);
    });

    it('does not add the project style logo beside the image to edit', async () => {
        const { studio } = await mount([PHOTON]);
        Alpine.store('studioProject', { id: null, withStyle: true, style: { logo: 'logo-1' } });
        await edit(studio, 'luma/photon-1');

        const body = await submit(studio);
        expect(body.get('source_image_id')).toBe('gen-1');
        expect(body.getAll('source_image_ids[]')).toEqual([]);
    });

    it('without an image to edit, the references and the logo go as usual', async () => {
        const { host, studio } = await mount([PHOTON]);
        Alpine.store('studioProject', { id: null, withStyle: true, style: { logo: 'logo-1' } });
        await use(studio, 'luma/photon-1', [png('a.png'), png('b.png')]);

        expect(notSent(host)).toEqual([]);
        expect(zoneNotices(host)).toEqual([]);
        const body = await submit(studio);
        expect(body.get('source_image_id')).toBeNull();
        expect(names(body, 'images[]')).toEqual(['a.png', 'b.png']);
        expect(body.getAll('source_image_ids[]')).toEqual(['logo-1']);
    });

    it('keeps them for another model: an edit model that takes references sends them', async () => {
        const { host, studio } = await mount([PHOTON, GPT]);
        await edit(studio, 'luma/photon-1', [png('a.png'), png('b.png')]);
        expect(notSent(host)).toEqual([LUMA, LUMA]);

        studio.selectModel('gpt-image-2');
        await settle();

        expect(notSent(host)).toEqual([]);
        const body = await submit(studio);
        expect(body.get('source_image_id')).toBe('gen-1');
        expect(names(body, 'images[]')).toEqual(['a.png', 'b.png']);
    });

    it('in French', async () => {
        globalThis.locale = { messages: JSON.parse(readFileSync(resolve(process.cwd(), 'resources/assets/locales/generated/fr-FR.json'), 'utf8')) };
        const { studio } = await mount([PHOTON]);
        await edit(studio, 'luma/photon-1', [png('a.png')]);

        const [slot] = studio.referenceSlots();
        expect(studio.referenceHeldReason(slot)).toBe(LUMA_FR);
        expect(studio.referenceZoneNotice(slot)).toBe(LUMA_FR);
    });

    // The rule is the `luma/` key prefix: it must name every image card of the
    // Luma provider, Photon Flash included, and no card of another provider.
    const imageCards = JSON.parse(readFileSync(resolve(process.cwd(), 'config/registry/base.json'), 'utf8'))
        .directory.flatMap(provider => (provider.models || [])
            .filter(model => model.type === 'image')
            .map(model => ({ provider: provider.key, key: model.key, config: model.config })));
    const lumaCards = imageCards.filter(card => card.provider === 'luma');

    it('the `luma/` prefix names the Luma image cards of the registry, and only those', () => {
        expect(lumaCards.map(card => card.key).sort()).toEqual(['luma/photon-1', 'luma/photon-flash-1']);
        expect(imageCards.filter(card => card.key.startsWith('luma/')).map(card => card.provider))
            .toEqual(lumaCards.map(() => 'luma'));
    });

    it.each(lumaCards.map(card => [card.key, card.config]))('the real %s card edits the image alone', async (key, config) => {
        const { host, studio } = await mount([[key, config]]);
        await edit(studio, key, [png('a.png')]);

        expect(notSent(host)).toEqual([LUMA]);
        const body = await submit(studio);
        expect(body.get('source_image_id')).toBe('gen-1');
        expect(names(body, 'images[]')).toEqual([]);
    });

    it('the real Photon card (four references in « Create ») gives the same reason and sends the image alone', async () => {
        const { host, studio } = await mount([['luma/photon-1', registryCard('luma/photon-1')]]);
        await edit(studio, 'luma/photon-1', [png('a.png')]);

        expect(notSent(host)).toEqual([LUMA]);
        const body = await submit(studio);
        expect(body.get('source_image_id')).toBe('gen-1');
        expect(names(body, 'images[]')).toEqual([]);
    });
});

describe('Image Studio: OpenAI and xAI count the image to edit in their limit (#701)', () => {
    // Their adapters count the image to edit among their images; the Studio
    // puts it first of the references zone, so it already sends one fewer.
    for (const [model, limit] of [['gpt-image-2', 16], ['grok-imagine-image', 5]]) {
        it(`${model}: the image to edit and ${limit - 1} references leave, the next is held`, async () => {
            const { host, studio } = await mount([[model, { images: { limit }, product: EDIT }]]);
            const files = Array.from({ length: limit }, (_, index) => png(`r${index + 1}.png`));
            await edit(studio, model, files);

            const reason = `This model accepts ${limit} references: this one will not be sent, it is kept for another model.`;
            expect(notSent(host)).toEqual([reason]);
            expect(heldTooltip(host, `r${limit}.png`)).toBe(reason);

            const body = await submit(studio);
            expect(body.get('source_image_id')).toBe('gen-1');
            expect(names(body, 'images[]')).toEqual(files.slice(0, limit - 1).map(file => file.name));
        });
    }
});
