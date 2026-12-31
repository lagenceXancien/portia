// @vitest-environment jsdom

import { readFileSync } from 'node:fs';
import path from 'node:path';

import { afterAll, afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

const ROOT = process.cwd();

vi.mock('../../resources/assets/js/app/api', () => ({ default: { get: vi.fn(() => new Promise(() => {})) } }));

const { toolTemplates } = await import('../../resources/assets/js/app/templates.js');
const { PreviewElement, PreviewController } = await import('../../resources/assets/js/base/preview-element.js');
const Alpine = (await import('alpinejs')).default;
const { initMediaDownload } = await import('../../resources/assets/js/app/media-download.js');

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

/** The whole result column of video.twig, its own x-show included, up to its closing tag. */
function resultColumn() {
    const start = videoTwig.indexOf('<div class="flex flex-col gap-4 grow"');
    expect(start, 'the result column of video.twig').toBeGreaterThan(-1);

    const tag = /<div\b|<\/div>/g;
    tag.lastIndex = start;
    let depth = 0;
    for (let match; (match = tag.exec(videoTwig));) {
        depth += match[0] === '</div>' ? -1 : 1;
        if (depth === 0) {
            return videoTwig.slice(start, tag.lastIndex);
        }
    }

    throw new Error('the result column of video.twig is not closed');
}
const tabStrip = read('resources/views/snippets/tool-tabs.twig');

let paused;

beforeAll(async () => {
    window.__ = text => text;
    Alpine.magic('itemState', () => ({ inFlight: state => state === 2, terminal: state => state >= 3, failed: state => state === 4, success: state => state === 3 }));
    Alpine.magic('__', () => text => text);
    // The visible Download above the result (#449).
    initMediaDownload();

    Alpine.data('studio', () => ({
        ...toolTemplates,
        init() {},
        activeTab: null,
        item: null,
        isProcessing: false,
        form: null,
        sourceVideo: null,
        sourceAudio: null,
        adapter: null,
        promptExpanded: false,
        promptOverflows: false,
        stepCreation: vi.fn(),
        preview: { id: 'v1', object: 'video', state: 3, title: 'clip', output_file: { url: 'https://cdn.test/v.mp4' }, params: {} },
        creations: [],
        tabs: () => ({ templates: true, community: true }),
        loadTab: vi.fn(),
    }));

    document.body.innerHTML = `<main x-data="studio">${untwig(tabStrip)}${untwig(resultColumn())}</main>`;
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
    // x-show hides and shows on a later animation frame: let a pending hide land before
    // showing again, or jsdom can run the hide after the show and leave the result hidden.
    const result = () => document.querySelector('main [x-show="!activeTab"]').style.display;
    const studioData = Alpine.$data(document.querySelector('main'));
    if (studioData.activeTab) {
        await vi.waitFor(() => expect(result()).toBe('none'));
    }
    studioData.activeTab = null;
    await vi.waitFor(() => expect(result()).toBe(''));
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

    it('only hides the result when a tab opens: the player stays in the page, paused', async () => {
        const video = player();

        button('Creations').click();
        await Alpine.nextTick();

        expect(paused).toContain(video);
        expect(video.isConnected).toBe(true);
        await vi.waitFor(() => expect(document.querySelector('main [x-show="!activeTab"]').style.display).toBe('none'));

        paused.length = 0;
        // jsdom never plays, so `video.paused` is always true: watch play() itself.
        const play = vi.spyOn(window.HTMLMediaElement.prototype, 'play').mockImplementation(() => Promise.resolve());
        Alpine.$data(document.querySelector('main')).closeTab();
        await Alpine.nextTick();
        await vi.waitFor(() => expect(document.querySelector('main [x-show="!activeTab"]').style.display).toBe(''));
        // Closing the tab restarts nothing.
        expect(play).not.toHaveBeenCalled();
    });

    it('the same tab button clicked again closes the tab without restarting the player', async () => {
        const play = vi.spyOn(window.HTMLMediaElement.prototype, 'play').mockImplementation(() => Promise.resolve());

        button('Community').click();
        await vi.waitFor(() => expect(document.querySelector('main [x-show="!activeTab"]').style.display).toBe('none'));
        button('Community').click();
        await vi.waitFor(() => expect(document.querySelector('main [x-show="!activeTab"]').style.display).toBe(''));

        expect(Alpine.$data(document.querySelector('main')).activeTab).toBe(null);
        expect(play).not.toHaveBeenCalled();
    });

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

// The callers that lost their own pause (bc8264b4): the composer reference thumbnails and the
// details sidebar thumbnails open the real viewer, which must silence the page player itself.
describe('the other viewer openers, with the real viewer', () => {
    let controller;
    let pagePlayer;

    beforeAll(() => {
        class CallersPreview extends PreviewElement {}
        customElements.define('x-preview-callers', CallersPreview);
        const el = document.createElement('x-preview-callers');
        document.body.appendChild(el);
        controller = new PreviewController(el);
        Alpine.magic('insights', () => ({ generationParams: () => [] }));
    });

    beforeEach(() => {
        window.preview = controller;
        pagePlayer = document.createElement('video');
        pagePlayer.setAttribute('data-creation-player', '');
        document.body.appendChild(pagePlayer);
    });

    afterEach(() => {
        controller.close();
        pagePlayer.remove();
    });

    it('a composer reference thumbnail (previewReference) pauses the page player', async () => {
        const { modelParamBindings } = await import('../../resources/assets/js/app/model-params.js');
        const entry = { item: { key: 'r', url: 'https://cdn.test/r.png', name: 'r' }, slot: { label: 'Reference' }, index: 0 };
        // The composer's own bindings, with one reference in them; no pauseCreationPlayback.
        const composer = Object.assign(modelParamBindings(), { referenceItems: () => [entry] });

        composer.previewReference(entry);

        expect(controller.el.classList.contains('open')).toBe(true);
        expect(paused).toContain(pagePlayer);
    });

    it('a details sidebar thumbnail (generation-params.twig) pauses the page player', async () => {
        Alpine.data('plainDetails', () => ({ init() {}, item: { input_files: [{ url: 'https://cdn.test/ref.png', size: 10, meta: { name: 'ref' } }], params: {} } }));
        const root = document.createElement('section');
        root.innerHTML = `<div x-data="plainDetails">${untwig(read('resources/views/snippets/details/generation-params.twig'))}</div>`;
        document.body.appendChild(root);
        await Alpine.nextTick();
        await Alpine.nextTick();

        root.querySelector('button img').closest('button').click();

        expect(controller.el.classList.contains('open')).toBe(true);
        expect(paused).toContain(pagePlayer);
        Alpine.destroyTree(root);
        root.remove();
    });

    it('"Open in full size" in the studio, with the real viewer, leaves the result paused', () => {
        button('Open in full size').click();

        expect(controller.el.classList.contains('open')).toBe(true);
        expect(paused).toContain(player());
    });
});
