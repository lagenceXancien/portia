// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';

// #450, owner's decision of 27/11: the references are cards over the prompt, in
// the style of Claude's chat. Every one is drawn at once, one click opens the
// viewer on the whole set, the round « × » removes one, a video is marked, and
// no pile is left to unfold. The real Image and Video Studios, the real cards
// snippet, the real viewer.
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

const cardsHtml = () => renderTwig('resources/views/snippets/composer-reference-cards.twig');
const addHtml = () => renderTwig('resources/views/snippets/composer-attachments.twig');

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

async function mount(studioName, catalog, html = cardsHtml()) {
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
    host.innerHTML = html;
    document.body.appendChild(host);
    await settle();

    return { host, studio: Alpine.$data(host), viewerEl: el };
}

const settle = (ms = 0) => new Promise(resolve => setTimeout(resolve, ms));
const png = name => new File(['x'], name, { type: 'image/png' });
const mp4 = name => new File(['x'], name, { type: 'video/mp4' });
const fire = async (el, type) => { el.dispatchEvent(new Event(type)); await settle(); };
const cardOf = (host, name) => host.querySelector(`img[src="blob:${name}"], video[src="blob:${name}"]`).closest('[data-reference-card]');
const cards = host => [...host.querySelectorAll('[data-reference-card]')];
const press = key => document.body.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true }));

afterEach(() => {
    viewer?.close();
    document.body.innerHTML = '';
    delete window.preview;
    storage.clear();
});

describe('every reference is a card, at once', () => {
    it('Image Studio: nine references, nine cards, no click needed, no pile and no « +n »', async () => {
        const { host, studio } = await mount('imagine', imageServices(9));
        studio.images = Array.from({ length: 9 }, (_, i) => png(`r${i + 1}.png`));
        await settle();

        expect(cards(host)).toHaveLength(9);
        expect(cards(host).map(el => el.querySelector('img').getAttribute('src')))
            .toEqual(Array.from({ length: 9 }, (_, i) => `blob:r${i + 1}.png`));
        // Each one is a real card: an image, its tag, a button that opens it, a button that removes it.
        for (const el of cards(host)) {
            expect(el.querySelector('[data-reference-tag]').textContent.trim()).toBe('Reference');
            expect(el.querySelectorAll('button')).toHaveLength(2);
        }
        // No counter, no pile button around the thumbnails, no stray preview.
        expect(host.textContent).not.toMatch(/\+\d/);
        expect(host.querySelector('button button')).toBeNull();
        expect(host.querySelectorAll('img')).toHaveLength(9);
        expect(host.querySelector('[data-reference-hover]')).toBeNull();
    });

    it('Video Studio: each frame is a card tagged with its position', async () => {
        const { host, studio } = await mount('video', videoServices(2));
        studio.frameItems = [{ source: 'file', file: png('a.png') }, { source: 'file', file: png('b.png') }];
        await settle();

        expect(cards(host).map(el => el.querySelector('[data-reference-tag]').textContent.trim()))
            .toEqual(['Start', 'End']);
    });

    it('a card is about 64 px: size-16, rounded, bordered', async () => {
        const { host, studio } = await mount('imagine', imageServices(4));
        studio.images = [png('a.png')];
        await settle();

        const [el] = cards(host);
        expect(el.classList).toContain('size-16');
        expect(el.classList).toContain('rounded-xl');
        expect(el.classList).toContain('border');
    });

    it('nothing is drawn without a reference, and the row appears with the first', async () => {
        const { host, studio } = await mount('imagine', imageServices(4));
        await settle();
        expect(host.querySelector('[data-reference-cards]')).toBeNull();

        studio.images = [png('a.png')];
        await settle();
        expect(host.querySelector('[data-reference-cards]')).not.toBeNull();
    });

    it('many references keep one row that scrolls sideways, so the prompt stays in place', async () => {
        const { host, studio } = await mount('imagine', imageServices(12));
        studio.images = Array.from({ length: 12 }, (_, i) => png(`r${i + 1}.png`));
        await settle();

        const row = host.querySelector('[data-reference-cards]');
        expect(row.classList).toContain('overflow-x-auto');
        expect(row.classList).not.toContain('flex-wrap');
        for (const el of cards(host)) {
            expect(el.classList).toContain('shrink-0');
        }
    });

    it('a reference with no picture shows its icon and its name', async () => {
        const { host, studio } = await mount('imagine', imageServices(4));
        studio.images = [new File(['x'], 'notes.pdf', { type: 'application/pdf' })];
        await settle();

        const [el] = cards(host);
        expect(el.querySelector('img, video')).toBeNull();
        expect(el.querySelector('i.ti')).not.toBeNull();
        expect(el.textContent).toContain('notes.pdf');
    });
});

describe('one click opens the viewer on the whole set', () => {
    it('the click on a card opens the viewer at that reference, the arrows page through the others', async () => {
        const { host, studio, viewerEl } = await mount('imagine', imageServices(4));
        studio.images = [png('a.png'), png('b.png'), png('c.png')];
        await settle();

        cardOf(host, 'b.png').querySelector('button').click();
        await settle();

        expect(viewer.items).toHaveLength(3);
        expect(viewer.index).toBe(1);
        expect(viewerEl.querySelector('.title').textContent).toBe('b.png');
        press('ArrowRight');
        expect(viewerEl.querySelector('.title').textContent).toBe('c.png');
    });

    it('the first click is the only one: nothing has to be unfolded before', async () => {
        const { host, studio } = await mount('video', videoServices(2));
        studio.frameItems = [{ source: 'file', file: png('a.png') }, { source: 'file', file: png('b.png') }];
        await settle();

        cardOf(host, 'a.png').querySelector('button').click();
        await settle();

        expect(viewer.items).toHaveLength(2);
        expect(viewer.index).toBe(0);
    });

    it('the « × » does not open the viewer', async () => {
        const { host, studio } = await mount('imagine', imageServices(4));
        studio.images = [png('a.png'), png('b.png')];
        await settle();

        cardOf(host, 'a.png').querySelector('[data-reference-remove]').click();
        await settle();

        expect(viewer.items ?? []).toHaveLength(0);
    });
});

describe('the « × » removes that reference', () => {
    it('only the card it sits on, in Image', async () => {
        const { host, studio } = await mount('imagine', imageServices(4));
        studio.images = [png('a.png'), png('b.png'), png('c.png')];
        await settle();

        cardOf(host, 'b.png').querySelector('[data-reference-remove]').click();
        await settle();

        expect(studio.images.map(file => file.name)).toEqual(['a.png', 'c.png']);
        expect(cards(host)).toHaveLength(2);
        expect(host.querySelector('img[src="blob:b.png"]')).toBeNull();
    });

    it('a frame, in Video; the row goes with the last one', async () => {
        const { host, studio } = await mount('video', videoServices(2));
        studio.frameItems = [{ source: 'file', file: png('a.png') }, { source: 'file', file: png('b.png') }];
        await settle();

        cardOf(host, 'a.png').querySelector('[data-reference-remove]').click();
        await settle();
        expect(studio.frameItems.map(item => item.file.name)).toEqual(['b.png']);

        cardOf(host, 'b.png').querySelector('[data-reference-remove]').click();
        await settle();
        expect(host.querySelector('[data-reference-cards]')).toBeNull();
    });

    it('is a real button with a name that says which reference, reachable by keyboard', async () => {
        const { host, studio } = await mount('imagine', imageServices(4));
        studio.images = [png('a.png'), png('logo.png')];
        await settle();

        const remove = cardOf(host, 'logo.png').querySelector('[data-reference-remove]');
        expect(remove.tagName).toBe('BUTTON');
        expect(remove.getAttribute('type')).toBe('button');
        expect(remove.getAttribute('tabindex')).toBeNull();
        expect(remove.getAttribute('aria-label')).toBe('Remove Reference · logo.png');
        // Hidden until the card is hovered or focused, then shown: by opacity, so it keeps its place in the tab order.
        expect(remove.classList).toContain('opacity-0');
        expect(remove.classList).toContain('group-focus-within:opacity-100');
        expect(remove.classList).toContain('group-hover:opacity-100');
    });

    it('scrolling the row closes the preview, which would otherwise stay where its card was', async () => {
        const { host, studio } = await mount('imagine', imageServices(12));
        studio.images = Array.from({ length: 12 }, (_, i) => png(`r${i + 1}.png`));
        await settle();

        await fire(cardOf(host, 'r1.png').querySelector('button'), 'focus');
        expect(host.querySelector('[data-reference-hover]')).not.toBeNull();

        await fire(host.querySelector('[data-reference-cards]'), 'scroll');
        expect(host.querySelector('[data-reference-hover]')).toBeNull();
    });

    it('the preview of a reference with no picture shows its icon and its name, never a broken image', async () => {
        const { host, studio } = await mount('imagine', imageServices(4));
        studio.images = [new File(['x'], 'notes.pdf', { type: 'application/pdf' })];
        await settle();

        await fire(cards(host)[0].querySelector('button'), 'focus');

        const preview = host.querySelector('[data-reference-hover]');
        expect(preview.querySelector('img, video')).toBeNull();
        expect(preview.querySelector('i.ti')).not.toBeNull();
        expect(preview.textContent).toContain('notes.pdf');
    });

    it('takes the preview away with it', async () => {
        const { host, studio } = await mount('imagine', imageServices(4));
        studio.images = [png('a.png'), png('b.png')];
        await settle();

        await fire(cardOf(host, 'b.png').querySelector('button'), 'focus');
        expect(host.querySelector('[data-reference-hover]')).not.toBeNull();

        cardOf(host, 'b.png').querySelector('[data-reference-remove]').click();
        await settle(250);
        expect(host.querySelector('[data-reference-hover]')).toBeNull();
    });
});

describe('a video reference', () => {
    it('is marked as a video, its still frame loaded and muted', async () => {
        const { host, studio } = await mount('video', videoServices(2));
        studio.frameItems = [{ source: 'file', file: mp4('clip.mp4') }, { source: 'file', file: png('still.png') }];
        await settle();

        const clip = cardOf(host, 'clip.mp4');
        expect(clip.querySelector('video').hasAttribute('muted')).toBe(true);
        expect(clip.querySelector('[data-reference-video-mark]')).not.toBeNull();
        expect(clip.textContent).toContain('Video');
        expect(cardOf(host, 'still.png').querySelector('[data-reference-video-mark]')).toBeNull();
    });
});

describe('the tag and the held state, on the card itself', () => {
    it('the tag is the short position of a frame', async () => {
        const { host, studio } = await mount('video', [{
            key: 'svc',
            name: 'Svc',
            models: [{
                key: 'video/a',
                name: 'A',
                granted: true,
                config: { frames: { limit: 1, labels: LABELS } },
            }],
        }]);
        studio.frameItems = [{ source: 'file', file: png('a.png') }];
        await settle();

        expect(cards(host).map(el => el.querySelector('[data-reference-tag]').textContent.trim())).toEqual(['Start']);
    });

    it('a held card shows its amber border and its grey, and says « Not sent » to a screen reader', async () => {
        const { host, studio } = await mount('imagine', imageServices(1));
        studio.images = [png('sent.png'), png('held.png')];
        await settle();

        const [sent, held] = cards(host);
        expect(held.classList).toContain('border-alert');
        expect(held.querySelector('button').classList).toContain('opacity-50');
        expect(held.querySelector('[role="note"]').textContent).toBe('Not sent');
        expect(sent.classList).toContain('border-line');
        expect(sent.querySelector('[role="note"]')).toBeNull();
    });
});

describe('the « + » stays where it was', () => {
    it('composer-attachments draws the « + » and its file fields, and no card', async () => {
        const { host, studio } = await mount('imagine', imageServices(4), addHtml());
        studio.images = [png('a.png')];
        await settle();

        expect(host.querySelector('.ti-plus')).not.toBeNull();
        expect(host.querySelector('input[type="file"]')).not.toBeNull();
        expect(host.querySelector('[data-reference-card]')).toBeNull();
        // Nor the old pile: the reference is drawn nowhere in this block.
        expect(host.querySelector('img, video')).toBeNull();
        expect(host.querySelector('[data-reference-hover]')).toBeNull();
    });
});
