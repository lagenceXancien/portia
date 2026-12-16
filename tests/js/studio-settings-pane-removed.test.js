// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

vi.mock('../../resources/assets/js/app/api', () => ({ default: { get: vi.fn(() => new Promise(() => {})) } }));
vi.mock('../../resources/assets/js/base/toast.js', () => ({ toast: { show: vi.fn(), error: vi.fn() } }));

// vitest's jsdom leaves no localStorage global: the one the page code reads, in memory.
const memory = new Map();
vi.stubGlobal('localStorage', {
    getItem: key => (memory.has(key) ? memory.get(key) : null),
    setItem: (key, value) => memory.set(key, String(value)),
    removeItem: key => memory.delete(key),
    clear: () => memory.clear(),
});

const { toolTemplates } = await import('../../resources/assets/js/app/templates.js');
const { quickModelParams } = await import('../../resources/assets/js/app/model-params.js');

/**
 * #439: the Réglages pane of the Studios is gone, and with it the workshop
 * mode that reopened it on every visit. Every setting is reached from the
 * prompt bar: the chips show the essential pickers, « More options » the rest.
 */

// jsdom swaps the global URL class, which node:fs does not accept: resolve a plain path.
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const source = file => fs.readFileSync(path.join(root, file), 'utf8');
const quickKeysOf = file => JSON.parse(source(file).match(/quickKeys: (\[[^\]]+\])/)[1].replaceAll("'", '"'));
const registry = JSON.parse(source('config/registry/base.json'));
const modelParams = key => registry.directory.flatMap(d => d.models || []).find(m => m.key === key).config.params;

/** The mixin as a studio holds it, Alpine's magics stubbed. */
function studio() {
    return {
        ...toolTemplates,
        activeTab: null,
        preview: null,
        $watch: vi.fn(),
        $nextTick: fn => fn(),
        $store: { studioProject: { id: null } },
        watchTabScroll: vi.fn(),
        loadTab: vi.fn(() => Promise.resolve()),
        followCreations: vi.fn(),
        stopFollowingCreations: vi.fn(),
    };
}

describe('a browser that still remembers the workshop mode', () => {
    beforeEach(() => {
        localStorage.setItem('studio.atelier', '1');
        window.sidebar = { open: vi.fn(), close: vi.fn(), isOpen: () => false, hasPane: () => false };
        window.history.replaceState({}, '', '/app/imagine');
    });

    afterEach(() => {
        localStorage.clear();
        delete window.sidebar;
    });

    it('opens the plain studio: no Créations tab forced, no pane asked for', async () => {
        const s = studio();

        s.initTemplates({ presetType: 'image', itemType: 'images' });
        // Nothing deferred either.
        await new Promise(resolve => setTimeout(resolve));

        expect(s.activeTab).toBeNull();
        expect(window.sidebar.open).not.toHaveBeenCalled();
        expect('atelier' in s).toBe(false);
        expect(typeof s.toggleAtelier).toBe('undefined');
    });

    it('still honours ?tab= from a link', () => {
        window.history.replaceState({}, '', '/app/imagine?tab=creations');
        const s = studio();

        s.initTemplates({ presetType: 'image', itemType: 'images' });

        expect(s.activeTab).toBe('creations');
        expect(window.sidebar.open).not.toHaveBeenCalled();
    });
});

describe('a right panel remembered as « settings »', () => {
    afterEach(() => {
        localStorage.clear();
        delete document.documentElement.dataset.sidebar;
        document.body.innerHTML = '';
        vi.resetModules();
    });

    it('does not open on a page that has no such pane any more', async () => {
        // What layouts/base.twig does before paint, from the same key.
        localStorage.setItem('sidebar:' + location.pathname.split('/').filter(Boolean).slice(0, 2).join('/'), 'settings');
        document.documentElement.dataset.sidebar = 'true';
        document.body.innerHTML = '<aside id="sidebar"><div data-pane="details"></div></aside>';

        const { default: sidebar } = await import('../../resources/assets/js/base/sidebar.js');

        expect(document.documentElement.dataset.sidebar).toBeUndefined();
        expect(sidebar.key).toBeNull();
        expect(sidebar.isOpen()).toBe(false);
        // The preference itself survives for the pages that still have the pane (the timeline).
        expect(localStorage.getItem('sidebar:' + location.pathname.split('/').filter(Boolean).slice(0, 2).join('/'))).toBe('settings');
    });

    it('still opens the pane a page does have', async () => {
        localStorage.setItem('sidebar:' + location.pathname.split('/').filter(Boolean).slice(0, 2).join('/'), 'details');
        document.documentElement.dataset.sidebar = 'true';
        document.body.innerHTML = '<aside id="sidebar"><div data-pane="details"></div></aside>';

        const { default: sidebar } = await import('../../resources/assets/js/base/sidebar.js');

        expect(sidebar.key).toBe('details');
        expect(sidebar.isOpen('details')).toBe(true);
    });
});

describe('the essential pickers of the bar, on real models of the registry', () => {
    const videoKeys = quickKeysOf('resources/assets/js/app/video.js');
    const imageKeys = quickKeysOf('resources/assets/js/app/imagine.js');

    it('Video: resolution, format and duration, in that order', () => {
        expect(quickModelParams(modelParams('bytedance/seedance-2.5'), videoKeys).map(f => f.key))
            .toEqual(['resolution', 'aspect_ratio', 'duration']);
        expect(quickModelParams(modelParams('kling/v4'), videoKeys).map(f => f.key))
            .toEqual(['resolution', 'aspect_ratio', 'duration']);
    });

    it('Video: a duration with more than 12 choices still gets its picker', () => {
        const duration = modelParams('bytedance/seedance-2.5').find(f => f.key === 'duration');

        expect(duration.options.length).toBeGreaterThan(12);
        expect(quickModelParams([duration], videoKeys).map(f => f.key)).toEqual(['duration']);
    });

    it('Image: the count of images does not take one of the three places', () => {
        expect(quickModelParams(modelParams('openai/gpt-image-2'), imageKeys).map(f => f.key))
            .toEqual(['num_images', 'size', 'quality']);

        // Count, format, resolution and quality all offered: four chips, not three.
        const fields = [
            { key: 'num_images', type: 'integer', min: 1, max: 4 },
            { key: 'aspect_ratio', options: [{ value: '1:1' }, { value: '16:9' }] },
            { key: 'resolution', options: [{ value: '1K' }, { value: '2K' }] },
            { key: 'quality', options: [{ value: 'low' }, { value: 'high' }] },
            { key: 'style_preset', options: [{ value: 'a' }, { value: 'b' }] },
        ];

        expect(quickModelParams(fields, imageKeys).map(f => f.key))
            .toEqual(['num_images', 'aspect_ratio', 'resolution', 'quality']);
    });

    it('Image: nor do the other names a model gives that count', () => {
        for (const count of ['num_results', 'num_samples']) {
            const fields = [
                { key: count, type: 'integer', min: 1, max: 4 },
                { key: 'size', options: [{ value: 'a' }, { value: 'b' }] },
                { key: 'aspect_ratio', options: [{ value: '1:1' }, { value: '16:9' }] },
                { key: 'quality', options: [{ value: 'low' }, { value: 'high' }] },
            ];

            expect(quickModelParams(fields, imageKeys).map(f => f.key), count)
                .toEqual([count, 'size', 'aspect_ratio', 'quality']);
        }
    });

    it('keeps three settings at most, in the studio order', () => {
        const fields = ['size', 'aspect_ratio', 'resolution', 'quality', 'background'].map(key => (
            { key, options: [{ value: 'a' }, { value: 'b' }] }
        ));

        expect(quickModelParams(fields, imageKeys).map(f => f.key)).toEqual(['size', 'aspect_ratio', 'resolution']);
        expect(quickModelParams(fields, imageKeys, 2).map(f => f.key)).toEqual(['size', 'aspect_ratio']);
    });
});
