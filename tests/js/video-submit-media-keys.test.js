import { readFileSync } from 'node:fs';
import { describe, expect, it, vi } from 'vitest';

// #723: POST /ai/videos refuses text on a media input of the model's card (`<key>` or `media_<key>`):
// only files go there, as `media_<key>[]` uploads. The Studio must never send text on one, whatever
// settings it holds: this submits the real studio for every real video card and reads the body.
vi.mock('alpinejs', () => ({ default: { data: vi.fn(), store: vi.fn(() => null) } }));
vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: { get: vi.fn(), post: vi.fn(() => Promise.resolve({})), delete: vi.fn() },
}));
vi.mock('../../resources/assets/js/base/toast.js', () => ({
    toast: { show: vi.fn(), success: vi.fn(), error: vi.fn() },
}));
vi.mock('../../resources/assets/js/app/last-used.js', () => ({
    lastUsed: { getLastUsed: vi.fn(() => null), setLastUsed: vi.fn() },
}));

import Alpine from 'alpinejs';
import { videoView } from '../../resources/assets/js/app/video.js';

const registry = JSON.parse(readFileSync(new URL('../../config/registry/base.json', import.meta.url), 'utf8'));
const cards = registry.directory.flatMap(service => service.models).filter(card => card.type === 'video');

function studioFor(card) {
    Alpine.data.mockClear();
    videoView();

    const [, factory] = Alpine.data.mock.calls.at(-1);
    const studio = factory(null, [], null);
    studio.adapter = { model: { key: card.key, name: card.key, granted: true, config: card.config } };
    studio.adapters = [studio.adapter];
    studio.$nextTick = callback => callback?.();

    return studio;
}

// What one submit() posts: [field name, value] pairs, plus the card's media input keys.
function posted(studio) {
    let body = null;
    studio.postBatch = vi.fn((url, form) => {
        body = form;
        return new Promise(() => {});
    });
    studio.prompt = 'a shot';
    studio.submit(null);

    return body ? [...body.entries()] : [];
}

function textOnAMediaInput(card, entries) {
    const keys = (card.config?.media_inputs || []).map(input => input.key || input.field);
    const names = keys.flatMap(key => [key, `media_${key}`]);

    return entries
        .filter(([name, value]) => names.includes(name.replace(/\[\]$/, '')) && typeof value === 'string')
        .map(([name]) => `${card.key}: ${name}`);
}

describe('The Studio never posts text on a media input of the model', () => {
    it('reads the real cards', () => {
        expect(cards.length).toBeGreaterThan(50);
    });

    it('with every setting of the card set to its default and a library source video', () => {
        const found = [];
        let submitted = 0;

        for (const card of cards) {
            const studio = studioFor(card);
            studio.selectModel(card.key);
            for (const field of [...(card.config?.params || []), ...(card.config?.json_params || [])]) {
                if (field.default !== undefined && field.default !== null) {
                    studio.params[field.key] = field.default;
                }
            }
            studio.sourceVideo = { id: 'library-video', url: 'https://cdn.test/library.mp4', origin: 'library' };

            const entries = posted(studio);
            submitted += entries.length > 0 ? 1 : 0;
            found.push(...textOnAMediaInput(card, entries));
        }

        expect(submitted).toBeGreaterThan(50);
        expect(found).toEqual([]);
    });

    it('after the user came from a model with a setting of the same name (Wan 3.0 `audio`)', () => {
        const wan = cards.find(card => card.key === 'alibaba/wan-3.0');
        expect(wan.config.params.some(field => field.key === 'audio')).toBe(true);

        const found = [];
        for (const card of cards.filter(item => (item.config?.media_inputs || []).some(input => input.key === 'audio'))) {
            const studio = studioFor(wan);
            studio.selectModel(wan.key);
            studio.params.audio = true;

            studio.adapter = { model: { key: card.key, name: card.key, granted: true, config: card.config } };
            studio.adapters = [studio.adapter];
            studio.selectModel(card.key);

            const entries = posted(studio);
            expect(entries.length, card.key).toBeGreaterThan(0);
            found.push(...textOnAMediaInput(card, entries));
        }

        expect(found).toEqual([]);
    });
});
