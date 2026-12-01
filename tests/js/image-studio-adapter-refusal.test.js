// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

// #697: the real Image Studio, mounted by the real Alpine, posting through the
// real api.js. An adapter's refusal (422) must reach the person as its reason;
// after « Edit », a model that cannot edit must not be sent the image as one
// to edit: it gets it as a reference when it takes one, or not at all, and
// the prompt field says so.
const toast = vi.hoisted(() => ({ show: vi.fn(), success: vi.fn(), error: vi.fn() }));
vi.mock('../../resources/assets/js/base/toast.js', () => ({ toast }));
vi.mock('../../resources/assets/js/base/toast', () => ({ toast }));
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
window.modal = { open: vi.fn(), close: vi.fn() };

import Alpine from 'alpinejs';
import { imagineView } from '../../resources/assets/js/app/imagine.js';

const settle = () => new Promise(done => setTimeout(done, 0));
let started = false;

// A fal edit card, SD Ultra as main has it (no reference zone), and SD Ultra
// as PR #664 makes it (one reference image, Create only).
const MODELS = [
    ['fal-ai/edit', { endpoint: 'fal-ai/edit', images: { limit: 2 } }],
    ['sd-ultra', { product: { workflows: ['image.create'] } }],
    ['sd-ultra-664', { images: { limit: 1 }, product: { workflows: ['image.create'] } }],
    // A fal Create card: the fal adapter reads `source_image_id` on any card.
    ['fal-ai/create', { endpoint: 'fal-ai/create', images: { limit: 1 }, product: { workflows: ['image.create'] } }],
];

async function mount() {
    if (!started) {
        window.Alpine = Alpine;
        // The page registers it; without it the studio's watcher throws.
        Alpine.store('studioProject', { id: null, withStyle: false });
        imagineView();
        Alpine.start();
        started = true;
    }

    window.__services = [{
        key: 'svc',
        name: 'Svc',
        models: MODELS.map(([key, config]) => ({ key, name: key, granted: true, type: 'image', config })),
    }];
    const host = document.createElement('div');
    host.setAttribute('x-data', 'imagine(null, window.__services, null, { embedded: true })');
    host.innerHTML = '<textarea :placeholder="promptPlaceholder()"></textarea>';
    document.body.appendChild(host);
    await settle();

    const studio = Alpine.$data(host);
    const placeholder = () => host.querySelector('textarea').getAttribute('placeholder');

    return { studio, placeholder };
}

/** After « Edit » on a generated image, then a switch to `key`. */
async function editThenUse(studio, key) {
    studio.selectModel('fal-ai/edit');
    studio.sourceImage = studio.createSourceImage({
        id: 'gen-1',
        title: 'Lighthouse',
        output_file: { id: 'file-1', url: '/gen-1.png' },
    });
    studio.selectModel(key);
    studio.prompt = 'a lighthouse at dawn';
    await settle();
    expect(studio.adapter.model.key).toBe(key);
}

function jsonResponse(status, body) {
    return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

/** Submit and return the FormData that left. */
async function submit(studio, response) {
    const fetch = vi.fn(() => Promise.resolve(response));
    vi.stubGlobal('fetch', fetch);
    await studio.submit();
    await settle();
    await settle();
    expect(fetch).toHaveBeenCalledTimes(1);
    const [url, init] = fetch.mock.calls[0];
    expect(String(url)).toContain('/ai/images');

    return init.body;
}

beforeEach(() => {
    toast.error.mockClear();
    toast.show.mockClear();
});

afterEach(() => {
    document.body.innerHTML = '';
    storage.clear();
    delete globalThis.locale;
    vi.unstubAllGlobals();
    vi.stubGlobal('localStorage', {
        getItem: key => (storage.has(key) ? storage.get(key) : null),
        setItem: (key, value) => storage.set(key, String(value)),
        removeItem: key => storage.delete(key),
        clear: () => storage.clear(),
    });
});

describe('Image Studio: an adapter refusal', () => {
    it('shows the reason the API gives with its 422', async () => {
        const { studio } = await mount();
        studio.selectModel('fal-ai/edit');
        studio.prompt = 'a cat';
        await settle();

        await submit(studio, jsonResponse(422, {
            code: 'model_input_refused',
            message: 'This model accepts at most 5 reference images.',
        }));

        expect(toast.error).toHaveBeenCalledWith('This model accepts at most 5 reference images.');
        expect(studio.isProcessing).toBe(false);
    });
});

describe('Image Studio: « Edit », then a model that cannot edit', () => {
    it('an edit model still gets the image to edit, by id', async () => {
        const { studio, placeholder } = await mount();
        await editThenUse(studio, 'fal-ai/edit');

        expect(placeholder()).toBe('Describe the change to make to this image');
        const body = await submit(studio, jsonResponse(422, { message: 'stop' }));

        expect(body.get('source_image_id')).toBe('gen-1');
        expect(body.getAll('source_image_ids[]')).toEqual([]);
    });

    it('a fal card outside the Edit workflow still gets it by id, as before', async () => {
        const { studio } = await mount();
        await editThenUse(studio, 'fal-ai/create');

        const body = await submit(studio, jsonResponse(422, { message: 'stop' }));

        expect(body.get('source_image_id')).toBe('gen-1');
        expect(body.getAll('source_image_ids[]')).toEqual([]);
    });

    it('a model without a reference zone is not sent the image, and the field says so', async () => {
        const { studio, placeholder } = await mount();
        await editThenUse(studio, 'sd-ultra');

        expect(placeholder()).toBe('This model can’t edit an image: yours won’t be sent. Describe the image to create');
        const body = await submit(studio, jsonResponse(422, { message: 'stop' }));

        expect(body.get('source_image_id')).toBeNull();
        expect(body.getAll('source_image_ids[]')).toEqual([]);
        // Kept: back on an edit model, it is the image to edit again.
        expect(studio.sourceImage?.id).toBe('gen-1');
    });

    it('a model that takes a reference gets the image as one, shown in its zone', async () => {
        const { studio, placeholder } = await mount();
        await editThenUse(studio, 'sd-ultra-664');

        const zone = studio.referenceSlots().find(slot => slot.key === 'images');
        expect(zone.items.map(item => [item.id, !!item.held])).toEqual([['gen-1', false]]);
        expect(placeholder()).toBe('Describe the image to create');

        const body = await submit(studio, jsonResponse(422, { message: 'stop' }));

        expect(body.get('source_image_id')).toBeNull();
        expect(body.getAll('source_image_ids[]')).toEqual(['gen-1']);
        expect(body.getAll('source_image_targets[]')).toEqual(['images']);
    });

    it('says it in French', async () => {
        globalThis.locale = {
            messages: JSON.parse(readFileSync(resolve(process.cwd(), 'resources/assets/locales/generated/fr-FR.json'), 'utf8')),
        };
        const { studio, placeholder } = await mount();
        await editThenUse(studio, 'sd-ultra');

        expect(placeholder()).toBe('Ce modèle ne sait pas modifier une image : la vôtre ne sera pas envoyée. Décrivez l’image à créer');
    });
});
