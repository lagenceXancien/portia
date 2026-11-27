// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, describe, expect, it, vi } from 'vitest';

// Recette 02/11, A1 : une référence que le modèle courant n'enverra pas reste
// affichée, grisée, avec un liseré ambre (couleur `alert` de la plateforme),
// dans le panneau des options comme dans la pile du composer. Ici les vrais
// gabarits Twig sont montés par le vrai Alpine sur le vrai Studio Image.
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
import { imagineView } from '../../resources/assets/js/app/imagine.js';
import { videoView } from '../../resources/assets/js/app/video.js';

/**
 * The Twig snippet as the browser gets it: comments gone, each translated
 * string printed as its English source, Twig tags dropped.
 */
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

const services = () => [{
    key: 'svc',
    name: 'Svc',
    models: [
        { key: 'image/a', name: 'A', granted: true, config: { images: { limit: 1 } } },
    ],
}];

let started = false;

const videoServices = () => [{
    key: 'svc',
    name: 'Svc',
    models: [
        { key: 'video/a', name: 'A', granted: true, config: { frames: { limit: 1 } } },
    ],
}];

async function mount(html, studioName = 'imagine', catalog = services()) {
    if (!started) {
        window.Alpine = Alpine;
        // As app/index.js does: the studio reads the page's project when it sends.
        Alpine.store('studioProject', studioProjectStore());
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

const settle = () => new Promise(resolve => setTimeout(resolve, 0));
const png = name => new File(['x'], name, { type: 'image/png' });
/** The options-panel thumbnail that shows this file. */
const thumb = (host, name) => host.querySelector(`img[src="blob:${name}"]`).parentElement;

afterEach(() => {
    document.body.innerHTML = '';
    storage.clear();
});

describe('a reference the model will not send is bordered in amber', () => {
    it('in the options panel thumbnails', async () => {
        const { host, studio } = await mount(options());
        studio.images = [png('sent.png'), png('held.png')];
        await settle();

        const [sent, held] = [thumb(host, 'sent.png'), thumb(host, 'held.png')];

        // A held thumbnail drops its title: its tooltip gives the reason alone (#268).
        expect(held.hasAttribute('title')).toBe(false);
        expect(held.classList).toContain('border-alert');
        expect(held.classList).toContain('opacity-50');
        expect(held.classList).not.toContain('border-line');

        expect(sent.getAttribute('title')).toBe('Reference · sent.png');
        expect(sent.classList).toContain('border-line');
        expect(sent.classList).not.toContain('border-alert');
        expect(sent.classList).not.toContain('opacity-50');

        // The warning still says why.
        expect(host.textContent).toContain('This model accepts 1 reference: only the first will be sent.');
    });

    it('in the composer pile, collapsed', async () => {
        const { host, studio } = await mount(composer());
        studio.images = [png('sent.png'), png('held.png')];
        await settle();

        const [sent, held] = [...host.querySelectorAll('button > span')];

        expect(held.querySelector('img').getAttribute('src')).toBe('blob:held.png');
        expect(held.classList).toContain('border-alert');
        // Greyed inside its border. The pile draws no « Not sent » label, too
        // small for it, and gives the reason on the chip's tooltip (A1, #227).
        expect(held.textContent).not.toContain('Not sent');
        expect(held.firstElementChild.classList).toContain('opacity-50');
        expect(held.firstElementChild.contains(held.querySelector('img'))).toBe(true);
        expect(held.classList).not.toContain('border-line');
        expect(sent.querySelector('img').getAttribute('src')).toBe('blob:sent.png');
        expect(sent.firstElementChild.classList).not.toContain('opacity-50');
        expect(sent.classList).toContain('border-line');
        expect(sent.classList).not.toContain('border-alert');
    });

    it('in the composer row, expanded', async () => {
        const { host, studio } = await mount(composer());
        studio.images = [png('sent.png'), png('held.png')];
        studio.attachmentsExpanded = true;
        await settle();

        const [sent, held] = [...host.querySelectorAll('div > span')];

        expect(held.querySelector('img').getAttribute('src')).toBe('blob:held.png');
        expect(held.classList).toContain('border-alert');
        expect(held.querySelector('button').classList).toContain('opacity-50');
        expect(held.classList).not.toContain('border-line');
        expect(sent.classList).toContain('border-line');
        expect(sent.classList).not.toContain('border-alert');
        expect(sent.querySelector('button').classList).not.toContain('opacity-50');
    });

    it('loses the border once a model takes it', async () => {
        const { host, studio } = await mount(options());
        studio.images = [png('sent.png'), png('held.png')];
        await settle();
        expect(thumb(host, 'held.png').classList).toContain('border-alert');

        studio.adapter.model.config.images.limit = 2;
        studio.images = [...studio.images];
        await settle();

        const thumbs = [thumb(host, 'sent.png'), thumb(host, 'held.png')];
        expect(thumbs.map(el => el.getAttribute('title'))).toEqual(['Reference · sent.png', 'Reference · held.png']);
        thumbs.forEach(el => expect(el.classList).not.toContain('border-alert'));
    });

    it('in the Video Studio too, on the frames past the limit', async () => {
        const frames = () => [{ source: 'file', file: png('start.png') }, { source: 'file', file: png('end.png') }];

        const panel = await mount(options(), 'video', videoServices());
        panel.studio.frameItems = frames();
        await settle();

        const [sent, held] = [thumb(panel.host, 'start.png'), thumb(panel.host, 'end.png')];
        expect(held.hasAttribute('title')).toBe(false);
        expect(held.classList).toContain('border-alert');
        expect(held.classList).toContain('opacity-50');
        expect(sent.classList).toContain('border-line');
        expect(sent.classList).not.toContain('border-alert');
        expect(panel.host.textContent).toContain('This model accepts 1 reference: only the first will be sent.');

        const pile = await mount(composer(), 'video', videoServices());
        pile.studio.frameItems = frames();
        await settle();

        const [sentChip, heldChip] = [...pile.host.querySelectorAll('button > span')];
        expect(heldChip.querySelector('img').getAttribute('src')).toBe('blob:end.png');
        expect(heldChip.classList).toContain('border-alert');
        expect(sentChip.classList).toContain('border-line');
        expect(sentChip.classList).not.toContain('border-alert');
    });
});
