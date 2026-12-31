// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';

// #443, the screen half: in the Video Studio the user says what each image is --
// start frame, end frame or reference -- from a menu on the card of the image.
// The real cards snippet mounted by the real Alpine on the real Video Studio, with
// Seedance 2.5 as the registry describes it (the only card that lists roles), the
// real viewer, and the request submit() hands to postBatch().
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

/** The references zone of the options pane, as the studio's settings draw it. */
function optionsHtml() {
    const twig = read('resources/views/snippets/studio-options-fields.twig');
    const from = '{% if references|default(false) %}';
    const start = twig.indexOf(from);
    if (start < 0) {
        throw new Error('The options pane no longer has its references zone: update this test.');
    }
    const zone = twig.slice(start + from.length);

    return zone.slice(0, zone.indexOf('{% endif %}'))
        .replace(/\{#[\s\S]*?#\}/g, '')
        .replace(/\{\{\s*p?__\((?:'[^']*',\s*)?'([^']*)'\)(?:\|e\('js'\))?\s*\}\}/g, '$1')
        .replace(/\{%[\s\S]*?%\}/g, '');
}

function composerHtml() {
    const box = read('resources/views/snippets/media-composer.twig')
        .match(/\{% if attachments\|default\(false\) %\}((?:\s+@[a-z.]+(?:="[^"]*")?)+)\{% endif %\}>/);
    if (!box || !box[1].includes('dropOnReferences($event)')) {
        throw new Error('The composer box no longer takes dropped files: update this test.');
    }

    return `<div data-composer-box${box[1]}>${renderTwig('resources/views/snippets/composer-reference-cards.twig')}</div>`;
}

const registry = JSON.parse(read('config/registry/base.json'));

function registryCard(key) {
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

const SEEDANCE = 'bytedance/seedance-2.5';
const PLAIN = 'video/plain';
const VOICED = 'video/voiced';
const SOUNDED = 'video/sounded';

/**
 * Seedance 2.5 as the registry has it, a model that cites its images but takes no role, one
 * whose images take roles beside a voice to edit (no card has both yet: the server rule counts it),
 * and one whose images take roles beside reference sounds the prompt cites.
 */
const catalog = () => [{
    key: 'svc',
    name: 'Svc',
    models: [
        { key: SEEDANCE, name: 'Seedance 2.5', granted: true, config: structuredClone(registryCard(SEEDANCE).config) },
        { key: PLAIN, name: 'Plain', granted: true, config: { frames: { limit: 9, reference_tag: 'Image', reference_mode: 'image_urls' } } },
        {
            key: VOICED,
            name: 'Voiced',
            granted: true,
            config: {
                frames: { limit: 9, reference_tag: 'Image', reference_mode: 'image_urls', reference_auto: true, roles: ['start', 'end', 'reference'], roles_exclusive: true },
                media_inputs: [{ key: 'audio', label: 'Voice', field: 'audio_url', mime: ['audio/mpeg'], limit: 1 }],
            },
        },
        {
            key: SOUNDED,
            name: 'Sounded',
            granted: true,
            config: {
                frames: { limit: 9, reference_tag: 'Image', reference_mode: 'image_urls', reference_auto: true, roles: ['start', 'end', 'reference'], roles_exclusive: true },
                media_inputs: [{ key: 'reference_audios', label: 'Reference sounds', field: 'audio_urls', mime: ['audio/mpeg'], reference_tag: 'Audio', multiple: true, limit: 3 }],
            },
        },
    ],
}];

let started = false;
let viewer;

beforeAll(() => {
    customElements.define('preview-element', PreviewElement);
});

// Alpine shows an x-show element on the next animation frame, not in the same tick, and a
// loaded machine can run that frame after any fixed delay: wait for Alpine's pending effects,
// then for a frame asked after theirs (frames run in the order they were asked).
const settle = async (ms = 40) => {
    await new Promise(done => setTimeout(done, ms));
    await Alpine.nextTick();
    await new Promise(done => requestAnimationFrame(() => setTimeout(done)));
};

async function mount(model = SEEDANCE, extra = '') {
    if (!started) {
        window.Alpine = Alpine;
        Alpine.store('studioProject', studioProjectStore());
        Alpine.plugin(Tooltip);
        videoView();
        Alpine.start();
        started = true;
    }

    const el = document.createElement('preview-element');
    document.body.append(el);
    viewer = new PreviewController(el);
    window.preview = viewer;

    window.__services = catalog();
    const host = document.createElement('div');
    host.setAttribute('x-data', 'video(null, window.__services, null, {})');
    host.innerHTML = composerHtml() + extra;
    document.body.appendChild(host);
    await settle();

    const studio = Alpine.$data(host);
    studio.selectModel(model);
    studio.prompt = 'a cat';
    studio.postBatch = vi.fn(() => new Promise(() => {}));
    await settle();

    return { host, studio, viewerEl: el };
}

const png = name => new File(['x'], name, { type: 'image/png' });
const mp4 = name => new File(['x'], name, { type: 'video/mp4' });
const mp3 = name => new File(['x'], name, { type: 'audio/mpeg' });
const frames = names => names.map(name => ({ source: 'file', file: png(name) }));
/** An image of the fixture: a file by its name, or `{ library, picture }` for one picked in the Library. */
const fixtureFrame = image => (typeof image === 'string' ? frames([image])[0] : libraryFrame(image.library, image.picture));
const libraryFrame = (id, title) => ({ source: 'library', resource: { id, title, output_file: { url: `/files/${id}.png` } } });
/** A video to edit as the Library picker leaves it on the studio (confirmReferenceLibrary). */
const libraryVideo = id => ({ id, url: `/files/${id}.mp4`, poster: null, title: 'The video to edit', origin: 'library', target: 'media:video' });

const cards = host => [...host.querySelectorAll('[data-reference-card]')];
/** What each card says at its foot: its tag, its tag and its role on two lines (« @Image1 · Start »), or « Not sent ». */
const feet = host => cards(host).map(card => {
    const held = card.querySelector('[data-reference-held]');
    const tag = card.querySelector('[data-reference-tag]');
    const lines = () => [...tag.children].filter(line => line.tagName !== 'TEMPLATE').map(line => line.textContent.trim());

    return held ? held.textContent.trim() : (tag.style.display === 'none' ? null : lines().join(' · '));
});
const trigger = card => card.querySelector('[data-reference-role-trigger]');
const menu = card => card.querySelector('[data-reference-role-menu]');
const isOpen = card => menu(card).hasAttribute('data-open');
const options = card => [...menu(card).querySelectorAll('[role="menuitemradio"]')];
const checked = card => options(card).filter(option => option.getAttribute('aria-checked') === 'true').map(option => option.dataset.referenceRoleOption);

/** Opens the menu of the card with a click on its foot, then picks a role in it. */
async function choose(host, index, role) {
    trigger(cards(host)[index]).click();
    await settle();
    menu(cards(host)[index]).querySelector(`[data-reference-role-option="${role}"]`).click();
    await settle();
}

function key(target, name) {
    const event = new KeyboardEvent('keydown', { key: name, bubbles: true, cancelable: true });
    target.dispatchEvent(event);

    return event;
}

/** The request the studio would send now, or null when it refuses to send. */
async function sent(studio) {
    studio.isProcessing = false;
    studio.postBatch.mockClear();
    await studio.submit();

    return studio.postBatch.mock.calls.length ? studio.postBatch.mock.calls[0][1] : null;
}

const names = (body, field = 'frames[]') => body.getAll(field).map(file => file.name);

const MIXED_IMAGES = 'A start or end image can’t be combined with reference images: keep one or the other.';
const MIXED_MEDIA = 'A start or end image can’t be combined with reference videos or sounds: keep one or the other.';
const EDITED = 'With a video or sound to edit, the images go as references: no start or end image.';

afterEach(() => {
    viewer?.close();
    document.body.innerHTML = '';
    delete window.preview;
    storage.clear();
    toast.show.mockClear();
    toast.error.mockClear();
    vi.restoreAllMocks();
});

describe('the role menu is on the cards that can take a role, and only there', () => {
    it('Seedance 2.5: each image card has the menu, with the three roles of its registry card', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png', 'b.png', 'c.png']);
        await settle();

        for (const card of cards(host)) {
            expect(trigger(card)).not.toBeNull();
            expect(trigger(card).getAttribute('aria-haspopup')).toBe('menu');
            expect(menu(card).getAttribute('role')).toBe('menu');
            expect(options(card).map(option => option.dataset.referenceRoleOption)).toEqual(['start', 'end', 'reference']);
            expect(options(card).map(option => option.textContent.trim())).toEqual(['Start frame', 'End frame', 'Reference']);
            expect(isOpen(card)).toBe(false);
        }
        // The button says which image it is about.
        expect(trigger(cards(host)[1]).getAttribute('aria-label')).toBe('Image role: @Image2 · b.png');
    });

    it('a model whose card lists no role has no menu on its cards', async () => {
        const { host, studio } = await mount(PLAIN);
        studio.frameItems = frames(['a.png', 'b.png']);
        await settle();

        expect(cards(host)).toHaveLength(2);
        expect(host.querySelector('[data-reference-role-trigger]')).toBeNull();
        expect(host.querySelector('[data-reference-role-menu]')).toBeNull();
    });

    it('a reference video of Seedance has no role: no menu on its card', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png']);
        studio.media = { reference_videos: [mp4('clip.mp4')] };
        await settle();

        expect(cards(host)).toHaveLength(2);
        expect(trigger(cards(host)[0])).not.toBeNull();
        expect(trigger(cards(host)[1])).toBeNull();
    });

    it('an image past the limit is not in the request: « Not sent », and no menu', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j'].map(letter => `${letter}.png`));
        await settle();

        expect(feet(host)[9]).toBe('Not sent');
        expect(trigger(cards(host)[9])).toBeNull();
        expect(trigger(cards(host)[8])).not.toBeNull();
    });
});

describe('without a choice the card shows what the server deduces, and no role is sent', () => {
    it('one image is the start', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png']);
        await settle();

        expect(feet(host)).toEqual(['@Image1 · Start']);
        expect(checked(cards(host)[0])).toEqual(['start']);

        const body = await sent(studio);
        expect(names(body)).toEqual(['a.png']);
        expect(body.has('frame_roles[]')).toBe(false);
        expect(body.has('frame_roles')).toBe(false);
    });

    it('two images are the start and the end', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png', 'b.png']);
        await settle();

        expect(feet(host)).toEqual(['@Image1 · Start', '@Image2 · End']);
        expect(cards(host)[1].querySelector('button').getAttribute('aria-label')).toBe('@Image2 · End frame · b.png');
        expect((await sent(studio)).has('frame_roles[]')).toBe(false);
    });

    it('three images are references, cited by their number', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png', 'b.png', 'c.png']);
        await settle();

        expect(feet(host)).toEqual(['@Image1', '@Image2', '@Image3']);
        expect(checked(cards(host)[0])).toEqual(['reference']);
        expect((await sent(studio)).has('frame_roles[]')).toBe(false);
    });

    it('two images the prompt cites are references', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png', 'b.png']);
        studio.prompt = 'the cat of @image1 in the street of @image2';
        await settle();

        expect(feet(host)).toEqual(['@Image1', '@Image2']);
    });

    it('an image next to a reference video is a reference', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png']);
        studio.media = { reference_videos: [mp4('clip.mp4')] };
        await settle();

        expect(feet(host)).toEqual(['@Image1', '@Video1']);
    });
});

// D2 (30/11): « Start » in place of @Image1 took away the tag a prompt cites. The card says both.
describe('a start or end image keeps the @tag the prompt cites, its role on a second line', () => {
    const lines = card => {
        const foot = card.querySelector('[data-reference-tag]');

        return [...foot.children].filter(line => line.tagName !== 'TEMPLATE').map(line => line.textContent.trim());
    };

    it('deduced: the two lines of each card, the tag first; the name of the card says both', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png', 'b.png']);
        await settle();

        expect(lines(cards(host)[0])).toEqual(['@Image1', 'Start']);
        expect(lines(cards(host)[1])).toEqual(['@Image2', 'End']);
        // Each line is cut with an ellipsis, never wraps out of the card.
        for (const line of cards(host)[0].querySelectorAll('[data-reference-tag] > span')) {
            expect(line.classList).toContain('truncate');
        }
        expect(cards(host)[0].querySelector('[data-reference-role-label]').textContent).toBe('Start');
        expect(cards(host)[0].querySelector('button').getAttribute('aria-label')).toBe('@Image1 · Start frame · a.png');
        expect(trigger(cards(host)[0]).getAttribute('aria-label')).toBe('Image role: @Image1 · Start frame · a.png');
    });

    it('chosen: the start keeps its tag; a reference has its tag alone', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png', 'b.png', 'c.png']);
        await settle();
        expect(cards(host).map(lines)).toEqual([['@Image1'], ['@Image2'], ['@Image3']]);

        await choose(host, 2, 'start');
        expect(lines(cards(host)[2])).toEqual(['@Image3', 'Start']);

        await choose(host, 2, 'reference');
        expect(cards(host).map(lines)).toEqual([['@Image1'], ['@Image2'], ['@Image3']]);
        expect(host.querySelector('[data-reference-role-label]')).toBeNull();
    });

    // The tag the card now shows is one the prompt can cite; citing it, with nothing chosen,
    // makes the server take the image as a reference. The card follows, both ways.
    it('nothing chosen: citing the tag of a deduced start makes it a reference on the card, and the role comes back with the tag gone', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png']);
        await settle();
        expect(feet(host)).toEqual(['@Image1 · Start']);

        studio.prompt = 'the cat of @image1';
        await settle();
        expect(feet(host)).toEqual(['@Image1']);
        expect(checked(cards(host)[0])).toEqual(['reference']);
        expect(cards(host)[0].querySelector('button').getAttribute('aria-label')).toBe('@Image1 · a.png');
        const body = await sent(studio);
        expect(names(body)).toEqual(['a.png']);
        expect(body.has('frame_roles[]')).toBe(false);

        studio.prompt = 'the cat';
        await settle();
        expect(feet(host)).toEqual(['@Image1 · Start']);
        expect(checked(cards(host)[0])).toEqual(['start']);
    });

    it('the options pane says the same: the tag, then the role', async () => {
        const { host, studio } = await mount(SEEDANCE, `<div data-options>${optionsHtml()}</div>`);
        studio.frameItems = frames(['a.png', 'b.png']);
        await settle();

        const labels = [...host.querySelectorAll('[data-options] [data-reference-role-label]')];
        expect(labels.map(label => label.textContent)).toEqual(['Start', 'End']);
        expect(labels[0].parentElement.firstElementChild.textContent).toBe('@Image1');
    });
});

describe('choosing a role changes the card and the request', () => {
    it('one image made a reference: the tag is its @tag and the request says « reference »', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png']);
        await settle();

        await choose(host, 0, 'reference');

        expect(feet(host)).toEqual(['@Image1']);
        expect(checked(cards(host)[0])).toEqual(['reference']);
        expect(isOpen(cards(host)[0])).toBe(false);

        const body = await sent(studio);
        expect(names(body)).toEqual(['a.png']);
        expect(body.getAll('frame_roles[]')).toEqual(['reference']);
    });

    it('two images swapped: the second is the start, the first the end, in the order of the files', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png', 'b.png']);
        await settle();

        // « Start » on the 2nd: the 1st, which was the start, returns to « reference ».
        await choose(host, 1, 'start');
        expect(feet(host)).toEqual(['Not sent', '@Image2 · Start']);

        await choose(host, 0, 'end');
        expect(feet(host)).toEqual(['@Image1 · End', '@Image2 · Start']);

        const body = await sent(studio);
        expect(names(body)).toEqual(['a.png', 'b.png']);
        expect(body.getAll('frame_roles[]')).toEqual(['end', 'start']);
    });

    it('the roles shown before the first choice stay: making one of three the start leaves the two others references', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png', 'b.png', 'c.png']);
        await settle();

        await choose(host, 1, 'start');

        expect(checked(cards(host)[0])).toEqual(['reference']);
        expect(checked(cards(host)[1])).toEqual(['start']);
        expect(checked(cards(host)[2])).toEqual(['reference']);
    });
});

describe('what the server would refuse is settled on the screen', () => {
    it('only one start: « Start » on another image returns the previous start to « Reference »', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png', 'b.png', 'c.png']);
        await settle();
        await choose(host, 0, 'start');
        await choose(host, 2, 'end');
        expect(feet(host)).toEqual(['@Image1 · Start', 'Not sent', '@Image3 · End']);

        await choose(host, 1, 'start');

        expect(feet(host)).toEqual(['Not sent', '@Image2 · Start', '@Image3 · End']);
        expect(checked(cards(host)[0])).toEqual(['reference']);

        const body = await sent(studio);
        expect(names(body)).toEqual(['b.png', 'c.png']);
        expect(body.getAll('frame_roles[]')).toEqual(['start', 'end']);
    });

    it('only one end: « End » on another image returns the previous end to « Reference »', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png', 'b.png', 'c.png']);
        await settle();
        await choose(host, 0, 'start');
        await choose(host, 1, 'end');

        await choose(host, 2, 'end');

        expect(feet(host)).toEqual(['@Image1 · Start', 'Not sent', '@Image3 · End']);
        const body = await sent(studio);
        expect(names(body)).toEqual(['a.png', 'c.png']);
        expect(body.getAll('frame_roles[]')).toEqual(['start', 'end']);
    });

    it('a start image next to references: the references are held back, with the reason on their card, and keep their menu', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png', 'b.png', 'c.png']);
        await settle();

        await choose(host, 1, 'start');

        expect(feet(host)).toEqual(['Not sent', '@Image2 · Start', 'Not sent']);
        const held = cards(host)[0].querySelector('[data-reference-held]');
        expect(held.getAttribute('aria-label')).toBe(MIXED_IMAGES);
        expect(trigger(cards(host)[0])).not.toBeNull();
        expect(studio.canSubmit()).toBe(true);

        const body = await sent(studio);
        expect(names(body)).toEqual(['b.png']);
        expect(body.getAll('frame_roles[]')).toEqual(['start']);
    });

    // D1 (30/11): the menu of a held image is the only way to give it its role back, so its chevron shows.
    it('an image held for its role shows the chevron of its menu, legible on the amber band, clear of « Not sent »', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png', 'b.png', 'c.png']);
        await settle();
        await choose(host, 1, 'start');

        const [held, start] = cards(host);
        const chevron = trigger(held);
        expect(chevron.classList).toContain('text-main');
        expect(chevron.classList).not.toContain('text-transparent');
        expect(chevron.querySelector('i.ti-chevron-down')).not.toBeNull();
        expect(trigger(start).classList).toContain('text-white');
        // The words leave the chevron its room, as a tag does on a sent card, on two lines if they need them.
        expect(held.querySelector('[data-reference-held]').classList).toContain('pe-2.5');
        expect(held.querySelector('[data-reference-held]').classList).not.toContain('whitespace-nowrap');
        // Still a button that names its image and opens the menu.
        expect(chevron.getAttribute('aria-haspopup')).toBe('menu');
        expect(chevron.getAttribute('aria-label')).toBe('Image role: @Image1 · a.png');
        chevron.click();
        await settle();
        expect(isOpen(held)).toBe(true);
        expect(checked(held)).toEqual(['reference']);
    });

    it('the start given back the « reference » role: every image leaves again, as references', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png', 'b.png', 'c.png']);
        await settle();
        await choose(host, 1, 'start');

        await choose(host, 1, 'reference');

        expect(feet(host)).toEqual(['@Image1', '@Image2', '@Image3']);
        const body = await sent(studio);
        expect(names(body)).toEqual(['a.png', 'b.png', 'c.png']);
        expect(body.getAll('frame_roles[]')).toEqual(['reference', 'reference', 'reference']);
    });

    it('an end image without a start image: the send is held with the reason, nothing leaves', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png', 'b.png']);
        await settle();

        // The start becomes a reference: the end is alone.
        await choose(host, 0, 'reference');

        expect(feet(host)).toEqual(['Not sent', '@Image2 · End']);
        expect(studio.canSubmit()).toBe(false);
        expect(studio.submitBlockers()).toContain('An end image needs a start image.');
        expect(await sent(studio)).toBeNull();
        expect(toast.error).toHaveBeenCalledWith('An end image needs a start image.');

        await choose(host, 0, 'start');
        expect(studio.canSubmit()).toBe(true);
        expect((await sent(studio)).getAll('frame_roles[]')).toEqual(['start', 'end']);
    });

    it('a start image next to a reference video: the video is held back with its reason, and leaves again with references', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png']);
        studio.media = { reference_videos: [mp4('clip.mp4')] };
        await settle();

        await choose(host, 0, 'start');

        expect(feet(host)).toEqual(['@Image1 · Start', 'Not sent']);
        expect(cards(host)[1].querySelector('[data-reference-held]').getAttribute('aria-label')).toBe(MIXED_MEDIA);
        let body = await sent(studio);
        expect(names(body)).toEqual(['a.png']);
        expect(body.getAll('frame_roles[]')).toEqual(['start']);
        expect(body.has('media_reference_videos[]')).toBe(false);

        await choose(host, 0, 'reference');

        expect(feet(host)).toEqual(['@Image1', '@Video1']);
        body = await sent(studio);
        expect(body.getAll('frame_roles[]')).toEqual(['reference']);
        expect(names(body, 'media_reference_videos[]')).toEqual(['clip.mp4']);
    });
});

// Owner's decision of 01/12 (option a): since main's #689 the Studio shows every input of the
// model at once, so on Seedance 2.5 the images sit beside « Vidéo à modifier ». The server takes
// no start or end image beside a video or sound to edit (VideoService::resolveFrameRoles,
// MIXED_WITH_MEDIA): the images are references, start and end are offered unavailable with the
// reason, and an image already given one is held « Not sent » with it.
describe('beside a video or sound to edit, the images are references', () => {
    const option = (card, role) => menu(card).querySelector(`[data-reference-role-option="${role}"]`);
    const reason = card => menu(card).querySelector('[data-reference-role-unavailable]');

    it('a Library video to edit, nothing chosen: the image is a reference, start and end unavailable with the reason, the request says « reference »', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png']);
        await settle();
        expect(feet(host)).toEqual(['@Image1 · Start']);
        expect(reason(cards(host)[0])).toBeNull();
        expect(option(cards(host)[0], 'start').hasAttribute('aria-disabled')).toBe(false);

        studio.sourceVideo = libraryVideo('vid-1');
        await settle();

        const [card] = cards(host);
        expect(feet(host)).toEqual(['@Image1']);
        expect(checked(card)).toEqual(['reference']);
        for (const role of ['start', 'end']) {
            expect(option(card, role).getAttribute('aria-disabled')).toBe('true');
            expect(option(card, role).classList).toContain('opacity-50');
        }
        expect(option(card, 'reference').hasAttribute('aria-disabled')).toBe(false);
        expect(option(card, 'reference').classList).not.toContain('opacity-50');
        expect(reason(card).textContent).toBe(EDITED);
        // Each unavailable role is described by the reason, by an id of its own card.
        expect(option(card, 'start').getAttribute('aria-describedby')).toBe(reason(card).id);
        expect(option(card, 'end').getAttribute('aria-describedby')).toBe(reason(card).id);
        expect(option(card, 'reference').hasAttribute('aria-describedby')).toBe(false);
        expect(reason(card).id).not.toBe('');

        expect(studio.canSubmit()).toBe(true);
        const body = await sent(studio);
        expect(body.get('source_video_id')).toBe('vid-1');
        expect(names(body)).toEqual(['a.png']);
        expect(body.getAll('frame_roles[]')).toEqual(['reference']);
    });

    it('two images and a video to edit are never a start and an end, and an unavailable role chosen changes nothing', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png', 'b.png']);
        studio.sourceVideo = libraryVideo('vid-1');
        await settle();
        expect(feet(host)).toEqual(['@Image1', '@Image2']);

        trigger(cards(host)[0]).click();
        await settle();
        option(cards(host)[0], 'start').click();
        await settle();
        studio.chooseFrameRole(studio.referenceSlots()[0].items[1], 'end');
        studio.chooseReferenceRole({ slot: studio.referenceSlots()[0], item: studio.referenceSlots()[0].items[0] }, 'start');
        await settle();

        expect(feet(host)).toEqual(['@Image1', '@Image2']);
        expect(studio.frameItems.map(item => item.role || null)).toEqual([null, null]);
        // The click on a role it can't take leaves the menu open, on the reason.
        expect(isOpen(cards(host)[0])).toBe(true);
        const body = await sent(studio);
        expect(body.getAll('frame_roles[]')).toEqual(['reference', 'reference']);
        expect(body.getAll('frame_roles[]')).not.toContain('start');
    });

    it('a start chosen, then a video to edit: the start is held with the reason everywhere, the send goes; the video removed, the roles come back', async () => {
        const { host, studio, viewerEl } = await mount(SEEDANCE, `<div data-options>${optionsHtml()}</div>`);
        studio.frameItems = frames(['a.png', 'b.png']);
        await settle();
        await choose(host, 1, 'start');
        expect(feet(host)).toEqual(['Not sent', '@Image2 · Start']);

        studio.sourceVideo = libraryVideo('vid-1');
        await settle();

        // The start is held for the video; the other image, a reference, leaves again.
        expect(feet(host)).toEqual(['@Image1', 'Not sent']);
        const held = cards(host)[1];
        expect(held.querySelector('[data-reference-held]').getAttribute('aria-label')).toBe(EDITED);
        // It keeps its menu, where the reference role is still there to take.
        expect(trigger(held)).not.toBeNull();
        expect(checked(held)).toEqual(['start']);
        expect(option(held, 'start').getAttribute('aria-disabled')).toBe('true');
        // The options pane, the larger preview and the viewer give the same reason.
        const pane = host.querySelector('[data-options]');
        expect([...pane.querySelectorAll('[role="note"]')].map(note => note.getAttribute('aria-label'))).toEqual([EDITED]);
        const picture = held.querySelector('button');
        picture.dispatchEvent(new Event('focus'));
        await settle();
        expect(host.querySelector('[data-reference-hover]').textContent).toContain(EDITED);
        picture.click();
        await settle();
        expect(viewerEl.querySelector('.note').textContent).toBe(EDITED);
        viewer.close();

        expect(studio.canSubmit()).toBe(true);
        expect(studio.submitBlockers()).toEqual([]);
        let body = await sent(studio);
        expect(body.get('source_video_id')).toBe('vid-1');
        expect(names(body)).toEqual(['a.png']);
        expect(body.getAll('frame_roles[]')).toEqual(['reference']);

        studio.removeSourceVideo();
        await settle();

        expect(feet(host)).toEqual(['Not sent', '@Image2 · Start']);
        expect(cards(host)[0].querySelector('[data-reference-held]').getAttribute('aria-label')).toBe(MIXED_IMAGES);
        expect(reason(cards(host)[1])).toBeNull();
        expect(option(cards(host)[1], 'start').hasAttribute('aria-disabled')).toBe(false);
        body = await sent(studio);
        expect(body.has('source_video_id')).toBe(false);
        expect(names(body)).toEqual(['b.png']);
        expect(body.getAll('frame_roles[]')).toEqual(['start']);
    });

    it('the held start given the reference role leaves with the video to edit', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png']);
        await settle();
        await choose(host, 0, 'start');
        studio.sourceVideo = libraryVideo('vid-1');
        await settle();
        expect(feet(host)).toEqual(['Not sent']);
        expect((await sent(studio)).has('frames[]')).toBe(false);

        await choose(host, 0, 'reference');

        expect(feet(host)).toEqual(['@Image1']);
        const body = await sent(studio);
        expect(names(body)).toEqual(['a.png']);
        expect(body.getAll('frame_roles[]')).toEqual(['reference']);
        expect(body.get('source_video_id')).toBe('vid-1');
    });

    it('a file dropped as the video to edit does the same, and leaves with the images as references', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png']);
        await settle();
        await choose(host, 0, 'start');

        studio.media = { video: [mp4('edit-me.mp4')] };
        await settle();

        expect(feet(host)[0]).toBe('Not sent');
        expect(cards(host)[0].querySelector('[data-reference-held]').getAttribute('aria-label')).toBe(EDITED);
        let body = await sent(studio);
        expect(names(body, 'media_video[]')).toEqual(['edit-me.mp4']);
        expect(body.has('frames[]')).toBe(false);
        expect(body.has('frame_roles[]')).toBe(false);

        await choose(host, 0, 'reference');
        body = await sent(studio);
        expect(names(body)).toEqual(['a.png']);
        expect(body.getAll('frame_roles[]')).toEqual(['reference']);
        expect(names(body, 'media_video[]')).toEqual(['edit-me.mp4']);
    });

    it('a reference video is not a video to edit: start stays available, and the video is the one held', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png']);
        studio.media = { reference_videos: [mp4('clip.mp4')] };
        await settle();

        expect(reason(cards(host)[0])).toBeNull();
        expect(option(cards(host)[0], 'start').hasAttribute('aria-disabled')).toBe(false);
        await choose(host, 0, 'start');
        expect(feet(host)).toEqual(['@Image1 · Start', 'Not sent']);
    });

    it('a source voice does the same on a model whose images take roles beside it', async () => {
        const { host, studio } = await mount(VOICED);
        studio.frameItems = frames(['a.png']);
        await settle();
        expect(feet(host)).toEqual(['@Image1 · Start']);

        studio.sourceAudio = { id: 'aud-1', title: 'The voice', origin: 'library' };
        await settle();

        expect(feet(host)).toEqual(['@Image1']);
        expect(option(cards(host)[0], 'start').getAttribute('aria-disabled')).toBe('true');
        expect(reason(cards(host)[0]).textContent).toBe(EDITED);
        const body = await sent(studio);
        expect(body.get('source_audio_id')).toBe('aud-1');
        expect(body.getAll('frame_roles[]')).toEqual(['reference']);
    });

    it('a sound file dropped as the voice to edit does the same as one from the Library', async () => {
        const { host, studio } = await mount(VOICED);
        studio.frameItems = frames(['a.png']);
        await settle();
        await choose(host, 0, 'start');

        studio.media = { audio: [mp3('voice.mp3')] };
        await settle();

        expect(feet(host)[0]).toBe('Not sent');
        expect(cards(host)[0].querySelector('[data-reference-held]').getAttribute('aria-label')).toBe(EDITED);
        const body = await sent(studio);
        expect(names(body, 'media_audio[]')).toEqual(['voice.mp3']);
        expect(body.has('frames[]')).toBe(false);
    });

    it('a reference sound is not a sound to edit: start stays available, and the sound is the one held', async () => {
        const { host, studio } = await mount(SOUNDED);
        studio.frameItems = frames(['a.png']);
        studio.media = { reference_audios: [mp3('beat.mp3')] };
        await settle();

        expect(reason(cards(host)[0])).toBeNull();
        expect(option(cards(host)[0], 'start').hasAttribute('aria-disabled')).toBe(false);
        await choose(host, 0, 'start');
        expect(feet(host)).toEqual(['@Image1 · Start', 'Not sent']);
        const body = await sent(studio);
        expect(body.getAll('frame_roles[]')).toEqual(['start']);
        expect(body.has('media_reference_audios[]')).toBe(false);
    });

    it('a Library video kept for another model, that this one does not take, leaves start available', async () => {
        const { host, studio } = await mount(VOICED);
        studio.frameItems = frames(['a.png']);
        studio.sourceVideo = libraryVideo('vid-1');
        await settle();

        expect(feet(host)).toEqual(['@Image1 · Start']);
        expect(reason(cards(host)[0])).toBeNull();
        expect(option(cards(host)[0], 'start').hasAttribute('aria-disabled')).toBe(false);
        const body = await sent(studio);
        expect(body.has('source_video_id')).toBe(false);
        expect(body.has('frame_roles[]')).toBe(false);
    });
});

// The requests of tests/Fixtures/video-frame-roles-requests.json are the ones the
// server half is fed in tests/Unit/Ai/VideoFrameRolesClientContractTest.php: what
// the screen writes here is what VideoApi and VideoService read there.
describe('the request of the screen is the one the server is tested with', () => {
    const contract = JSON.parse(read('tests/Fixtures/video-frame-roles-requests.json'));

    it.each(contract.map(entry => [entry.name, entry]))('%s', async (_name, entry) => {
        const { host, studio } = await mount();
        studio.frameItems = entry.images.map(fixtureFrame);
        studio.prompt = entry.prompt;
        await settle();

        for (const [index, role] of entry.choices) {
            await choose(host, index, role);
        }

        // A video to edit picked in the Library, after the choices (01/12).
        if (entry.video) {
            studio.sourceVideo = libraryVideo(entry.video.library);
            await settle();
        }

        expect(feet(host)).toEqual(entry.cards);

        const body = await sent(studio);
        const fields = [...body.entries()]
            .filter(([field]) => field.startsWith('frame') || field.startsWith('source_'))
            .map(([field, value]) => [field, value instanceof File ? value.name : String(value)]);

        expect(fields).toEqual(entry.fields);
        expect(body.get('prompt')).toBe(entry.prompt);
    });
});

describe('the roles follow the files that are really sent', () => {
    it('an image past the limit has no role in the request', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j'].map(letter => `${letter}.png`));
        await settle();

        // A choice that changes nothing on screen, but is a choice: the roles are sent.
        await choose(host, 0, 'reference');

        const body = await sent(studio);
        expect(names(body)).toHaveLength(9);
        expect(names(body)).not.toContain('j.png');
        expect(body.getAll('frame_roles[]')).toEqual(Array(9).fill('reference'));
    });

    it('a freed number is closed up in the roles as it is in the files', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png', 'b.png', 'c.png', 'd.png']);
        await settle();
        await choose(host, 0, 'reference');

        cards(host)[1].querySelector('[data-reference-remove]').click();
        await settle();

        expect(feet(host)).toEqual(['@Image1', '@Image3', '@Image4']);
        const body = await sent(studio);
        expect(names(body)).toEqual(['a.png', 'c.png', 'd.png']);
        expect(body.getAll('frame_roles[]')).toEqual(['reference', 'reference', 'reference']);
    });

    it('a Library image after an image held for its role: its position counts among the images sent', async () => {
        const { host, studio } = await mount();
        studio.frameItems = [...frames(['a.png']), libraryFrame('lib-1', 'From the library'), ...frames(['c.png'])];
        await settle();

        await choose(host, 1, 'start');
        await choose(host, 2, 'end');

        expect(feet(host)).toEqual(['Not sent', '@Image2 · Start', '@Image3 · End']);
        const body = await sent(studio);
        expect(body.getAll('frame_library_item_ids[]')).toEqual(['lib-1']);
        expect(body.getAll('frame_library_item_positions[]')).toEqual(['0']);
        expect(names(body)).toEqual(['c.png']);
        expect(body.getAll('frame_roles[]')).toEqual(['start', 'end']);
    });

    it('a file dropped on a card takes the role of the image it replaces', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png', 'b.png']);
        await settle();
        await choose(host, 1, 'start');
        await choose(host, 0, 'end');

        const drop = new Event('drop', { bubbles: true, cancelable: true });
        Object.defineProperty(drop, 'dataTransfer', { value: { files: [png('new.png')] } });
        cards(host)[1].dispatchEvent(drop);
        await settle();

        expect(feet(host)).toEqual(['@Image1 · End', '@Image2 · Start']);
        const body = await sent(studio);
        expect(names(body)).toEqual(['a.png', 'new.png']);
        expect(body.getAll('frame_roles[]')).toEqual(['end', 'start']);
    });
});

describe('a model without roles neither shows nor sends a role chosen on another model', () => {
    it('after the switch: no menu, the plain tags, every image sent, no role in the request', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png', 'b.png', 'c.png']);
        await settle();
        await choose(host, 1, 'start');
        expect(feet(host)).toEqual(['Not sent', '@Image2 · Start', 'Not sent']);

        studio.selectModel(PLAIN);
        studio.prompt = 'a cat';
        await settle();

        expect(feet(host)).toEqual(['@Image1', '@Image2', '@Image3']);
        expect(host.querySelector('[data-reference-role-trigger]')).toBeNull();
        expect(host.querySelector('[data-reference-held]')).toBeNull();
        expect(cards(host)[1].querySelector('button').getAttribute('aria-label')).toBe('@Image2 · b.png');

        const body = await sent(studio);
        expect(names(body)).toEqual(['a.png', 'b.png', 'c.png']);
        expect(body.has('frame_roles[]')).toBe(false);
        expect(body.has('frame_roles')).toBe(false);
    });
});

describe('the menu from the keyboard', () => {
    it('opens from its button, the focus on the current role; the arrows move among the roles', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png', 'b.png']);
        await settle();
        const card = cards(host)[1];

        trigger(card).focus();
        // What Enter or Space does on a focused button.
        trigger(card).click();
        await settle();

        expect(isOpen(card)).toBe(true);
        expect(trigger(card).getAttribute('aria-expanded')).toBe('true');
        // The 2nd of two images is the end until told otherwise.
        expect(document.activeElement).toBe(options(card)[1]);

        expect(key(document.activeElement, 'ArrowDown').defaultPrevented).toBe(true);
        expect(document.activeElement).toBe(options(card)[2]);
        key(document.activeElement, 'ArrowDown');
        expect(document.activeElement).toBe(options(card)[0]);
        key(document.activeElement, 'ArrowUp');
        expect(document.activeElement).toBe(options(card)[2]);
        key(document.activeElement, 'Home');
        expect(document.activeElement).toBe(options(card)[0]);
        key(document.activeElement, 'End');
        expect(document.activeElement).toBe(options(card)[2]);
        expect(isOpen(card)).toBe(true);
    });

    it('the down arrow on the button opens the menu too', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png']);
        await settle();
        const card = cards(host)[0];

        trigger(card).focus();
        key(trigger(card), 'ArrowDown');
        await settle();

        expect(isOpen(card)).toBe(true);
        expect(card.contains(document.activeElement)).toBe(true);
        expect(document.activeElement.getAttribute('role')).toBe('menuitemradio');
    });

    it('a role taken from the keyboard closes the menu and gives the focus back to the button', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png']);
        await settle();
        const card = cards(host)[0];
        trigger(card).focus();
        trigger(card).click();
        await settle();
        key(document.activeElement, 'End');

        // Enter on the focused role.
        document.activeElement.click();
        await settle();

        expect(feet(host)).toEqual(['@Image1']);
        expect(isOpen(cards(host)[0])).toBe(false);
        expect(document.activeElement).toBe(trigger(cards(host)[0]));
    });

    it('Escape closes it without a choice and gives the focus back to the button', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png']);
        await settle();
        const card = cards(host)[0];
        trigger(card).focus();
        trigger(card).click();
        await settle();
        expect(isOpen(card)).toBe(true);

        key(document.activeElement, 'Escape');
        await settle();

        expect(isOpen(card)).toBe(false);
        expect(trigger(card).getAttribute('aria-expanded')).toBe('false');
        expect(document.activeElement).toBe(trigger(card));
        expect(feet(host)).toEqual(['@Image1 · Start']);
        expect((await sent(studio)).has('frame_roles[]')).toBe(false);
    });

    it('Tab leaves the menu, which closes', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png']);
        await settle();
        const card = cards(host)[0];
        trigger(card).click();
        await settle();

        expect(key(document.activeElement, 'Tab').defaultPrevented).toBe(false);
        await settle();

        expect(isOpen(card)).toBe(false);
    });
});

describe('the card keeps what it did', () => {
    it('a click on the picture still opens the viewer on that image, and opens no menu', async () => {
        const { host, studio, viewerEl } = await mount();
        studio.frameItems = frames(['a.png', 'b.png']);
        await settle();

        cards(host)[1].querySelector('button').click();
        await settle();

        expect(viewerEl.querySelector('img').getAttribute('src')).toContain('b.png');
        expect(isOpen(cards(host)[1])).toBe(false);
    });

    it('a click on the foot opens the menu and not the viewer', async () => {
        const { host, studio, viewerEl } = await mount();
        studio.frameItems = frames(['a.png']);
        await settle();
        const before = viewerEl.innerHTML;

        trigger(cards(host)[0]).click();
        await settle();

        expect(isOpen(cards(host)[0])).toBe(true);
        expect(viewerEl.innerHTML).toBe(before);
    });

    it('a click elsewhere closes the menu; opening another card closes the first', async () => {
        // jsdom lays nothing out, and Alpine's click.outside ignores an element with no box.
        vi.spyOn(HTMLElement.prototype, 'offsetWidth', 'get').mockReturnValue(64);
        vi.spyOn(HTMLElement.prototype, 'offsetHeight', 'get').mockReturnValue(64);
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png', 'b.png']);
        await settle();

        trigger(cards(host)[0]).click();
        await settle();
        trigger(cards(host)[1]).click();
        await settle();

        expect(isOpen(cards(host)[0])).toBe(false);
        expect(isOpen(cards(host)[1])).toBe(true);

        document.body.click();
        await settle();
        expect(isOpen(cards(host)[1])).toBe(false);
    });

    it('the larger preview stays away while a menu is open, and comes back once it is closed', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png', 'b.png']);
        await settle();
        const picture = cards(host)[1].querySelector('button');

        picture.dispatchEvent(new Event('focus'));
        await settle();
        expect(host.querySelector('[data-reference-hover]')).not.toBeNull();

        trigger(cards(host)[0]).click();
        await settle();
        expect(host.querySelector('[data-reference-hover]')).toBeNull();

        picture.dispatchEvent(new Event('focus'));
        await settle();
        expect(host.querySelector('[data-reference-hover]')).toBeNull();

        key(document.activeElement, 'Escape');
        await settle();
        picture.dispatchEvent(new Event('focus'));
        await settle();
        expect(host.querySelector('[data-reference-hover]')).not.toBeNull();
    });

    it('the « × » still removes the image, its role with it', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png', 'b.png']);
        await settle();
        await choose(host, 1, 'start');
        await choose(host, 0, 'end');

        cards(host)[1].querySelector('[data-reference-remove]').click();
        await settle();

        expect(cards(host)).toHaveLength(1);
        expect(feet(host)).toEqual(['@Image1 · End']);
        expect(studio.canSubmit()).toBe(false);
    });
});

describe('an image held for its role says why wherever it is shown, and still takes its place', () => {
    it('the viewer and the larger preview give the reason of the role, not the one of the limit', async () => {
        const { host, studio, viewerEl } = await mount();
        studio.frameItems = frames(['a.png', 'b.png', 'c.png']);
        await settle();
        await choose(host, 1, 'start');
        const picture = cards(host)[0].querySelector('button');

        picture.dispatchEvent(new Event('focus'));
        await settle();
        expect(host.querySelector('[data-reference-hover]').textContent).toContain(MIXED_IMAGES);

        picture.click();
        await settle();
        expect(viewerEl.querySelector('.note').hidden).toBe(false);
        expect(viewerEl.querySelector('.note').textContent).toBe(MIXED_IMAGES);
    });

    it('the options pane gives the same reason on its thumbnail, and no notice about a limit that is not reached', async () => {
        const { host, studio } = await mount(SEEDANCE, `<div data-options>${optionsHtml()}</div>`);
        studio.frameItems = frames(['a.png', 'b.png', 'c.png']);
        studio.media = { reference_videos: [mp4('clip.mp4')] };
        await settle();
        await choose(host, 1, 'start');
        const pane = host.querySelector('[data-options]');

        const notes = [...pane.querySelectorAll('[role="note"]')].map(note => note.getAttribute('aria-label'));
        expect(notes).toEqual([MIXED_IMAGES, MIXED_IMAGES, MIXED_MEDIA]);
        const tips = [...pane.querySelectorAll('span.absolute.inset-0')]
            .filter(el => el.__x_tippy?.state.isEnabled)
            .map(el => el.__x_tippy.props.content);
        expect(tips).toEqual([MIXED_IMAGES, MIXED_IMAGES, MIXED_MEDIA]);
        expect(pane.textContent).not.toContain('will be sent');

        // The notice is the one of the limit: it comes with a tenth image, and only for the images.
        studio.frameItems = frames(['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j'].map(letter => `${letter}.png`));
        await settle();
        expect(pane.textContent.split('This model accepts 9 references: only the first 9 will be sent.')).toHaveLength(2);
    });

    it('nine images, one the start: the eight held for their role keep the zone full, a tenth is refused', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i'].map(letter => `${letter}.png`));
        await settle();
        await choose(host, 0, 'start');
        expect(feet(host)).toEqual(['@Image1 · Start', ...Array(8).fill('Not sent')]);

        studio.dropOnReferences({ dataTransfer: { files: [png('j.png')] } });
        await settle();

        expect(studio.frameItems).toHaveLength(9);
        expect(toast.show).toHaveBeenCalledWith('No reference slot can take this file with the selected model.', expect.anything());
    });

    it('seven images, one the start: of five files dropped, the two the zone still has room for are taken', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a', 'b', 'c', 'd', 'e', 'f', 'g'].map(letter => `${letter}.png`));
        await settle();
        await choose(host, 0, 'start');

        studio.dropOnReferences({ dataTransfer: { files: ['h', 'i', 'j', 'k', 'l'].map(letter => png(`${letter}.png`)) } });
        await settle();

        expect(studio.frameItems.map(item => item.file.name)).toEqual(['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i'].map(letter => `${letter}.png`));
        // None is past the limit: each « Not sent » is for the role, and one choice sends them all.
        await choose(host, 0, 'reference');
        expect(feet(host)).toEqual([1, 2, 3, 4, 5, 6, 7, 8, 9].map(number => `@Image${number}`));
    });

    // The Studio shows every input of the model (no category since main's #689): a video dropped
    // then goes to the video to edit, the one zone with room, and that video holds the start back.
    it('ten videos held beside a start image keep their zone full too: one more goes to the video to edit', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png']);
        studio.media = { reference_videos: Array.from({ length: 10 }, (_, index) => mp4(`clip-${index}.mp4`)) };
        await settle();
        await choose(host, 0, 'start');
        expect(feet(host)).toEqual(['@Image1 · Start', ...Array(10).fill('Not sent')]);

        studio.dropOnReferences({ dataTransfer: { files: [mp4('one-more.mp4')] } });
        await settle();

        expect(studio.media.reference_videos).toHaveLength(10);
        expect(studio.media.video.map(file => file.name)).toEqual(['one-more.mp4']);
        expect(feet(host)[0]).toBe('Not sent');
        expect(cards(host)[0].querySelector('[data-reference-held]').getAttribute('aria-label')).toBe(EDITED);
    });
});

describe('the choice stays what the user made', () => {
    it('an image added after a choice is a reference, never a deduced end', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png']);
        await settle();
        await choose(host, 0, 'reference');

        studio.frameItems = [...studio.frameItems, ...frames(['b.png'])];
        await settle();

        expect(feet(host)).toEqual(['@Image1', '@Image2']);
        expect(studio.canSubmit()).toBe(true);
        const body = await sent(studio);
        expect(names(body)).toEqual(['a.png', 'b.png']);
        expect(body.getAll('frame_roles[]')).toEqual(['reference', 'reference']);
    });

    it('an image past the limit takes no role, and takes none from the image that has it', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j'].map(letter => `${letter}.png`));
        await settle();
        await choose(host, 0, 'start');
        const past = studio.referenceSlots()[0].items[9];
        expect(past.name).toBe('j.png');

        studio.chooseFrameRole(past, 'start');
        await settle();

        expect(feet(host)[0]).toBe('@Image1 · Start');
        const body = await sent(studio);
        expect(names(body)).toEqual(['a.png']);
        expect(body.getAll('frame_roles[]')).toEqual(['start']);
    });

    it('scrolling the row closes the open menu', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png', 'b.png']);
        await settle();
        trigger(cards(host)[0]).click();
        await settle();
        expect(isOpen(cards(host)[0])).toBe(true);

        host.querySelector('[data-reference-cards]').dispatchEvent(new Event('scroll'));
        await settle();

        expect(isOpen(cards(host)[0])).toBe(false);
    });
});

// D3 (30/11): a prompt that cites an image held back for its role points to nothing the
// model gets. Said under the cards while it lasts; the send is not held.
describe('a prompt that cites an image held for its role is warned, and still leaves', () => {
    const warning = host => host.querySelector('[data-reference-cited-held]');
    const shown = host => warning(host).style.display !== 'none' && warning(host).textContent.trim() !== '';
    const says = tags => `The prompt cites ${tags}, which the model won’t get with these roles.`;

    it('appears for the held image the prompt cites, in any case and with « # », and goes when the prompt stops citing it', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png', 'b.png', 'c.png']);
        await settle();
        await choose(host, 1, 'start');
        expect(feet(host)).toEqual(['Not sent', '@Image2 · Start', 'Not sent']);
        expect(warning(host).style.display).toBe('none');

        studio.prompt = 'the cat of @image1 walks';
        await settle();
        expect(shown(host)).toBe(true);
        expect(warning(host).textContent.trim()).toBe(says('@Image1'));
        expect(warning(host).getAttribute('role')).toBe('status');

        // The start image is sent: citing it is no warning. Both held ones, in the order of the cards.
        studio.prompt = '#IMAGE3 then @Image2 then @image1';
        await settle();
        expect(warning(host).textContent.trim()).toBe(says('@Image1, @Image3'));

        // @image10 is not @image1.
        studio.prompt = 'only @image2 and @image10';
        await settle();
        expect(warning(host).style.display).toBe('none');
    });

    it('the send still goes, with the images and roles of the cards, the prompt as written', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png', 'b.png', 'c.png']);
        await settle();
        await choose(host, 1, 'start');
        studio.prompt = 'the cat of @image1';
        await settle();
        expect(shown(host)).toBe(true);

        expect(studio.canSubmit()).toBe(true);
        expect(studio.submitBlockers()).toEqual([]);
        const body = await sent(studio);
        expect(names(body)).toEqual(['b.png']);
        expect(body.getAll('frame_roles[]')).toEqual(['start']);
        expect(body.get('prompt')).toBe('the cat of @image1');
        expect(toast.error).not.toHaveBeenCalled();
    });

    it('goes when the image is no longer held: given back the « reference » role, or removed', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png', 'b.png', 'c.png']);
        await settle();
        await choose(host, 1, 'start');
        studio.prompt = 'the cat of @image3';
        await settle();
        expect(shown(host)).toBe(true);

        await choose(host, 1, 'reference');
        expect(feet(host)).toEqual(['@Image1', '@Image2', '@Image3']);
        expect(warning(host).style.display).toBe('none');

        await choose(host, 0, 'start');
        expect(warning(host).textContent.trim()).toBe(says('@Image3'));
        cards(host)[2].querySelector('[data-reference-remove]').click();
        await settle();
        expect(warning(host).style.display).toBe('none');
    });

    it('a held image keeps the number of its card past a freed one; a storyboard shot cites it too', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png', 'b.png', 'c.png', 'd.png']);
        await settle();
        await choose(host, 0, 'reference');
        cards(host)[1].querySelector('[data-reference-remove]').click();
        await settle();
        await choose(host, 1, 'start');
        expect(feet(host)).toEqual(['Not sent', '@Image3 · Start', 'Not sent']);

        studio.prompt = 'a street';
        studio.params.multi_prompt = [{ prompt: 'the dog of @image4', duration: '5' }];
        await settle();
        expect(warning(host).textContent.trim()).toBe(says('@Image4'));
    });

    it('an image past the limit is not held for its role: citing it is not this warning', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j'].map(letter => `${letter}.png`));
        await settle();
        await choose(host, 0, 'start');
        expect(feet(host)[9]).toBe('Not sent');

        studio.prompt = 'the cat of @image10';
        await settle();
        expect(warning(host).style.display).toBe('none');

        studio.prompt = 'the cat of @image9 and @image10';
        await settle();
        expect(warning(host).textContent.trim()).toBe(says('@Image9'));
    });

    it('a model without roles never warns', async () => {
        const { host, studio } = await mount(PLAIN);
        studio.frameItems = frames(['a.png', 'b.png', 'c.png']);
        studio.prompt = '@image1 @image2 @image3';
        await settle();

        expect(studio.referenceCitedHeldWarning()).toBe('');
        expect(warning(host).style.display).toBe('none');
    });
});

describe('the roles beside the other rules of the row', () => {
    it('a video to edit holds the start: citing an image after it would name another on the server, the send waits', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png', 'b.png']);
        await settle();
        await choose(host, 1, 'reference');
        studio.sourceVideo = libraryVideo('vid-1');
        studio.prompt = 'the cat of @image2';
        await settle();
        expect(feet(host)).toEqual(['Not sent', '@Image2']);

        expect(studio.submitBlockers()).toEqual([EDITED]);
        expect(await sent(studio)).toBeNull();

        await choose(host, 0, 'reference');
        expect(studio.submitBlockers()).toEqual([]);
        expect(names(await sent(studio))).toEqual(['a.png', 'b.png']);
    });

    it('an image held for its role still changes place with the others (#447), and each keeps its role', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png', 'b.png', 'c.png']);
        await settle();
        await choose(host, 2, 'start');
        expect(feet(host)).toEqual(['Not sent', 'Not sent', '@Image3 · Start']);

        const slot = studio.framesSlot();
        expect(studio.referenceCanMove(slot, slot.items[2], -1)).toBe(true);
        expect(studio.moveReferenceItemTo(slot, slot.items[2], 0)).toBe(true);
        await settle();

        expect(studio.frameItems.map(entry => entry.file.name)).toEqual(['c.png', 'a.png', 'b.png']);
        expect(feet(host)).toEqual(['@Image1 · Start', 'Not sent', 'Not sent']);
        expect(names(await sent(studio))).toEqual(['c.png']);
    });

    it('an image followed from another model (#440) takes a role here, and goes back home with its file', async () => {
        const { host, studio } = await mount();
        // The images of Kling O1 Reference, in a zone Seedance 2.5 does not have.
        studio.media = { references: [png('a.png'), png('b.png')] };
        await settle();
        expect(feet(host)).toEqual(['@Image1 · Start', '@Image2 · End']);

        await choose(host, 1, 'start');

        expect(feet(host)).toEqual(['Not sent', '@Image2 · Start']);
        const body = await sent(studio);
        expect(names(body)).toEqual(['b.png']);
        expect(body.getAll('frame_roles[]')).toEqual(['start']);
        expect(studio.frameItems).toEqual([]);
        expect(studio.media.references.map(file => file.name)).toEqual(['a.png', 'b.png']);
    });

    it('a held image removed leaves its number free, as any other (#447)', async () => {
        const { host, studio } = await mount();
        studio.frameItems = frames(['a.png', 'b.png', 'c.png']);
        await settle();
        await choose(host, 2, 'start');

        studio.removeReferenceItem(studio.framesSlot(), studio.framesSlot().items[0]);
        await settle();

        expect(feet(host)).toEqual(['Not sent', '@Image3 · Start']);
    });
});
