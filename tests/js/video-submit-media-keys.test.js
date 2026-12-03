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

const everyInputKey = new Set(cards.flatMap(card => (card.config?.media_inputs || []).map(input => input.key || input.field)));

// The Studio posts settings and `media_<key>[]` files, nothing else: no text under a media input of the card
// (`<key>`, `media_<key>`), none under `media_` at all, and none under a bare name that is another card's input
// key unless it is a setting of this one. The server refuses less (a plain value there is ignored): what
// "looks like a file" is its rule, tested in VideoApiSourceVideoTest, and is not copied here.
function textOnAMediaInput(card, entries) {
    const keys = (card.config?.media_inputs || []).map(input => input.key || input.field);
    const names = keys.flatMap(key => [key, `media_${key}`]);
    const settings = [...(card.config?.params || []), ...(card.config?.json_params || [])].map(field => field.key);

    return entries
        .filter(([name, value]) => {
            const bare = name.replace(/\[\]$/, '');

            return typeof value === 'string' && (
                names.includes(bare)
                || bare.startsWith('media_')
                || (everyInputKey.has(bare) && !settings.includes(bare))
            );
        })
        .map(([name]) => `${card.key}: ${name}`);
}

// A file posted anywhere but `media_<key>[]` of an input of the current card, or more of them than the input takes
// (a source video or voice aimed at it counts for one): VideoApi refuses both, they would be dropped.
function misplacedFiles(card, entries, sourceTakes = {}) {
    const inputs = Object.fromEntries((card.config?.media_inputs || []).map(input => [input.key || input.field, input]));
    const count = {};
    const found = [];

    for (const [name, value] of entries) {
        if (typeof value === 'string') {
            continue;
        }

        const key = name.match(/^media_(.+)\[\]$/)?.[1];
        if (!key || !inputs[key]) {
            found.push(`${card.key}: a file under "${name}"`);
            continue;
        }

        count[key] = (count[key] || 0) + 1;
    }

    for (const [key, files] of Object.entries(count)) {
        const limit = inputs[key].limit || 1;
        if (files + (sourceTakes[key] || 0) > limit) {
            found.push(`${card.key}: ${files} files in media_${key}[], it takes ${limit}`);
        }
    }

    return found;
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
            found.push(...misplacedFiles(card, entries, studio.sourceVideoInUse() ? { [studio.sourceVideoTarget().replace(/^media:/, '')]: 1 } : {}));
        }

        expect(submitted).toBeGreaterThan(50);
        expect(found).toEqual([]);
    });

    // Switching model resets the settings (reset() empties what the new model has no default for), so none is
    // carried over: this is about the files, which the studio keeps in their zones for another model (recette 02/11).
    it('with files left in every zone of every model, carried over to another one', () => {
        const everyKey = [...everyInputKey];
        const found = [];
        let files = 0;

        for (const card of cards) {
            const studio = studioFor(cards[0]);
            studio.selectModel(cards[0].key);
            studio.media = Object.fromEntries(everyKey.map(key => [key, Array.from({ length: 12 }, (_, i) => new File(['x'], `${key}-${i}.mp4`, { type: 'video/mp4' }))]));
            studio.sourceVideo = { id: 'library-video', url: 'https://cdn.test/library.mp4', origin: 'library' };

            studio.adapter = { model: { key: card.key, name: card.key, granted: true, config: card.config } };
            studio.adapters = [studio.adapter];
            studio.selectModel(card.key);

            const entries = posted(studio);
            files += entries.filter(([, value]) => typeof value !== 'string').length;
            found.push(...textOnAMediaInput(card, entries));
            found.push(...misplacedFiles(card, entries, studio.sourceVideoInUse() ? { [studio.sourceVideoTarget().replace(/^media:/, '')]: 1 } : {}));
        }

        expect(files).toBeGreaterThan(50);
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
