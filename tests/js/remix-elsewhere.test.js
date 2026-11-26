// @vitest-environment jsdom
// templates.js reaches the generation notice (#482), which loads Alpine and the toast element: both need a DOM.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

// Recette 02/11, A3: a video opened from a studio's Creations landed in the
// Image studio.
vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: { get: vi.fn(), post: vi.fn(), delete: vi.fn() },
}));

import { toolTemplates } from '../../resources/assets/js/app/templates.js';

beforeEach(() => {
    vi.clearAllMocks();
    vi.stubGlobal('window', {
        location: { href: 'https://portia.test/app/composer/track-1' },
        history: { pushState: vi.fn() },
    });
});

afterEach(() => vi.unstubAllGlobals());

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
