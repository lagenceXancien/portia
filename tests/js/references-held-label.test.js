// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, describe, expect, it, vi } from 'vitest';

// A1 (#227), décision de la propriétaire sur #268 : une référence que le
// modèle courant n'enverra pas garde une seule boîte de légende. Son texte
// (Reference, Source, nom de la zone) reçoit une seconde ligne « Non envoyée »,
// sans étiquette à part. L'infobulle qui dit pourquoi (limite 1, limite n, zone
// absente du modèle) vient de toute la vignette. Dans le panneau des options
// la boîte est dessinée sur la vignette ; dans la rangée dépliée du composer,
// trop petite, la boîte est l'infobulle de la vignette elle-même. La pile
// repliée donne la raison seule : son infobulle « Images » s'efface sur une
// pastille retenue. Les vrais gabarits Twig sont montés par le vrai Alpine,
// avec le vrai plugin d'infobulles, sur le vrai Studio Image et Studio Vidéo.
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
        // As app/index.js does: the studio reads the page's project when it sends.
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

const settle = () => new Promise(resolve => setTimeout(resolve, 0));
const png = name => new File(['x'], name, { type: 'image/png' });


/** Every element whose own text reads « Not sent ». */
const notSent = root => [...root.querySelectorAll('*')]
    .filter(el => el.tagName !== 'TEMPLATE' && [...el.childNodes].some(node => node.nodeType === 3 && node.textContent.trim() === 'Not sent'));

/** The text lines of a caption box, its x-if templates left out. */
const lines = box => [...box.children].filter(el => el.tagName !== 'TEMPLATE').map(el => el.textContent.trim());

/** One options-panel thumbnail: its frame, the box around it, its caption box, the layer over the frame that holds the reason. */
function optionsThumb(host, src) {
    const frame = host.querySelector(`img[src="blob:${src}"]`).closest('div.w-28');
    const box = frame.parentElement;
    const caption = box.querySelector(':scope > span');
    const cover = frame.querySelector(':scope > span');

    return { frame, box, caption, cover, tooltip: cover?.__x_tippy };
}

/** True when the element, or a parent up to `root`, is greyed. */
const dimmed = (el, root) => {
    for (let node = el; node && node !== root; node = node.parentElement) {
        if (node.classList.contains('opacity-50')) {
            return true;
        }
    }

    return false;
};

/** Each tooltip that would show for the pointer on `el`: its own and its parents' up to `root`. */
const tooltipsOver = (el, root) => {
    const found = [];
    for (let node = el; node && node !== root.parentElement; node = node.parentElement) {
        if (node.__x_tippy?.state.isEnabled) {
            found.push(node.__x_tippy.props.content);
        }
        if (node.getAttribute?.('title')) {
            found.push(node.getAttribute('title'));
        }
    }

    return found;
};

afterEach(() => {
    document.body.innerHTML = '';
    storage.clear();
});

describe('options panel: one caption box, « Not sent » on its second line', () => {
    it('Image Studio, limit 1: the held box has two lines, the sent one a single line', async () => {
        const { host, studio } = await mount(options(), 'imagine', imageServices(1));
        studio.images = [png('sent.png'), png('held.png')];
        await settle();

        const sent = optionsThumb(host, 'sent.png');
        const held = optionsThumb(host, 'held.png');

        expect(lines(sent.caption)).toEqual(['Reference']);
        expect(lines(held.caption)).toEqual(['Reference', 'Not sent']);

        // No separate pill: the one « Not sent » text is the caption's line.
        const marks = notSent(host);
        expect(marks).toHaveLength(1);
        expect(marks[0].parentElement).toBe(held.caption);
        expect(held.box.querySelectorAll(':scope > span')).toHaveLength(1);

        // A screen reader gets the reason.
        expect(marks[0].getAttribute('role')).toBe('note');
        expect(marks[0].getAttribute('aria-label')).toBe(ONE);

        // The frame keeps its amber border and its grey; the box is not greyed.
        expect(held.frame.classList).toContain('border-alert');
        expect(held.frame.classList).toContain('opacity-50');
        expect(dimmed(held.caption, host)).toBe(false);
        expect(sent.frame.classList).not.toContain('border-alert');
    });

    it('the reason shows from anywhere on the held thumbnail, alone', async () => {
        const { host, studio } = await mount(options(), 'imagine', imageServices(1));
        studio.images = [png('sent.png'), png('held.png')];
        await settle();

        const sent = optionsThumb(host, 'sent.png');
        const held = optionsThumb(host, 'held.png');

        // The reason sits on a layer over the whole frame, image included; the
        // caption box over it lets the pointer through to it.
        expect(held.tooltip.state.isEnabled).toBe(true);
        expect(held.tooltip.props.content).toBe(ONE);
        expect([...held.cover.classList]).toEqual(expect.arrayContaining(['absolute', 'inset-0']));
        expect(held.cover.parentElement).toBe(held.frame);
        expect(held.caption.classList).toContain('pointer-events-none');
        // Drawn after the image (a hover scales it, which lifts it above what
        // comes before) and before the remove button, which stays clickable.
        const after = (a, b) => Boolean(a.compareDocumentPosition(b) & Node.DOCUMENT_POSITION_FOLLOWING);
        expect(after(held.frame.querySelector('img'), held.cover)).toBe(true);
        expect(after(held.cover, held.frame.querySelector('button[aria-label="Remove"]'))).toBe(true);

        // One tooltip there: the frame drops its title, the caption has none.
        expect(tooltipsOver(held.cover, held.box)).toEqual([ONE]);
        expect(held.caption.querySelector('[title]')).toBeNull();
        expect([...held.caption.querySelectorAll('*')].some(el => el.__x_tippy)).toBe(false);

        // A sent thumbnail has no reason, only its name.
        expect(sent.cover).toBeNull();
        expect(tooltipsOver(sent.frame.querySelector('img'), sent.box)).toEqual(['Reference · sent.png']);
    });

    it('Video Studio, limit 2: the third frame, past the limit, gets the second line', async () => {
        const { host, studio } = await mount(options(), 'video', videoServices(2));
        studio.frameItems = ['a', 'b', 'c'].map(name => ({ source: 'file', file: png(`${name}.png`) }));
        await settle();

        const held = optionsThumb(host, 'c.png');
        expect(['a.png', 'b.png', 'c.png'].map(src => lines(optionsThumb(host, src).caption))).toEqual([['1'], ['2'], ['3', 'Not sent']]);
        expect(held.tooltip.props.content).toBe(TWO);
        expect(notSent(host)).toHaveLength(1);
    });

    it('for a zone the model does not use', async () => {
        const { host, studio } = await mount(options(), 'imagine', imageServices(1));
        studio.referenceLimits = () => ({});
        studio.images = [png('only.png')];
        await settle();

        const held = optionsThumb(host, 'only.png');
        expect(lines(held.caption)).toEqual(['Reference', 'Not sent']);
        expect(held.tooltip.props.content).toBe(ABSENT);
        expect(notSent(host)[0].getAttribute('aria-label')).toBe(ABSENT);
    });

    it('goes back to one line once a model takes the reference', async () => {
        const { host, studio } = await mount(options(), 'imagine', imageServices(1));
        studio.images = [png('sent.png'), png('held.png')];
        await settle();
        expect(lines(optionsThumb(host, 'held.png').caption)).toHaveLength(2);

        studio.adapter.model.config.images.limit = 2;
        studio.images = [...studio.images];
        await settle();

        const held = optionsThumb(host, 'held.png');
        expect(lines(held.caption)).toEqual(['Reference']);
        expect(notSent(host)).toHaveLength(0);
        // No reason left on a thumbnail now sent.
        expect(held.cover).toBeNull();
        expect([...host.querySelectorAll('*')].filter(el => el.__x_tippy?.state.isEnabled)).toHaveLength(0);
        expect(held.frame.getAttribute('title')).toBe('Reference · held.png');
    });
});

describe('composer row, expanded: the thumbnail tooltip is the one box', () => {
    it('Video Studio, limit 2: caption, « Not sent », then why, from the whole chip', async () => {
        const { host, studio } = await mount(composer(), 'video', videoServices(2));
        studio.frameItems = ['a', 'b', 'c'].map(name => ({ source: 'file', file: png(`${name}.png`) }));
        studio.attachmentsExpanded = true;
        await settle();

        const chip = src => host.querySelector(`img[src="blob:${src}"]`).closest('button');
        const caption = src => chip(src).__x_tippy.props.content;

        // A sent chip's tooltip is its caption, one line; a held one adds the two lines under it.
        expect(caption('a.png')).toBe('Images · a.png');
        expect(caption('b.png')).toBe('Images · b.png');
        expect(caption('c.png')).toBe(`Images · c.png\nNot sent\n${TWO}`);

        // The tooltip covers the whole thumbnail, its grey included.
        const held = chip('c.png');
        expect(held.classList).toContain('size-full');
        expect(held.classList).toContain('opacity-50');
        expect(held.parentElement.classList).toContain('border-alert');
        expect(tooltipsOver(held.querySelector('img'), held.parentElement)).toEqual([caption('c.png')]);

        // No visible pill: « Not sent » stays for a screen reader only, with the reason, and no tooltip of its own.
        const marks = notSent(host);
        expect(marks).toHaveLength(1);
        expect(marks[0].classList).toContain('sr-only');
        expect(marks[0].getAttribute('role')).toBe('note');
        expect(marks[0].getAttribute('aria-label')).toBe(TWO);
        expect(marks[0].__x_tippy).toBeUndefined();
        expect(marks[0].parentElement).toBe(held.parentElement);
    });

    it('Image Studio, limit 1, and back to one line when the model takes it', async () => {
        const { host, studio } = await mount(composer(), 'imagine', imageServices(1));
        studio.images = [png('sent.png'), png('held.png')];
        studio.attachmentsExpanded = true;
        await settle();

        const tip = src => host.querySelector(`img[src="blob:${src}"]`).closest('button').__x_tippy.props.content;
        expect(tip('sent.png')).toBe('Reference · sent.png');
        expect(tip('held.png')).toBe(`Reference · held.png\nNot sent\n${ONE}`);

        studio.adapter.model.config.images.limit = 2;
        studio.images = [...studio.images];
        await settle();

        expect(tip('held.png')).toBe('Reference · held.png');
        expect(notSent(host)).toHaveLength(0);
    });
});

describe('composer pile, collapsed: a held chip gives its reason alone', () => {
    it('no text drawn, the reason on the chip, the pile\'s « Images » steps aside on it', async () => {
        const { host, studio } = await mount(composer(), 'imagine', imageServices(1));
        studio.images = [png('sent.png'), png('held.png')];
        await settle();

        const pile = host.querySelector('img[src="blob:held.png"]').closest('button');
        expect(pile.textContent).not.toContain('Not sent');
        expect(pile.__x_tippy.props.content).toBe('Images');

        const notes = [...pile.querySelectorAll('[role="note"]')];
        expect(notes).toHaveLength(1);
        const [note] = notes;
        expect(note.__x_tippy.props.content).toBe(ONE);
        expect(note.getAttribute('aria-label')).toBe(ONE);
        expect(note.parentElement.querySelector('img').getAttribute('src')).toBe('blob:held.png');
        expect(note.parentElement.classList).toContain('border-alert');

        const sentImg = host.querySelector('img[src="blob:sent.png"]');
        expect(tooltipsOver(sentImg, pile)).toEqual(['Images']);

        // The pointer on the held chip: one tooltip, the reason.
        note.dispatchEvent(new MouseEvent('mouseenter', { relatedTarget: sentImg }));
        expect(tooltipsOver(note, pile)).toEqual([ONE]);

        // Back on the rest of the pile: « Images » again, shown at once.
        note.dispatchEvent(new MouseEvent('mouseleave', { relatedTarget: sentImg }));
        expect(tooltipsOver(sentImg, pile)).toEqual(['Images']);
        expect(pile.__x_tippy.state.isShown || pile.__x_tippy.state.isVisible).toBe(true);
    });

    it('leaving the pile from the held chip does not pop « Images » back', async () => {
        const { host, studio } = await mount(composer(), 'imagine', imageServices(1));
        studio.images = [png('sent.png'), png('held.png')];
        await settle();

        const pile = host.querySelector('img[src="blob:held.png"]').closest('button');
        const note = pile.querySelector('[role="note"]');

        note.dispatchEvent(new MouseEvent('mouseenter', { relatedTarget: document.body }));
        expect(pile.__x_tippy.state.isEnabled).toBe(false);
        note.dispatchEvent(new MouseEvent('mouseleave', { relatedTarget: document.body }));

        expect(pile.__x_tippy.state.isEnabled).toBe(true);
        expect(pile.__x_tippy.state.isVisible).toBe(false);
    });

    it('a sent chip has no note and leaves « Images » alone', async () => {
        const { host, studio } = await mount(composer(), 'imagine', imageServices(2));
        studio.images = [png('a.png'), png('b.png')];
        await settle();

        const pile = host.querySelector('img[src="blob:a.png"]').closest('button');
        expect(pile.querySelectorAll('[role="note"]')).toHaveLength(0);
        expect(tooltipsOver(host.querySelector('img[src="blob:b.png"]'), pile)).toEqual(['Images']);
    });
});
