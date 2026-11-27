// @vitest-environment jsdom
import fs from 'node:fs';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

// The network and the toasts are the only stand-ins: the studio, its chips, its panel and Alpine are the real ones.
vi.mock('../../resources/assets/js/app/api.js', () => ({ default: {
    get: vi.fn(async url => ({ data: {}, json: async () => (url === '/styles' ? { enabled: true, system: [], mine: [], workspace: [] } : {}) })),
    post: vi.fn(),
} }));
vi.mock('../../resources/assets/js/base/toast.js', () => ({ toast: { show: vi.fn(), error: vi.fn(), success: vi.fn() } }));

import Alpine from 'alpinejs';
import { videoView } from '../../resources/assets/js/app/video.js';
import { studioProjectStore } from '../../resources/assets/js/app/studio-project.js';

/*
 * #652: on a Studio page the pickers are one summary chip (« 16:9 · 1K · 1× »)
 * and a panel anchored on the bar. Rendered by Twig, mounted on the real
 * Video studio with the real catalogue.
 */
const root = path.resolve(__dirname, '../..');

const render = () => String.raw`
require getcwd() . '/vendor/autoload.php';
$twig = new Twig\Environment(new Twig\Loader\FilesystemLoader(getcwd() . '/resources/views'), ['autoescape' => 'html']);
$twig->addFunction(new Twig\TwigFunction('__', fn($text) => $text));
$twig->addFunction(new Twig\TwigFunction('p__', fn($context, $text) => $text));
echo $twig->render('/snippets/composer-chips.twig', ['tool' => false, 'chips_inline' => true, 'settings_panel' => true, 'references' => true, 'cinema' => false]);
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
});

async function mount(model = 'bytedance/seedance-2.5') {
    window.__services = services;
    document.body.innerHTML = `<div x-data="video('${model}', window.__services, null, { embedded: true })"><div class="flex">${html}</div></div>`;
    await Alpine.nextTick();
    await Alpine.nextTick();

    return {
        studio: Alpine.$data(document.body.firstElementChild),
        chip: document.querySelector('[data-testid="studio-settings-chip"]'),
        panel: document.querySelector('[data-testid="studio-settings-panel"]'),
    };
}

const parts = () => [...document.querySelectorAll('[data-settings-part]')].map(node => [node.dataset.settingsPart, node.textContent.trim()]);
const empty = () => document.querySelector('[data-settings-empty]');
const settle = () => new Promise(resolve => setTimeout(resolve, 60));

describe('the bar\'s settings chip and panel', () => {
    it('replaces the pickers: plain text reading « Options » while nothing is chosen, no picker chip, no « More options »', async () => {
        const { studio, chip } = await mount();

        expect(chip).not.toBeNull();
        expect(document.querySelector('[data-testid="studio-more-options"]')).toBeNull();
        expect(document.querySelectorAll('button[aria-label="Number of times"]')).toHaveLength(0);
        // The anchored popover, named for assistive tech; the zones inside it.
        expect(document.querySelector('[data-testid="studio-settings-panel"]').hasAttribute('x-anchored')).toBe(true);
        expect(document.querySelector('[data-testid="studio-settings-panel"]').classList.contains('menu')).toBe(true);
        expect(document.querySelector('[data-testid="studio-settings-panel"]').getAttribute('role')).toBe('dialog');
        expect(document.querySelector('[data-testid="studio-settings-panel"]').getAttribute('aria-label')).toBe('Options');
        expect(chip.getAttribute('aria-haspopup')).toBe('dialog');
        expect(chip.getAttribute('aria-label')).toBe('Options');
        // Plain text, as a chat composer shows its options: no frame, no icon.
        expect(chip.className).not.toMatch(/border/);
        expect(chip.querySelector('.ti-adjustments-horizontal')).toBeNull();
        expect(document.querySelector('[data-testid="studio-settings-panel"] [x-for="slot in referenceSlots()"]')).not.toBeNull();
        const names = studio.quickParamsList.map(f => f.key);
        expect(names).toEqual(['resolution', 'aspect_ratio', 'duration']);
        // Nothing chosen, the count at one: no value, the word « Options ».
        expect(parts()).toEqual([]);
        expect(empty().style.display).not.toBe('none');
        expect(empty().textContent.trim()).toBe('Options');
    });

    it('reads the chosen values in short, and flags a setting chosen beyond them', async () => {
        const { studio, chip } = await mount();

        studio.pickParamOption(studio.quickParamsList.find(f => f.key === 'aspect_ratio'), '16:9');
        studio.batchTimes = 4;
        await Alpine.nextTick();

        // The chosen values only, in the pickers' order, then the count; « Options » leaves.
        expect(parts()).toEqual([['aspect_ratio', '16:9'], ['batch', '4×']]);
        await settle();
        expect(empty().style.display).toBe('none');
        expect(chip.getAttribute('aria-label')).toBe('Options · 16:9 · 4×');
        expect(document.querySelector('[data-testid="studio-settings-dot"]')).toBeNull();

        // A setting the chip does not show (generate_audio): the dot.
        studio.params.generate_audio = true;
        await Alpine.nextTick();
        expect(studio.settingsBeyondSummary()).toBe(true);
        expect(document.querySelector('[data-testid="studio-settings-dot"]')).not.toBeNull();

        // Back to the original; the cinema on, alone, lights it too.
        studio.params.generate_audio = studio.original.generate_audio;
        await Alpine.nextTick();
        expect(document.querySelector('[data-testid="studio-settings-dot"]')).toBeNull();
        studio.cinema.on = true;
        await Alpine.nextTick();
        expect(studio.settingsBeyondSummary()).toBe(true);
        expect(document.querySelector('[data-testid="studio-settings-dot"]')).not.toBeNull();
        studio.cinema.on = false;
    });

    it('opens the panel with every picker, a choice there shows in the chip, Escape closes it', async () => {
        const { studio, chip, panel } = await mount();

        expect(panel.hasAttribute('data-open')).toBe(false);
        chip.click();
        await Alpine.nextTick();
        expect(panel.hasAttribute('data-open')).toBe(true);
        expect(chip.getAttribute('aria-expanded')).toBe('true');

        // The pickers, as the window drew them: one row of buttons per field, the count of runs, no model row.
        const labels = [...panel.querySelectorAll('label > span:nth-child(2)')].map(node => node.textContent.trim());
        for (const field of studio.quickParamsList) {
            expect(labels).toContain(studio.paramName(field));
        }
        expect(panel.textContent).toContain('Number of times');
        expect(panel.querySelector('[x-text="adapterDisplayName()"]')).toBeNull();

        const option = [...panel.querySelectorAll('button')].find(node => node.textContent.trim() === '1080p');
        expect(option, 'a resolution button in the panel').toBeTruthy();
        option.click();
        await Alpine.nextTick();
        expect(studio.params.resolution).toBe('1080p');
        expect(parts().find(p => p[0] === 'resolution')).toEqual(['resolution', '1080p']);

        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        await Alpine.nextTick();
        expect(panel.hasAttribute('data-open')).toBe(false);

        // The cross closes it too.
        chip.click();
        await Alpine.nextTick();
        expect(panel.hasAttribute('data-open')).toBe(true);
        document.querySelector('[data-testid="studio-settings-close"]').click();
        await Alpine.nextTick();
        expect(panel.hasAttribute('data-open')).toBe(false);
    });

    it('stays whatever template is chosen, and a template that needs images opens it', async () => {
        const { studio, chip, panel } = await mount();

        studio.selectedTemplate = { id: 't1', title: 'Mini moi', inputs: { min: 1 } };
        await Alpine.nextTick();
        expect(document.querySelector('[data-testid="studio-settings-chip"]'), 'the chip stays with a template').not.toBeNull();
        expect(document.querySelector('[data-testid="studio-settings-panel"]')).not.toBeNull();

        // A template that needs a photo and has none: the panel opens, not a window the page no longer has.
        studio.inputsRequired = () => true;
        studio.inputCount = () => 0;
        studio.promptForInputs();
        await Alpine.nextTick();
        expect(panel.hasAttribute('data-open')).toBe(true);
        expect(window.modal.open).not.toHaveBeenCalledWith('options');
        expect(chip.getAttribute('aria-expanded')).toBe('true');
    });

    it('moves the focus into the panel and back to the chip, and leaves Escape to a window in front', async () => {
        const { studio, chip, panel } = await mount();

        chip.click();
        await Alpine.nextTick();
        await settle();
        expect(panel.hasAttribute('data-open')).toBe(true);
        expect(document.activeElement).toBe(document.querySelector('[data-testid="studio-settings-close"]'));

        // A window in front (the library picker) takes Escape: the panel stays.
        const modal = document.createElement('modal-element');
        modal.className = 'open';
        document.body.appendChild(modal);
        studio.settingsPanelEscape();
        await Alpine.nextTick();
        expect(panel.hasAttribute('data-open')).toBe(true);

        modal.remove();
        studio.settingsPanelEscape();
        await Alpine.nextTick();
        await settle();
        expect(panel.hasAttribute('data-open')).toBe(false);
        expect(document.activeElement).toBe(chip);
    });

    it('stays open while a window it opened is in front, closes on any other click outside', async () => {
        const { studio, panel } = await mount();
        studio.openStudioSettings();
        await Alpine.nextTick();
        await settle();
        expect(panel.hasAttribute('data-open')).toBe(true);

        // jsdom lays nothing out, so Alpine's `.outside` never fires here: the handler it calls is exercised
        // with the events it would receive. A click inside a window (the library picker) the panel opened: it stays.
        const modal = document.createElement('modal-element');
        modal.innerHTML = '<button type="button" id="in-modal">pick</button>';
        document.body.appendChild(modal);
        studio.settingsPanelOutside({ target: document.getElementById('in-modal') });
        await Alpine.nextTick();
        expect(panel.hasAttribute('data-open')).toBe(true);

        // A click anywhere else: it closes.
        studio.settingsPanelOutside({ target: document.body });
        await Alpine.nextTick();
        expect(panel.hasAttribute('data-open')).toBe(false);
    });
});
