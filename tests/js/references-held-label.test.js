// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, describe, expect, it, vi } from 'vitest';

// A1 (#227, #268) : une référence que le modèle courant n'enverra pas ajoute
// « Non envoyée » en seconde ligne de la boîte de légende de sa vignette (une
// seule boîte, lisible malgré le grisé), et l'infobulle de toute la vignette
// dit pourquoi (limite 1, limite n, zone absente du modèle). La pile repliée du
// composer, trop petite pour le texte, garde seulement la raison (infobulle et
// aria-label), seule : l'infobulle « Images » de la pile s'efface sur une
// pastille retenue. La rangée dépliée garde sa petite étiquette. Les
// vrais gabarits Twig sont montés par le vrai Alpine, avec le vrai plugin
// d'infobulles, sur le vrai Studio Image et le vrai Studio Vidéo.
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
// The package's main entry is unbuilt source Node cannot resolve; the app gets the ESM build through Vite.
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

const ONE = 'This model accepts 1 reference: this one will not be sent, it is kept for another model.';
const TWO = 'This model accepts 2 references: this one will not be sent, it is kept for another model.';
const ABSENT = 'This model does not use this reference: it is kept for another model.';

const imageServices = (limit = 1) => [{
    key: 'svc',
    name: 'Svc',
    models: [{ key: 'image/a', name: 'A', granted: true, config: { images: { limit } } }],
}];

const videoServices = (limit = 1) => [{
    key: 'svc',
    name: 'Svc',
    models: [{ key: 'video/a', name: 'A', granted: true, config: { frames: { limit } } }],
}];

let started = false;

async function mount(html, studioName, catalog) {
    if (!started) {
        window.Alpine = Alpine;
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

const settle = () => new Promise(resolve => setTimeout(resolve, 0));
const png = name => new File(['x'], name, { type: 'image/png' });

/** The « Not sent » labels, each with what its tooltip and aria-label say. */
const labels = root => [...root.querySelectorAll('[role="note"]')]
    .filter(el => el.textContent.trim() === 'Not sent')
    .map(el => ({ el, tooltip: el.__x_tippy?.props.content, aria: el.getAttribute('aria-label') }));

/** The thumbnail an options-panel label belongs to. */
const thumbOf = label => label.parentElement.querySelector('div[title]');

/** True when the element, or a parent up to `root`, is greyed. */
const dimmed = (el, root) => {
    for (let node = el; node && node !== root; node = node.parentElement) {
        if (node.classList.contains('opacity-50')) {
            return true;
        }
    }

    return false;
};

afterEach(() => {
    document.body.innerHTML = '';
    storage.clear();
});

describe('a held reference says « Not sent », and why', () => {
    it('in the Image Studio options panel, limit 1', async () => {
        const { host, studio } = await mount(options(), 'imagine', imageServices(1));
        studio.images = [png('sent.png'), png('held.png')];
        await settle();

        const found = labels(host);
        expect(found).toHaveLength(1);
        expect(thumbOf(found[0].el).getAttribute('title')).toBe('held.png');
        expect(found[0].tooltip).toBe(ONE);
        expect(found[0].aria).toBe(ONE);

        // The thumbnail is still greyed and amber, the label is not greyed.
        expect(thumbOf(found[0].el).classList).toContain('opacity-50');
        expect(thumbOf(found[0].el).classList).toContain('border-alert');
        expect(dimmed(found[0].el, host)).toBe(false);

        const sent = host.querySelector('div[title="sent.png"]');
        expect(sent.parentElement.querySelector('[role="note"]')).toBeNull();
        expect(sent.textContent).not.toContain('Not sent');
    });

    it('in the Video Studio options panel, limit 2', async () => {
        const { host, studio } = await mount(options(), 'video', videoServices(2));
        studio.frameItems = ['a', 'b', 'c'].map(name => ({ source: 'file', file: png(`${name}.png`) }));
        await settle();

        const found = labels(host);
        expect(found).toHaveLength(1);
        expect(thumbOf(found[0].el).querySelector('img').getAttribute('src')).toBe('blob:c.png');
        expect(found[0].tooltip).toBe(TWO);
        expect(found[0].aria).toBe(TWO);
        expect(dimmed(found[0].el, host)).toBe(false);
    });

    it('for a zone the model does not use', async () => {
        const { host, studio } = await mount(options(), 'imagine', imageServices(1));
        // The zone still shows, but the plan sends nothing from it.
        studio.referenceLimits = () => ({});
        studio.images = [png('only.png')];
        await settle();

        const found = labels(host);
        expect(found).toHaveLength(1);
        expect(found[0].tooltip).toBe(ABSENT);
        expect(found[0].aria).toBe(ABSENT);
    });

    it('goes once a model takes the reference', async () => {
        const { host, studio } = await mount(options(), 'imagine', imageServices(1));
        studio.images = [png('sent.png'), png('held.png')];
        await settle();
        expect(labels(host)).toHaveLength(1);

        studio.adapter.model.config.images.limit = 2;
        studio.images = [...studio.images];
        await settle();

        expect(labels(host)).toHaveLength(0);
    });

    it('in the Image Studio composer pile, collapsed, only through the tooltip', async () => {
        const { host, studio } = await mount(composer(), 'imagine', imageServices(1));
        studio.images = [png('sent.png'), png('held.png')];
        await settle();

        // The pile's chips are too small for the label: no text is drawn.
        const pile = host.querySelector('img[src="blob:held.png"]').closest('button');
        expect(pile).not.toBeNull();
        expect(labels(host)).toHaveLength(0);
        expect(pile.textContent).not.toContain('Not sent');

        // The held chip still says why, on its tooltip and to a screen reader.
        const notes = [...pile.querySelectorAll('[role="note"]')];
        expect(notes).toHaveLength(1);
        expect(notes[0].textContent.trim()).toBe('');
        expect(notes[0].__x_tippy?.props.content).toBe(ONE);
        expect(notes[0].getAttribute('aria-label')).toBe(ONE);

        // It sits on the held chip, amber and greyed; the sent one has neither.
        const chip = notes[0].parentElement;
        expect(chip.classList).toContain('border-alert');
        expect(chip.querySelector('img').getAttribute('src')).toBe('blob:held.png');
        expect(dimmed(chip.querySelector('img'), host)).toBe(true);

        const sentChip = host.querySelector('img[src="blob:sent.png"]').closest('button > span');
        expect(sentChip.querySelector('[role="note"]')).toBeNull();
        expect(sentChip.classList).not.toContain('border-alert');
        expect(dimmed(sentChip.querySelector('img'), host)).toBe(false);

        // Expanding the same pile shows the label again.
        studio.attachmentsExpanded = true;
        await settle();

        const found = labels(host);
        expect(found).toHaveLength(1);
        expect(found[0].tooltip).toBe(ONE);
        expect(found[0].aria).toBe(ONE);
        expect(found[0].el.parentElement.querySelector('img').getAttribute('src')).toBe('blob:held.png');
    });

    it('in the Video Studio composer row, expanded, limit 2', async () => {
        const { host, studio } = await mount(composer(), 'video', videoServices(2));
        studio.frameItems = ['a', 'b', 'c'].map(name => ({ source: 'file', file: png(`${name}.png`) }));
        studio.attachmentsExpanded = true;
        await settle();

        const found = labels(host);
        expect(found).toHaveLength(1);
        expect(found[0].tooltip).toBe(TWO);
        expect(found[0].aria).toBe(TWO);
        expect(dimmed(found[0].el, host)).toBe(false);

        const chip = found[0].el.parentElement;
        expect(chip.querySelector('img').getAttribute('src')).toBe('blob:c.png');
        expect(dimmed(chip.querySelector('img'), host)).toBe(true);
        ['blob:a.png', 'blob:b.png'].forEach(src => expect(dimmed(host.querySelector(`img[src="${src}"]`), host)).toBe(false));
    });
});
