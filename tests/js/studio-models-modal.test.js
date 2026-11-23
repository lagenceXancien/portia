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
 * C3 (02/11): the real « models » modal, rendered by Twig, mounted on the
 * real Video studio with the real video catalogue.
 */
const root = path.resolve(__dirname, '../..');

const render = String.raw`
require getcwd() . '/vendor/autoload.php';
$twig = new Twig\Environment(new Twig\Loader\FilesystemLoader(getcwd() . '/resources/views'), ['autoescape' => 'html']);
$twig->addFunction(new Twig\TwigFunction('__', fn($text) => $text));
$twig->addFunction(new Twig\TwigFunction('p__', fn($context, $text) => $text));
echo $twig->render('/snippets/studio-models-modal.twig', ['option' => ['billing' => ['usage_mode' => 'unpaced']]]);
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

let modalHtml;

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
    modalHtml = execFileSync('php', ['-r', render], { cwd: root, encoding: 'utf8' });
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

async function mount(model = null, list = services) {
    window.__services = list;
    document.body.innerHTML = `<div x-data="video(${model ? `'${model}'` : 'null'}, window.__services, null, { embedded: true })">${modalHtml}</div>`;
    await Alpine.nextTick();
    await Alpine.nextTick();

    return {
        studio: Alpine.$data(document.body.firstElementChild),
        modal: document.querySelector('modal-element'),
        search: document.querySelector('modal-element input[type="text"]'),
    };
}

const groupLabels = () => [...document.querySelectorAll('[data-model-group] > button > span:first-of-type')].map(node => node.textContent);
const rowKeys = () => [...document.querySelectorAll('[data-model-key]')].map(node => node.dataset.modelKey);

async function type(input, text) {
    input.value = text;
    input.dispatchEvent(new Event('input'));
    await Alpine.nextTick();
}

describe('the studios\' models modal', () => {
    it('opens on closed makers, one row each once opened, Kling 4.0 first', async () => {
        const { studio } = await mount();
        // Nothing remembered, nothing selected in Kuaishou: every maker is closed.
        studio.adapter = null;
        await Alpine.nextTick();

        expect(groupLabels()).toContain('Kuaishou');
        expect(rowKeys()).toEqual([]);

        [...document.querySelectorAll('[data-model-group]')].find(node => node.dataset.modelGroup === 'brand:Kuaishou').querySelector('button').click();
        await Alpine.nextTick();

        // The Create tool: Kling 4.0 Edit, a video-to-video model, is not among its models.
        expect(rowKeys()[0]).toBe('kling/v4');
        expect(rowKeys()).not.toContain('fal-ai/kling-video/v3/pro');
        expect(document.querySelector('[data-model-previous]').textContent.trim()).toMatch(/^Previous versions \(\d+\)$/);
        // The opened maker is remembered for the next visit.
        expect(JSON.parse(window.localStorage.getItem('studio.models.open'))).toEqual(['brand:Kuaishou']);
    });

    it('shows a row\'s references, its cost and the upgrade it needs', async () => {
        await mount();
        await type(document.querySelector('modal-element input[type="text"]'), 'kling');

        const row = document.querySelector('[data-model-key="kling/v4"]');
        const chips = [...row.querySelectorAll('[data-chip]')].map(node => node.dataset.chip);

        expect(row.querySelector('[data-model-name]').textContent).toBe('Kling 4.0');
        // Create offers its frames and its reference images, but both leave as
        // `image_urls`, which takes 10: the most it receives, not 20. The 5
        // reference videos belong to the Reference tool.
        expect(chips).toEqual(['refs', 'kinds', 'cost']);
        expect(row.querySelector('[data-chip="refs"]').textContent).toBe('Refs 10');
        expect(row.querySelector('[data-chip="kinds"]').textContent).toBe('Image');
        expect(row.querySelector('[data-chip="cost"] x-credit').getAttribute('data-value')).toBe('12');
        expect(row.textContent).not.toContain('Upgrade plan');

        const locked = document.querySelector('[data-model-key="fal-ai/kling-video/v1.6/pro"]');
        expect(locked.textContent).toContain('Upgrade plan');
        expect(locked.querySelector('a[href="app/billing"]')).not.toBeNull();
        expect(locked.querySelector('a[href="app/models/?model=fal-ai/kling-video/v1.6/pro"]')).not.toBeNull();
    });

    it('counts the most references a model receives in one generation, under each tool', async () => {
        const { studio, search } = await mount();
        const refs = key => document.querySelector(`[data-model-key="${key}"] [data-chip="refs"]`)?.textContent;
        const kinds = key => document.querySelector(`[data-model-key="${key}"] [data-chip="kinds"]`)?.textContent;

        await type(search, 'kling');
        // Frames only: a start and an end image.
        expect(refs('fal-ai/kling-video/v3/4k')).toBe('Refs 2');

        await type(search, 'marey');
        expect(refs('moonvalley/marey/t2v')).toBe('No refs');
        expect(kinds('moonvalley/marey/t2v')).toBeUndefined();

        studio.selectWorkflow('video.reference');
        await Alpine.nextTick();
        await type(search, 'kling');

        // 10 images on `image_urls` and 5 videos on `video_urls`.
        expect(refs('kling/v4')).toBe('Refs 15');
        expect(kinds('kling/v4')).toBe('Image · Video');
        // Kling O3 too: frames and reference images on one field of 4.
        expect(refs('fal-ai/kling-video/o3/pro')).toBe('Refs 4');
        // Kling O1 here keeps one zone, its 7 references: its frames are for Create.
        expect(refs('fal-ai/kling-video/o1/image-to-video')).toBe('Refs 7');

        studio.selectWorkflow('video.edit');
        await Alpine.nextTick();
        await type(search, 'kling');
        // Edit: the video to edit and its 4 reference images.
        expect(refs('fal-ai/kling-video/o1/image-to-video')).toBe('Refs 5');

        studio.selectWorkflow('all');
        await Alpine.nextTick();
        await type(search, 'kling');
        // « All » shows every zone of Kling O1, but its tools never send them
        // together: 2 frames, 7 references or a video and 4 images, so 7.
        expect(refs('fal-ai/kling-video/o1/image-to-video')).toBe('Refs 7');
        expect(refs('kling/v4')).toBe('Refs 15');
    });

    it('opens only the makers a search finds, and Enter picks the first result', async () => {
        const { studio, search } = await mount();

        await type(search, 'kling');
        expect(groupLabels()).toEqual(['Kuaishou']);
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

    it('opens on the selected model\'s group, scrolled to its row', async () => {
        const { studio, modal } = await mount();
        studio.selectModel('fal-ai/kling-video/v2.6/pro');
        await Alpine.nextTick();
        expect(rowKeys()).not.toContain('fal-ai/kling-video/v2.6/pro');

        modal.classList.add('open');
        await new Promise(resolve => setTimeout(resolve, 0));
        await Alpine.nextTick();
        await Alpine.nextTick();

        const row = document.querySelector('[data-model-key="fal-ai/kling-video/v2.6/pro"]');
        expect(row).not.toBeNull();
        expect(row.scrollIntoView).toHaveBeenCalled();
        // Opened for this visit, not written down as the user's choice.
        expect(window.localStorage.getItem('studio.models.open')).toBeNull();
    });

    it('still opens when the browser refuses its storage', async () => {
        const blocked = () => { throw new Error('blocked'); };
        useStorage({ getItem: blocked, setItem: blocked, removeItem: blocked });

        const { studio } = await mount();
        document.querySelector('[data-model-group="brand:Kuaishou"] > button').click();
        await Alpine.nextTick();

        expect(rowKeys()[0]).toBe('kling/v4');
        // Alpine would swallow a throw from the click: the toggle itself must not throw.
        expect(() => studio.togglePickerGroup('brand:Google')).not.toThrow();
        expect(studio.pickerOpen.has('brand:Google')).toBe(true);
    });

    it('opens the makers the user left open last time', async () => {
        window.localStorage.setItem('studio.models.open', JSON.stringify(['brand:Kuaishou']));

        const { studio } = await mount();
        studio.adapter = null;
        await Alpine.nextTick();

        expect(rowKeys()[0]).toBe('kling/v4');
        expect(document.querySelector('[data-model-group="brand:Kuaishou"] > button').getAttribute('aria-expanded')).toBe('true');
    });

    it('remembers what the user toggles, not the selected model\'s group it opened itself', async () => {
        const { studio, modal } = await mount();
        studio.selectModel('fal-ai/kling-video/v2.6/pro');
        modal.classList.add('open');
        await new Promise(resolve => setTimeout(resolve, 0));
        await Alpine.nextTick();
        expect(document.querySelector('[data-model-key="fal-ai/kling-video/v2.6/pro"]')).not.toBeNull();

        document.querySelector('[data-model-group="brand:Google"] > button').click();
        await Alpine.nextTick();

        expect(JSON.parse(window.localStorage.getItem('studio.models.open'))).toEqual(['brand:Google']);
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

    it('describes the row under the pointer, on hover and in the side panel', async () => {
        await mount();
        await type(document.querySelector('modal-element input[type="text"]'), 'kling');

        const row = document.querySelector('[data-model-key="fal-ai/kling-video/v3/pro"]');
        const card = services.flatMap(service => service.models).find(model => model.key === 'fal-ai/kling-video/v3/pro');
        expect(row.querySelector('button').getAttribute('title')).toBe(card.description);

        row.dispatchEvent(new MouseEvent('mouseenter'));
        await Alpine.nextTick();

        const panel = document.querySelector('[data-model-detail]');
        expect(panel.querySelector('h3').textContent).toBe(row.querySelector('[data-model-name]').textContent);
        expect(panel.textContent).toContain(card.description);
    });
});
