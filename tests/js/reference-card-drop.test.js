// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';

// #447 on the cards of #450: a file dropped on a reference card replaces that
// reference in place -- same number, same place, the others untouched -- on a
// « Not sent » card and in a full zone too. The real cards snippet inside the
// composer's box with its own drop (media-composer.twig), mounted by the real
// Alpine on the real Image and Video Studios, with the real viewer.
vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: { get: vi.fn(() => new Promise(() => {})), post: vi.fn(() => new Promise(() => {})), delete: vi.fn() },
}));
vi.mock('../../resources/assets/js/base/toast.js', () => ({
    toast: { show: vi.fn(), success: vi.fn(), error: vi.fn() },
}));
vi.mock('../../resources/assets/js/app/last-used.js', () => ({
    lastUsed: { getLastUsed: vi.fn(() => null), setLastUsed: vi.fn() },
}));
vi.mock('../../resources/assets/css/preview.css', () => ({}));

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
HTMLMediaElement.prototype.pause = () => {};
HTMLMediaElement.prototype.play = () => Promise.resolve();

import Alpine from 'alpinejs';
import { studioProjectStore } from '../../resources/assets/js/app/studio-project.js';
import Tooltip from '@ryangjchandler/alpine-tooltip/dist/module.esm.js';
import { imagineView } from '../../resources/assets/js/app/imagine.js';
import { videoView } from '../../resources/assets/js/app/video.js';
import { PreviewController, PreviewElement } from '../../resources/assets/js/base/preview-element.js';
import { toast } from '../../resources/assets/js/base/toast.js';

const read = file => readFileSync(resolve(process.cwd(), file), 'utf8');

function renderTwig(file) {
    return read(file)
        .replace(/\{#[\s\S]*?#\}/g, '')
        .replace(/\{\{\s*p?__\((?:'[^']*',\s*)?'([^']*)'\)(?:\|e\('js'\))?\s*\}\}/g, '$1')
        .replace(/\{%[\s\S]*?%\}/g, '');
}

/**
 * The cards where the page has them: inside the composer's box, which takes any
 * file dropped on it as one more reference. The box's own drop attributes are
 * read from media-composer.twig, so the test follows the page.
 */
function composerHtml() {
    const box = read('resources/views/snippets/media-composer.twig')
        .match(/\{% if attachments\|default\(false\) %\}((?:\s+@[a-z.]+(?:="[^"]*")?)+)\{% endif %\}>/);
    if (!box || !box[1].includes('dropOnReferences($event)')) {
        throw new Error('The composer box no longer takes dropped files: update this test.');
    }

    return `<div data-composer-box${box[1]}>${renderTwig('resources/views/snippets/composer-reference-cards.twig')}</div>`;
}

const LABELS = [{ short: 'Start', label: 'Start frame' }, { short: 'End', label: 'End frame' }];

const imageServices = (limit = 4) => [{
    key: 'svc',
    name: 'Svc',
    models: [{ key: 'image/a', name: 'A', granted: true, config: { images: { limit } } }],
}];
const taggedVideoServices = (limit = 4) => [{
    key: 'svc',
    name: 'Svc',
    models: [{ key: 'video/a', name: 'A', granted: true, config: { frames: { limit, reference_tag: 'Image', reference_mode: 'image_urls' } } }],
}];
const framesVideoServices = (limit = 2) => [{
    key: 'svc',
    name: 'Svc',
    models: [{ key: 'video/a', name: 'A', granted: true, config: { frames: { limit, labels: LABELS } } }],
}];

let started = false;
let viewer;

beforeAll(() => {
    customElements.define('preview-element', PreviewElement);
});

const settle = (ms = 0) => new Promise(done => setTimeout(done, ms));

async function mount(studioName, catalog) {
    if (!started) {
        window.Alpine = Alpine;
        Alpine.store('studioProject', studioProjectStore());
        Alpine.plugin(Tooltip);
        imagineView();
        videoView();
        Alpine.start();
        started = true;
    }

    const el = document.createElement('preview-element');
    document.body.append(el);
    viewer = new PreviewController(el);
    window.preview = viewer;

    window.__services = catalog;
    const host = document.createElement('div');
    host.setAttribute('x-data', `${studioName}(null, window.__services, null, {})`);
    host.innerHTML = composerHtml();
    document.body.appendChild(host);
    await settle();

    return { host, studio: Alpine.$data(host), viewerEl: el };
}

const png = name => new File(['x'], name, { type: 'image/png' });
const frames = names => names.map(name => ({ source: 'file', file: png(name) }));

const cards = host => [...host.querySelectorAll('[data-reference-card]')];
const fileName = src => src.replace(/^blob:/, '').replace(/#\d+$/, '');
const pictures = host => cards(host).map(card => fileName(card.querySelector('img').getAttribute('src')));
const tags = host => cards(host).map(card => card.querySelector('[data-reference-tag]').textContent.trim());
const heldWords = host => cards(host).map(card => card.querySelector('[data-reference-held]')?.textContent.trim() ?? null);

/** What the browser sends the element under the pointer when files are let go over it. */
async function dropFiles(target, ...files) {
    const event = new Event('drop', { bubbles: true, cancelable: true });
    Object.defineProperty(event, 'dataTransfer', { value: { files } });
    target.dispatchEvent(event);
    await settle();

    return event;
}

/** A browser only lets a drop happen where the dragover was refused its default. */
function dragOver(target) {
    const event = new Event('dragover', { bubbles: true, cancelable: true });
    target.dispatchEvent(event);

    return event;
}

afterEach(() => {
    viewer?.close();
    document.body.innerHTML = '';
    delete window.preview;
    storage.clear();
    toast.show.mockClear();
});

describe('a file dropped on a card replaces that reference in place', () => {
    it('Video Studio: the 2nd card takes the file, keeps @Image2, the others have not moved and none is added', async () => {
        const { host, studio } = await mount('video', taggedVideoServices(4));
        studio.frameItems = frames(['a.png', 'b.png', 'c.png']);
        await settle();
        expect(tags(host)).toEqual(['@Image1', '@Image2', '@Image3']);

        const second = cards(host)[1];
        expect(dragOver(second).defaultPrevented).toBe(true);
        const drop = await dropFiles(second, png('new.png'));

        expect(drop.defaultPrevented).toBe(true);
        // The zone has room for a 4th: had the box around the cards taken the drop too, there would be 4.
        expect(studio.frameItems.map(entry => entry.file.name)).toEqual(['a.png', 'new.png', 'c.png']);
        expect(pictures(host)).toEqual(['a.png', 'new.png', 'c.png']);
        expect(tags(host)).toEqual(['@Image1', '@Image2', '@Image3']);
        expect(toast.show).not.toHaveBeenCalled();
    });

    it('Image Studio: the 1st card takes the file, the others have not moved and none is added', async () => {
        const { host, studio } = await mount('imagine', imageServices(4));
        studio.images = [png('a.png'), png('b.png'), png('c.png')];
        await settle();

        const first = cards(host)[0];
        expect(dragOver(first).defaultPrevented).toBe(true);
        await dropFiles(first, png('new.png'));

        expect(studio.images.map(file => file.name)).toEqual(['new.png', 'b.png', 'c.png']);
        expect(pictures(host)).toEqual(['new.png', 'b.png', 'c.png']);
    });

    it('the file lands on the picture, on the tag or on the « × »: the card they are in takes it', async () => {
        const { host, studio } = await mount('imagine', imageServices(4));
        studio.images = [png('a.png'), png('b.png'), png('c.png')];
        await settle();

        await dropFiles(cards(host)[0].querySelector('img'), png('one.png'));
        await dropFiles(cards(host)[1].querySelector('[data-reference-tag]'), png('two.png'));
        await dropFiles(cards(host)[2].querySelector('[data-reference-remove]'), png('three.png'));

        expect(studio.images.map(file => file.name)).toEqual(['one.png', 'two.png', 'three.png']);
        expect(pictures(host)).toEqual(['one.png', 'two.png', 'three.png']);
    });

    it('Video Studio, positions: the End frame takes the file and stays the End frame', async () => {
        const { host, studio } = await mount('video', framesVideoServices(2));
        studio.frameItems = frames(['a.png', 'b.png']);
        await settle();

        await dropFiles(cards(host)[1], png('new.png'));

        expect(studio.frameItems.map(entry => entry.file.name)).toEqual(['a.png', 'new.png']);
        expect(pictures(host)).toEqual(['a.png', 'new.png']);
        expect(tags(host)).toEqual(['Start', 'End']);
    });

    it('of several files dropped at once, the first one the zone accepts replaces; no other is added', async () => {
        const { host, studio } = await mount('imagine', imageServices(4));
        studio.images = [png('a.png'), png('b.png')];
        await settle();

        await dropFiles(cards(host)[1], new File(['x'], 'notes.txt', { type: 'text/plain' }), png('new.png'), png('more.png'));

        expect(studio.images.map(file => file.name)).toEqual(['a.png', 'new.png']);
    });
});

describe('a full zone', () => {
    it('Image Studio: three of three, a drop on the 2nd swaps it, with no refusal', async () => {
        const { host, studio } = await mount('imagine', imageServices(3));
        studio.images = [png('a.png'), png('b.png'), png('c.png')];
        await settle();

        await dropFiles(cards(host)[1], png('new.png'));

        expect(studio.images.map(file => file.name)).toEqual(['a.png', 'new.png', 'c.png']);
        expect(pictures(host)).toEqual(['a.png', 'new.png', 'c.png']);
        expect(heldWords(host)).toEqual([null, null, null]);
        expect(toast.show).not.toHaveBeenCalled();
    });

    it('Video Studio: two frames of two, a drop on the 1st swaps it', async () => {
        const { host, studio } = await mount('video', framesVideoServices(2));
        studio.frameItems = frames(['a.png', 'b.png']);
        await settle();

        await dropFiles(cards(host)[0], png('new.png'));

        expect(studio.frameItems.map(entry => entry.file.name)).toEqual(['new.png', 'b.png']);
        expect(tags(host)).toEqual(['Start', 'End']);
        expect(toast.show).not.toHaveBeenCalled();
    });
});

describe('a « Not sent » card', () => {
    it('Image Studio: the held card takes the file and is still held; the sent one has not moved', async () => {
        const { host, studio } = await mount('imagine', imageServices(1));
        studio.images = [png('sent.png'), png('held.png')];
        await settle();
        expect(heldWords(host)).toEqual([null, 'Not sent']);

        const held = cards(host)[1];
        expect(dragOver(held).defaultPrevented).toBe(true);
        await dropFiles(held, png('new.png'));

        expect(studio.images.map(file => file.name)).toEqual(['sent.png', 'new.png']);
        expect(pictures(host)).toEqual(['sent.png', 'new.png']);
        expect(heldWords(host)).toEqual([null, 'Not sent']);
        expect(cards(host)[1].classList).toContain('border-alert');
    });

    it('the file lands on the words « Not sent » themselves: the card takes it', async () => {
        const { host, studio } = await mount('imagine', imageServices(1));
        studio.images = [png('sent.png'), png('held.png')];
        await settle();

        await dropFiles(cards(host)[1].querySelector('[data-reference-held]'), png('new.png'));

        expect(studio.images.map(file => file.name)).toEqual(['sent.png', 'new.png']);
    });

    it('Video Studio: the frame past the limit takes the file and keeps its words', async () => {
        const { host, studio } = await mount('video', framesVideoServices(2));
        studio.frameItems = frames(['a.png', 'b.png', 'c.png']);
        await settle();
        expect(heldWords(host)).toEqual([null, null, 'Not sent']);

        await dropFiles(cards(host)[2], png('new.png'));

        expect(studio.frameItems.map(entry => entry.file.name)).toEqual(['a.png', 'b.png', 'new.png']);
        expect(pictures(host)).toEqual(['a.png', 'b.png', 'new.png']);
        expect(heldWords(host)).toEqual([null, null, 'Not sent']);
    });
});

describe('the card is drawn again for the new file', () => {
    it('Image Studio: a file of the same name, in the same place, gives a new card with the new picture', async () => {
        const { host, studio } = await mount('imagine', imageServices(4));
        studio.images = [png('a.png'), png('b.png')];
        await settle();

        const [first, second] = cards(host);
        const before = second.querySelector('img').getAttribute('src');
        await dropFiles(second, png('b.png'));

        expect(studio.images.map(file => file.name)).toEqual(['a.png', 'b.png']);
        expect(cards(host)).toHaveLength(2);
        // The untouched card is the same element; the replaced one is a new element (its key carries the file).
        expect(cards(host)[0]).toBe(first);
        expect(cards(host)[1]).not.toBe(second);
        expect(second.isConnected).toBe(false);
        expect(cards(host)[1].querySelector('img').getAttribute('src')).not.toBe(before);
    });

    it('Video Studio: the same, on a frame', async () => {
        const { host, studio } = await mount('video', taggedVideoServices(4));
        studio.frameItems = frames(['a.png', 'b.png']);
        await settle();

        const [first, second] = cards(host);
        await dropFiles(first, png('a.png'));

        expect(cards(host)[0]).not.toBe(first);
        expect(first.isConnected).toBe(false);
        expect(cards(host)[1]).toBe(second);
    });
});

describe('what the card did before, it still does', () => {
    it('the click on the replaced card opens the viewer on the new file, among the others', async () => {
        const { host, studio, viewerEl } = await mount('imagine', imageServices(4));
        studio.images = [png('a.png'), png('b.png'), png('c.png')];
        await settle();

        await dropFiles(cards(host)[1], png('new.png'));
        expect(viewer.items ?? [], 'a drop opens nothing').toHaveLength(0);

        cards(host)[1].querySelector('button').click();
        await settle();

        expect(viewer.items).toHaveLength(3);
        expect(viewer.index).toBe(1);
        expect(viewerEl.querySelector('.title').textContent).toBe('new.png');
    });

    it('the « × » of the replaced card removes it, and only it', async () => {
        const { host, studio } = await mount('imagine', imageServices(4));
        studio.images = [png('a.png'), png('b.png'), png('c.png')];
        await settle();

        await dropFiles(cards(host)[1], png('new.png'));
        cards(host)[1].querySelector('[data-reference-remove]').click();
        await settle();

        expect(studio.images.map(file => file.name)).toEqual(['a.png', 'c.png']);
        expect(pictures(host)).toEqual(['a.png', 'c.png']);
    });

    it('the preview of the old file goes with it; the new card shows its own', async () => {
        const { host, studio } = await mount('imagine', imageServices(4));
        studio.images = [png('a.png'), png('b.png')];
        await settle();

        cards(host)[1].querySelector('button').dispatchEvent(new Event('focus'));
        await settle();
        expect(host.querySelector('[data-reference-hover]').textContent).toContain('b.png');

        await dropFiles(cards(host)[1], png('new.png'));
        await settle(250);
        expect(host.querySelector('[data-reference-hover]')).toBeNull();

        cards(host)[1].querySelector('button').dispatchEvent(new Event('focus'));
        await settle();
        expect(host.querySelector('[data-reference-hover]').textContent).toContain('new.png');
    });

    it('the row stays where it was scrolled, with its fades', async () => {
        const { host, studio } = await mount('imagine', imageServices(9));
        studio.images = Array.from({ length: 9 }, (_, i) => png(`r${i + 1}.png`));
        await settle();

        const row = host.querySelector('[data-reference-cards]');
        for (const [name, value] of Object.entries({ scrollWidth: 648, clientWidth: 300, scrollLeft: 120 })) {
            Object.defineProperty(row, name, { configurable: true, writable: true, value });
        }
        row.dispatchEvent(new Event('scroll'));
        const shown = side => host.querySelector(`[data-reference-fade="${side}"]`).style.display !== 'none';
        await vi.waitFor(() => expect([shown('start'), shown('end')]).toEqual([true, true]), { timeout: 3000, interval: 20 });

        await dropFiles(cards(host)[4], png('new.png'));
        await settle(40);

        expect(host.querySelector('[data-reference-cards]')).toBe(row);
        expect(row.scrollLeft).toBe(120);
        expect([shown('start'), shown('end')]).toEqual([true, true]);
        expect(cards(host)).toHaveLength(9);
        expect(pictures(host)[4]).toBe('new.png');
    });
});

describe('around the cards, the box still adds', () => {
    it('a file dropped beside the cards is one more reference, not a replacement', async () => {
        const { host, studio } = await mount('imagine', imageServices(4));
        studio.images = [png('a.png'), png('b.png')];
        await settle();

        await dropFiles(host.querySelector('[data-reference-cards]'), png('new.png'));

        expect(studio.images.map(file => file.name)).toEqual(['a.png', 'b.png', 'new.png']);
        expect(cards(host)).toHaveLength(3);
    });

    it('a file the zone does not take, dropped on a card: nothing is replaced, nothing is added, the refusal is said once', async () => {
        const { host, studio } = await mount('imagine', imageServices(4));
        studio.images = [png('a.png'), png('b.png')];
        await settle();

        await dropFiles(cards(host)[0], new File(['x'], 'notes.txt', { type: 'text/plain' }));

        expect(studio.images.map(file => file.name)).toEqual(['a.png', 'b.png']);
        expect(pictures(host)).toEqual(['a.png', 'b.png']);
        expect(toast.show).toHaveBeenCalledTimes(1);
    });
});
