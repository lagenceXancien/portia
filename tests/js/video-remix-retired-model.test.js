import { readFileSync } from 'node:fs';
import { beforeEach, describe, expect, it, vi } from 'vitest';

// #238: Remix of a video made with Pika 2.2 or Veo 3.1 Lite, once both are out
// of the catalogue. Drives the real video studio's actionRemix().
vi.mock('alpinejs', () => ({ default: { data: vi.fn() } }));
vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: { get: vi.fn(), post: vi.fn(), delete: vi.fn() },
}));
const show = vi.fn();
vi.mock('../../resources/assets/js/base/toast.js', () => ({
    toast: { show: (...args) => show(...args), success: vi.fn(), error: vi.fn() },
}));
vi.mock('../../resources/assets/js/app/last-used.js', () => ({
    lastUsed: { getLastUsed: vi.fn(() => null), setLastUsed: vi.fn() },
}));
vi.mock('../../resources/assets/js/app/product-events.js', () => ({
    PRODUCT_EVENTS: {}, trackProductEvent: vi.fn(), trackGenerationOutcome: vi.fn(),
}));

import Alpine from 'alpinejs';
import { videoView } from '../../resources/assets/js/app/video.js';

const registry = JSON.parse(readFileSync(new URL('../../config/registry/base.json', import.meta.url), 'utf8'));
// The studio's adapters, built as the page builds them: one per video card.
const adapters = registry.directory.flatMap(service => service.models
    .filter(model => model.type === 'video')
    .map(model => ({ ...service, models: undefined, model: { ...model, granted: true } })));

function studio() {
    Alpine.data.mockClear();
    videoView();
    const [, factory] = Alpine.data.mock.calls.at(-1);
    const s = factory(null, [], null, { embedded: true });
    s.adapters = adapters;
    s.adapter = adapters.find(a => a.model.key === 'fal-ai/veo3.1/fast');
    s.workflow = 'all';
    s.$nextTick = callback => callback();
    s.$refs = {};
    s.reset = vi.fn();
    return s;
}

describe('Remix of a video made with a model fal.ai retired (#238)', () => {
    beforeEach(() => show.mockReset());

    it.each([
        ['fal-ai/pika/v2.2', 'Pika 2.2', false],
        ['fal-ai/veo3.1/lite', 'Veo 3.1 Lite', true],
    ])('%s: keeps the current model and says the old one is gone', (key, name, suggestsFast) => {
        const s = studio();
        const current = s.adapter;
        s.preview = { id: 'v1', model: key, params: { prompt: 'Un phare', duration: '5' }, input_files: [] };

        expect(() => s.actionRemix()).not.toThrow();

        expect(s.adapter).toBe(current);
        expect(s.form).toBe(true);
        expect(show).toHaveBeenCalledTimes(1);
        const notice = show.mock.calls[0][0];
        expect(notice).toContain(name);
        expect(notice).toContain('no longer available');
        // Independent of any saved catalogue: Veo 3.1 Fast is suggested for Lite, nothing for Pika.
        expect(notice.includes('suggested alternative')).toBe(suggestsFast);
        expect(notice.includes('Veo 3.1 (Fast) is the suggested alternative')).toBe(suggestsFast);
        expect(notice).toContain(s.adapterDisplayName());
    });

    it('a Veo 3.1 Fast video remixes on Veo 3.1 Fast without a notice', () => {
        const s = studio();
        s.adapter = adapters.find(a => a.model.key !== 'fal-ai/veo3.1/fast');
        s.preview = { id: 'v2', model: 'fal-ai/veo3.1/fast', params: { prompt: 'Un phare' }, input_files: [] };

        s.actionRemix();

        expect(s.adapter.model.key).toBe('fal-ai/veo3.1/fast');
        expect(show).not.toHaveBeenCalled();
    });
});
