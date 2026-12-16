import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { describe, expect, it, vi } from 'vitest';

vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: { get: vi.fn(), post: vi.fn(), delete: vi.fn() },
}));
vi.mock('../../resources/assets/js/base/toast.js', () => ({
    toast: { show: vi.fn(), success: vi.fn(), error: vi.fn() },
}));

import { describeModelParam, modelParamBindings } from '../../resources/assets/js/app/model-params.js';

// The real registry the studio is built from, not a copy.
const registry = JSON.parse(readFileSync(fileURLToPath(new URL('../../config/registry/base.json', import.meta.url)), 'utf8'));

function model(key) {
    let found = null;
    const walk = (node) => {
        if (found || !node || typeof node !== 'object') return;
        if (node.key === key && node.type && node.name) { found = node; return; }
        Object.values(node).forEach(walk);
    };
    walk(registry);
    return found;
}

function param(modelKey, paramKey) {
    let found = null;
    const walk = (node) => {
        if (found || !node || typeof node !== 'object') return;
        if (node.key === paramKey && 'placeholder' in node) { found = node; return; }
        Object.values(node).forEach(walk);
    };
    walk(model(modelKey));
    return found;
}

function studio() {
    return { ...modelParamBindings(), params: {} };
}

/** R-C7 (#256): what the Video studio really sends for Kling O3's advanced options. */
describe('Kling O3 in the Video studio', () => {
    it.each(['fal-ai/kling-video/o3/standard', 'fal-ai/kling-video/o3/pro'])('%s: « Add an item » builds an element fal accepts', (key) => {
        const field = param(key, 'elements');
        expect(describeModelParam(field).control).toBe('elements');

        const s = studio();
        s.addJsonItem(field);

        expect(s.params.elements).toEqual([{ frontal_image_url: '', reference_image_urls: [] }]);
    });
});
