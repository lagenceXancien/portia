// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';

// #450: a reference shows its file name and an enlarged preview on hover or
// focus, and a click opens the viewer on the whole set, in send order. The real
// Image and Video Studios, the real composer snippet, the real viewer.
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
URL.createObjectURL = vi.fn(file => `blob:${file.name}`);
URL.revokeObjectURL = vi.fn();
HTMLMediaElement.prototype.pause = () => {};
HTMLMediaElement.prototype.play = () => Promise.resolve();

import Alpine from 'alpinejs';
import { studioProjectStore } from '../../resources/assets/js/app/studio-project.js';
import Tooltip from '@ryangjchandler/alpine-tooltip/dist/module.esm.js';
import { imagineView } from '../../resources/assets/js/app/imagine.js';
import { videoView } from '../../resources/assets/js/app/video.js';
import { PreviewController, PreviewElement } from '../../resources/assets/js/base/preview-element.js';

function renderTwig(file) {
    return readFileSync(resolve(process.cwd(), file), 'utf8')
        .replace(/\{#[\s\S]*?#\}/g, '')
        .replace(/\{\{\s*p?__\((?:'[^']*',\s*)?'([^']*)'\)(?:\|e\('js'\))?\s*\}\}/g, '$1')
        .replace(/\{%[\s\S]*?%\}/g, '');
}

const composer = () => renderTwig('resources/views/snippets/composer-attachments.twig');

const LABELS = [{ short: 'Start', label: 'Start frame' }, { short: 'End', label: 'End frame' }];

const imageServices = (limit = 4) => [{
    key: 'svc',
    name: 'Svc',
    models: [{ key: 'image/a', name: 'A', granted: true, config: { images: { limit } } }],
}];

const videoServices = (limit = 2) => [{
    key: 'svc',
    name: 'Svc',
    models: [{ key: 'video/a', name: 'A', granted: true, config: { frames: { limit, labels: LABELS } } }],
}];

let started = false;
let viewer;

beforeAll(() => {
    customElements.define('preview-element', PreviewElement);
});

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
    host.innerHTML = composer();
    document.body.appendChild(host);
    await settle();

    return { host, studio: Alpine.$data(host), viewerEl: el };
}

const settle = (ms = 0) => new Promise(resolve => setTimeout(resolve, ms));
const png = name => new File(['x'], name, { type: 'image/png' });
const mp4 = name => new File(['x'], name, { type: 'video/mp4' });
const fire = async (el, type) => { el.dispatchEvent(new Event(type)); await settle(); };
const card = host => host.querySelector('[data-reference-hover]');
const thumb = (host, name) => host.querySelector(`img[src="blob:${name}"], video[src="blob:${name}"]`).closest('button');

afterEach(() => {
    viewer?.close();
    document.body.innerHTML = '';
    delete window.preview;
    storage.clear();
});

describe('referenceItemTitle', () => {
    it('is "role · name": the start frame in Video, the reference in Image', async () => {
        const video = await mount('video', videoServices());
        video.studio.frameItems = [{ source: 'file', file: png('first.png') }, { source: 'file', file: png('last.png') }];
        await settle();

        expect(video.studio.referenceItems().map(entry => video.studio.referenceItemTitle(entry)))
            .toEqual(['Start frame · first.png', 'End frame · last.png']);
        document.body.innerHTML = '';

        const image = await mount('imagine', imageServices());
        image.studio.images = [png('logo.png'), png('product.png')];
        await settle();

        expect(image.studio.referenceItems().map(entry => image.studio.referenceItemTitle(entry)))
            .toEqual(['Reference · logo.png', 'Reference · product.png']);
    });

    it('is the role alone without a name, or when the name is the role', async () => {
        const { studio } = await mount('imagine', imageServices());
        studio.images = [png('a.png')];
        await settle();
        const entry = studio.referenceItems()[0];

        expect(studio.referenceItemTitle({ ...entry, item: { ...entry.item, name: '' } })).toBe('Reference');
        expect(studio.referenceItemTitle({ ...entry, item: { ...entry.item, name: 'Reference' } })).toBe('Reference');
    });

    it('prefixes the @tag when the zone numbers its references', async () => {
        const { studio } = await mount('imagine', imageServices());
        studio.images = [png('a.png'), png('logo.png')];
        await settle();
        const entry = studio.referenceItems()[1];

        expect(studio.referenceItemTitle({ ...entry, slot: { ...entry.slot, referenceTag: 'image' }, item: { ...entry.item, positionLabel: null } }))
            .toBe('@image2 · logo.png');
    });
});

describe('the hover card, expanded row', () => {
    async function expanded() {
        const mounted = await mount('video', videoServices(2));
        mounted.studio.frameItems = ['a', 'b', 'c'].map(name => ({ source: 'file', file: png(`${name}.png`) }));
        mounted.studio.attachmentsExpanded = true;
        await settle();

        return mounted;
    }

    it('shows the enlarged image and "role · name" after a short rest, and goes on leaving', async () => {
        const { host } = await expanded();

        await fire(thumb(host, 'a.png'), 'mouseenter');
        expect(card(host)).toBeNull();

        await settle(250);
        expect(card(host)).not.toBeNull();
        expect(card(host).querySelector('img').getAttribute('src')).toBe('blob:a.png');
        expect(card(host).textContent).toContain('Start frame · a.png');
        expect(card(host).textContent).not.toContain('Not sent');
        expect(card(host).style.left).toMatch(/px$/);
        expect(card(host).style.bottom).toMatch(/px$/);

        await fire(thumb(host, 'a.png'), 'mouseleave');
        expect(card(host)).toBeNull();
    });

    it('does not open for a pointer that only passes through', async () => {
        const { host } = await expanded();

        await fire(thumb(host, 'a.png'), 'mouseenter');
        await settle(50);
        await fire(thumb(host, 'a.png'), 'mouseleave');
        await settle(250);

        expect(card(host)).toBeNull();

        // The pointer resting its 150 ms does open it.
        await fire(thumb(host, 'a.png'), 'mouseenter');
        await settle(250);
        expect(card(host)).not.toBeNull();
    });

    it('a held reference says "Not sent" and why, as its tooltip does', async () => {
        const { host } = await expanded();

        await fire(thumb(host, 'c.png'), 'mouseenter');
        await settle(250);

        expect(card(host).textContent).toContain('c.png');
        expect(card(host).textContent).toContain('Not sent');
        expect(card(host).textContent).toContain('This model accepts 2 references: this one will not be sent');
        expect(thumb(host, 'c.png').__x_tippy.props.content).toContain('Not sent');
    });

    it('is reachable by keyboard focus at once, and closed by Escape', async () => {
        const { host } = await expanded();

        await fire(thumb(host, 'b.png'), 'focus');
        expect(card(host).textContent).toContain('End frame · b.png');
        expect(thumb(host, 'b.png').getAttribute('aria-label')).toBe('End frame · b.png');

        thumb(host, 'b.png').dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        await settle();
        expect(card(host)).toBeNull();
    });

    it('Escape closes a card opened by the pointer, with the focus elsewhere', async () => {
        const { host } = await expanded();

        await fire(thumb(host, 'a.png'), 'mouseenter');
        await settle(250);
        expect(card(host)).not.toBeNull();

        document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        await settle();
        expect(card(host)).toBeNull();
    });

    it('closes when focus leaves', async () => {
        const { host } = await expanded();

        await fire(thumb(host, 'a.png'), 'focus');
        expect(card(host)).not.toBeNull();
        await fire(thumb(host, 'a.png'), 'blur');
        expect(card(host)).toBeNull();
    });

    it('stays away while referenceHoverBlocked is set (a drag)', async () => {
        const { host, studio } = await expanded();
        studio.referenceHoverBlocked = true;

        await fire(thumb(host, 'a.png'), 'focus');
        await fire(thumb(host, 'a.png'), 'mouseenter');
        await settle(250);

        expect(card(host)).toBeNull();

        // The same pointer opens it once nothing holds the card back.
        studio.referenceHoverBlocked = false;
        await fire(thumb(host, 'a.png'), 'focus');
        expect(card(host)).not.toBeNull();
    });

    it('moves to the reference the pointer goes to next', async () => {
        const { host } = await expanded();

        await fire(thumb(host, 'a.png'), 'mouseenter');
        await settle(250);
        await fire(thumb(host, 'a.png'), 'mouseleave');
        await fire(thumb(host, 'b.png'), 'mouseenter');
        await settle(250);

        expect(card(host).textContent).toContain('End frame · b.png');
        expect(card(host).querySelector('img').getAttribute('src')).toBe('blob:b.png');
    });

    it('writes the file name as text, never as markup', async () => {
        const name = '<img src="x" onerror="window.__xss = 1">.png';
        const { host, studio } = await mount('imagine', imageServices(4));
        studio.images = [png(name)];
        studio.attachmentsExpanded = true;
        await settle();

        await fire(host.querySelector('button[aria-label]'), 'focus');

        expect(card(host).textContent).toContain(`Reference · ${name}`);
        expect(card(host).querySelector('img[src="x"]')).toBeNull();
        expect(card(host).querySelectorAll('img')).toHaveLength(1);
        expect(window.__xss).toBeUndefined();
    });

    it('goes when the row folds under it, and does not come back when it unfolds', async () => {
        const { host, studio } = await expanded();

        await fire(thumb(host, 'a.png'), 'mouseenter');
        await settle(250);
        expect(card(host)).not.toBeNull();

        // Folded from elsewhere (a generation starts): the thumbnail goes with no mouseleave.
        studio.attachmentsExpanded = false;
        await settle();
        expect(card(host)).toBeNull();

        studio.attachmentsExpanded = true;
        await settle(250);
        expect(card(host)).toBeNull();
    });

    it('goes with its reference when that one is removed, and stays away when it is added again', async () => {
        const { host, studio } = await expanded();

        await fire(thumb(host, 'c.png'), 'mouseenter');
        await settle(250);
        expect(card(host).textContent).toContain('c.png');

        studio.frameItems = studio.frameItems.slice(0, 2);
        await settle();
        expect(card(host)).toBeNull();

        studio.frameItems = [...studio.frameItems, { source: 'file', file: png('c.png') }];
        await settle(250);
        expect(card(host)).toBeNull();
    });

    it('a reference video is a still image: loaded, muted, not playing', async () => {
        const { host, studio } = await mount('video', videoServices(2));
        studio.frameItems = [{ source: 'file', file: mp4('clip.mp4') }];
        studio.attachmentsExpanded = true;
        await settle();

        await fire(thumb(host, 'clip.mp4'), 'focus');
        const video = card(host).querySelector('video');

        expect(video.getAttribute('src')).toBe('blob:clip.mp4');
        expect(video.hasAttribute('muted')).toBe(true);
        expect(video.hasAttribute('autoplay')).toBe(false);
        expect(card(host).textContent).toContain('Start frame · clip.mp4');
    });

    it('plays muted only when referenceHoverPlaysVideo is turned on', async () => {
        const { host, studio } = await mount('video', videoServices(2));
        studio.frameItems = [{ source: 'file', file: mp4('clip.mp4') }];
        studio.attachmentsExpanded = true;
        studio.referenceHoverPlaysVideo = true;
        await settle();

        await fire(thumb(host, 'clip.mp4'), 'focus');

        expect(card(host).querySelector('video').hasAttribute('autoplay')).toBe(true);
    });
});

describe('the hover card, collapsed pile', () => {
    it('shows the reference under the pointer, with its name', async () => {
        const { host, studio } = await mount('imagine', imageServices(4));
        studio.images = [png('a.png'), png('b.png')];
        await settle();

        const chip = host.querySelector('img[src="blob:b.png"]').closest('span.relative');
        await fire(chip, 'mouseenter');
        await settle(250);

        expect(card(host).textContent).toContain('Reference · b.png');
        expect(card(host).querySelector('img').getAttribute('src')).toBe('blob:b.png');
    });

    it('shows the chip under the pointer, not the last one, and goes when the pointer leaves the pile', async () => {
        const { host, studio } = await mount('imagine', imageServices(4));
        studio.images = [png('a.png'), png('b.png')];
        await settle();

        const pile = host.querySelector('img[src="blob:a.png"]').closest('button');
        await fire(host.querySelector('img[src="blob:a.png"]').closest('span.relative'), 'mouseenter');
        await settle(250);
        expect(card(host).textContent).toContain('Reference · a.png');

        await fire(pile, 'mouseleave');
        expect(card(host)).toBeNull();
    });

    it('a click unfolds the pile and takes the card away, open or still resting', async () => {
        const { host, studio } = await mount('imagine', imageServices(4));
        studio.images = [png('a.png'), png('b.png')];
        await settle();

        // Open (a mouse click focuses the pile first), then the click.
        const pile = host.querySelector('img[src="blob:b.png"]').closest('button');
        await fire(pile, 'focus');
        expect(card(host)).not.toBeNull();
        pile.click();
        await settle(250);
        expect(studio.attachmentsExpanded).toBe(true);
        expect(card(host)).toBeNull();

        // Still resting its 150 ms when the pile unfolds.
        studio.attachmentsExpanded = false;
        await settle();
        await fire(host.querySelector('img[src="blob:b.png"]').closest('span.relative'), 'mouseenter');
        studio.attachmentsExpanded = true;
        await settle(250);
        expect(card(host)).toBeNull();
        expect(studio.referenceHover).toBeNull();
    });

    it('focus on the pile shows the last reference', async () => {
        const { host, studio } = await mount('imagine', imageServices(4));
        studio.images = [png('a.png'), png('b.png'), png('last.png')];
        await settle();

        await fire(host.querySelector('img[src="blob:last.png"]').closest('button'), 'focus');

        expect(card(host).textContent).toContain('Reference · last.png');
    });
});

describe('a click opens the viewer on the whole set, in send order', () => {
    const titles = viewerEl => viewerEl.querySelector('.title').textContent;
    const press = key => document.body.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true }));

    it('on the clicked reference, the start frame first; the arrows page through all of them, the held one too', async () => {
        const { host, studio, viewerEl } = await mount('video', videoServices(2));
        studio.frameItems = ['a', 'b', 'c'].map(name => ({ source: 'file', file: png(`${name}.png`) }));
        studio.attachmentsExpanded = true;
        await settle();

        expect(studio.referenceGallery().map(found => found.options.name)).toEqual(['a.png', 'b.png', 'c.png']);

        await fire(thumb(host, 'a.png'), 'focus');
        expect(card(host)).not.toBeNull();
        thumb(host, 'a.png').click();
        await settle();
        expect(titles(viewerEl)).toBe('a.png');
        expect(viewer.items).toHaveLength(3);
        expect(card(host)).toBeNull();

        press('ArrowRight');
        expect(titles(viewerEl)).toBe('b.png');
        press('ArrowRight');
        expect(titles(viewerEl)).toBe('c.png');
        press('ArrowLeft');
        expect(titles(viewerEl)).toBe('b.png');
    });

    it('on the right index when the middle reference is clicked', async () => {
        const { host, studio, viewerEl } = await mount('imagine', imageServices(4));
        studio.images = [png('a.png'), png('b.png'), png('c.png')];
        studio.attachmentsExpanded = true;
        await settle();

        thumb(host, 'b.png').click();
        await settle();

        expect(viewer.index).toBe(1);
        expect(titles(viewerEl)).toBe('b.png');
        press('ArrowLeft');
        expect(titles(viewerEl)).toBe('a.png');
    });

    it('opens on a held reference when that one is clicked', async () => {
        const { host, studio, viewerEl } = await mount('video', videoServices(2));
        studio.frameItems = ['a', 'b', 'c'].map(name => ({ source: 'file', file: png(`${name}.png`) }));
        studio.attachmentsExpanded = true;
        await settle();

        expect(studio.referenceItems()[2].item.held).toBe(true);
        thumb(host, 'c.png').click();
        await settle();

        expect(viewer.index).toBe(2);
        expect(titles(viewerEl)).toBe('c.png');
    });

    it('two references of one name: the one clicked opens', async () => {
        const { host, studio } = await mount('imagine', imageServices(4));
        studio.images = [png('same.png'), png('other.png'), png('same.png')];
        studio.attachmentsExpanded = true;
        await settle();

        [...host.querySelectorAll('img[src="blob:same.png"]')][1].closest('button').click();
        await settle();

        expect(viewer.index).toBe(2);
    });

    it('the frames come before the other zones, as they are sent', async () => {
        const { host, studio, viewerEl } = await mount('video', [{
            key: 'svc',
            name: 'Svc',
            models: [{
                key: 'video/a',
                name: 'A',
                granted: true,
                config: { frames: { limit: 2, labels: LABELS }, media_inputs: [{ key: 'style', mime: ['image/png'], limit: 1 }] },
            }],
        }]);
        studio.media = { style: [png('style.png')] };
        studio.frameItems = ['a', 'b'].map(name => ({ source: 'file', file: png(`${name}.png`) }));
        studio.attachmentsExpanded = true;
        await settle();

        expect(studio.referenceGallery().map(found => found.options.name)).toEqual(['a.png', 'b.png', 'style.png']);

        thumb(host, 'style.png').click();
        await settle();
        expect(viewer.index).toBe(2);
        press('ArrowRight');
        expect(titles(viewerEl)).toBe('a.png');
    });

    it('a reference the viewer cannot show does not shift the index', async () => {
        const { host, studio, viewerEl } = await mount('imagine', imageServices(4));
        studio.images = [new File(['x'], 'notes.pdf', { type: 'application/pdf' }), png('a.png'), png('c.png')];
        studio.attachmentsExpanded = true;
        await settle();

        thumb(host, 'a.png').click();
        await settle();

        expect(viewer.items).toHaveLength(2);
        expect(viewer.index).toBe(0);
        expect(titles(viewerEl)).toBe('a.png');
    });

});
