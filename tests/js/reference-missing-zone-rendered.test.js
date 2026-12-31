// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, describe, expect, it, vi } from 'vitest';

// #255, rendu réel : le vrai gabarit du panneau des options, monté par le vrai
// Alpine sur le vrai Studio Image et Studio Vidéo, change de modèle par
// selectModel() et doit afficher (puis retirer) la phrase. Les références de
// la bibliothèque comptent comme des images, et la phrase existe en français.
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
import { imagineView } from '../../resources/assets/js/app/imagine.js';
import { videoView } from '../../resources/assets/js/app/video.js';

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

let started = false;
const settle = () => new Promise(done => setTimeout(done, 0));

async function mount(studioName, models) {
    if (!started) {
        window.Alpine = Alpine;
        Alpine.plugin(Tooltip);
        Alpine.store('studioProject', { id: null });
        imagineView();
        videoView();
        Alpine.start();
        started = true;
    }

    window.__services = [{ key: 'svc', name: 'Svc', models: models.map(([key, config]) => ({ key, name: key, granted: true, config })) }];
    const host = document.createElement('div');
    host.setAttribute('x-data', `${studioName}(null, window.__services, null, {})`);
    host.innerHTML = options();
    document.body.appendChild(host);
    await settle();

    const studio = Alpine.$data(host);
    const use = async key => {
        studio.selectModel(key);
        await settle();
        expect(studio.adapter.model.key).toBe(key);
    };

    return { host, studio, use };
}

/** Every rendered line of the panel that says something stays home. */
const notices = host => [...host.querySelectorAll('p')]
    .map(p => p.textContent.trim())
    .filter(text => /will not be sent with this model|avec ce modèle|uses no reference/.test(text));

const png = name => new File(['x'], name, { type: 'image/png' });

afterEach(() => {
    document.body.innerHTML = '';
    storage.clear();
    delete globalThis.locale;
});

describe('options panel shows the missing-zone notice', () => {
    it('Video Studio: shown after switching to a model without frames, gone after switching back', async () => {
        const { host, studio, use } = await mount('video', [
            ['video/frames', { frames: { limit: 4 } }],
            ['video/edit', { media_inputs: [{ key: 'video', mime: ['video/mp4'], limit: 1 }] }],
            ['video/t2v', {}],
        ]);
        await use('video/frames');
        studio.frameItems = [png('a.png'), png('b.png')].map(file => ({ source: 'file', file }));
        await settle();
        expect(notices(host)).toEqual([]);

        await use('video/edit');
        expect(notices(host)).toEqual(['2 images will not be sent with this model.']);

        await use('video/frames');
        expect(notices(host)).toEqual([]);

        // No zone at all: only the existing sentence, never both.
        await use('video/t2v');
        expect(notices(host)).toEqual(['This model uses no reference: they are kept for another model.']);
    });

    it('Video Studio: library frames are images', async () => {
        const { host, studio, use } = await mount('video', [
            ['video/frames', { frames: { limit: 4 } }],
            ['video/edit', { media_inputs: [{ key: 'video', mime: ['video/mp4'], limit: 1 }] }],
        ]);
        await use('video/frames');
        studio.frameItems = [{ source: 'library', resource: { id: 'r1', title: 'Lib', output_file: { url: '/r1.png' } } }];
        await settle();

        await use('video/edit');
        expect(notices(host)).toEqual(['1 image will not be sent with this model.']);
    });

    it('Image Studio: shown under the zones, library picks in a media zone counted as images', async () => {
        const { host, studio, use } = await mount('imagine', [
            ['image/style', { images: { limit: 1 }, media_inputs: [{ key: 'style', mime: ['image/png'], limit: 2 }] }],
            ['image/plain', { images: { limit: 1 } }],
        ]);
        await use('image/style');
        studio.libraryReferences = { 'media:style': [{ id: 'l1', title: 'L1' }, { id: 'l2', title: 'L2' }] };
        await settle();
        expect(notices(host)).toEqual([]);

        await use('image/plain');
        expect(notices(host)).toEqual(['2 images will not be sent with this model.']);

        // In the options panel, after the zones it concerns.
        const p = [...host.querySelectorAll('p')].find(el => el.textContent.includes('will not be sent'));
        const zoneLabel = [...host.querySelectorAll('label span')].find(el => el.textContent.trim() !== '');
        expect(zoneLabel).toBeTruthy();
        expect(zoneLabel.compareDocumentPosition(p) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();

        await use('image/style');
        expect(notices(host)).toEqual([]);
    });

    it('in French, with the right agreement', async () => {
        globalThis.locale = { messages: JSON.parse(readFileSync(resolve(process.cwd(), 'resources/assets/locales/generated/fr-FR.json'), 'utf8')) };
        const { host, studio, use } = await mount('video', [
            ['video/frames', { frames: { limit: 4 } }],
            // A sound zone, not an image one: the image would move to it (#440).
            ['video/t2i', { media_inputs: [{ key: 'start', mime: ['audio/mpeg'], limit: 1 }] }],
        ]);
        await use('video/frames');
        studio.frameItems = [{ source: 'file', file: png('a.png') }];
        studio.media = {
            video: [new File(['x'], 'a.mp4', { type: 'video/mp4' }), new File(['x'], 'b.mp4', { type: 'video/mp4' })],
            audio: [new File(['x'], 'v.mp3', { type: 'audio/mpeg' })],
            other: [new File(['x'], 'd.bin', { type: 'application/octet-stream' }), new File(['x'], 'e.bin', { type: 'application/octet-stream' })],
        };
        await use('video/t2i');

        expect(notices(host).sort()).toEqual([
            '1 image ne sera pas envoyée avec ce modèle.',
            '1 son ne sera pas envoyé avec ce modèle.',
            '2 fichiers ne seront pas envoyés avec ce modèle.',
            '2 vidéos ne seront pas envoyées avec ce modèle.',
        ].sort());

        studio.media = { video: [new File(['x'], 'a.mp4', { type: 'video/mp4' })] };
        studio.frameItems = [png('a.png'), png('b.png')].map(file => ({ source: 'file', file }));
        await settle();
        expect(notices(host).sort()).toEqual([
            '1 vidéo ne sera pas envoyée avec ce modèle.',
            '2 images ne seront pas envoyées avec ce modèle.',
        ].sort());
    });
});

describe('referenceMediaKind', () => {
    it('reads the file type first, then the zone key', async () => {
        const { referenceMediaKind } = await import('../../resources/assets/js/app/model-params.js');

        // A video dropped in a zone whose key names no media.
        expect(referenceMediaKind({ file: new File(['x'], 'a.mp4', { type: 'video/mp4' }) }, 'media:reference')).toBe('video');
        // A file the browser could not type (.mkv on some systems), in a video zone.
        expect(referenceMediaKind({ file: new File(['x'], 'a.mkv', { type: '' }) }, 'media:video')).toBe('video');
        expect(referenceMediaKind({ file: new File(['x'], 'a.bin', { type: '' }) }, 'media:voice')).toBe('sound');
        expect(referenceMediaKind({ file: new File(['x'], 'a.bin', { type: '' }) }, 'media:other')).toBe('file');
    });
});
