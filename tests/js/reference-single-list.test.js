// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, describe, expect, it, vi } from 'vitest';

// #447, Image Studio: the references of a zone are one list, Library picks and
// files mixed, in the order they were added. The cards above the prompt and the
// options pane show that order, a replaced reference keeps its place, and the
// request says the order to the server (`reference_order[]`).
//
// The real Twig (cards inside the composer's box, the zones' file fields, the
// options pane) mounted by the real Alpine on the real Image Studio. Files are
// let go on the box, picked in the file field or dropped on a card; Library
// picks go through the pane's « Library » tile and the picker's own functions.
// The request is read where it leaves the page: the api module.
//
// The cases of tests/Fixtures/image-reference-order-cases.json are shared with
// ImageReferenceOrderClientContractTest.php, which gives the same request to
// the real ImagesApi and checks what the model gets.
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
// One address per file, so two files of the same name are told apart.
const addresses = new WeakMap();
let addressCount = 0;
URL.createObjectURL = vi.fn(file => {
    if (!addresses.has(file)) {
        addresses.set(file, `blob:${file.name}#${++addressCount}`);
    }

    return addresses.get(file);
});
URL.revokeObjectURL = vi.fn();

import Alpine from 'alpinejs';
import Tooltip from '@ryangjchandler/alpine-tooltip/dist/module.esm.js';
import api from '../../resources/assets/js/app/api.js';
import { imagineView } from '../../resources/assets/js/app/imagine.js';
import { studioProjectStore } from '../../resources/assets/js/app/studio-project.js';

const read = file => readFileSync(resolve(process.cwd(), file), 'utf8');
const twig = source => source
    .replace(/\{#[\s\S]*?#\}/g, '')
    .replace(/\{\{\s*p?__\((?:'[^']*',\s*)?'([^']*)'\)(?:\|e\('js'\))?\s*\}\}/g, '$1')
    .replace(/\{%[\s\S]*?%\}/g, '');

function between(source, from, to, keepEnds = false) {
    const start = source.indexOf(from);
    const end = source.indexOf(to, start + from.length);
    if (start < 0 || end < 0) {
        throw new Error(`The page no longer has « ${from} »: update this test.`);
    }

    return keepEnds ? source.slice(start, end + to.length) : source.slice(start + from.length, end);
}

/** The page's three places for references: the box with its cards, the file fields, the options pane. */
function pageHtml() {
    const box = read('resources/views/snippets/media-composer.twig')
        .match(/\{% if attachments\|default\(false\) %\}((?:\s+@[a-z.]+(?:="[^"]*")?)+)\{% endif %\}>/);
    if (!box || !box[1].includes('dropOnReferences($event)')) {
        throw new Error('The composer box no longer takes dropped files: update this test.');
    }

    const cards = twig(read('resources/views/snippets/composer-reference-cards.twig'));
    const fields = between(
        twig(read('resources/views/snippets/composer-attachments.twig')),
        '<template x-for="slot in referenceSlots()"',
        '</template>',
        true,
    );
    const pane = twig(between(
        read('resources/views/snippets/studio-options-fields.twig'),
        '{% if references|default(false) %}',
        '{% endif %}',
    ));

    return `<div data-composer-box${box[1]}>${cards}</div><div data-fields>${fields}</div><div data-pane>${pane}</div>`;
}

/** One image model, with the zones and the limits of the case. An endpoint: the Library can feed it. */
function catalog(limits) {
    const config = { endpoint: 'provider/model' };

    for (const [zone, limit] of Object.entries(limits)) {
        if (zone === 'images') {
            config.images = { limit };
        } else {
            config.media_inputs = [...(config.media_inputs || []), { key: zone.slice('media:'.length), label: zone, limit }];
        }
    }

    return [{ key: 'svc', name: 'Svc', models: [{ key: 'image/a', name: 'A', granted: true, config }] }];
}

const realFetch = globalThis.fetch;
let started = false;
const settle = (ms = 0) => new Promise(done => setTimeout(done, ms));

async function mount(limits) {
    if (!started) {
        window.Alpine = Alpine;
        Alpine.store('studioProject', studioProjectStore());
        Alpine.plugin(Tooltip);
        imagineView();
        Alpine.start();
        started = true;
    }

    window.modal = { open: vi.fn(), close: vi.fn() };
    window.__services = catalog(limits);
    const host = document.createElement('div');
    host.setAttribute('x-data', 'imagine(null, window.__services, null, {})');
    host.innerHTML = pageHtml();
    document.body.appendChild(host);
    await settle();

    return { host, studio: Alpine.$data(host) };
}

const pngs = new Map();
/** The file of that name; asked twice, the very same file. */
const png = name => pngs.get(name) || pngs.set(name, new File([name], `${name}.png`, { type: 'image/png' })).get(name);
/** A Library image, as the Library list gives it. */
const libraryImage = id => ({
    id,
    title: id,
    state: 3,
    output_file: { id: `file-${id}`, url: `https://cdn.test/${id}.png` },
});

/** The name of a reference from its picture: a file's name without .png, or a Library image's id. */
const nameOf = src => String(src).replace(/^blob:/, '').replace(/#\d+$/, '').replace(/^https:\/\/cdn\.test\//, '').replace(/\.png$/, '');

const cards = host => [...host.querySelectorAll('[data-reference-card]')];
const cardNames = host => cards(host).map(card => nameOf(card.querySelector('img').getAttribute('src')));
const heldCards = host => cards(host)
    .filter(card => card.querySelector('[data-reference-held]'))
    .map(card => nameOf(card.querySelector('img').getAttribute('src')));

/** The options pane: one block per zone, its thumbnails in order. */
const paneBlocks = host => [...host.querySelectorAll('[data-pane] > div')];
const paneNames = host => paneBlocks(host)
    .map(block => [...block.querySelectorAll('div.w-28.h-36')].map(frame => nameOf(frame.querySelector('img').getAttribute('src'))));
const paneHeld = host => paneBlocks(host).flatMap(block => [...block.querySelectorAll('div.w-28.h-36')]
    .filter(frame => frame.parentElement.textContent.includes('Not sent'))
    .map(frame => nameOf(frame.querySelector('img').getAttribute('src'))));

const zoneKeys = studio => studio.referenceSlots().map(slot => slot.key);

async function drop(target, ...files) {
    const event = new Event('drop', { bubbles: true, cancelable: true });
    Object.defineProperty(event, 'dataTransfer', { value: { files } });
    target.dispatchEvent(event);
    await settle();
}

/** A file: let go on the composer's box (main zone), or picked in the zone's own file field. */
async function addFile(host, zone, name) {
    if (zone === 'images') {
        await drop(host.querySelector('[data-composer-box]'), png(name));
        return;
    }

    const field = host.querySelector(`[id="reference-input-${zone}"]`);
    Object.defineProperty(field, 'files', { configurable: true, value: [png(name)] });
    field.dispatchEvent(new Event('change', { bubbles: true }));
    await settle();
}

/** A Library image: the zone's « Library » tile in the pane, the image chosen, the choice confirmed. */
async function addFromLibrary(host, studio, zone, ...ids) {
    const block = paneBlocks(host)[zoneKeys(studio).indexOf(zone)];
    const tile = [...block.querySelectorAll('button')].find(button => button.textContent.trim() === 'Library');
    tile.click();
    await settle();
    expect(window.modal.open).toHaveBeenLastCalledWith('reference-library');

    ids.forEach(id => studio.toggleReferenceLibraryItem(libraryImage(id)));
    studio.confirmReferenceLibrary();
    await settle();
}

async function play(host, studio, steps) {
    for (const [action, ...args] of steps) {
        if (action === 'file') {
            await addFile(host, args[0], args[1]);
        } else if (action === 'library') {
            await addFromLibrary(host, studio, args[0], args[1]);
        } else if (action === 'replace_with_file') {
            await drop(cards(host)[args[0]], png(args[1]));
        } else if (action === 'replace_with_library') {
            // The Image Studio has no gesture for it yet: the function a gesture would call.
            const entry = studio.referenceItems()[args[0]];
            expect(studio.replaceReferenceItem(entry.slot, entry.item, libraryImage(args[1]))).toBe(true);
            await settle();
        } else if (action === 'remove') {
            cards(host)[args[0]].querySelector('[data-reference-remove]').click();
            await settle();
        } else if (action === 'limits') {
            for (const [zone, limit] of Object.entries(args[0])) {
                if (zone === 'images') {
                    studio.adapter.model.config.images.limit = limit;
                } else {
                    studio.adapter.model.config.media_inputs.find(input => `media:${input.key}` === zone).limit = limit;
                }
            }
            await settle();
        } else {
            throw new Error(`Unknown step « ${action} ».`);
        }
    }
}

const REFERENCE_FIELD = /^(images\[\]|media_[a-zA-Z0-9_-]+\[\]|source_image_ids\[\]|source_image_targets\[\]|reference_order(\[\])?|source_image_id|source_image_target)$/;

/** Generate, and the requests that left: the reference fields of each, in the order they were written. */
async function generate(studio) {
    api.post.mockClear();
    studio.prompt = 'a prompt';
    await studio.submit();
    await settle();

    return api.post.mock.calls
        .filter(([url]) => url === '/ai/images')
        .map(([, body]) => [...body.entries()]
            .filter(([key]) => REFERENCE_FIELD.test(key))
            .map(([key, value]) => [key, typeof value === 'string' ? value : nameOf(value.name)]));
}

const order = body => body.filter(([key]) => key.startsWith('reference_order')).map(([, value]) => value);

function projectStyle(logo) {
    const store = Alpine.store('studioProject');
    store.style = logo ? { logo } : null;
    store.withStyle = Boolean(logo);
}

/**
 * What ImagesApi makes of a request, said in a few lines, to check that the
 * model gets the references in the order the screen shows. The real server is
 * given the same requests in ImageReferenceOrderClientContractTest.php.
 */
function asTheServerReadsIt(body) {
    const zones = {};
    const zone = key => (zones[key] = zones[key] || { library: [], file: [] });
    const ids = body.filter(([key]) => key === 'source_image_ids[]').map(([, value]) => value);
    const targets = body.filter(([key]) => key === 'source_image_targets[]').map(([, value]) => value);

    ids.forEach((id, index) => zone(targets[index].replace(':', '_')).library.push(id));
    body.filter(([key]) => /^(images|media_.+)\[\]$/.test(key))
        .forEach(([key, value]) => zone(key.slice(0, -2)).file.push(value));

    const asked = {};
    for (const entry of order(body)) {
        const [, key, kind, index] = entry.match(/^(images|media:[a-zA-Z0-9_-]+):(library|file):(\d+)$/);
        (asked[key.replace(':', '_')] = asked[key.replace(':', '_')] || []).push([kind, Number(index)]);
    }

    return Object.fromEntries(Object.entries(zones).map(([key, kinds]) => [
        key,
        asked[key] ? asked[key].map(([kind, index]) => kinds[kind][index]) : [...kinds.library, ...kinds.file],
    ]));
}

afterEach(() => {
    document.body.innerHTML = '';
    storage.clear();
    pngs.clear();
    projectStyle(null);
    globalThis.fetch = realFetch;
});

const { cases } = JSON.parse(read('tests/Fixtures/image-reference-order-cases.json'));

describe('Image Studio: one list per zone, and the request that says it', () => {
    it.each(cases)('$name', async ({ limits, logo, steps, shown, held, body, model_gets: modelGets }) => {
        const { host, studio } = await mount(limits);
        projectStyle(logo);

        await play(host, studio, steps);

        const zones = zoneKeys(studio);
        const expected = zones.map(zone => shown[zone] || []);
        // The options pane, zone by zone; the cards, the zones one after the other.
        expect(paneNames(host)).toEqual(expected);
        expect(cardNames(host)).toEqual(expected.flat());
        expect(heldCards(host)).toEqual(held);
        expect(paneHeld(host)).toEqual(held);

        const [request, ...others] = await generate(studio);
        expect(others).toEqual([]);
        expect(request).toEqual(body);

        // What the screen shows as sent, with the project's logo after it, is what the model gets.
        const sentOnScreen = Object.fromEntries(zones
            .map(zone => [zone.replace(':', '_'), (shown[zone] || []).filter(name => !held.includes(name))])
            .filter(([, names]) => names.length > 0));
        if (logo) {
            sentOnScreen.images = [...(sentOnScreen.images || []), logo];
        }
        expect(modelGets).toEqual(sentOnScreen);
        expect(asTheServerReadsIt(request)).toEqual(modelGets);
    });
});

describe('the order follows what the user does', () => {
    it('a Library image taken off and picked again goes to the end', async () => {
        const { host, studio } = await mount({ images: 4 });
        await play(host, studio, [['library', 'images', 'L1'], ['file', 'images', 'a'], ['remove', 0], ['library', 'images', 'L1']]);

        expect(cardNames(host)).toEqual(['a', 'L1']);
        expect(paneNames(host)).toEqual([['a', 'L1']]);
        expect(order((await generate(studio))[0])).toEqual(['images:file:0', 'images:library:0']);
    });

    it('two Library images picked at once after a file come after it, in the order chosen', async () => {
        const { host, studio } = await mount({ images: 4 });
        await addFile(host, 'images', 'a');
        await addFromLibrary(host, studio, 'images', 'L2', 'L1');
        await addFile(host, 'images', 'b');

        expect(cardNames(host)).toEqual(['a', 'L2', 'L1', 'b']);
        expect((await generate(studio))[0]).toEqual([
            ['images[]', 'a'],
            ['source_image_ids[]', 'L2'],
            ['source_image_targets[]', 'images'],
            ['source_image_ids[]', 'L1'],
            ['source_image_targets[]', 'images'],
            ['images[]', 'b'],
            ['reference_order[]', 'images:file:0'],
            ['reference_order[]', 'images:library:0'],
            ['reference_order[]', 'images:library:1'],
            ['reference_order[]', 'images:file:1'],
        ]);
    });

    it('a file dropped on a « Not sent » Library pick takes its place and is still not sent', async () => {
        const { host, studio } = await mount({ images: 4 });
        await play(host, studio, [
            ['file', 'images', 'a'], ['library', 'images', 'L1'], ['file', 'images', 'b'],
            ['limits', { images: 1 }], ['replace_with_file', 1, 'n'],
        ]);

        expect(cardNames(host)).toEqual(['a', 'n', 'b']);
        expect(heldCards(host)).toEqual(['n', 'b']);
        expect((await generate(studio))[0]).toEqual([['images[]', 'a']]);
    });

    it('replaced twice, there and back, the place is still the same', async () => {
        const { host, studio } = await mount({ images: 4 });
        await play(host, studio, [
            ['file', 'images', 'a'], ['library', 'images', 'L1'], ['file', 'images', 'b'],
            ['replace_with_file', 1, 'n'], ['replace_with_library', 1, 'L2'], ['replace_with_file', 0, 'm'],
        ]);

        expect(cardNames(host)).toEqual(['m', 'L2', 'b']);
        expect(paneNames(host)).toEqual([['m', 'L2', 'b']]);
        expect(order((await generate(studio))[0])).toEqual(['images:file:0', 'images:library:0', 'images:file:1']);
    });

    it('a file dropped on a thumbnail of the options pane keeps the place too', async () => {
        const { host, studio } = await mount({ images: 4 });
        await play(host, studio, [['file', 'images', 'a'], ['library', 'images', 'L1'], ['file', 'images', 'b']]);

        await drop(paneBlocks(host)[0].querySelectorAll('div.w-28.h-36')[1], png('n'));

        expect(paneNames(host)).toEqual([['a', 'n', 'b']]);
        expect(cardNames(host)).toEqual(['a', 'n', 'b']);
    });

    it('a model with room again sends the reference that was held, at its place', async () => {
        const { host, studio } = await mount({ images: 4 });
        await play(host, studio, [
            ['file', 'images', 'a'], ['library', 'images', 'L1'], ['file', 'images', 'b'], ['limits', { images: 1 }],
        ]);
        expect((await generate(studio))[0]).toEqual([['images[]', 'a']]);

        await play(host, studio, [['limits', { images: 3 }]]);
        studio.isProcessing = false;

        expect(heldCards(host)).toEqual([]);
        expect(order((await generate(studio))[0])).toEqual(['images:file:0', 'images:library:0', 'images:file:1']);
    });
});

describe('what leaves by another way stays out of the order', () => {
    it('the image an edit works on comes first on screen, leaves by its id, and is not counted', async () => {
        const { host, studio } = await mount({ images: 4 });
        await play(host, studio, [['file', 'images', 'a'], ['library', 'images', 'L1']]);
        studio.sourceImage = studio.createSourceImage(libraryImage('S'), 'images');
        await settle();

        expect(cardNames(host)).toEqual(['S', 'a', 'L1']);
        expect((await generate(studio))[0]).toEqual([
            ['source_image_id', 'S'],
            ['source_image_target', 'images'],
            ['images[]', 'a'],
            ['source_image_ids[]', 'L1'],
            ['source_image_targets[]', 'images'],
            ['reference_order[]', 'images:file:0'],
            ['reference_order[]', 'images:library:0'],
        ]);
    });

    it('the project\'s logo already picked by the user is sent once, where the user put it', async () => {
        const { host, studio } = await mount({ images: 4 });
        projectStyle('LOGO');
        await play(host, studio, [['file', 'images', 'a'], ['library', 'images', 'LOGO'], ['file', 'images', 'b']]);

        expect((await generate(studio))[0]).toEqual([
            ['images[]', 'a'],
            ['source_image_ids[]', 'LOGO'],
            ['source_image_targets[]', 'images'],
            ['images[]', 'b'],
            ['reference_order[]', 'images:file:0'],
            ['reference_order[]', 'images:library:0'],
            ['reference_order[]', 'images:file:1'],
        ]);
    });

    it('a full zone leaves no room for the project\'s logo: the order names the user\'s references only', async () => {
        const { host, studio } = await mount({ images: 2 });
        projectStyle('LOGO');
        await play(host, studio, [['file', 'images', 'a'], ['library', 'images', 'L1']]);

        expect((await generate(studio))[0]).toEqual([
            ['images[]', 'a'],
            ['source_image_ids[]', 'L1'],
            ['source_image_targets[]', 'images'],
            ['reference_order[]', 'images:file:0'],
            ['reference_order[]', 'images:library:0'],
        ]);
    });
});

describe('the brush paints on the first reference of the list', () => {
    // The model gets the list in the order shown, and a painted area goes with
    // its first image: the brush must show that one, not the first Library pick.
    const first = async (host, studio) => {
        const [request] = await generate(studio);
        const sent = request.find(([key]) => key === 'images[]' || key === 'source_image_ids[]');

        return { card: cardNames(host)[0], sent: sent[1], brush: nameOf(studio.editSource().url), origin: studio.editSource().origin };
    };

    it('a file added before a Library image: the brush shows the file', async () => {
        const { host, studio } = await mount({ images: 4 });
        await play(host, studio, [['file', 'images', 'a'], ['library', 'images', 'L1']]);

        expect(await first(host, studio)).toEqual({ card: 'a', sent: 'a', brush: 'a', origin: 'file' });
    });

    it('a Library image added before a file: the brush shows the Library image, as before', async () => {
        const { host, studio } = await mount({ images: 4 });
        await play(host, studio, [['library', 'images', 'L1'], ['file', 'images', 'a']]);

        expect(await first(host, studio)).toEqual({ card: 'L1', sent: 'L1', brush: 'L1', origin: 'library' });
    });

    it('a Library image put on the first file: the brush shows it, not the pick that was there before', async () => {
        const { host, studio } = await mount({ images: 4 });
        await play(host, studio, [['file', 'images', 'a'], ['library', 'images', 'L1'], ['replace_with_library', 0, 'L2']]);

        expect(await first(host, studio)).toEqual({ card: 'L2', sent: 'L2', brush: 'L2', origin: 'library' });
    });

    it('a file dropped on the first Library image: the brush shows it, and it is the file a brush model is given', async () => {
        const { host, studio } = await mount({ images: 4 });
        await play(host, studio, [['library', 'images', 'L1'], ['file', 'images', 'a'], ['replace_with_file', 0, 'n']]);

        expect(await first(host, studio)).toEqual({ card: 'n', sent: 'n', brush: 'n', origin: 'file' });
        expect(studio.firstAttachedImageFile()).toBe(png('n'));
    });

    it('a model that takes one image: the brush shows the one sent, not the Library image kept for another model', async () => {
        const { host, studio } = await mount({ images: 4 });
        await play(host, studio, [['file', 'images', 'a'], ['library', 'images', 'L1'], ['limits', { images: 1 }]]);

        expect(heldCards(host)).toEqual(['L1']);
        expect(await first(host, studio)).toEqual({ card: 'a', sent: 'a', brush: 'a', origin: 'file' });
    });

    it('files only in another zone than the main one: the brush shows the first one shown there', async () => {
        const { host, studio } = await mount({ 'media:image': 3 });
        await play(host, studio, [['library', 'media:image', 'M1'], ['file', 'media:image', 'g'], ['replace_with_file', 0, 'n']]);

        expect(cardNames(host)).toEqual(['n', 'g']);
        expect(nameOf(studio.editSource().url)).toBe('n');
    });

    it('in another zone than the main one, the brush follows that zone\'s list too', async () => {
        const { host, studio } = await mount({ 'media:image': 3 });
        await play(host, studio, [['library', 'media:image', 'M1'], ['file', 'media:image', 'g']]);

        expect(cardNames(host)).toEqual(['M1', 'g']);
        expect(nameOf(studio.editSource().url)).toBe('M1');

        await play(host, studio, [['remove', 0], ['library', 'media:image', 'M2']]);

        expect(cardNames(host)).toEqual(['g', 'M2']);
        expect(nameOf(studio.editSource().url)).toBe('g');
    });
});

describe('a request the server would refuse never leaves', () => {
    const mixed = async count => {
        const { host, studio } = await mount({ images: 80 });
        await addFile(host, 'images', 'f0');
        await addFromLibrary(host, studio, 'images', 'L1');
        await drop(host.querySelector('[data-composer-box]'), ...Array.from({ length: count - 2 }, (_, i) => png(`f${i + 1}`)));
        expect(cards(host)).toHaveLength(count);

        return (await generate(studio))[0];
    };

    it('64 references, the most an order may name: the order is sent', async () => {
        const request = await mixed(64);

        expect(order(request)).toHaveLength(64);
        expect(order(request).slice(0, 3)).toEqual(['images:file:0', 'images:library:0', 'images:file:1']);
        expect(order(request).at(-1)).toBe('images:file:62');
    });

    it('65 references: no order at all, the request is the one of before', async () => {
        const request = await mixed(65);

        expect(order(request)).toEqual([]);
        expect(request.filter(([key]) => key === 'images[]')).toHaveLength(64);
        expect(request.filter(([key]) => key === 'source_image_ids[]')).toEqual([['source_image_ids[]', 'L1']]);
    });
});

describe('a wipe and a Remix start from nothing', () => {
    it('after a wipe, files put back come in the order they are put back', async () => {
        const { host, studio } = await mount({ images: 4 });
        await play(host, studio, [['file', 'images', 'a'], ['library', 'images', 'L1'], ['file', 'images', 'b']]);

        studio.clearAttachments();
        await settle();
        expect(cards(host)).toHaveLength(0);

        // The very same files, the other way round.
        await play(host, studio, [['file', 'images', 'b'], ['file', 'images', 'a']]);

        expect(cardNames(host)).toEqual(['b', 'a']);
        expect((await generate(studio))[0]).toEqual([['images[]', 'b'], ['images[]', 'a']]);
    });

    it('a Remix of a mixed creation: its references come back as files, in the order sent, and no order is needed', async () => {
        const { host, studio } = await mount({ images: 4 });
        // Something else in the box, mixed, before the Remix.
        await play(host, studio, [['file', 'images', 'x'], ['library', 'images', 'L9'], ['file', 'images', 'y']]);

        globalThis.fetch = vi.fn(() => Promise.resolve({
            blob: () => Promise.resolve(new Blob(['kept'], { type: 'image/png' })),
        }));
        const kept = (name, position) => ({
            object: 'image_file',
            url: `https://cdn.test/kept/${name}.png`,
            meta: { name: `${name}.png`, mime: 'image/png', slot: 'images', position },
        });

        await studio.restoreGeneration({
            model: 'image/a',
            params: { prompt: 'before' },
            // As the server kept them: the file, the Library image, the file. The store's own order is no promise.
            input_files: [kept('L1', 1), kept('b', 2), kept('a', 0)],
        });
        await settle();

        expect(cardNames(host)).toEqual(['a', 'L1', 'b']);
        expect(paneNames(host)).toEqual([['a', 'L1', 'b']]);
        expect((await generate(studio))[0]).toEqual([['images[]', 'a'], ['images[]', 'L1'], ['images[]', 'b']]);

        // And the list goes on from there: a Library image picked now comes last.
        studio.isProcessing = false;
        await addFromLibrary(host, studio, 'images', 'L2');
        expect(cardNames(host)).toEqual(['a', 'L1', 'b', 'L2']);
        expect(order((await generate(studio))[0])).toEqual(['images:file:0', 'images:file:1', 'images:file:2', 'images:library:0']);
    });
});

describe('several creations at once', () => {
    it('each request of the batch carries the same references and the same order', async () => {
        const { host, studio } = await mount({ images: 4 });
        await play(host, studio, [['file', 'images', 'a'], ['library', 'images', 'L1'], ['file', 'images', 'b']]);
        studio.batchTimes = 2;
        api.post.mockImplementation(() => Promise.resolve({ json: () => Promise.resolve({ id: 'made', state: 1 }) }));
        studio.showBatch = vi.fn();

        const requests = await generate(studio);
        api.post.mockImplementation(() => new Promise(() => {}));

        expect(requests).toHaveLength(2);
        expect(requests[0]).toEqual([
            ['images[]', 'a'],
            ['source_image_ids[]', 'L1'],
            ['source_image_targets[]', 'images'],
            ['images[]', 'b'],
            ['reference_order[]', 'images:file:0'],
            ['reference_order[]', 'images:library:0'],
            ['reference_order[]', 'images:file:1'],
        ]);
        expect(requests[1]).toEqual(requests[0]);
    });
});
