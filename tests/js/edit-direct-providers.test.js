// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';

// #701: « Edit » on the n-th image of a batch, through the real Image Studio
// mounted by the real Alpine. The image to edit leaves as that output, whether
// it goes as the image to edit (`source_image_file_id`) or, to a model that
// takes it as a reference, paired in `source_image_file_ids[]`.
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
import { imagineView } from '../../resources/assets/js/app/imagine.js';

const settle = () => new Promise(done => setTimeout(done, 0));
let started = false;

// The direct models as the registry declares them: no fal endpoint, the
// Edit workflow, their reference limit. And a model that only takes a
// reference (SD Ultra as PR #664 makes it).
const MODELS = [
    ['gpt-image-2', { images: { limit: 16 }, product: { workflows: ['image.create', 'image.edit'] } }],
    ['grok-imagine-image', { images: { limit: 5 }, product: { workflows: ['image.create', 'image.edit'] } }],
    ['luma/photon-1', { images: { limit: 1 }, product: { workflows: ['image.create', 'image.edit'] } }],
    ['reference-only', { images: { limit: 2 }, product: { workflows: ['image.create'] } }],
];

const BATCH = {
    id: 'gen-1',
    title: 'Lighthouse',
    state: 'completed',
    params: { prompt: 'a lighthouse' },
    output_files: [
        { id: 'file-1', url: '/gen-1-a.png' },
        { id: 'file-2', url: '/gen-1-b.png' },
    ],
};

async function mount() {
    if (!started) {
        window.Alpine = Alpine;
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
    document.body.appendChild(host);
    await settle();

    return Alpine.$data(host);
}

/** « Edit » on the second image of a batch made with `model`, as the thumbnails pick it. */
async function editSecondOutput(studio, model) {
    studio.preview = { ...BATCH, model, output_file: BATCH.output_files[1] };
    studio.actionEdit();
    studio.prompt = 'make it night';
    await settle();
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

afterEach(() => {
    document.body.innerHTML = '';
    storage.clear();
    vi.unstubAllGlobals();
    vi.stubGlobal('localStorage', localStorageStub);
});

describe('Image Studio: « Edit » with a model used directly (#701)', () => {
    for (const model of ['gpt-image-2', 'grok-imagine-image', 'luma/photon-1']) {
        it(`${model} keeps the Edit and is sent the chosen image of the batch to edit`, async () => {
            const studio = await mount();
            await editSecondOutput(studio, model);

            expect(studio.adapter.model.key).toBe(model);
            expect(studio.sendsSourceImage()).toBe(true);
            const body = await submit(studio);

            expect(body.get('source_image_id')).toBe('gen-1');
            expect(body.get('source_image_file_id')).toBe('file-2');
            expect(body.getAll('source_image_ids[]')).toEqual([]);
        });
    }

    it('a model that takes the image as a reference is sent that same output, paired with its id', async () => {
        const studio = await mount();
        await editSecondOutput(studio, 'gpt-image-2');
        studio.selectModel('reference-only');
        await settle();

        const body = await submit(studio);

        expect(body.get('source_image_id')).toBeNull();
        expect(body.getAll('source_image_ids[]')).toEqual(['gen-1']);
        expect(body.getAll('source_image_targets[]')).toEqual(['images']);
        expect(body.getAll('source_image_file_ids[]')).toEqual(['file-2']);
    });

    it('a library reference beside it keeps one file id per id, in order', async () => {
        const studio = await mount();
        await editSecondOutput(studio, 'gpt-image-2');
        studio.selectModel('reference-only');
        studio.libraryReferences = {
            images: [studio.createSourceImage({ id: 'lib-9', output_file: { id: 'file-9', url: '/lib-9.png' } }, 'images')],
        };
        await settle();

        const body = await submit(studio);

        expect(body.getAll('source_image_ids[]')).toEqual(['gen-1', 'lib-9']);
        expect(body.getAll('source_image_file_ids[]')).toEqual(['file-2', 'file-9']);
    });

    it('the project style logo beside it keeps the file ids paired, its own empty', async () => {
        const studio = await mount();
        Alpine.store('studioProject', { id: null, withStyle: true, style: { logo: 'logo-1' } });
        try {
            await editSecondOutput(studio, 'gpt-image-2');
            studio.selectModel('reference-only');
            await settle();

            const body = await submit(studio);

            expect(body.getAll('source_image_ids[]')).toEqual(['gen-1', 'logo-1']);
            expect(body.getAll('source_image_file_ids[]')).toEqual(['file-2', '']);
        } finally {
            Alpine.store('studioProject', { id: null, withStyle: false });
        }
    });
});
