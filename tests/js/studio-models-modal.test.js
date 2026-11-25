// @vitest-environment jsdom
import fs from 'node:fs';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

// The network and the toasts are the only stand-ins: the studio, its modal and Alpine are the real ones.
vi.mock('../../resources/assets/js/app/api.js', () => ({ default: { get: vi.fn(async () => ({ data: {} })), post: vi.fn() } }));
vi.mock('../../resources/assets/js/base/toast.js', () => ({ toast: { show: vi.fn(), error: vi.fn(), success: vi.fn() } }));

import Alpine from 'alpinejs';
import { videoView } from '../../resources/assets/js/app/video.js';
import { studioProjectStore } from '../../resources/assets/js/app/studio-project.js';

/*
 * The « Choose a model » window, Design V2 (25/11): the real window, rendered
 * by Twig, mounted on the real Video studio with the real video catalogue.
 */
const root = path.resolve(__dirname, '../..');

const render = context => String.raw`
require getcwd() . '/vendor/autoload.php';
$twig = new Twig\Environment(new Twig\Loader\FilesystemLoader(getcwd() . '/resources/views'), ['autoescape' => 'html']);
$twig->addFunction(new Twig\TwigFunction('__', fn($text) => $text));
$twig->addFunction(new Twig\TwigFunction('p__', fn($context, $text) => $text));
echo $twig->render('/snippets/studio-models-modal.twig', ['option' => ['billing' => ['usage_mode' => 'unpaced']]] + json_decode('${JSON.stringify(context)}', true));
`;

const registry = JSON.parse(fs.readFileSync(path.join(root, 'config/registry/base.json'), 'utf8'));
const services = registry.directory
    // What StudioModels sends: the plan's grant and the estimate; Kling 1.6 Pro is outside the plan.
    .map(service => ({
        ...service,
        models: (service.models || []).filter(model => model.type === 'video').map(model => ({
            ...model,
            granted: model.key !== 'fal-ai/kling-video/v1.6/pro',
            estimation: model.key === 'kling/v4' ? 12 : 0,
        })),
    }))
    .filter(service => service.models.length);

let memberHtml;
let ownerHtml;

/** The browser's storage, in memory: Node's own is off without a file. */
function useStorage(storage) {
    Object.defineProperty(window, 'localStorage', { value: storage, configurable: true, writable: true });
    Object.defineProperty(globalThis, 'localStorage', { value: storage, configurable: true, writable: true });
}

function memoryStorage() {
    const items = new Map();

    return {
        getItem: key => (items.has(key) ? items.get(key) : null),
        setItem: (key, value) => items.set(key, String(value)),
        removeItem: key => items.delete(key),
        clear: () => items.clear(),
    };
}

beforeEach(() => useStorage(memoryStorage()));

beforeAll(() => {
    memberHtml = execFileSync('php', ['-r', render({ workspace: { owner_id: 'owner' }, user: { id: 'member' } })], { cwd: root, encoding: 'utf8' });
    ownerHtml = execFileSync('php', ['-r', render({ workspace: { owner_id: 'owner' }, user: { id: 'owner' } })], { cwd: root, encoding: 'utf8' });
    window.Alpine = Alpine;
    // As app/index.js does: the studio reads the page's project when it sends.
    Alpine.store('studioProject', studioProjectStore());
    window.modal = { close: vi.fn(), open: vi.fn() };
    Element.prototype.scrollIntoView = vi.fn();
    videoView();
    Alpine.start();
});

afterEach(async () => {
    document.body.innerHTML = '';
    await Alpine.nextTick();
    vi.clearAllMocks();
});

async function mount(model = null, list = services, html = memberHtml) {
    window.__services = list;
    document.body.innerHTML = `<div x-data="video(${model ? `'${model}'` : 'null'}, window.__services, null, { embedded: true })">${html}</div>`;
    await Alpine.nextTick();
    await Alpine.nextTick();

    return {
        studio: Alpine.$data(document.body.firstElementChild),
        modal: document.querySelector('modal-element'),
        search: document.querySelector('modal-element input[type="search"]'),
    };
}

// The rows of the list, recommended cards aside.
const rowKeys = () => [...document.querySelectorAll('[data-model-all] [data-model-key]')].map(node => node.dataset.modelKey);
const row = key => document.querySelector(`[data-model-all] [data-model-key="${key}"]`);
const tags = key => [...row(key).querySelectorAll('[data-tag]')].map(node => node.textContent);

async function type(input, text) {
    input.value = text;
    input.dispatchEvent(new Event('input'));
    await Alpine.nextTick();
}

describe('the studios\' « Choose a model » window', () => {
    it('shows one row per family, the newest first, its other versions folded under it', async () => {
        const { studio } = await mount();
        studio.adapter = null;
        await Alpine.nextTick();

        // No maker to unfold: Kling 4.0 is there at once, Kling 3 behind « previous versions ».
        expect(document.querySelector('[data-model-group]')).toBeNull();
        expect(rowKeys()).toContain('kling/v4');
        expect(rowKeys()).not.toContain('fal-ai/kling-video/v3/pro');
        // Hailuo H3 is a variant of the same family as H3 Max: one row, not two.
        expect(rowKeys().filter(key => key.startsWith('minimax/h3'))).toHaveLength(1);
        expect(row('kling/v4').querySelector('[data-model-byline]').textContent).toMatch(/^Kuaishou · /);

        // Newest line first: nothing comes before a line released in October 2026.
        const released = key => services.flatMap(service => service.models).find(model => model.key === key).config.product.released;
        expect(released(rowKeys()[0]) >= released('kling/v4')).toBe(true);

        const previous = row('kling/v4').closest('[data-model-line]').querySelector('[data-model-previous]');
        expect(previous.textContent.trim()).toMatch(/^\d+ other versions$/);
        previous.click();
        await Alpine.nextTick();

        expect(rowKeys()).toContain('fal-ai/kling-video/v3/pro');
        // The opened versions are remembered for the next visit.
        expect(JSON.parse(window.localStorage.getItem('studio.models.open'))).toEqual([previous.closest('[data-model-line]').dataset.modelLine + '#previous']);
    });

    it('puts the models the administrator recommends first, three at most', async () => {
        await mount();
        const cards = [...document.querySelectorAll('[data-model-recommended] [data-model-key]')].map(node => node.dataset.modelKey);

        expect(cards.sort()).toEqual(['bytedance/seedance-2.5', 'fal-ai/veo3.1', 'kling/v4']);
    });

    it('says what a model takes in plain words, never « Refs »', async () => {
        const { search } = await mount();

        expect(document.querySelector('[data-model-all]').textContent).not.toMatch(/Refs|No refs/);
        // A start and an end image are not two references (Hailuo H3, folded under H3 Max).
        await type(search, 'hailuo');
        expect(tags('minimax/h3')).toContain('Start and end images');
        expect(tags('minimax/h3').join(' ')).not.toMatch(/Up to 2 images/);
        await type(search, '');
        // Seedance 2.5 makes the sound with the picture.
        expect(tags('bytedance/seedance-2.5')).toContain('Sound included');
        // Three facts at most per row.
        rowKeys().forEach(key => expect(tags(key).length).toBeLessThanOrEqual(3));
    });

    it('keeps a model outside the plan on its row, with a lock and no upgrade button', async () => {
        const { search } = await mount();
        await type(search, 'kling 1.6');

        const locked = row('fal-ai/kling-video/v1.6/pro');
        expect(locked.querySelector('[data-model-locked]')).not.toBeNull();
        expect(locked.textContent).not.toContain('Upgrade plan');
        expect(locked.querySelector('a[href="app/billing"]')).toBeNull();

        // The preview says why; a member is told who can change it.
        locked.dispatchEvent(new MouseEvent('mouseenter'));
        await Alpine.nextTick();
        const note = document.querySelector('[data-model-locked-note]');
        expect(note.textContent).toContain('The owner of the workspace can change the plan to add it.');
        expect(note.querySelector('a[href="app/billing"]')).toBeNull();
    });

    it('offers the plans to the owner of the workspace only', async () => {
        const { search } = await mount(null, services, ownerHtml);
        await type(search, 'kling 1.6');

        row('fal-ai/kling-video/v1.6/pro').dispatchEvent(new MouseEvent('mouseenter'));
        await Alpine.nextTick();

        expect(document.querySelector('[data-model-locked-note] a[href="app/billing"]')).not.toBeNull();
    });

    it('filters on what one wants to do, and hides the recommended while filtering', async () => {
        await mount();
        const sound = document.querySelector('[data-model-filter="sound"]');
        expect(sound).not.toBeNull();

        sound.click();
        await Alpine.nextTick();

        expect(document.querySelector('[data-model-recommended]')).toBeNull();
        expect(rowKeys().length).toBeGreaterThan(0);
        rowKeys().forEach(key => expect(tags(key)).toContain('Sound included'));
    });

    it('shows in the preview what the model accepts, its length and its cost', async () => {
        await mount();

        row('kling/v4').dispatchEvent(new MouseEvent('mouseenter'));
        await Alpine.nextTick();

        const panel = document.querySelector('[data-model-detail]');
        const card = services.flatMap(service => service.models).find(model => model.key === 'kling/v4');
        expect(panel.querySelector('h3').textContent).toBe('Kling 4.0');
        expect(panel.textContent).toContain(card.description);
        expect(panel.textContent).toContain('Up to 30 seconds');
        expect(panel.querySelector('[data-model-cost] x-credit').getAttribute('data-value')).toBe('12');
    });

    it('picks on Enter the first result of a search', async () => {
        const { studio, search } = await mount();

        await type(search, 'kling');
        expect(rowKeys()[0]).toBe('kling/v4');
        // The folded versions open too: the search found them.
        expect(rowKeys()).toContain('fal-ai/kling-video/v3/pro');

        search.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
        await Alpine.nextTick();

        expect(studio.adapter.model.key).toBe('kling/v4');
        expect(window.modal.close).toHaveBeenCalled();
    });

    it('neither submits nor picks on Enter with an empty search', async () => {
        const { studio, search } = await mount();
        const before = studio.adapter?.model?.key;
        const enter = new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true });

        search.dispatchEvent(enter);
        await Alpine.nextTick();

        // A browser submits the form on an Enter left alone, and the form's submit closes the modal.
        expect(enter.defaultPrevented).toBe(true);
        expect(studio.adapter?.model?.key).toBe(before);
        expect(window.modal.close).not.toHaveBeenCalled();
    });

    it('picks on Enter the first result the plan includes, past a locked one', async () => {
        const locked = services.map(service => ({
            ...service,
            models: service.models.map(model => (model.key === 'kling/v4' ? { ...model, granted: false } : model)),
        }));
        const { studio, search } = await mount(null, locked);

        await type(search, 'kling');
        const [first, second] = rowKeys();
        expect(first).toBe('kling/v4');

        search.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
        await Alpine.nextTick();

        expect(studio.adapter.model.key).toBe(second);
    });

    it('opens on the selected model\'s versions, scrolled to its row, without writing it down', async () => {
        const { studio, modal } = await mount();
        studio.selectModel('fal-ai/kling-video/v2.6/pro');
        await Alpine.nextTick();
        expect(rowKeys()).not.toContain('fal-ai/kling-video/v2.6/pro');

        modal.classList.add('open');
        await new Promise(resolve => setTimeout(resolve, 0));
        await Alpine.nextTick();
        await Alpine.nextTick();

        const selected = row('fal-ai/kling-video/v2.6/pro');
        expect(selected).not.toBeNull();
        expect(selected.scrollIntoView).toHaveBeenCalled();
        expect(window.localStorage.getItem('studio.models.open')).toBeNull();
    });

    it('still opens when the browser refuses its storage', async () => {
        const blocked = () => { throw new Error('blocked'); };
        useStorage({ getItem: blocked, setItem: blocked, removeItem: blocked });

        const { studio } = await mount();

        expect(rowKeys()).toContain('kling/v4');
        // Alpine would swallow a throw from the click: the toggle itself must not throw.
        expect(() => studio.togglePickerGroup('line:Kuaishou/Kling#previous')).not.toThrow();
        expect(studio.pickerOpen.has('line:Kuaishou/Kling#previous')).toBe(true);
    });
});
