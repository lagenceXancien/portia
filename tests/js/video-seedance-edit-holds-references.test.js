// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, describe, expect, it, vi } from 'vitest';

// #706: Seedance 2.5 edits one video, and its video to edit shares fal's
// `video_urls` with the reference videos. While a video to edit is there, the
// reference videos stay in their zone, greyed, « Not sent » with the reason,
// and leave the request; removing the video to edit sends them again. The real
// options panel, mounted by the real Alpine on the real Video Studio, with the
// real Seedance 2.5 card of config/registry/base.json.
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
import Tooltip from '@ryangjchandler/alpine-tooltip/dist/module.esm.js';
import { studioProjectStore } from '../../resources/assets/js/app/studio-project.js';
import { videoView } from '../../resources/assets/js/app/video.js';

const SEEDANCE = 'bytedance/seedance-2.5';
const HELD = 'This model can’t take it with “Vidéo à modifier”: it is kept until “Vidéo à modifier” is removed.';
const ZONE = 'This model can’t take these with “Vidéo à modifier”: they are kept until “Vidéo à modifier” is removed.';

function card(key) {
    const registry = JSON.parse(readFileSync(resolve(process.cwd(), 'config/registry/base.json'), 'utf8'));
    const found = registry.directory.flatMap(service => service.models || []).find(model => model.key === key);
    if (!found) {
        throw new Error(`${key} is missing from the registry`);
    }

    return found;
}

/** The references part of the options panel, as the browser gets it, in English. */
function options() {
    let twig = readFileSync(resolve(process.cwd(), 'resources/views/snippets/studio-options-fields.twig'), 'utf8');
    const from = '{% if references|default(false) %}';
    twig = twig.slice(twig.indexOf(from) + from.length);
    twig = twig.slice(0, twig.indexOf('{% endif %}'));

    return twig
        .replace(/\{#[\s\S]*?#\}/g, '')
        .replace(/\{\{\s*p?__\((?:'[^']*',\s*)?'([^']*)'\)(?:\|e\('js'\))?\s*\}\}/g, '$1')
        .replace(/\{%[\s\S]*?%\}/g, '');
}

/**
 * The composer's prompt field as media-composer.twig writes it for the Video
 * Studio (video.twig passes promptPlaceholder() and tagPattern()), then its
 * cards of references (#450): what the prompt can cite and each card's caption.
 */
function composer() {
    let field = readFileSync(resolve(process.cwd(), 'resources/views/snippets/media-composer.twig'), 'utf8');
    field = field.slice(field.indexOf('<x-composer-input'), field.indexOf('</x-composer-input>') + '</x-composer-input>'.length)
        .replace('{{ placeholder }}', 'promptPlaceholder()')
        .replace(/\{% if pattern is defined %\}:pattern="\{\{ pattern \}\}"\{% endif %\}/, ':pattern="tagPattern()"')
        .replace(/\{%[\s\S]*?%\}/g, '')
        .replace(/\{\{[\s\S]*?\}\}/g, '');
    const pile = readFileSync(resolve(process.cwd(), 'resources/views/snippets/composer-reference-cards.twig'), 'utf8')
        .replace(/\{#[\s\S]*?#\}/g, '')
        .replace(/\{\{\s*p?__\((?:'[^']*',\s*)?'([^']*)'\)(?:\|e\('js'\))?\s*\}\}/g, '$1')
        .replace(/\{%[\s\S]*?%\}/g, '');

    return field + pile;
}

let started = false;
const settle = () => new Promise(done => setTimeout(done, 0));

async function mount(html = options()) {
    if (!started) {
        window.Alpine = Alpine;
        Alpine.store('studioProject', studioProjectStore());
        Alpine.plugin(Tooltip);
        videoView();
        Alpine.start();
        started = true;
    }

    const seedance = card(SEEDANCE);
    window.__services = [{ key: 'falai', name: 'fal', models: [{ ...seedance, granted: true }] }];
    const host = document.createElement('div');
    host.setAttribute('x-data', 'video(null, window.__services, null, {})');
    host.innerHTML = html;
    document.body.appendChild(host);
    await settle();

    const studio = Alpine.$data(host);
    studio.selectModel(SEEDANCE);
    await settle();
    expect(studio.adapter.model.key).toBe(SEEDANCE);
    studio.postBatch = vi.fn(() => new Promise(() => {}));
    studio.rememberModel = vi.fn();

    return { host, studio };
}

async function sent(studio) {
    studio.isProcessing = false;
    studio.prompt = 'Make @video1 dance';
    await studio.submit();
    const [, body] = studio.postBatch.mock.calls.at(-1);

    return body;
}

const mp4 = name => new File(['x'], name, { type: 'video/mp4' });
const names = (body, key) => body.getAll(key).map(file => file.name);

/** The reference videos zone of the panel: its thumbnails' « Not sent » notes and its notice. */
function referenceZone(host) {
    const zone = [...host.querySelectorAll('label')]
        .find(label => label.textContent.trim() === 'Vidéos de référence')
        ?.parentElement;
    expect(zone, 'the reference videos zone is shown').toBeTruthy();

    return {
        notSent: [...zone.querySelectorAll('[role="note"]')].map(note => [note.textContent.trim(), note.getAttribute('aria-label')]),
        notice: zone.querySelector('p')?.textContent.trim() || '',
    };
}

/** The first line of each reference video's caption in the options panel: its @tag, else the zone's name. */
function captions(host) {
    const zone = [...host.querySelectorAll('label')]
        .find(label => label.textContent.trim() === 'Vidéos de référence')
        .parentElement;

    return [...zone.querySelectorAll('div.w-28')]
        .map(frame => frame.parentElement.querySelector(':scope > span > span').textContent.trim());
}

/** What the prompt field can cite: its tag pattern and its placeholder. */
function promptField(host) {
    const field = host.querySelector('x-composer-input');
    const pattern = field.getAttribute('pattern');

    return {
        citesVideo: !!pattern && new RegExp(pattern, 'i').test('@video1'),
        citesImage: !!pattern && new RegExp(pattern, 'i').test('@image1'),
        placeholder: field.getAttribute('placeholder'),
    };
}

/**
 * What one card of the composer says (#450): its tag, and when held its
 * « Not sent » with the reason a screen reader gets, one per line.
 */
const chipCaption = (host, name) => {
    const card = host.querySelector(`[data-reference-card] video[src="blob:${name}"]`).closest('[data-reference-card]');
    const held = card.querySelector('[data-reference-held]');

    return [
        card.querySelector('[data-reference-tag] span').textContent.trim(),
        ...(held ? [held.textContent.trim(), held.getAttribute('aria-label')] : []),
    ].join('\n');
};

const CITES_ALL = { citesVideo: true, citesImage: true, placeholder: 'Use @image1, @video1 to refer to the added files' };
const CITES_IMAGES = { citesVideo: false, citesImage: true, placeholder: 'Use @image1 to reference the added images' };

afterEach(() => {
    document.body.innerHTML = '';
    storage.clear();
});

describe('Seedance 2.5: a video to edit holds the reference videos back', () => {
    it('both zones are offered, and reference videos alone are sent', async () => {
        const { host, studio } = await mount();
        studio.media = { reference_videos: [mp4('dance.mp4')] };
        await settle();

        expect(referenceZone(host)).toEqual({ notSent: [], notice: '' });
        let body = await sent(studio);
        expect(names(body, 'media_reference_videos[]')).toEqual(['dance.mp4']);
        expect(names(body, 'media_video[]')).toEqual([]);

        // A video to edit alone leaves alone.
        studio.media = { video: [mp4('clip.mp4')] };
        await settle();
        body = await sent(studio);
        expect(names(body, 'media_video[]')).toEqual(['clip.mp4']);
        expect(names(body, 'media_reference_videos[]')).toEqual([]);
    });

    it('an uploaded video to edit: the references are « Not sent » with the reason, and only the edit leaves', async () => {
        const { host, studio } = await mount();
        studio.media = { reference_videos: [mp4('dance.mp4'), mp4('walk.mp4')], video: [mp4('clip.mp4')] };
        await settle();

        expect(referenceZone(host)).toEqual({
            notSent: [['Not sent', HELD], ['Not sent', HELD]],
            notice: ZONE,
        });

        let body = await sent(studio);
        expect(names(body, 'media_video[]')).toEqual(['clip.mp4']);
        expect(names(body, 'media_reference_videos[]')).toEqual([]);
        // Kept for later, not dropped.
        expect(studio.media.reference_videos).toHaveLength(2);

        // The video to edit removed: the references go again.
        studio.media = { ...studio.media, video: [] };
        await settle();
        expect(referenceZone(host)).toEqual({ notSent: [], notice: '' });
        body = await sent(studio);
        expect(names(body, 'media_reference_videos[]')).toEqual(['dance.mp4', 'walk.mp4']);
    });

    it('a Library video to edit holds them the same way', async () => {
        const { host, studio } = await mount();
        studio.sourceVideo = { id: 'vid-1', title: 'Clip', output_file: { url: 'https://cdn.test/clip.mp4' } };
        studio.media = { reference_videos: [mp4('dance.mp4')] };
        await settle();

        expect(referenceZone(host)).toEqual({ notSent: [['Not sent', HELD]], notice: ZONE });

        const body = await sent(studio);
        expect(body.get('source_video_id')).toBe('vid-1');
        expect(body.get('source_video_target')).toBe('media:video');
        expect(names(body, 'media_reference_videos[]')).toEqual([]);
    });

    it('references past the limit stay shown, held, while the video to edit is there', async () => {
        // Seedance takes 10 reference videos: an 11th was already held for the limit, and must not
        // vanish from the zone when the video to edit holds the other ten.
        const { host, studio } = await mount();
        const references = Array.from({ length: 11 }, (_, index) => mp4(`ref-${index + 1}.mp4`));
        studio.media = { reference_videos: references, video: [mp4('clip.mp4')] };
        await settle();

        expect(studio.referencePlan()['media:reference_videos'].held.map(item => item.name))
            .toEqual(references.map(file => file.name));
        expect(referenceZone(host).notSent).toHaveLength(11);

        const body = await sent(studio);
        expect(names(body, 'media_video[]')).toEqual(['clip.mp4']);
        expect(names(body, 'media_reference_videos[]')).toEqual([]);
    });

    it('held references carry no @Video tag and the prompt does not offer one, until the video to edit is removed', async () => {
        // fal reads @Video1 as the video being edited: a held reference captioned @Video1, or a prompt
        // offering @video1 for it, would name a file that is not sent.
        const { host, studio } = await mount(options() + composer());
        studio.attachmentsExpanded = true;

        // A video to edit alone holds nothing: the prompt field is as before.
        studio.media = { video: [mp4('clip.mp4')] };
        await settle();
        expect(promptField(host)).toEqual(CITES_ALL);

        studio.media = { reference_videos: [mp4('dance.mp4'), mp4('walk.mp4')] };
        await settle();

        expect(captions(host)).toEqual(['@Video1', '@Video2']);
        expect(chipCaption(host, 'dance.mp4')).toBe('@Video1');
        expect(promptField(host)).toEqual(CITES_ALL);

        studio.media = { ...studio.media, video: [mp4('clip.mp4')] };
        await settle();
        expect(captions(host)).toEqual(['Vidéos', 'Vidéos']);
        expect(chipCaption(host, 'dance.mp4')).toBe(`Vidéos
Not sent
${HELD}`);
        expect(chipCaption(host, 'walk.mp4')).toBe(`Vidéos
Not sent
${HELD}`);
        expect(studio.tagNames()).toEqual(['image']);
        expect(promptField(host)).toEqual(CITES_IMAGES);

        // The video to edit removed: the tags come back, in the panel, the pile and the prompt.
        studio.media = { ...studio.media, video: [] };
        await settle();
        expect(captions(host)).toEqual(['@Video1', '@Video2']);
        expect(chipCaption(host, 'walk.mp4')).toBe('@Video2');
        expect(promptField(host)).toEqual(CITES_ALL);
    });

    it('a Library video to edit withholds the tags the same way, and gives them back when removed', async () => {
        const { host, studio } = await mount(options() + composer());
        studio.attachmentsExpanded = true;
        studio.sourceVideo = { id: 'vid-1', title: 'Clip', output_file: { url: 'https://cdn.test/clip.mp4' } };
        studio.media = { reference_videos: [mp4('dance.mp4')] };
        await settle();

        expect(captions(host)).toEqual(['Vidéos']);
        expect(chipCaption(host, 'dance.mp4')).toBe(`Vidéos
Not sent
${HELD}`);
        expect(promptField(host)).toEqual(CITES_IMAGES);

        studio.removeSourceVideo();
        await settle();
        expect(captions(host)).toEqual(['@Video1']);
        expect(chipCaption(host, 'dance.mp4')).toBe('@Video1');
        expect(promptField(host)).toEqual(CITES_ALL);
    });

    it('past the limit too: none of the 11 held references is tagged while the video to edit is there', async () => {
        const { host, studio } = await mount();
        const references = Array.from({ length: 11 }, (_, index) => mp4(`ref-${index + 1}.mp4`));
        studio.media = { reference_videos: references, video: [mp4('clip.mp4')] };
        await settle();

        expect(captions(host)).toEqual(references.map(() => 'Vidéos'));

        studio.media = { ...studio.media, video: [] };
        await settle();
        expect(captions(host)).toEqual(references.map((_, index) => `@Video${index + 1}`));
    });
});
