// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';

// #447, second part (owner's decisions of 30/11): a reference card dragged onto
// another takes its place, and the prompt's tags are rewritten so each one still
// names the same picture. The arrows stay, for the keyboard. The real cards
// snippet inside the composer's box, and the real options pane, mounted by the
// real Alpine on the real Video and Image Studios; the request is the one
// submit() hands to postBatch().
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
const registry = JSON.parse(read('config/registry/base.json'));

/** A model's card from the real registry. */
function card(key) {
    let found = null;
    const walk = node => {
        if (found || !node || typeof node !== 'object') {
            return;
        }
        if (node.key === key && node.config) {
            found = node;
            return;
        }
        Object.values(node).forEach(walk);
    };
    walk(registry);

    return found;
}

function renderTwig(file, from = null, to = null) {
    let twig = read(file);

    if (from) {
        twig = twig.slice(twig.indexOf(from) + from.length);
        twig = twig.slice(0, twig.indexOf(to));
    }

    return twig
        .replace(/\{#[\s\S]*?#\}/g, '')
        .replace(/\{\{\s*p?__\((?:'[^']*',\s*)?'([^']*)'\)(?:\|e\('js'\))?\s*\}\}/g, '$1')
        .replace(/\{%[\s\S]*?%\}/g, '');
}

/** The cards inside the composer's box, whose own drop attributes are read from the page. */
function composerHtml() {
    const box = read('resources/views/snippets/media-composer.twig')
        .match(/\{% if attachments\|default\(false\) %\}((?:\s+@[a-z.]+(?:="[^"]*")?)+)\{% endif %\}>/);
    if (!box || !box[1].includes('dropOnReferences($event)')) {
        throw new Error('The composer box no longer takes dropped files: update this test.');
    }

    return `<div data-composer-box${box[1]}>${renderTwig('resources/views/snippets/composer-reference-cards.twig')}</div>`;
}

const paneHtml = () => renderTwig(
    'resources/views/snippets/studio-options-fields.twig',
    '{% if references|default(false) %}',
    '{% endif %}',
);

const services = config => [{ key: 'svc', name: 'Svc', models: [{ key: 'video/a', name: 'A', granted: true, config }] }];
const seedance = () => card('bytedance/seedance-2.5').config;
const tagged = (limit = 4) => ({ frames: { limit, mime: ['image/png'], reference_tag: 'Image', reference_mode: 'image_urls' } });
const withVideos = (tag = 'Video') => ({
    frames: { limit: 9, mime: ['image/png'], reference_tag: 'Image', reference_mode: 'image_urls' },
    media_inputs: [{ key: 'reference_videos', field: 'video_urls', mime: ['video/mp4'], limit: 3, ...(tag ? { reference_tag: tag } : {}) }],
});
const startEnd = () => ({ frames: { limit: 2, labels: [{ short: 'Start', label: 'Start frame' }, { short: 'End', label: 'End frame' }] } });

let started = false;
let viewer;

beforeAll(() => {
    customElements.define('preview-element', PreviewElement);
});

const settle = (ms = 0) => new Promise(done => setTimeout(done, ms));

async function mount(studioName, catalog, html = composerHtml()) {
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

    const studio = Alpine.$data(host);
    if (studioName === 'video') {
        studio.workflow = 'video.create';
    }
    await settle();

    return { host, studio, viewerEl: el };
}

const png = name => new File(['x'], name, { type: 'image/png' });
const mp4 = name => new File(['x'], name, { type: 'video/mp4' });
const frames = names => names.map(name => ({ source: 'file', file: png(`${name}.png`) }));
const letters = count => frames('abcdefghi'.slice(0, count).split(''));

const cards = host => [...host.querySelectorAll('[data-reference-card]')];
const fileName = src => src.replace(/^blob:/, '').replace(/#\d+$/, '').replace(/\.(png|mp4)$/, '');
const pictures = host => cards(host).map(el => fileName(el.querySelector('img, video').getAttribute('src')));
const tags = host => cards(host).map(el => el.querySelector('[data-reference-tag]').textContent.trim());
const frameNames = studio => studio.frameItems.map(entry => (entry.file ? entry.file.name : entry.resource.title).replace('.png', ''));

/** What a browser hands every event of one drag: the data the page put in it, never a file for a drag of the page's own. */
function transferOf(files = []) {
    const data = new Map();

    return {
        files,
        get types() {
            return files.length ? ['Files'] : [...data.keys()];
        },
        setData: (type, value) => data.set(type, String(value)),
        getData: type => data.get(type) ?? '',
        clearData: () => data.clear(),
        setDragImage: vi.fn(),
        effectAllowed: 'uninitialized',
        dropEffect: 'none',
    };
}

function fire(target, type, dataTransfer, extra = {}) {
    const event = new Event(type, { bubbles: true, cancelable: true });
    Object.defineProperty(event, 'dataTransfer', { value: dataTransfer });
    for (const [key, value] of Object.entries(extra)) {
        Object.defineProperty(event, key, { value });
    }
    target.dispatchEvent(event);

    return event;
}

/**
 * A card dragged with the pointer and let go over `target`, as a browser does
 * it: nothing starts on an element that is not draggable, and the drop only
 * happens where the dragover was refused its default. Returns what happened.
 */
async function drag(source, target) {
    const origin = source.closest('[draggable="true"]');
    if (!origin) {
        return { started: false, dropped: false };
    }

    const transfer = transferOf();
    fire(source, 'dragstart', transfer);
    await settle();

    const over = fire(target, 'dragover', transfer);
    await settle();
    const dropped = over.defaultPrevented;
    if (dropped) {
        fire(target, 'drop', transfer);
    }
    // The card may have been drawn again by the move: the browser still ends the drag.
    fire(origin.isConnected ? origin : document.body, 'dragend', transfer);
    await settle();

    return { started: true, dropped, transfer };
}

async function dropFiles(target, ...files) {
    const event = fire(target, 'drop', transferOf(files));
    await settle();

    return event;
}

/** The request submit() builds, without leaving the page. */
async function sent(studio) {
    studio.postBatch = vi.fn(() => new Promise(() => {}));
    studio.rememberModel = vi.fn();
    studio.isProcessing = false;
    await studio.submit();
    expect(studio.postBatch, 'the request leaves').toHaveBeenCalledTimes(1);

    return studio.postBatch.mock.calls[0][1];
}

const sentFrames = body => body.getAll('frames[]').map(file => file.name.replace('.png', ''));

afterEach(() => {
    viewer?.close();
    document.body.innerHTML = '';
    delete window.preview;
    storage.clear();
    toast.show.mockClear();
    toast.error.mockClear();
});

describe('a card dragged onto another takes its place', () => {
    it('Seedance 2.5, the 5th onto the 2nd: the three in between shift by one, the prompt follows, the request has the new order', async () => {
        const { host, studio } = await mount('video', services(seedance()));
        studio.frameItems = letters(8);
        studio.prompt = 'The dog from @image5 meets @image2, then @image3 and @image4, under @image8';
        await settle();
        expect(tags(host)).toEqual(['@Image1', '@Image2', '@Image3', '@Image4', '@Image5', '@Image6', '@Image7', '@Image8']);

        const result = await drag(cards(host)[4], cards(host)[1]);

        expect(result).toMatchObject({ started: true, dropped: true });
        expect(pictures(host)).toEqual(['a', 'e', 'b', 'c', 'd', 'f', 'g', 'h']);
        expect(tags(host)).toEqual(['@Image1', '@Image2', '@Image3', '@Image4', '@Image5', '@Image6', '@Image7', '@Image8']);
        // e was @image5 and is @image2; b, c, d were 2, 3, 4 and are 3, 4, 5; h has not moved.
        expect(studio.prompt).toBe('The dog from @image2 meets @image3, then @image4 and @image5, under @image8');

        const body = await sent(studio);
        expect(sentFrames(body)).toEqual(['a', 'e', 'b', 'c', 'd', 'f', 'g', 'h']);
        expect(body.get('prompt')).toBe('The dog from @image2 meets @image3, then @image4 and @image5, under @image8');
    });

    it('towards the end too: the 1st onto the 3rd, the two it passes come back by one', async () => {
        const { host, studio } = await mount('video', services(tagged(4)));
        studio.frameItems = letters(4);
        studio.prompt = '@image1 @image2 @image3 @image4';
        await settle();

        await drag(cards(host)[0], cards(host)[2]);

        expect(pictures(host)).toEqual(['b', 'c', 'a', 'd']);
        expect(studio.prompt).toBe('@image3 @image1 @image2 @image4');
    });

    it('the drag starts on the picture, the pointer lets go on the tag: the cards around them move', async () => {
        const { host, studio } = await mount('video', services(tagged(4)));
        studio.frameItems = letters(3);
        await settle();

        await drag(cards(host)[2].querySelector('img'), cards(host)[0].querySelector('[data-reference-tag]'));

        expect(frameNames(studio)).toEqual(['c', 'a', 'b']);
    });

    it('a Library picture and files move alike, and the request says where the Library one sits', async () => {
        const { host, studio } = await mount('video', services(tagged(4)));
        studio.frameItems = [
            ...letters(2),
            { source: 'library', resource: { id: 'lib-1', title: 'lib', output_file: { url: 'blob:lib.png' } } },
        ];
        studio.prompt = '@image3 then @image1';
        await settle();

        await drag(cards(host)[2], cards(host)[0]);

        expect(pictures(host)).toEqual(['lib', 'a', 'b']);
        expect(studio.prompt).toBe('@image1 then @image2');
        const body = await sent(studio);
        expect(body.getAll('frame_library_item_ids[]')).toEqual(['lib-1']);
        expect(body.getAll('frame_library_item_positions[]').map(Number)).toEqual([0]);
        expect(sentFrames(body)).toEqual(['a', 'b']);
    });

    it('a card let go on itself, or on nothing, changes nothing', async () => {
        const { host, studio } = await mount('video', services(tagged(4)));
        studio.frameItems = letters(3);
        studio.prompt = '@image1 @image2';
        await settle();

        const onItself = await drag(cards(host)[1], cards(host)[1]);
        expect(onItself).toMatchObject({ started: true, dropped: false });

        // Dragged out and let go nowhere: the next drag is not confused by it.
        const transfer = transferOf();
        fire(cards(host)[0], 'dragstart', transfer);
        fire(cards(host)[0], 'dragend', transfer);
        await settle();

        expect(frameNames(studio)).toEqual(['a', 'b', 'c']);
        expect(studio.prompt).toBe('@image1 @image2');
    });
});

describe('the tags of the prompt keep naming the same picture', () => {
    it('two pictures that swap are each rewritten once; a longer number and other words are left alone', async () => {
        const { host, studio } = await mount('video', services(tagged(4)));
        studio.frameItems = letters(3);
        studio.prompt = '@image1 with @image2, not @image12 nor @image21, @images1, @imagery2, @video1, image1, mail me@image.com';
        await settle();

        await drag(cards(host)[1], cards(host)[0]);

        expect(pictures(host)).toEqual(['b', 'a', 'c']);
        expect(studio.prompt).toBe('@image2 with @image1, not @image12 nor @image21, @images1, @imagery2, @video1, image1, mail me@image.com');
    });

    it('#image and capitals are the same tag for the server: rewritten, in the spelling the user chose', async () => {
        const { host, studio } = await mount('video', services(tagged(4)));
        studio.frameItems = letters(3);
        studio.prompt = '#image1 beside @IMAGE2 and @Image3';
        await settle();

        await drag(cards(host)[2], cards(host)[0]);

        expect(studio.prompt).toBe('#image2 beside @IMAGE3 and @Image1');
    });

    it('a prompt that cites no moved picture is not touched', async () => {
        const { host, studio } = await mount('video', services(tagged(4)));
        studio.frameItems = letters(4);
        studio.prompt = 'only @image4 here';
        await settle();

        await drag(cards(host)[1], cards(host)[0]);

        expect(frameNames(studio)).toEqual(['b', 'a', 'c', 'd']);
        expect(studio.prompt).toBe('only @image4 here');
    });

    it('Kling 3 (elements): @Element and its @image spelling both follow, in the storyboard shots as in the prompt', async () => {
        const { host, studio } = await mount('video', services(card('fal-ai/kling-video/v3/pro').config));
        studio.frameItems = letters(3);
        studio.prompt = 'the hero @Element1 runs to @image3';
        studio.params.multi_prompt = [
            { prompt: 'wide shot of @Element1', duration: 3 },
            { prompt: 'close-up on @element3 and @Element2', duration: 5 },
        ];
        await settle();
        expect(tags(host)).toEqual(['@Element1', '@Element2', '@Element3']);

        await drag(cards(host)[2], cards(host)[0]);

        expect(pictures(host)).toEqual(['c', 'a', 'b']);
        expect(studio.prompt).toBe('the hero @Element2 runs to @image1');
        expect(studio.params.multi_prompt).toEqual([
            { prompt: 'wide shot of @Element2', duration: 3 },
            { prompt: 'close-up on @element1 and @Element3', duration: 5 },
        ]);
    });

    it('the storyboard held as the text of its JSON field is rewritten too, and stays that JSON', async () => {
        const { host, studio } = await mount('video', services(card('fal-ai/kling-video/v3/pro').config));
        studio.frameItems = letters(2);
        studio.prompt = 'a city at night';
        studio.params.multi_prompt = JSON.stringify([{ prompt: 'close-up on @Element2', duration: 3 }]);
        await settle();

        await drag(cards(host)[1], cards(host)[0]);

        expect(JSON.parse(studio.params.multi_prompt)).toEqual([{ prompt: 'close-up on @Element1', duration: 3 }]);
        expect(studio.prompt).toBe('a city at night');
    });

    it('Kling O3 reads @element2 as the 2nd picture too: it follows the picture like @image2', async () => {
        const { host, studio } = await mount('video', services(card('fal-ai/kling-video/o3/pro').config));
        studio.frameItems = letters(3);
        studio.prompt = '@element2 walks past @image1';
        await settle();
        expect(tags(host)).toEqual(['@Image1', '@Image2', '@Image3']);

        await drag(cards(host)[1], cards(host)[0]);

        expect(studio.prompt).toBe('@element1 walks past @image2');
    });

    it('a model whose pictures do not answer to @element leaves that word alone', async () => {
        const { host, studio } = await mount('video', services(tagged(4)));
        studio.frameItems = letters(2);
        studio.prompt = '@element1 and @image1';
        await settle();

        await drag(cards(host)[1], cards(host)[0]);

        expect(studio.prompt).toBe('@element1 and @image2');
    });
});

describe('a free number stays where it is', () => {
    it('the numbers belong to the places: the pictures change number around the hole, the hole is still the next one filled', async () => {
        const { host, studio } = await mount('video', services(tagged(5)));
        studio.frameItems = letters(4);
        await settle();
        cards(host)[1].querySelector('[data-reference-remove]').click();
        await settle();
        expect(pictures(host)).toEqual(['a', 'c', 'd']);
        expect(tags(host)).toEqual(['@Image1', '@Image3', '@Image4']);
        studio.prompt = '@image1 @image3 @image4, and the free @image2';
        await settle();

        await drag(cards(host)[2], cards(host)[0]);

        expect(pictures(host)).toEqual(['d', 'a', 'c']);
        expect(tags(host)).toEqual(['@Image1', '@Image3', '@Image4']);
        // d: 4 -> 1, a: 1 -> 3, c: 3 -> 4. The free number names no picture: left as written.
        expect(studio.prompt).toBe('@image3 @image4 @image1, and the free @image2');
        expect(studio.referenceSlots()[0].nextTag).toBe('@Image2');

        // Still held back while the free number is cited, as before the move.
        expect(studio.canSubmit()).toBe(false);

        studio.attachReferenceFiles(studio.referenceSlots()[0], [png('new.png')]);
        await settle();
        expect(pictures(host)).toEqual(['d', 'new', 'a', 'c']);
        expect(tags(host)).toEqual(['@Image1', '@Image2', '@Image3', '@Image4']);
        const body = await sent(studio);
        expect(sentFrames(body)).toEqual(['d', 'new', 'a', 'c']);
        expect(body.get('prompt')).toBe('@image3 @image4 @image1, and the free @image2');
    });

    it('a hole at the head of the row stays at the head', async () => {
        const { host, studio } = await mount('video', services(tagged(5)));
        studio.frameItems = letters(3);
        await settle();
        cards(host)[0].querySelector('[data-reference-remove]').click();
        await settle();
        expect(tags(host)).toEqual(['@Image2', '@Image3']);
        studio.prompt = '@image2 and @image3';

        await drag(cards(host)[1], cards(host)[0]);

        expect(pictures(host)).toEqual(['c', 'b']);
        expect(tags(host)).toEqual(['@Image2', '@Image3']);
        expect(studio.prompt).toBe('@image3 and @image2');
    });
});

describe('a « Not sent » card is outside the order', () => {
    it('it cannot be dragged, takes no card, and the sent ones still move among themselves', async () => {
        const { host, studio } = await mount('video', services(tagged(3)));
        studio.frameItems = letters(4);
        studio.prompt = '@image1 @image3';
        await settle();
        expect(cards(host).map(el => !!el.querySelector('[data-reference-held]'))).toEqual([false, false, false, true]);
        expect(cards(host).map(el => el.getAttribute('draggable'))).toEqual(['true', 'true', 'true', null]);

        expect(await drag(cards(host)[3], cards(host)[0])).toMatchObject({ started: false });
        expect(await drag(cards(host)[0], cards(host)[3])).toMatchObject({ started: true, dropped: false });
        expect(frameNames(studio)).toEqual(['a', 'b', 'c', 'd']);
        expect(studio.prompt).toBe('@image1 @image3');

        await drag(cards(host)[0], cards(host)[2]);
        expect(frameNames(studio)).toEqual(['b', 'c', 'a', 'd']);
        expect(studio.prompt).toBe('@image3 @image2');
        expect(cards(host).map(el => !!el.querySelector('[data-reference-held]'))).toEqual([false, false, false, true]);
    });

    it('a file dropped on it still replaces it', async () => {
        const { host, studio } = await mount('video', services(tagged(2)));
        studio.frameItems = letters(3);
        await settle();

        await dropFiles(cards(host)[2], png('new.png'));

        expect(frameNames(studio)).toEqual(['a', 'b', 'new']);
    });
});

describe('a file from the desktop is not a card', () => {
    it('a file dropped on a card that can be dragged replaces it, and moves nothing', async () => {
        const { host, studio } = await mount('video', services(tagged(4)));
        studio.frameItems = letters(3);
        studio.prompt = '@image1 @image2';
        await settle();

        const over = fire(cards(host)[1], 'dragover', transferOf([png('new.png')]));
        expect(over.defaultPrevented).toBe(true);
        await dropFiles(cards(host)[1], png('new.png'));

        expect(frameNames(studio)).toEqual(['a', 'new', 'c']);
        expect(studio.prompt).toBe('@image1 @image2');
    });

    it('a dragged card replaces nothing and adds nothing: the same pictures, in another order, with no refusal said', async () => {
        const { host, studio } = await mount('video', services(tagged(4)));
        studio.frameItems = letters(3);
        await settle();
        const before = [...studio.frameItems.map(entry => entry.file)];

        const { transfer } = await drag(cards(host)[0], cards(host)[1]);

        expect(studio.frameItems).toHaveLength(3);
        expect(studio.frameItems.map(entry => entry.file)).toEqual([before[1], before[0], before[2]]);
        expect(toast.show).not.toHaveBeenCalled();
        // The drag carries a mark of the page's own, no address a text field would paste.
        expect(transfer.types).toEqual(['application/x-reference-card']);
    });

    it('the picture\'s address a browser puts in the drag of an image is taken out: only the mark is left', async () => {
        const { host, studio } = await mount('video', services(tagged(4)));
        studio.frameItems = letters(2);
        await settle();

        // A drag that starts on an <img> comes with its address and its HTML, which a text field would paste.
        const transfer = transferOf();
        transfer.setData('text/uri-list', 'blob:a.png');
        transfer.setData('text/html', '<img src="blob:a.png">');
        transfer.setData('text/plain', 'blob:a.png');
        fire(cards(host)[0].querySelector('img'), 'dragstart', transfer);
        await settle();

        expect(transfer.types).toEqual(['application/x-reference-card']);
        expect(transfer.getData('text/plain')).toBe('');
        fire(cards(host)[0], 'dragend', transfer);
    });

    it('a card let go on the box beside the cards is not taken for a file: nothing added, nothing said', async () => {
        const { host, studio } = await mount('video', services(tagged(4)));
        studio.frameItems = letters(2);
        await settle();

        const transfer = transferOf();
        fire(cards(host)[0], 'dragstart', transfer);
        fire(host.querySelector('[data-reference-cards]'), 'drop', transfer);
        fire(cards(host)[0], 'dragend', transfer);
        await settle();

        expect(frameNames(studio)).toEqual(['a', 'b']);
        expect(toast.show).not.toHaveBeenCalled();
    });

    it('a file that arrives while a drag was left unfinished is still a file: it replaces', async () => {
        const { host, studio } = await mount('video', services(tagged(4)));
        studio.frameItems = letters(3);
        await settle();

        // The browser lost the end of the drag (the window lost the pointer).
        fire(cards(host)[0], 'dragstart', transferOf());
        await settle();
        // Over the very card that drag had picked up, where a card could not be let go.
        expect(fire(cards(host)[0], 'dragover', transferOf([png('new.png')])).defaultPrevented).toBe(true);
        await dropFiles(cards(host)[0], png('new.png'));

        expect(frameNames(studio)).toEqual(['new', 'b', 'c']);
    });

    it('after a move, a file dropped on the moved card replaces it at its new number', async () => {
        const { host, studio } = await mount('video', services(tagged(4)));
        studio.frameItems = letters(3);
        await settle();

        await drag(cards(host)[2], cards(host)[0]);
        await dropFiles(cards(host)[0], png('new.png'));

        expect(frameNames(studio)).toEqual(['new', 'a', 'b']);
        expect(tags(host)).toEqual(['@Image1', '@Image2', '@Image3']);
    });
});

describe('the zones that can be put in order', () => {
    it('reference videos the prompt cites by number move among themselves, and @video follows while @image does not', async () => {
        const { host, studio } = await mount('video', services(withVideos('Video')));
        studio.frameItems = letters(2);
        studio.media = { reference_videos: ['v1', 'v2', 'v3'].map(name => mp4(`${name}.mp4`)) };
        studio.prompt = '@image1 dances like @video1, then @video3';
        await settle();
        expect(pictures(host)).toEqual(['a', 'b', 'v1', 'v2', 'v3']);

        await drag(cards(host)[4], cards(host)[2]);

        expect(pictures(host)).toEqual(['a', 'b', 'v3', 'v1', 'v2']);
        expect(studio.prompt).toBe('@image1 dances like @video2, then @video1');
        const body = await sent(studio);
        expect(body.getAll('media_reference_videos[]').map(file => file.name)).toEqual(['v3.mp4', 'v1.mp4', 'v2.mp4']);
        expect(sentFrames(body)).toEqual(['a', 'b']);
    });

    it('a card does not leave its zone: a picture let go on a video moves nothing', async () => {
        const { host, studio } = await mount('video', services(withVideos('Video')));
        studio.frameItems = letters(2);
        studio.media = { reference_videos: ['v1', 'v2'].map(name => mp4(`${name}.mp4`)) };
        await settle();

        const result = await drag(cards(host)[0], cards(host)[3]);

        expect(result).toMatchObject({ started: true, dropped: false });
        expect(pictures(host)).toEqual(['a', 'b', 'v1', 'v2']);
    });

    it('a video zone with no number has no order to change: its cards are not draggable and have no arrows', async () => {
        const { host, studio } = await mount('video', services(withVideos(null)));
        studio.media = { reference_videos: ['v1', 'v2'].map(name => mp4(`${name}.mp4`)) };
        await settle();

        expect(cards(host).map(el => el.getAttribute('draggable'))).toEqual([null, null]);
        expect(host.querySelectorAll('[data-reference-move]')).toHaveLength(0);
        expect(await drag(cards(host)[1], cards(host)[0])).toMatchObject({ started: false });
    });

    it('Start and End frames, no tag: the End dragged onto the Start becomes the Start, and the prompt is not read', async () => {
        const { host, studio } = await mount('video', services(startEnd()));
        studio.frameItems = letters(2);
        studio.prompt = 'like @image1';
        await settle();

        await drag(cards(host)[1], cards(host)[0]);

        expect(pictures(host)).toEqual(['b', 'a']);
        expect(tags(host)).toEqual(['Start', 'End']);
        expect(studio.prompt).toBe('like @image1');
        expect(sentFrames(await sent(studio))).toEqual(['b', 'a']);
    });

    it('a single reference, or a zone of one, has nothing to move', async () => {
        const { host, studio } = await mount('video', services(tagged(4)));
        studio.frameItems = letters(1);
        await settle();

        expect(cards(host)[0].getAttribute('draggable')).toBeNull();
        expect(host.querySelectorAll('[data-reference-move]')).toHaveLength(0);
    });

    it('Image Studio: its cards are not draggable and have no arrows; a file still replaces', async () => {
        const catalog = [{ key: 'svc', name: 'Svc', models: [{ key: 'image/a', name: 'A', granted: true, config: { images: { limit: 4 } } }] }];
        const { host, studio } = await mount('imagine', catalog);
        studio.images = [png('a.png'), png('b.png'), png('c.png')];
        await settle();

        expect(cards(host).map(el => el.getAttribute('draggable'))).toEqual([null, null, null]);
        expect(host.querySelectorAll('[data-reference-move]')).toHaveLength(0);
        expect(fire(cards(host)[1], 'dragover', transferOf([png('new.png')])).defaultPrevented).toBe(true);
        await dropFiles(cards(host)[1], png('new.png'));
        expect(studio.images.map(file => file.name)).toEqual(['a.png', 'new.png', 'c.png']);
    });
});

describe('with the keyboard: the arrows of the card', () => {
    const arrow = (el, direction) => el.querySelector(`[data-reference-move="${direction}"]`);

    it('« Move back » on the 1st card puts it 2nd, the prompt follows, and the focus stays on that card\'s arrow', async () => {
        const { host, studio } = await mount('video', services(tagged(4)));
        studio.frameItems = letters(3);
        studio.prompt = '@image1 then @image2';
        await settle();
        expect(arrow(cards(host)[0], 1).getAttribute('aria-label')).toBe('Move back');
        expect(arrow(cards(host)[0], -1).getAttribute('aria-label')).toBe('Move forward');

        arrow(cards(host)[0], 1).focus();
        arrow(cards(host)[0], 1).click();
        await settle();

        expect(pictures(host)).toEqual(['b', 'a', 'c']);
        expect(studio.prompt).toBe('@image2 then @image1');
        expect(document.activeElement).toBe(arrow(cards(host)[1], 1));

        // Once more with the same key: it reaches the end, where only the way back is left.
        document.activeElement.click();
        await settle();
        expect(pictures(host)).toEqual(['b', 'c', 'a']);
        expect(studio.prompt).toBe('@image3 then @image1');
        expect(arrow(cards(host)[2], 1).disabled).toBe(true);
        expect(document.activeElement).toBe(arrow(cards(host)[2], -1));

        document.activeElement.click();
        await settle();
        expect(pictures(host)).toEqual(['b', 'a', 'c']);
        expect(studio.prompt).toBe('@image2 then @image1');
        expect(document.activeElement).toBe(arrow(cards(host)[1], -1));
    });

    it('no arrow leads out of the row, nor past the last one sent', async () => {
        const { host, studio } = await mount('video', services(tagged(2)));
        studio.frameItems = letters(3);
        await settle();

        const [first, second, held] = cards(host);
        expect([arrow(first, -1).disabled, arrow(first, 1).disabled]).toEqual([true, false]);
        expect([arrow(second, -1).disabled, arrow(second, 1).disabled]).toEqual([false, true]);
        expect(held.querySelectorAll('[data-reference-move]')).toHaveLength(0);
    });

    it('the card still opens the viewer, and its « × » still removes it, after a move', async () => {
        const { host, studio, viewerEl } = await mount('video', services(tagged(4)));
        studio.frameItems = letters(3);
        await settle();

        arrow(cards(host)[2], -1).click();
        await settle();
        expect(viewer.items ?? [], 'a move opens nothing').toHaveLength(0);

        cards(host)[1].querySelector('button').click();
        await settle();
        expect(viewer.items).toHaveLength(3);
        expect(viewer.index).toBe(1);
        expect(viewerEl.querySelector('.title').textContent).toBe('c.png');
        viewer.close();

        cards(host)[1].querySelector('[data-reference-remove]').click();
        await settle();
        expect(pictures(host)).toEqual(['a', 'b']);
    });
});

describe('the options pane keeps its arrows', () => {
    const thumbs = host => [...host.querySelectorAll('div.w-28.h-36')];
    const caption = thumb => thumb.parentElement.querySelector(':scope > span > span').textContent.trim();

    it('« Move back » on the 1st thumbnail: the same move, the same rewrite', async () => {
        const { host, studio } = await mount('video', services(tagged(4)), paneHtml());
        studio.frameItems = letters(3);
        studio.prompt = '@image1 then @image2';
        await settle();

        thumbs(host)[0].querySelector('[aria-label="Move back"]').click();
        await settle();

        expect(frameNames(studio)).toEqual(['b', 'a', 'c']);
        expect(thumbs(host).map(caption)).toEqual(['@Image1', '@Image2', '@Image3']);
        expect(studio.prompt).toBe('@image2 then @image1');
    });

    it('the last one sent cannot step onto a « Not sent » one, which has no way forward either', async () => {
        const { host, studio } = await mount('video', services(tagged(2)), paneHtml());
        studio.frameItems = letters(3);
        studio.prompt = '@image2';
        await settle();

        const [, second, held] = thumbs(host);
        expect(second.querySelector('[aria-label="Move back"]').disabled).toBe(true);
        expect(second.querySelector('[aria-label="Move forward"]').disabled).toBe(false);
        expect(held.querySelector('[aria-label="Move forward"]').disabled).toBe(true);

        // Called all the same (an old page, a script): nothing moves, the tag is not rewritten.
        studio.moveReferenceItem(studio.referenceSlots()[0], studio.referenceSlots()[0].items[1], 1);
        await settle();
        expect(frameNames(studio)).toEqual(['a', 'b', 'c']);
        expect(studio.prompt).toBe('@image2');
    });

    it('a numbered video zone gets the arrows too', async () => {
        const { host, studio } = await mount('video', services(withVideos('Video')), paneHtml());
        studio.media = { reference_videos: ['v1', 'v2'].map(name => mp4(`${name}.mp4`)) };
        studio.prompt = '@video2';
        await settle();

        thumbs(host)[1].querySelector('[aria-label="Move forward"]').click();
        await settle();

        expect(studio.media.reference_videos.map(file => file.name)).toEqual(['v2.mp4', 'v1.mp4']);
        expect(studio.prompt).toBe('@video1');
    });
});

describe('while a card is dragged', () => {
    it('the larger preview stays away, and comes back once the drag is over', async () => {
        const { host, studio } = await mount('video', services(tagged(4)));
        studio.frameItems = letters(3);
        await settle();

        cards(host)[0].querySelector('button').dispatchEvent(new Event('focus'));
        await settle();
        expect(host.querySelector('[data-reference-hover]')).not.toBeNull();

        const transfer = transferOf();
        fire(cards(host)[0], 'dragstart', transfer);
        await settle();
        expect(host.querySelector('[data-reference-hover]')).toBeNull();
        cards(host)[1].querySelector('button').dispatchEvent(new Event('focus'));
        await settle();
        expect(host.querySelector('[data-reference-hover]')).toBeNull();

        fire(cards(host)[0], 'dragend', transfer);
        await settle();
        cards(host)[1].querySelector('button').dispatchEvent(new Event('focus'));
        await settle();
        expect(host.querySelector('[data-reference-hover]').textContent).toContain('b.png');
    });

    it('the card it would take the place of is marked, and only while the pointer is on it', async () => {
        const { host, studio } = await mount('video', services(tagged(4)));
        studio.frameItems = letters(3);
        await settle();
        const marked = () => cards(host).map(el => el.classList.contains('ring-2'));

        const transfer = transferOf();
        fire(cards(host)[0], 'dragstart', transfer);
        fire(cards(host)[2], 'dragover', transfer);
        await settle();
        expect(marked()).toEqual([false, false, true]);

        fire(cards(host)[2], 'dragleave', transfer, { relatedTarget: host });
        await settle();
        expect(marked()).toEqual([false, false, false]);

        fire(cards(host)[0], 'dragend', transfer);
    });

    it('the row stays where it was scrolled', async () => {
        const { host, studio } = await mount('video', services(seedance()));
        studio.frameItems = letters(9);
        await settle();

        const row = host.querySelector('[data-reference-cards]');
        for (const [name, value] of Object.entries({ scrollWidth: 648, clientWidth: 300, scrollLeft: 120 })) {
            Object.defineProperty(row, name, { configurable: true, writable: true, value });
        }

        await drag(cards(host)[8], cards(host)[3]);

        expect(host.querySelector('[data-reference-cards]')).toBe(row);
        expect(row.scrollLeft).toBe(120);
        expect(pictures(host)).toEqual(['a', 'b', 'c', 'i', 'd', 'e', 'f', 'g', 'h']);
    });
});

describe('after any sequence of moves, every tag still names the picture it named', () => {
    // A small seeded generator: the same sequences on every run.
    const dice = seed => () => {
        seed = (seed + 0x6D2B79F5) | 0;
        let t = Math.imul(seed ^ (seed >>> 15), 1 | seed);
        t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;

        return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
    };
    const pick = (roll, count) => Math.floor(roll() * count);
    const tagsOf = (text, name) => [...String(text).matchAll(new RegExp(`[@#]${name}(\\d+)`, 'gi'))].map(match => Number(match[1]));
    const slotOf = (studio, key) => studio.referenceSlots().find(slot => slot.key === key);
    /** number -> file name, for every reference of the zone, sent or not. */
    const byNumber = slot => new Map(slot.items.map(item => [item.number, item.file.name]));
    /** What each tag of the text names, in the order written: a file name, or the bare number when it names none. */
    const named = (text, name, slot) => tagsOf(text, name).map(number => byNumber(slot).get(number) ?? `free:${number}`);

    it('pictures and videos, with free numbers and « Not sent » cards, over 60 random sequences', async () => {
        let requests = 0;

        for (let seed = 1; seed <= 60; seed++) {
            const roll = dice(seed);
            const { studio } = await mount('video', services({
                frames: { limit: 6, mime: ['image/png'], reference_tag: 'Image', reference_mode: 'image_urls' },
                media_inputs: [{ key: 'reference_videos', field: 'video_urls', mime: ['video/mp4'], limit: 4, reference_tag: 'Video' }],
            }));
            studio.frameItems = frames('abcdefgh'.slice(0, 3 + pick(roll, 6)).split(''));
            studio.media = { reference_videos: ['v', 'w', 'x', 'y', 'z'].slice(0, 2 + pick(roll, 4)).map(name => mp4(`${name}.mp4`)) };
            await settle();

            // Free some numbers, anywhere: head, middle, end.
            for (const key of ['frames', 'media:reference_videos']) {
                for (let removals = pick(roll, 3); removals > 0; removals--) {
                    const slot = slotOf(studio, key);
                    if (slot.items.length > 2) {
                        studio.removeReferenceItem(slot, slot.items[pick(roll, slot.items.length)]);
                    }
                }
            }

            const heads = ['@image', '#image', '@Image', '@IMAGE', '@video', '#Video'];
            const words = Array.from({ length: 4 + pick(roll, 6) }, () => `${heads[pick(roll, heads.length)]}${1 + pick(roll, 12)}`);
            studio.prompt = `a ${words.join(' then ')} z`;
            const prompt = studio.prompt;
            expect(tagsOf(prompt, 'image').length + tagsOf(prompt, 'video').length, 'the prompt cites references').toBe(words.length);

            const zones = { frames: 'image', 'media:reference_videos': 'video' };
            const before = Object.fromEntries(Object.entries(zones).map(([key, name]) => [key, {
                names: named(prompt, name, slotOf(studio, key)),
                numbers: slotOf(studio, key).items.map(item => item.number),
                held: slotOf(studio, key).items.filter(item => item.held).map(item => item.file.name),
                files: [...slotOf(studio, key).items.map(item => item.file.name)].sort(),
            }]));

            for (let step = 0; step < 12; step++) {
                const key = Object.keys(zones)[pick(roll, 2)];
                const slot = slotOf(studio, key);
                // Any card onto any place, the ones that cannot move and the places that do not exist included.
                studio.moveReferenceItemTo(slot, slot.items[pick(roll, slot.items.length)], pick(roll, slot.items.length + 2) - 1);

                for (const [zone, name] of Object.entries(zones)) {
                    const now = slotOf(studio, zone);
                    const where = `seed ${seed}, step ${step}, ${zone}, « ${studio.prompt} »`;

                    expect(named(studio.prompt, name, now), where).toEqual(before[zone].names);
                    expect(now.items.map(item => item.number), where).toEqual(before[zone].numbers);
                    expect(now.items.filter(item => item.held).map(item => item.file.name), where).toEqual(before[zone].held);
                    expect([...now.items.map(item => item.file.name)].sort(), where).toEqual(before[zone].files);
                }
                // Nothing but the digits of the tags is rewritten.
                expect(studio.prompt.replace(/\d+/g, '0')).toBe(prompt.replace(/\d+/g, '0'));
            }

            // What leaves: the server numbers the files by their order, with no free number.
            // Either the request is held back, or each tag names there the picture it named.
            if (studio.referenceConflicts().length === 0) {
                requests += 1;
                const body = await sent(studio);
                const lists = { frames: body.getAll('frames[]'), 'media:reference_videos': body.getAll('media_reference_videos[]') };

                for (const [zone, name] of Object.entries(zones)) {
                    const there = tagsOf(body.get('prompt'), name).map(number => lists[zone][number - 1]?.name ?? null);
                    const here = before[zone].names.map(file => (
                        file.startsWith('free:') || before[zone].held.includes(file) ? null : file
                    ));

                    expect(there, `seed ${seed}, ${zone}, the request`).toEqual(here);
                }
            }

            document.body.innerHTML = '';
        }

        expect(requests, 'sequences whose request leaves').toBeGreaterThan(5);
    }, 60_000);
});
