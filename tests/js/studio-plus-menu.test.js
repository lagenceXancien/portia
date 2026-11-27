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
echo $twig->render('/snippets/media-library-picker-modal.twig', ['picker_upload' => true]);
echo '<!--music-->';
echo $twig->render('/snippets/studio-plus-menu.twig', ['project' => true, 'plan' => 'composer']);
`;

const registry = JSON.parse(fs.readFileSync(path.join(root, 'config/registry/base.json'), 'utf8'));
const services = registry.directory
    .map(service => ({
        ...service,
        models: (service.models || []).filter(model => model.type === 'video').map(model => ({ ...model, granted: true, estimation: 0 })),
    }))
    .filter(service => service.models.length);

let html;
let musicHtml;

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
    [html, musicHtml] = execFileSync('php', ['-r', render()], { cwd: root, encoding: 'utf8' }).split('<!--music-->');
    window.Alpine = Alpine;
    Alpine.store('studioProject', studioProjectStore());
    // A studio without zones, as the Music studio holds the bindings: no referenceSlots(), the templates mixin's
    // inputsMissing() but no inputCount() (seen in Chrome: the nudge threw a ReferenceError on Music).
    Alpine.data('bareStudio', () => ({ ...modelParamBindings(), inputsMissing: () => 0 }));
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
const shown = node => node !== null && node.style.display !== 'none';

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

    it('lists one « Add » row per zone the model takes, then « For this creation »', async () => {
        const { studio, plus } = await mount();
        plus.click();
        await Alpine.nextTick();

        const expected = studio.referenceSlots().filter(slot => slot.canAdd).map(slot => slot.key);
        expect(expected.length).toBeGreaterThan(0);
        expect([...document.querySelectorAll('[data-plus-add]')].map(node => node.dataset.plusAdd)).toEqual(expected);
        // A zone the library serves says so; one it cannot serve says the device.
        for (const action of studio.plusAddActions()) {
            const row = document.querySelector(`[data-plus-add="${action.key}"]`);
            expect(row.textContent).toContain(action.supportsLibrary ? 'From the library or your device' : 'From the device');
        }

        const headings = texts('[data-testid="studio-plus-menu"] li[role="presentation"]');
        expect(headings).toEqual(['Add', 'For this creation']);
        // Zones still take more: the « every zone is full » row stays hidden.
        expect(shown(document.querySelector('[data-testid="studio-plus-full"]').closest('li'))).toBe(false);
        const addHeading = document.querySelector('[data-testid="studio-plus-menu"] li[role="presentation"]');
        expect(shown(addHeading)).toBe(true);
        // « Add » comes before « For this creation » in the menu.
        const menuText = document.querySelector('[data-testid="studio-plus-menu"]').textContent;
        expect(menuText.indexOf('Add')).toBeLessThan(menuText.indexOf('For this creation'));
    });

    it('an « Add » row opens the picker window on its Library tab and closes the menu', async () => {
        const { studio, plus, menu } = await mount();
        plus.click();
        await Alpine.nextTick();

        const action = studio.plusAddActions().find(a => a.supportsLibrary);
        expect(action, 'the model has a zone the library serves').toBeTruthy();
        const input = document.getElementById(`reference-input-${action.slot.key}`);
        const click = vi.spyOn(input, 'click').mockImplementation(() => {});

        document.querySelector(`[data-plus-add="${action.key}"]`).click();
        await Alpine.nextTick();

        expect(window.modal.open).toHaveBeenCalledWith('reference-library');
        expect(click).not.toHaveBeenCalled();
        expect(studio.libraryPicker.slotKey).toBe(action.slot.key);
        expect(studio.libraryPicker.tab).toBe('library');
        expect(menu.hasAttribute('data-open')).toBe(false);

        // The tabs: Library selected, Upload beside it; the grid shows, the drop zone not yet.
        const tabs = document.querySelector('[data-testid="reference-picker-tabs"]');
        expect(tabs.querySelector('[data-testid="reference-picker-tab-library"]').getAttribute('aria-selected')).toBe('true');
        expect(tabs.querySelector('[data-testid="reference-picker-tab-upload"]').getAttribute('aria-selected')).toBe('false');
        expect(document.querySelector('[data-testid="reference-picker-drop"]')).toBeNull();
    });

    it('the Upload tab: a click opens the zone\'s file field and closes the window, a drop hands the files to the zone', async () => {
        const { studio, plus } = await mount();
        plus.click();
        await Alpine.nextTick();
        const action = studio.plusAddActions().find(a => a.supportsLibrary);
        document.querySelector(`[data-plus-add="${action.key}"]`).click();
        await Alpine.nextTick();

        document.querySelector('[data-testid="reference-picker-tab-upload"]').click();
        await Alpine.nextTick();
        expect(studio.libraryPicker.tab).toBe('upload');
        const drop = document.querySelector('[data-testid="reference-picker-drop"]');
        expect(drop).not.toBeNull();
        expect(document.querySelector('[data-testid="reference-picker-tab-upload"]').getAttribute('aria-selected')).toBe('true');

        const input = document.getElementById(`reference-input-${action.slot.key}`);
        const click = vi.spyOn(input, 'click').mockImplementation(() => {});
        drop.click();
        expect(window.modal.close).toHaveBeenCalledTimes(1);
        expect(click).toHaveBeenCalledTimes(1);

        // A drop lands in the zone itself, through the studio's own attachReferenceFiles().
        const before = studio.referenceItems().length;
        const file = new File(['x'], 'drop.png', { type: 'image/png' });
        const event = new Event('drop', { bubbles: true, cancelable: true });
        Object.defineProperty(event, 'dataTransfer', { value: { files: [file] } });
        drop.dispatchEvent(event);
        await Alpine.nextTick();
        const items = studio.referenceItems();
        expect(items.length).toBe(before + 1);
        expect(items.at(-1).item.name).toBe('drop.png');
        expect(items.at(-1).slot.key).toBe(action.slot.key);
        expect(window.modal.close).toHaveBeenCalledTimes(2);
    });

    it('a zone the library cannot serve goes straight to the device', async () => {
        const { studio } = await mount();
        const action = studio.plusAddActions()[0];
        const input = document.getElementById(`reference-input-${action.slot.key}`);
        const click = vi.spyOn(input, 'click').mockImplementation(() => {});

        studio.openReferencePicker({ ...action.slot, supportsLibrary: false });

        expect(click).toHaveBeenCalledTimes(1);
        expect(window.modal.open).not.toHaveBeenCalled();
    });

    it('reads the project back from the address when the bar mounts, as the folder chip did', async () => {
        const store = Alpine.store('studioProject');
        const fromAddress = vi.spyOn(store, 'fromAddress');

        await mount();

        expect(fromAddress).toHaveBeenCalledTimes(1);
        fromAddress.mockRestore();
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

    it('a studio without zones (Music) shows « For this creation » alone: no « Add » heading, no rows, no full-zones row', async () => {
        const warn = vi.spyOn(console, 'warn').mockImplementation(() => {});
        const error = vi.spyOn(console, 'error').mockImplementation(() => {});
        document.body.innerHTML = `<div x-data="bareStudio">${musicHtml}</div>`;
        await Alpine.nextTick();
        await Alpine.nextTick();
        const music = Alpine.$data(document.body.firstElementChild);

        // The nudge expression evaluates without a thrown reference (Music has no inputCount()).
        const logged = [...warn.mock.calls, ...error.mock.calls].map(call => call.map(String).join(' ')).join(' | ');
        expect(logged).not.toMatch(/inputCount|ReferenceError/);
        expect(document.querySelector('[data-testid="studio-plus-button"]').classList.contains('reference-nudge')).toBe(false);
        warn.mockRestore();
        error.mockRestore();

        expect(music.plusHasZones()).toBe(false);
        expect(music.plusAddActions()).toEqual([]);
        expect(music.plusZonesFull()).toBe(false);

        document.querySelector('[data-testid="studio-plus-button"]').click();
        await Alpine.nextTick();

        expect(document.querySelector('[data-testid="studio-plus-menu"]').hasAttribute('data-open')).toBe(true);
        expect(document.querySelectorAll('[data-plus-add]')).toHaveLength(0);
        const headings = [...document.querySelectorAll('[data-testid="studio-plus-menu"] li[role="presentation"]')];
        expect(headings.map(node => [node.textContent.trim(), shown(node)])).toEqual([['Add', false], ['For this creation', true]]);
        expect(shown(document.querySelector('[data-testid="studio-plus-full"]').closest('li'))).toBe(false);
        expect(document.querySelector('[data-testid="studio-plus-project"]')).not.toBeNull();
        expect(document.querySelector('[data-testid="studio-plus-style"]')).toBeNull();
    });

    it('every zone full: one row that opens the options window', async () => {
        const { studio, plus, row } = await mount();
        // Every zone filled through the studio's own state, up to its limit.
        const limits = studio.referenceLimits();
        const file = name => new File(['x'], name, { type: 'image/png' });
        const media = { ...studio.media };
        for (const slot of studio.referenceSlots()) {
            const limit = limits[slot.key] || 1;
            if (slot.key === 'frames') {
                studio.frameItems = Array.from({ length: limit }, (_, i) => ({ source: 'file', file: file(`frame-${i}.png`) }));
            } else {
                media[slot.key.replace(/^media:/, '')] = Array.from({ length: limit }, (_, i) => file(`ref-${i}.png`));
            }
        }
        studio.media = media;
        await Alpine.nextTick();
        expect(studio.referenceSlots().every(slot => !slot.canAdd)).toBe(true);

        plus.click();
        await Alpine.nextTick();
        // x-show settles its toggle on the next frame.
        await new Promise(resolve => setTimeout(resolve, 50));

        // The « + » opens its menu, not the options window itself.
        expect(document.querySelector('[data-testid="studio-plus-menu"]').hasAttribute('data-open')).toBe(true);
        expect(window.modal.open).not.toHaveBeenCalled();
        expect(studio.plusZonesFull()).toBe(true);
        expect(document.querySelectorAll('[data-plus-add]')).toHaveLength(0);
        expect(shown(row('studio-plus-full').closest('li'))).toBe(true);

        row('studio-plus-full').click();
        expect(window.modal.open).toHaveBeenCalledTimes(1);
        expect(window.modal.open).toHaveBeenCalledWith('options');
    });
});
