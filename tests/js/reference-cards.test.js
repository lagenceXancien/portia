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
// x-show hides and shows on the next frame, not in the same tick: a frame asked after
// Alpine's own, not a fixed delay a loaded machine can outrun.
const drawn = async () => {
    await settle(40);
    await Alpine.nextTick();
    await new Promise(done => requestAnimationFrame(() => setTimeout(done)));
};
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

    it('a held card shows its amber border and its grey, and has « Not sent » written on it', async () => {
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

// Owner's decision of 29/11 (D2): a touch screen has no hover, so « Not sent »
// is written on the held card and the viewer gives the reason with the picture.
describe('« Not sent » can be read without a hover', () => {
    const ONE = 'This model accepts 1 reference: this one will not be sent, it is kept for another model.';
    const TWO = 'This model accepts 2 references: this one will not be sent, it is kept for another model.';
    const ABSENT = 'This model does not use this reference: it is kept for another model.';

    /** Hidden from the eye: the sr-only class, a display:none (x-show), or a greyed parent. */
    const unseen = (el, root) => {
        for (let node = el; node && node !== root; node = node.parentElement) {
            if (node.classList.contains('sr-only') || node.style.display === 'none' || node.classList.contains('opacity-50')) {
                return true;
            }
        }

        return false;
    };

    /** The tag is taken off the card (x-show), not merely greyed with the picture. */
    const tagOff = card => card.querySelector('[data-reference-tag]').style.display === 'none';

    const note = viewerEl => viewerEl.querySelector('.note');

    it('Image Studio: the words are on the held card, in view, where its tag was; a sent card keeps its tag', async () => {
        const { host, studio } = await mount('imagine', imageServices(1));
        studio.images = [png('sent.png'), png('held.png')];
        await settle();

        const [sent, held] = cards(host);
        const words = held.querySelector('[data-reference-held]');

        expect(words.textContent.trim()).toBe('Not sent');
        expect(unseen(words, host)).toBe(false);
        // Over the foot of the card, and the pointer goes through it to the card: a tap still opens the viewer.
        expect([...words.classList]).toEqual(expect.arrayContaining(['absolute', 'bottom-0', 'inset-x-0', 'pointer-events-none']));
        // In place of the tag, not on top of it.
        expect(tagOff(held)).toBe(true);

        expect(sent.querySelector('[data-reference-held]')).toBeNull();
        expect(tagOff(sent)).toBe(false);
        expect(sent.querySelector('[data-reference-tag]').textContent.trim()).toBe('Reference');
    });

    it('the held card keeps a name that says its role and its file, and the reason for a screen reader', async () => {
        const { host, studio } = await mount('imagine', imageServices(1));
        studio.images = [png('sent.png'), png('held.png')];
        await settle();

        const held = cards(host)[1];
        expect(held.querySelector('button').getAttribute('aria-label')).toBe('Reference · held.png');
        expect(held.querySelector('[data-reference-remove]').getAttribute('aria-label')).toBe('Remove Reference · held.png');
        expect(held.querySelector('[data-reference-held]').getAttribute('aria-label')).toBe(ONE);
    });

    // 30/11: « Non envoyée » is wider than the 62 px band, which cut it. The band
    // now takes a second line when its words need it; jsdom has no layout, so the
    // classes that would forbid the wrap or cut the words are what it can see
    // (the measured proof is the e2e, in French, at desktop and 390 px).
    it('the words are never cut: the band may take a second line, in French as in English', async () => {
        const french = cardsHtml().replaceAll('Not sent', 'Non envoyée');
        expect(french).toContain('>Non envoyée</span>');
        const { host, studio } = await mount('imagine', imageServices(1), french);
        studio.images = [png('sent.png'), png('held.png')];
        await settle();

        const held = cards(host)[1];
        const words = held.querySelector('[data-reference-held]');
        // The whole words, as plain text: nothing shortened, nothing tucked in a child.
        expect(words.textContent).toBe('Non envoyée');
        expect(words.children).toHaveLength(0);
        // Nothing keeps them on one line, cuts them with an ellipsis, splits a word or caps the band's height.
        const classes = [...words.classList];
        for (const forbidden of ['whitespace-nowrap', 'text-nowrap', 'whitespace-pre', 'truncate', 'text-ellipsis', 'text-clip', 'break-all']) {
            expect(classes, forbidden).not.toContain(forbidden);
        }
        expect(classes.filter(name => /^(line-clamp-|h-|max-h-)/.test(name))).toEqual([]);
        expect(words.getAttribute('style') ?? '').not.toMatch(/white-space|text-overflow|height/);
        // It grows upward from the foot of the card, which keeps its 64 px; the « × » is not part of it.
        expect([...words.classList]).toEqual(expect.arrayContaining(['absolute', 'bottom-0', 'inset-x-0']));
        expect(held.classList).toContain('size-16');
        expect(words.contains(held.querySelector('[data-reference-remove]'))).toBe(false);
    });

    it('Video Studio: the frame past the limit has the words, the first two their position', async () => {
        const { host, studio } = await mount('video', videoServices(2));
        studio.frameItems = ['a', 'b', 'c'].map(name => ({ source: 'file', file: png(`${name}.png`) }));
        await settle();

        expect(cards(host).map(el => el.querySelector('[data-reference-held]')?.textContent.trim() ?? null))
            .toEqual([null, null, 'Not sent']);
        expect(cards(host).map(el => tagOff(el))).toEqual([false, false, true]);
        expect(unseen(cards(host)[2].querySelector('[data-reference-held]'), host)).toBe(false);
    });

    it('the words go and the tag comes back once the model takes the reference', async () => {
        const { host, studio } = await mount('imagine', imageServices(1));
        studio.images = [png('sent.png'), png('held.png')];
        await settle();
        expect(host.querySelectorAll('[data-reference-held]')).toHaveLength(1);

        studio.adapter.model.config.images.limit = 2;
        studio.images = [...studio.images];
        await drawn();

        expect(host.querySelectorAll('[data-reference-held]')).toHaveLength(0);
        expect(cards(host).map(el => tagOff(el))).toEqual([false, false]);
    });

    it('Image Studio: the viewer opened on a held reference shows why it is not sent', async () => {
        const { host, studio, viewerEl } = await mount('imagine', imageServices(1));
        studio.images = [png('sent.png'), png('held.png')];
        await settle();

        cardOf(host, 'held.png').querySelector('button').click();
        await settle();

        expect(viewerEl.querySelector('.title').textContent).toBe('held.png');
        expect(note(viewerEl).hidden).toBe(false);
        expect(note(viewerEl).textContent).toBe(ONE);
        // The very text of the preview card, from the same function.
        expect(note(viewerEl).textContent).toBe(studio.referenceHeldReason(studio.referenceItems()[1].slot));
        // The picture is still the file's, and the file is still what is downloaded.
        expect(viewerEl.querySelector('.media img').getAttribute('src')).toBe('blob:held.png');
        expect(viewer.state.file.name).toBe('held.png');
        expect(viewer.state.revokeOnClose).toBe(true);
    });

    it('a reference that is sent opens with no reason, and goes to the viewer as before: the file itself', async () => {
        const { host, studio, viewerEl } = await mount('imagine', imageServices(1));
        studio.images = [png('sent.png'), png('held.png')];
        await settle();
        const open = vi.spyOn(viewer, 'open');

        cardOf(host, 'sent.png').querySelector('button').click();
        await settle();

        expect(viewerEl.querySelector('.title').textContent).toBe('sent.png');
        expect(note(viewerEl).hidden).toBe(true);
        expect(note(viewerEl).textContent).toBe('');

        const [sent, held] = open.mock.calls[0][0].items;
        expect(sent).toBe(studio.images[0]);
        expect(held.note).toBe(ONE);
        expect(held.file).toBe(studio.images[1]);
    });

    it('the arrows carry the reason along: shown on the held one, gone on the next', async () => {
        const { host, studio, viewerEl } = await mount('video', videoServices(2));
        studio.frameItems = ['a', 'b', 'c'].map(name => ({ source: 'file', file: png(`${name}.png`) }));
        await settle();

        cardOf(host, 'b.png').querySelector('button').click();
        await settle();
        expect(note(viewerEl).hidden).toBe(true);

        press('ArrowRight');
        expect(viewerEl.querySelector('.title').textContent).toBe('c.png');
        expect(note(viewerEl).hidden).toBe(false);
        expect(note(viewerEl).textContent).toBe(TWO);

        press('ArrowRight');
        expect(viewerEl.querySelector('.title').textContent).toBe('a.png');
        expect(note(viewerEl).hidden).toBe(true);
        expect(note(viewerEl).textContent).toBe('');

        press('ArrowLeft');
        expect(note(viewerEl).textContent).toBe(TWO);
    });

    it('a reference of a zone the model lacks gives that reason; one picked from the library carries it too', async () => {
        const { host, studio, viewerEl } = await mount('imagine', imageServices(1));
        studio.referenceLimits = () => ({});
        studio.images = [png('only.png')];
        await settle();

        cardOf(host, 'only.png').querySelector('button').click();
        await settle();
        expect(note(viewerEl).textContent).toBe(ABSENT);
        viewer.close();

        // Not a File: an item with a URL keeps its own options, and gets the note.
        const entry = { slot: studio.referenceItems()[0].slot, item: { key: 'lib', held: true } };
        expect(studio.referenceViewerNoted({ entry, options: { src: '/x.png', title: 'x', type: 'image' } }))
            .toEqual({ src: '/x.png', title: 'x', type: 'image', note: ABSENT });
    });

    it('nothing changes for a creation: an item with no note draws none, and closing clears the last one', async () => {
        const { host, studio, viewerEl } = await mount('imagine', imageServices(1));
        studio.images = [png('sent.png'), png('held.png')];
        await settle();

        cardOf(host, 'held.png').querySelector('button').click();
        await settle();
        expect(note(viewerEl).hidden).toBe(false);

        viewer.close();
        expect(note(viewerEl).hidden).toBe(true);
        expect(note(viewerEl).textContent).toBe('');

        viewer.open({ items: [{ src: '/a.png', title: 'creation', type: 'image' }, png('local.png')], index: 0 });
        expect(viewerEl.querySelector('.title').textContent).toBe('creation');
        expect(note(viewerEl).hidden).toBe(true);
        expect(viewer.items[0]).toEqual({ src: '/a.png', title: 'creation', type: 'image' });
        expect(Object.keys(viewer.items[1]).sort()).toEqual(['file', 'revokeOnClose', 'size', 'src', 'title', 'type']);
        press('ArrowRight');
        expect(note(viewerEl).hidden).toBe(true);
    });

    it('each held reference gives the reason of its own zone, not of another one', async () => {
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
        studio.media = { style: [png('style-1.png'), png('style-2.png')] };
        studio.frameItems = ['a', 'b', 'c'].map(name => ({ source: 'file', file: png(`${name}.png`) }));
        await settle();

        cardOf(host, 'style-2.png').querySelector('button').click();
        await settle();
        expect(viewerEl.querySelector('.title').textContent).toBe('style-2.png');
        expect(note(viewerEl).textContent).toBe(ONE);
        viewer.close();

        cardOf(host, 'c.png').querySelector('button').click();
        await settle();
        expect(viewerEl.querySelector('.title').textContent).toBe('c.png');
        expect(note(viewerEl).textContent).toBe(TWO);
    });

    it('the viewer of the other screens: an item that has its own address keeps it, with or without a file', async () => {
        const { viewerEl } = await mount('imagine', imageServices(1));
        URL.createObjectURL.mockClear();
        URL.revokeObjectURL.mockClear();

        // A caller that gives a file for the download and its own address for the screen: nothing is made from the file.
        const own = { src: 'blob:own-address', title: 'own', type: 'image', file: png('own.png') };
        viewer.open({ items: [own, { src: '/film.mp4', title: 'film', type: 'video' }, { src: '/voice.mp3', title: 'voice', type: 'audio' }], index: 0 });

        expect(URL.createObjectURL).not.toHaveBeenCalled();
        expect(viewer.items[0]).toBe(own);
        expect(viewerEl.querySelector('.media img').getAttribute('src')).toBe('blob:own-address');
        expect(note(viewerEl).hidden).toBe(true);

        press('ArrowRight');
        expect(viewerEl.querySelector('.media video').getAttribute('src')).toBe('/film.mp4');
        expect(note(viewerEl).hidden).toBe(true);
        press('ArrowRight');
        expect(viewerEl.querySelector('.media audio').getAttribute('src')).toBe('/voice.mp3');
        expect(note(viewerEl).hidden).toBe(true);
        expect(note(viewerEl).textContent).toBe('');

        // The address was the caller's: closing does not take it away from them.
        viewer.close();
        expect(URL.revokeObjectURL).not.toHaveBeenCalled();
    });

    it('a held video opens as a video with its reason; a held file the viewer cannot draw opens nothing', async () => {
        const { viewerEl } = await mount('imagine', imageServices(1));
        URL.createObjectURL.mockClear();

        viewer.open({ items: [{ file: new File(['x'], 'notes.pdf', { type: 'application/pdf' }), note: 'kept' }], index: 0 });
        expect(viewer.state).toBeNull();
        expect(viewerEl.classList.contains('open')).toBe(false);
        expect(URL.createObjectURL).not.toHaveBeenCalled();

        viewer.open({ items: [{ file: mp4('clip.mp4'), note: 'kept' }], index: 0 });
        expect(viewerEl.querySelector('.media video').getAttribute('src')).toBe('blob:clip.mp4');
        expect(viewerEl.querySelector('.title').textContent).toBe('clip.mp4');
        expect(note(viewerEl).hidden).toBe(false);
        expect(note(viewerEl).textContent).toBe('kept');
    });
});

// Owner's decision of 29/11 (D1): the row scrolls sideways, and a fade at an
// edge says that cards are hidden beyond it. jsdom lays nothing out: the sizes
// are given to the row the component reads, and the drawn fades are checked.
describe('a fade where cards are hidden beyond the edge', () => {
    const row = host => host.querySelector('[data-reference-cards]');
    const fade = (host, side) => host.querySelector(`[data-reference-fade="${side}"]`);
    const shown = el => el.style.display !== 'none';
    const fades = host => ({ start: shown(fade(host, 'start')), end: shown(fade(host, 'end')) });
    /** The drawn fades, once the frame that shows or hides them has passed (a loaded machine takes longer). */
    const expectFades = (host, expected) => vi.waitFor(() => expect(fades(host)).toEqual(expected), { timeout: 3000, interval: 20 });

    /** The row as a browser would measure it. */
    function lay(el, { scrollWidth, clientWidth, scrollLeft = 0 }) {
        for (const [name, value] of Object.entries({ scrollWidth, clientWidth, scrollLeft })) {
            Object.defineProperty(el, name, { configurable: true, writable: true, value });
        }
    }

    const scrollTo = async (el, scrollLeft) => {
        el.scrollLeft = scrollLeft;
        await fire(el, 'scroll');
        await drawn();
    };

    async function nine(studioName = 'imagine') {
        const mounted = await mount(studioName, studioName === 'imagine' ? imageServices(9) : videoServices(9));
        if (studioName === 'imagine') {
            mounted.studio.images = Array.from({ length: 9 }, (_, i) => png(`r${i + 1}.png`));
        } else {
            mounted.studio.frameItems = Array.from({ length: 9 }, (_, i) => ({ source: 'file', file: png(`r${i + 1}.png`) }));
        }
        await settle();

        return mounted;
    }

    it('no fade when every card fits', async () => {
        const { host, studio } = await mount('imagine', imageServices(4));
        studio.images = [png('a.png'), png('b.png')];
        await settle();

        lay(row(host), { scrollWidth: 300, clientWidth: 300 });
        await fire(window, 'resize');
        await drawn();

        await expectFades(host, { start: false, end: false });
    });

    for (const studioName of ['imagine', 'video']) {
        it(`${studioName}: nine cards in a narrow row, the fade follows the scroll from one end to the other`, async () => {
            const { host } = await nine(studioName);
            lay(row(host), { scrollWidth: 648, clientWidth: 326 });

            await scrollTo(row(host), 0);
            await expectFades(host, { start: false, end: true });

            await scrollTo(row(host), 120);
            await expectFades(host, { start: true, end: true });

            // At the very end, to the pixel a browser rounds.
            await scrollTo(row(host), 321.5);
            await expectFades(host, { start: true, end: false });

            await scrollTo(row(host), 0.5);
            await expectFades(host, { start: false, end: true });
        });
    }

    it('a right-to-left row scrolls with a negative offset: the same fades', async () => {
        const { host } = await nine();
        lay(row(host), { scrollWidth: 648, clientWidth: 326 });

        await scrollTo(row(host), -120);
        await expectFades(host, { start: true, end: true });

        await scrollTo(row(host), -322);
        await expectFades(host, { start: true, end: false });
    });

    it('follows the window: narrower, the fade comes; wider, it goes', async () => {
        const { host } = await nine();
        lay(row(host), { scrollWidth: 648, clientWidth: 700 });
        await fire(window, 'resize');
        await drawn();
        await expectFades(host, { start: false, end: false });

        lay(row(host), { scrollWidth: 648, clientWidth: 326 });
        await fire(window, 'resize');
        await drawn();
        await expectFades(host, { start: false, end: true });

        lay(row(host), { scrollWidth: 648, clientWidth: 700 });
        await fire(window, 'resize');
        await drawn();
        await expectFades(host, { start: false, end: false });
    });

    it('follows the references: one more than fits brings the fade, removing it takes the fade away', async () => {
        const { host, studio } = await mount('imagine', imageServices(9));
        studio.images = [png('a.png'), png('b.png')];
        await settle();
        const el = row(host);
        // A row 150 px wide; each card takes 72 px.
        Object.defineProperty(el, 'clientWidth', { configurable: true, get: () => 150 });
        Object.defineProperty(el, 'scrollWidth', { configurable: true, get: () => Math.max(150, cards(host).length * 72) });
        Object.defineProperty(el, 'scrollLeft', { configurable: true, writable: true, value: 0 });
        await fire(window, 'resize');
        await drawn();
        await expectFades(host, { start: false, end: false });

        studio.images = [...studio.images, png('c.png')];
        await drawn();
        expect(row(host)).toBe(el);
        await expectFades(host, { start: false, end: true });

        cardOf(host, 'c.png').querySelector('[data-reference-remove]').click();
        await drawn();
        await expectFades(host, { start: false, end: false });
    });

    it('the fade lets the pointer through, hides from a screen reader, and the « × » is drawn above it', async () => {
        const { host } = await nine();
        lay(row(host), { scrollWidth: 648, clientWidth: 326 });
        await scrollTo(row(host), 120);

        for (const side of ['start', 'end']) {
            const el = fade(host, side);
            expect(el.classList).toContain('pointer-events-none');
            expect(el.getAttribute('aria-hidden')).toBe('true');
            expect(el.querySelector('button, a, [tabindex]')).toBeNull();
            // Beside the scrolling row, not inside it: it does not scroll away with the cards.
            expect(el.parentElement).toBe(row(host).parentElement);
            expect(row(host).contains(el)).toBe(false);
        }
        expect(fade(host, 'start').classList).toContain('start-0');
        expect(fade(host, 'end').classList).toContain('end-0');

        // Painted after the cards, and under each « × »: the row's box isolates the order.
        expect(row(host).parentElement.classList).toContain('isolate');
        expect(row(host).compareDocumentPosition(fade(host, 'end')) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
        for (const el of cards(host)) {
            expect(el.querySelector('[data-reference-remove]').classList).toContain('z-10');
        }
        expect([...fade(host, 'end').classList].some(name => /^z-/.test(name))).toBe(false);
    });

    it('a few pixels scrolled are enough: the first card is already cut', async () => {
        const { host } = await nine();
        lay(row(host), { scrollWidth: 648, clientWidth: 326 });

        await scrollTo(row(host), 6);
        await expectFades(host, { start: true, end: true });

        await scrollTo(row(host), 316);
        await expectFades(host, { start: true, end: true });
    });

    it('follows the row itself: it narrows with no window resize (a side panel opens), the fade comes', async () => {
        const observed = [];
        globalThis.ResizeObserver = class {
            constructor(callback) {
                this.callback = callback;
            }

            observe(el) {
                observed.push({ el, callback: this.callback });
            }

            disconnect() {}
        };

        try {
            const { host } = await nine();
            expect(observed.map(found => found.el)).toEqual([row(host)]);

            lay(row(host), { scrollWidth: 648, clientWidth: 700 });
            observed[0].callback([]);
            await drawn();
            await expectFades(host, { start: false, end: false });

            // No scroll, no window resize, no change in the references: only the row's own box.
            lay(row(host), { scrollWidth: 648, clientWidth: 326 });
            observed[0].callback([]);
            await drawn();
            await expectFades(host, { start: false, end: true });
        } finally {
            delete globalThis.ResizeObserver;
        }
    });

    it('with no reference, no row and no fade', async () => {
        const { host } = await mount('imagine', imageServices(4));
        await settle();

        expect(host.querySelector('[data-reference-fade]')).toBeNull();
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
