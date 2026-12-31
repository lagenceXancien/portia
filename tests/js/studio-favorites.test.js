// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';

// #451: the member's own star on a creation, in the real Image and Video studios.
vi.mock('alpinejs', () => ({ default: { data: vi.fn() } }));

vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: {
        get: vi.fn(() => Promise.resolve({ json: () => Promise.resolve({ data: [] }) })),
        post: vi.fn(),
        put: vi.fn(),
        delete: vi.fn(),
    },
}));
vi.mock('../../resources/assets/js/base/toast.js', () => ({
    toast: { show: vi.fn(), success: vi.fn(), error: vi.fn() },
}));
vi.mock('../../resources/assets/js/app/last-used.js', () => ({
    lastUsed: { getLastUsed: vi.fn(() => null), setLastUsed: vi.fn() },
}));

import Alpine from 'alpinejs';
import api from '../../resources/assets/js/app/api.js';
import { toast } from '../../resources/assets/js/base/toast.js';
import { videoView } from '../../resources/assets/js/app/video.js';
import { imagineView } from '../../resources/assets/js/app/imagine.js';

function studio(register, kind, object) {
    Alpine.data.mockClear();
    register();
    const [, factory] = Alpine.data.mock.calls.at(-1);
    const instance = factory(null, [], null);
    instance.$nextTick = callback => callback();
    instance.$itemState = { inFlight: state => state === 2 };
    instance.creationsKind = kind;
    instance.paging = { creations: { cursor: null, more: true } };
    instance.creations = [
        { id: 'a', object, state: 3, is_favorite: false },
        { id: 'b', object, state: 3, is_favorite: true },
        { id: 'c', object, state: 3, is_favorite: false },
    ];
    // The open one and its Recents row are copies of the feed's row, as in the page.
    instance.preview = { id: 'a', object, state: 3, is_favorite: false };
    const recentsRow = { id: 'a', object, state: 3, is_favorite: false };
    instance.$store = { recents: { find: id => (id === 'a' ? recentsRow : null) } };
    instance.recentsRow = recentsRow;

    return instance;
}

const failing = () => Promise.reject(new Error('offline'));
const ok = () => Promise.resolve({ json: () => Promise.resolve({}) });

describe.each([
    ['image studio', imagineView, 'images', 'image'],
    ['video studio', videoView, 'videos', 'video'],
])('%s: the favorite star', (_name, register, kind, object) => {
    beforeEach(() => {
        vi.clearAllMocks();
        window.history.replaceState({}, '', '/app/');
    });

    it('stars on every copy at once, and asks the server for this member\'s star', async () => {
        const s = studio(register, kind, object);
        api.put.mockImplementation(ok);

        const pending = s.toggleFavorite(s.creations[0]);

        expect(s.creations[0].is_favorite).toBe(true);
        expect(s.preview.is_favorite).toBe(true);
        expect(s.recentsRow.is_favorite).toBe(true);
        await pending;
        expect(api.put).toHaveBeenCalledTimes(1);
        expect(api.put.mock.calls[0][0]).toBe(`/library/${kind}/a/favorite`);
        expect(toast.error).not.toHaveBeenCalled();
        expect(s.creations[0].is_favorite).toBe(true);
    });

    it('unstars with a DELETE', async () => {
        const s = studio(register, kind, object);
        api.delete.mockImplementation(ok);

        await s.toggleFavorite(s.creations[1]);

        expect(api.delete.mock.calls[0][0]).toBe(`/library/${kind}/b/favorite`);
        expect(s.creations[1].is_favorite).toBe(false);
    });

    it('puts the star back, with a notice, when the save fails', async () => {
        const s = studio(register, kind, object);
        api.put.mockImplementation(failing);

        await s.toggleFavorite(s.creations[0]);

        expect(s.creations[0].is_favorite).toBe(false);
        expect(s.preview.is_favorite).toBe(false);
        expect(s.recentsRow.is_favorite).toBe(false);
        expect(toast.error).toHaveBeenCalledTimes(1);
    });

    it('puts an unstar back too', async () => {
        const s = studio(register, kind, object);
        api.delete.mockImplementation(failing);

        await s.toggleFavorite(s.creations[1]);

        expect(s.creations[1].is_favorite).toBe(true);
        expect(toast.error).toHaveBeenCalledTimes(1);
    });

    it('sends one request when clicked twice before the answer', async () => {
        const s = studio(register, kind, object);
        let release;
        api.put.mockImplementation(() => new Promise(resolve => { release = () => resolve({}); }));

        const first = s.toggleFavorite(s.creations[0]);
        s.toggleFavorite(s.creations[0]);
        release();
        await first;

        expect(api.put).toHaveBeenCalledTimes(1);
        expect(api.delete).not.toHaveBeenCalled();
        expect(s.creations[0].is_favorite).toBe(true);
    });

    it('asks the feed for the starred ones only when the filter is on', async () => {
        const s = studio(register, kind, object);
        s.activeTab = 'creations';
        s.creationsQuery = '';

        s.setCreationsFavoritesOnly(true);
        await Promise.resolve();

        expect(s.creationsFavoritesOnly).toBe(true);
        const [path, params] = api.get.mock.calls.at(-1);
        expect(path).toBe(`/library/${kind}`);
        expect(params.favorite).toBe(1);

        s.setCreationsFavoritesOnly(false);
        await Promise.resolve();
        expect(api.get.mock.calls.at(-1)[1].favorite).toBeUndefined();
    });

    it('drops an unstarred creation from the starred-only feed, and brings it back if the save fails', async () => {
        const s = studio(register, kind, object);
        s.creationsFavoritesOnly = true;
        api.delete.mockImplementationOnce(failing);

        const pending = s.toggleFavorite(s.creations[1]);
        expect(s.creations.map(row => row.id)).toEqual(['a', 'c']);
        await pending;

        expect(s.creations.map(row => row.id)).toEqual(['a', 'b', 'c']);
        expect(s.creations[1].is_favorite).toBe(true);

        api.delete.mockImplementationOnce(ok);
        await s.toggleFavorite(s.creations[1]);
        expect(s.creations.map(row => row.id)).toEqual(['a', 'c']);
    });

    it('keeps the open creation in the starred-only feed until the feed is shown again', async () => {
        const s = studio(register, kind, object);
        s.creationsFavoritesOnly = true;
        s.creationsLoaded = true;
        s.creations = s.creations.map(row => ({ ...row, is_favorite: true }));
        s.preview = { ...s.creations[1] };
        s.activeTab = null;
        api.delete.mockImplementationOnce(ok);

        await s.toggleFavorite(s.preview);
        expect(s.creations.map(row => row.id)).toEqual(['a', 'b', 'c']);
        expect(s.creationStepAvailable(1)).toBe(true);

        s.dropUnstarred();
        expect(s.creations.map(row => row.id)).toEqual(['a', 'c']);
    });

    it('shows a new generation: the filter goes off, nobody starred it yet', () => {
        const s = studio(register, kind, object);
        s.creationsFavoritesOnly = true;
        s.activeTab = 'creations';
        s.followCreations = vi.fn();

        s.showGenerated({ id: 'new', object, state: 2 });

        expect(s.creationsFavoritesOnly).toBe(false);
        expect(s.creations[0].id).toBe('new');
        expect(api.get.mock.calls.at(-1)[1].favorite).toBeUndefined();
    });
});

describe('what can be starred', () => {
    it('is an image or a video, not a composition or an empty row', () => {
        const s = studio(imagineView, 'images', 'image');

        expect(s.canFavorite({ id: 'x', object: 'image' })).toBe(true);
        expect(s.canFavorite({ id: 'x', object: 'video' })).toBe(true);
        expect(s.canFavorite({ id: 'x', object: 'composition' })).toBe(false);
        expect(s.canFavorite({ object: 'image' })).toBe(false);
        expect(s.canFavorite(null)).toBe(false);
    });
});
