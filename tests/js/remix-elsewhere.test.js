import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

// Recette 02/11, A3: Remix in Music changed model in silence, and a video
// opened from a studio's Creations landed in the Image studio.
vi.mock('alpinejs', () => ({ default: { data: vi.fn() } }));
vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: { get: vi.fn(), post: vi.fn(), delete: vi.fn() },
}));
vi.mock('../../resources/assets/js/base/toast.js', () => ({
    toast: { show: vi.fn(), success: vi.fn(), error: vi.fn() },
}));
vi.mock('../../resources/assets/js/app/last-used.js', () => ({
    lastUsed: { getLastUsed: vi.fn(() => null), setLastUsed: vi.fn() },
}));

import Alpine from 'alpinejs';
import { toast } from '../../resources/assets/js/base/toast.js';
import { composerView } from '../../resources/assets/js/app/composer.js';
import { toolTemplates } from '../../resources/assets/js/app/templates.js';

beforeEach(() => {
    vi.clearAllMocks();
    vi.stubGlobal('window', {
        location: { href: 'https://portia.test/app/composer/track-1' },
        history: { pushState: vi.fn() },
    });
});

afterEach(() => vi.unstubAllGlobals());

function composer(adapters) {
    Alpine.data.mockClear();
    composerView();

    const [, factory] = Alpine.data.mock.calls.at(-1);
    const studio = factory(null, [], null, { embedded: true });
    studio.workflow = 'all';
    studio.adapters = adapters;
    studio.adapter = adapters[0];
    studio.$nextTick = callback => callback();
    studio.$refs = {};

    return studio;
}

const music = (key, extra = {}) => ({ model: { key, name: key, granted: true, config: {}, ...extra } });

describe('Remix in Music', () => {
    it('says the model of the track is gone, and which one it moves to', () => {
        const studio = composer([music('music/now')]);
        studio.preview = { id: 'track-1', model: 'music/gone', params: { prompt: 'a waltz', duration: 30 } };

        studio.actionRemix();

        expect(toast.show).toHaveBeenCalledTimes(1);
        const [message] = toast.show.mock.calls[0];
        expect(message).toContain('music/gone');
        expect(message).toContain('music/now');
        expect(studio.prompt).toBe('a waltz');
        expect(studio.params.duration).toBe(30);
    });

    it('says a retired model is retired', () => {
        const studio = composer([music('music/now'), music('music/old', { attributes: { deprecated: true } })]);
        studio.preview = { id: 'track-1', model: 'music/old', params: { prompt: 'a waltz' } };

        studio.actionRemix();

        expect(studio.adapter.model.key).toBe('music/old');
        expect(toast.show).toHaveBeenCalledTimes(1);
        expect(toast.show.mock.calls[0][0]).toContain('retired');
    });

    it('says nothing when the model is still there', () => {
        const studio = composer([music('music/now')]);
        studio.preview = { id: 'track-1', model: 'music/now', params: { prompt: 'a waltz' } };

        studio.actionRemix();

        expect(toast.show).not.toHaveBeenCalled();
    });
});

describe('a creation of another kind opens in its own studio', () => {
    function shelf(itemType) {
        const studio = { ...toolTemplates, _itemType: itemType, select: vi.fn() };
        window.location = 'unchanged';

        return studio;
    }

    it.each([
        ['images', { id: 'v-1', object: 'video' }, 'app/video/v-1'],
        ['videos', { id: 'i-1', object: 'image' }, 'app/imagine/i-1'],
        ['images', { id: 'c-1', object: 'composition' }, 'app/composer/c-1'],
        ['compositions', { id: 'v-2', object: 'video' }, 'app/video/v-2'],
    ])('from %s, %o goes to %s', (itemType, item, target) => {
        const studio = shelf(itemType);

        studio.openCreation(item);

        expect(window.location).toBe(target);
        expect(studio.select).not.toHaveBeenCalled();
    });

    it('one of its own kind opens here', () => {
        const studio = shelf('videos');
        const item = { id: 'v-1', object: 'video' };

        studio.openCreation(item);

        expect(studio.select).toHaveBeenCalledWith(item);
        expect(window.location).toBe('unchanged');
    });
});
