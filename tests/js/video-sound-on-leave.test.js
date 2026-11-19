// @vitest-environment jsdom

import { readFileSync } from 'node:fs';
import path from 'node:path';

import { afterAll, afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

const ROOT = process.cwd();

vi.mock('../../resources/assets/js/app/api', () => ({ default: { get: vi.fn(() => new Promise(() => {})) } }));

const { toolTemplates } = await import('../../resources/assets/js/app/templates.js');
const { PreviewElement, PreviewController } = await import('../../resources/assets/js/base/preview-element.js');
const Alpine = (await import('alpinejs')).default;

/**
 * #438: the real markup, not a hand-built DOM. The result player and the
 * "Open in full size" button come from video.twig, the tab strip from
 * tool-tabs.twig; Twig tags are stripped and the labels kept, then Alpine
 * runs them against the real mixin.
 */
const read = file => readFileSync(path.join(ROOT, file), 'utf8');

function untwig(source) {
    return source
        .replace(/\{#[\s\S]*?#\}/g, '')
        .replace(/\{\{\s*(?:p__|__)\((?:'[^']*',\s*)?'([^']*)'\)\s*\}\}/g, '$1')
        .replace(/\{\{[\s\S]*?\}\}/g, '#')
        .replace(/\{%[\s\S]*?%\}/g, '');
}

const videoTwig = read('resources/views/templates/app/video.twig');
const resultBlock = videoTwig.match(/<template x-for="file in \(preview\.output_file[\s\S]*?<\/template>/)?.[0];
const tabStrip = read('resources/views/snippets/tool-tabs.twig');

let paused;

beforeAll(async () => {
    expect(resultBlock, 'the result player block of video.twig').toBeTruthy();

    Alpine.data('studio', () => ({
        ...toolTemplates,
        init() {},
        activeTab: null,
        item: null,
        preview: { id: 'v1', object: 'video', output_file: { url: 'https://cdn.test/v.mp4' } },
        creations: [],
        tabs: () => ({ templates: true, community: true }),
        loadTab: vi.fn(),
    }));

    document.body.innerHTML = `<main x-data="studio">${untwig(tabStrip)}<div x-show="!activeTab">${untwig(resultBlock)}</div></main>`;
    window.Alpine = Alpine;
    Alpine.start();
    await Alpine.nextTick();
});

// Alpine's cleanups run while jsdom still has a document.
afterAll(async () => {
    Alpine.destroyTree(document.querySelector('main'));
    document.body.innerHTML = '';
    await Alpine.nextTick();
});

beforeEach(() => {
    paused = [];
    vi.spyOn(window.HTMLMediaElement.prototype, 'pause').mockImplementation(function () { paused.push(this); });
    window.preview = { open: vi.fn(() => paused.slice()) };
});

afterEach(async () => {
    Alpine.$data(document.querySelector('main')).activeTab = null;
    await Alpine.nextTick();
    vi.restoreAllMocks();
});

const player = () => document.querySelector('main video');
const button = name => [...document.querySelectorAll('main button')]
    .find(b => b.textContent.trim() === name || b.getAttribute('aria-label') === name);

describe('the Video Studio result player (video.twig + mixin)', () => {
    it('is paused by "Open in full size" before the viewer opens', () => {
        expect(player()).toBeTruthy();

        button('Open in full size').click();

        expect(window.preview.open).toHaveBeenCalledTimes(1);
        // What had been paused at the moment the viewer was asked to open.
        expect(window.preview.open.mock.results[0].value).toContain(player());
    });

    for (const tab of ['Creations', 'Templates', 'Community']) {
        it(`is paused when the ${tab} tab opens over it`, () => {
            const video = player();
            expect(video).toBeTruthy();

            button(tab).click();

            expect(paused).toContain(video);
            expect(Alpine.$data(document.querySelector('main')).activeTab).toBe(tab.toLowerCase());
        });
    }

    it('pauses every marked player, not only the first', () => {
        const second = document.createElement('audio');
        second.setAttribute('data-creation-player', '');
        document.querySelector('main').appendChild(second);

        button('Creations').click();

        expect(paused).toEqual(expect.arrayContaining([player(), second]));
        second.remove();
    });
});

describe('the viewer, closed three ways', () => {
    let controller;

    beforeAll(() => {
        customElements.define('x-preview-test', PreviewElement);
        const el = document.createElement('x-preview-test');
        document.body.appendChild(el);
        controller = new PreviewController(el);
    });

    const open = () => {
        controller.open({ src: 'https://cdn.test/v.mp4', title: 'v', type: 'video' });
        const video = controller.el.getVideo();
        expect(video).toBeTruthy();
        return video;
    };

    it('the cross pauses its video and empties it', () => {
        const video = open();
        controller.el.querySelector('.close').click();
        expect(paused).toContain(video);
        expect(controller.state).toBeNull();
        expect(controller.el.getVideo()).toBeNull();
    });

    it('Escape pauses its video and empties it', () => {
        const video = open();
        document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        expect(paused).toContain(video);
        expect(controller.state).toBeNull();
        expect(controller.el.getVideo()).toBeNull();
    });

    it('a click on the background pauses its video and empties it', () => {
        const video = open();
        controller.el.querySelector('.backdrop').click();
        expect(paused).toContain(video);
        expect(controller.state).toBeNull();
        expect(controller.el.getVideo()).toBeNull();
    });
});

describe('a control inside a nested component', () => {
    it('still pauses the player: $root there is the nested component, not the studio', async () => {
        Alpine.data('outerStudio', () => ({ ...toolTemplates, init() {}, activeTab: null, loadTab: vi.fn(), creations: [] }));
        const root = document.createElement('section');
        root.innerHTML = '<div x-data="outerStudio"><header x-data="{}"><button type="button" @click="selectTab(\'creations\')">go</button></header><video data-creation-player></video></div>';
        document.body.appendChild(root);
        await Alpine.nextTick();

        root.querySelector('button').click();

        expect(paused).toContain(root.querySelector('video'));
        Alpine.destroyTree(root);
        root.remove();
    });
});

describe('the composer reference thumbnails (model-params.js)', () => {
    it('pause the page player before the viewer opens, and open without the mixin', async () => {
        const { modelParamBindings } = await import('../../resources/assets/js/app/model-params.js');
        const { previewReference } = modelParamBindings();
        const entry = { item: { file: { src: 'https://cdn.test/r.png', type: 'image' } }, slot: {} };
        const calls = [];
        window.preview = { open: vi.fn(() => calls.slice()) };

        previewReference.call({ pauseCreationPlayback: () => calls.push('paused') }, entry);
        expect(window.preview.open.mock.results[0].value).toEqual(['paused']);

        previewReference.call({}, entry);
        expect(window.preview.open).toHaveBeenCalledTimes(2);
    });
});

describe('the details sidebar thumbnails (generation-params.twig)', () => {
    const params = untwig(read('resources/views/snippets/details/generation-params.twig'));
    const files = [{ url: 'https://cdn.test/ref.png', size: 10, meta: { name: 'ref' } }];

    beforeAll(() => {
        Alpine.magic('insights', () => ({ generationParams: () => [] }));
    });

    async function mount(data) {
        const root = document.createElement('section');
        root.innerHTML = `<div x-data="${data}">${params}<video data-creation-player></video></div>`;
        document.body.appendChild(root);
        await Alpine.nextTick();
        await Alpine.nextTick();
        return root;
    }

    const thumb = root => root.querySelector('button img').closest('button');

    it('pauses the page player before the viewer opens on an input file', async () => {
        Alpine.data('detailsStudio', () => ({ ...toolTemplates, init() {}, item: { input_files: files, params: {} } }));
        const root = await mount('detailsStudio');

        thumb(root).click();

        expect(window.preview.open).toHaveBeenCalledTimes(1);
        expect(window.preview.open.mock.results[0].value).toContain(root.querySelector('video'));
        Alpine.destroyTree(root);
        root.remove();
    });

    it('still opens the viewer in a detail pane without the mixin', async () => {
        Alpine.data('plainDetails', () => ({ init() {}, item: { input_files: files, params: {} } }));
        const root = await mount('plainDetails');

        thumb(root).click();

        expect(window.preview.open).toHaveBeenCalledTimes(1);
        Alpine.destroyTree(root);
        root.remove();
    });
});
