// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, describe, expect, it, vi } from 'vitest';

// #447, what the page itself does: the real Twig of the options pane and of the
// composer's row, mounted by the real Alpine on the real studios. A file dropped
// on a thumbnail replaces that reference, the caption says the number kept and
// the add tile says the number the next one takes.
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
import { studioProjectStore } from '../../resources/assets/js/app/studio-project.js';
import Tooltip from '@ryangjchandler/alpine-tooltip/dist/module.esm.js';
import { imagineView } from '../../resources/assets/js/app/imagine.js';
import { videoView } from '../../resources/assets/js/app/video.js';

/** The Twig snippet as the browser gets it, each string in its English source. */
function renderTwig(file, from = null, to = null) {
    let twig = readFileSync(resolve(process.cwd(), file), 'utf8');

    if (from) {
        twig = twig.slice(twig.indexOf(from) + from.length);
        twig = twig.slice(0, twig.indexOf(to));
    }

    return twig
        .replace(/\{#[\s\S]*?#\}/g, '')
        .replace(/\{\{\s*p?__\((?:'[^']*',\s*)?'([^']*)'\)(?:\|e\('js'\))?\s*\}\}/g, '$1')
        .replace(/\{%[\s\S]*?%\}/g, '');
}

const options = () => renderTwig(
    'resources/views/snippets/studio-options-fields.twig',
    '{% if references|default(false) %}',
    '{% endif %}',
);
const composer = () => renderTwig('resources/views/snippets/composer-attachments.twig');

const videoServices = [{
    key: 'svc',
    name: 'Svc',
    models: [{ key: 'video/a', name: 'A', granted: true, config: { frames: { limit: 4, reference_tag: 'Image', reference_mode: 'image_urls' } } }],
}];
const imageServices = [{
    key: 'svc',
    name: 'Svc',
    models: [{ key: 'image/a', name: 'A', granted: true, config: { images: { limit: 3 } } }],
}];

let started = false;
const settle = () => new Promise(done => setTimeout(done, 0));

async function mount(html, studioName, catalog) {
    if (!started) {
        window.Alpine = Alpine;
        Alpine.store('studioProject', studioProjectStore());
        Alpine.plugin(Tooltip);
        imagineView();
        videoView();
        Alpine.start();
        started = true;
    }

    window.__services = catalog;
    const host = document.createElement('div');
    host.setAttribute('x-data', `${studioName}(null, window.__services, null, {})`);
    host.innerHTML = html;
    document.body.appendChild(host);
    await settle();

    return { host, studio: Alpine.$data(host) };
}

const png = name => new File(['x'], name, { type: 'image/png' });
const fileFrames = names => names.map(name => ({ source: 'file', file: png(`${name}.png`) }));

/** What the browser sends a thumbnail when a file is let go over it. */
function dropFile(target, file) {
    const event = new Event('drop', { bubbles: true, cancelable: true });
    Object.defineProperty(event, 'dataTransfer', { value: { files: [file] } });
    target.dispatchEvent(event);

    return event;
}

/** A browser only lets a drop happen where the dragover was refused its default. */
function dragOver(target) {
    const event = new Event('dragover', { bubbles: true, cancelable: true });
    target.dispatchEvent(event);

    return event;
}

/** The options pane's thumbnails, in order: frame and caption text. */
const paneThumbs = host => [...host.querySelectorAll('div.w-28.h-36')].map(frame => ({
    frame,
    src: frame.querySelector('img')?.getAttribute('src'),
    caption: frame.parentElement.querySelector(':scope > span > span').textContent.trim(),
}));
/** The composer's expanded row: one chip per reference, the one that holds the remove button. */
const rowChips = host => [...host.querySelectorAll('img')].map(img => img.closest('span.group'));

afterEach(() => {
    document.body.innerHTML = '';
    storage.clear();
});

describe('options pane, Video Studio', () => {
    it('a file dropped on the 2nd thumbnail replaces it: same caption, the others untouched', async () => {
        const { host, studio } = await mount(options(), 'video', videoServices);
        studio.frameItems = fileFrames(['a', 'b', 'c']);
        await settle();

        const second = paneThumbs(host)[1].frame;
        expect(dragOver(second).defaultPrevented).toBe(true);

        const outside = vi.fn();
        host.addEventListener('drop', outside);
        const drop = dropFile(second, png('new.png'));
        await settle();

        expect(drop.defaultPrevented).toBe(true);
        // The drop stays on the thumbnail: nothing around it takes the file a second time.
        expect(outside).not.toHaveBeenCalled();
        expect(studio.frameItems.map(entry => entry.file.name)).toEqual(['a.png', 'new.png', 'c.png']);
        expect(paneThumbs(host).map(thumb => [thumb.src, thumb.caption])).toEqual([
            ['blob:a.png', '@Image1'],
            ['blob:new.png', '@Image2'],
            ['blob:c.png', '@Image3'],
        ]);
    });

    it('a removed reference leaves its number free: the captions keep theirs, the add tile names the free one', async () => {
        const { host, studio } = await mount(options(), 'video', videoServices);
        studio.frameItems = fileFrames(['a', 'b', 'c']);
        await settle();

        paneThumbs(host)[1].frame.querySelector('button[aria-label="Remove"]').click();
        await settle();

        expect(paneThumbs(host).map(thumb => [thumb.src, thumb.caption])).toEqual([
            ['blob:a.png', '@Image1'],
            ['blob:c.png', '@Image3'],
        ]);

        const addTile = host.querySelector('button.border-dashed');
        expect(addTile.textContent.trim()).toBe('@Image2');
    });

    it('with no number free the add tile keeps its usual words', async () => {
        const { host, studio } = await mount(options(), 'video', videoServices);
        studio.frameItems = fileFrames(['a', 'b']);
        await settle();

        expect(host.querySelector('button.border-dashed').textContent.trim()).not.toMatch(/^@/);
    });
});

describe('options pane, Image Studio', () => {
    it('a file dropped on a thumbnail replaces that image', async () => {
        const { host, studio } = await mount(options(), 'imagine', imageServices);
        studio.images = [png('a.png'), png('b.png'), png('c.png')];
        await settle();

        const first = paneThumbs(host)[0].frame;
        expect(dragOver(first).defaultPrevented).toBe(true);
        dropFile(first, png('new.png'));
        await settle();

        expect(studio.images.map(file => file.name)).toEqual(['new.png', 'b.png', 'c.png']);
        expect(paneThumbs(host).map(thumb => thumb.src)).toEqual(['blob:new.png', 'blob:b.png', 'blob:c.png']);
    });
});

describe('composer row, expanded', () => {
    it('Video Studio: a file dropped on a chip replaces that reference and nothing else takes the drop', async () => {
        const { host, studio } = await mount(composer(), 'video', videoServices);
        studio.frameItems = fileFrames(['a', 'b', 'c']);
        studio.attachmentsExpanded = true;
        await settle();

        const chips = rowChips(host);
        expect(chips).toHaveLength(3);
        expect(dragOver(chips[2]).defaultPrevented).toBe(true);

        const outside = vi.fn();
        host.addEventListener('drop', outside);
        dropFile(chips[2], png('new.png'));
        await settle();

        expect(outside).not.toHaveBeenCalled();
        expect(studio.frameItems.map(entry => entry.file.name)).toEqual(['a.png', 'b.png', 'new.png']);
        expect([...host.querySelectorAll('img')].map(img => img.getAttribute('src'))).toEqual(['blob:a.png', 'blob:b.png', 'blob:new.png']);
    });

    it('Image Studio: a file dropped on a chip replaces that image', async () => {
        const { host, studio } = await mount(composer(), 'imagine', imageServices);
        studio.images = [png('a.png'), png('b.png')];
        studio.attachmentsExpanded = true;
        await settle();

        dropFile(rowChips(host)[0], png('new.png'));
        await settle();

        expect(studio.images.map(file => file.name)).toEqual(['new.png', 'b.png']);
    });
});
