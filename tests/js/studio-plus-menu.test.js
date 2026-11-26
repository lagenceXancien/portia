// @vitest-environment jsdom
import fs from 'node:fs';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

// The network and the toasts are the only stand-ins: the studio, its « + » and Alpine are the real ones.
vi.mock('../../resources/assets/js/app/api.js', () => ({ default: {
    // The styles endpoint answers enabled and empty; everything else, nothing.
    get: vi.fn(async url => ({ data: {}, json: async () => (url === '/styles' ? { enabled: true, system: [], mine: [], workspace: [] } : {}) })),
    post: vi.fn(),
} }));
vi.mock('../../resources/assets/js/base/toast.js', () => ({ toast: { show: vi.fn(), error: vi.fn(), success: vi.fn() } }));

import Alpine from 'alpinejs';
import { videoView } from '../../resources/assets/js/app/video.js';
import { modelParamBindings } from '../../resources/assets/js/app/model-params.js';
import { studioProjectStore } from '../../resources/assets/js/app/studio-project.js';

/*
 * #648: the bar's « + » is one menu in two sections, after the Chat's « + »:
 * « Add » (the reference zones) and « For this creation » (project, project
 * style, style). Rendered by Twig, mounted on the real Video studio with the
 * real catalogue.
 */
const root = path.resolve(__dirname, '../..');

const render = () => String.raw`
require getcwd() . '/vendor/autoload.php';
$twig = new Twig\Environment(new Twig\Loader\FilesystemLoader(getcwd() . '/resources/views'), ['autoescape' => 'html']);
$twig->addFunction(new Twig\TwigFunction('__', fn($text) => $text));
$twig->addFunction(new Twig\TwigFunction('p__', fn($context, $text) => $text));
echo $twig->render('/snippets/studio-plus-menu.twig', ['project' => true, 'styles' => true, 'plan' => 'video']);
echo $twig->render('/snippets/composer-attachments.twig', []);
`;

const registry = JSON.parse(fs.readFileSync(path.join(root, 'config/registry/base.json'), 'utf8'));
const services = registry.directory
    .map(service => ({
        ...service,
        models: (service.models || []).filter(model => model.type === 'video').map(model => ({ ...model, granted: true, estimation: 0 })),
    }))
    .filter(service => service.models.length);

let html;

function useStorage() {
    const items = new Map();
    const storage = {
        getItem: key => (items.has(key) ? items.get(key) : null),
        setItem: (key, value) => items.set(key, String(value)),
        removeItem: key => items.delete(key),
        clear: () => items.clear(),
    };
    Object.defineProperty(window, 'localStorage', { value: storage, configurable: true, writable: true });
    Object.defineProperty(globalThis, 'localStorage', { value: storage, configurable: true, writable: true });
}

beforeEach(() => useStorage());

beforeAll(() => {
    html = execFileSync('php', ['-r', render()], { cwd: root, encoding: 'utf8' });
    window.Alpine = Alpine;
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
    const project = Alpine.store('studioProject');
    project.id = null; project.name = ''; project.path = ''; project.style = null; project.withStyle = false;
});

async function mount(model = 'bytedance/seedance-2.5') {
    window.__services = services;
    document.body.innerHTML = `<div x-data="video('${model}', window.__services, null, { embedded: true })">${html}</div>`;
    await Alpine.nextTick();
    await Alpine.nextTick();

    const studio = Alpine.$data(document.body.firstElementChild);

    return {
        studio,
        plus: document.querySelector('[data-testid="studio-plus-button"]'),
        menu: document.querySelector('[data-testid="studio-plus-menu"]'),
        row: id => document.querySelector(`[data-testid="${id}"]`),
    };
}

const texts = selector => [...document.querySelectorAll(selector)].map(node => node.textContent.replace(/\s+/g, ' ').trim());

describe('the bar\'s « + »', () => {
    it('always opens its menu, never the file dialog straight away, even for one zone', async () => {
        const { studio, plus, menu } = await mount();
        const click = vi.spyOn(HTMLInputElement.prototype, 'click').mockImplementation(() => {});

        expect(studio.referenceSlots().length).toBeGreaterThan(0);
        expect(menu.hasAttribute('data-open')).toBe(false);

        plus.click();
        await Alpine.nextTick();

        expect(menu.hasAttribute('data-open')).toBe(true);
        expect(plus.getAttribute('aria-expanded')).toBe('true');
        expect(click).not.toHaveBeenCalled();
        expect(window.modal.open).not.toHaveBeenCalled();
        click.mockRestore();
    });

    it('lists « Add » rows for each zone and source the model takes, then « For this creation »', async () => {
        const { studio, plus } = await mount();
        plus.click();
        await Alpine.nextTick();

        const expected = studio.referenceActions().map(action => action.key);
        expect(expected.length).toBeGreaterThan(0);
        expect([...document.querySelectorAll('[data-plus-add]')].map(node => node.dataset.plusAdd)).toEqual(expected);

        const headings = texts('[data-testid="studio-plus-menu"] li[role="presentation"]');
        expect(headings).toEqual(['Add', 'For this creation']);
        // « Add » comes before « For this creation » in the menu.
        const menuText = document.querySelector('[data-testid="studio-plus-menu"]').textContent;
        expect(menuText.indexOf('Add')).toBeLessThan(menuText.indexOf('For this creation'));
    });

    it('an « Add » row from the device opens that zone\'s file field and closes the menu', async () => {
        const { studio, plus, menu } = await mount();
        plus.click();
        await Alpine.nextTick();

        const action = studio.referenceActions().find(a => a.source === 'file');
        const input = document.getElementById(`reference-input-${action.slot.key}`);
        const click = vi.spyOn(input, 'click').mockImplementation(() => {});

        document.querySelector(`[data-plus-add="${action.key}"]`).click();
        await Alpine.nextTick();

        expect(click).toHaveBeenCalledTimes(1);
        expect(menu.hasAttribute('data-open')).toBe(false);
    });

    it('the Project row says where the creation goes, opens the project window, and lets go of it', async () => {
        const { plus, row } = await mount();
        const store = Alpine.store('studioProject');
        const open = vi.spyOn(store, 'open').mockImplementation(() => {});
        plus.click();
        await Alpine.nextTick();

        expect(row('studio-plus-project').textContent).toContain('No project');
        expect(row('studio-plus-project-clear')).toBeNull();

        row('studio-plus-project').click();
        expect(open).toHaveBeenCalledTimes(1);

        store.id = 'p1'; store.name = 'Mango'; store.path = 'Clients/Mango';
        await Alpine.nextTick();
        expect(row('studio-plus-project').textContent).toContain('Clients/Mango');

        row('studio-plus-project-clear').click();
        await Alpine.nextTick();
        expect(store.id).toBeNull();
        expect(row('studio-plus-project').textContent).toContain('No project');
        open.mockRestore();
    });

    it('the Project style row appears once the project has a style and toggles it', async () => {
        const { plus, row } = await mount();
        const store = Alpine.store('studioProject');
        plus.click();
        await Alpine.nextTick();
        expect(row('studio-plus-project-style')).toBeNull();

        store.id = 'p1'; store.name = 'Mango'; store.style = { colors: ['#000'] };
        await Alpine.nextTick();
        const toggle = row('studio-plus-project-style');
        expect(toggle).not.toBeNull();
        expect(toggle.textContent).toContain('Colours and tone of « Mango »');
        expect(toggle.getAttribute('aria-checked')).toBe('false');

        toggle.click();
        await Alpine.nextTick();
        expect(store.withStyle).toBe(true);
        expect(row('studio-plus-project-style').getAttribute('aria-checked')).toBe('true');
    });

    it('the Style row names the style in play, opens the styles window, and clears it', async () => {
        const { studio, plus, row } = await mount();
        plus.click();
        await Alpine.nextTick();
        // The row fetches the styles when it shows: the stand-in answers enabled.
        await new Promise(resolve => setTimeout(resolve, 0));
        await Alpine.nextTick();

        expect(studio.stylesEnabled()).toBe(true);
        expect(row('studio-plus-style').textContent).toContain('None');
        expect(row('studio-plus-style-clear')).toBeNull();

        row('studio-plus-style').click();
        expect(window.modal.open).toHaveBeenCalledWith('styles');

        studio.applyStyle({ id: 's1', title: 'Argentique' });
        await Alpine.nextTick();
        expect(row('studio-plus-style').textContent).toContain('#Argentique');

        row('studio-plus-style-clear').click();
        await Alpine.nextTick();
        expect(studio.style).toBeNull();
    });

    it('a studio without zones (Music) gets no « Add » rows and no full-zones row', () => {
        const music = { ...modelParamBindings() };

        expect(music.plusHasZones()).toBe(false);
        expect(music.plusAddActions()).toEqual([]);
        expect(music.plusZonesFull()).toBe(false);
    });

    it('every zone full: one row that opens the options window', async () => {
        const { studio, plus, row } = await mount();
        // Every slot refuses more.
        const slots = studio.referenceSlots().map(slot => ({ ...slot, canAdd: false }));
        studio.referenceSlots = () => slots;
        plus.click();
        await Alpine.nextTick();

        expect(studio.plusZonesFull()).toBe(true);
        expect(document.querySelectorAll('[data-plus-add]')).toHaveLength(0);
        row('studio-plus-full').click();
        expect(window.modal.open).toHaveBeenCalledWith('options');
    });
});
