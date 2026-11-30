import { describe, expect, it, vi } from 'vitest';

let registered = null;
const apiGet = vi.fn();

vi.mock('alpinejs', () => ({ default: { data: (name, factory) => { registered = { name, factory }; } } }));
vi.mock('../../resources/assets/js/app/api', () => ({ default: { get: apiGet } }));
vi.mock('../../resources/assets/js/base/toast', () => ({ toast: {} }));
vi.mock('../../resources/assets/js/base/translate', () => ({ __: (s) => s, p__: (c, s) => s }));

const { connectorLists, shelvesOf, composioCatalogueView, MIN_SEARCH } = await import('../../resources/assets/js/app/composio-catalogue.js');

const apps = [
    { slug: 'gmail', label: 'Gmail', connected: true, category: 'Mail' },
    { slug: 'slack', label: 'Slack', connected: false, category: 'Chat' },
    { slug: 'notion', label: 'Notion', connected: false, description: 'Pages et bases' },
];

describe('the apps page lists', () => {
    it('keeps connected apps in Yours and lists them last in Browse', () => {
        const lists = connectorLists(apps, '');

        expect(lists.mine.map(e => e.app.slug)).toEqual(['gmail']);
        expect(lists.browse.map(e => e.app.slug)).toEqual(['slack', 'notion', 'gmail']);
        expect(lists.browse.at(-1).done).toBe(true);
    });

    it('narrows both lists with one search, description included', () => {
        expect(connectorLists(apps, 'bases').browse.map(e => e.app.slug)).toEqual(['notion']);
        expect(connectorLists(apps, 'GMA').mine.map(e => e.app.slug)).toEqual(['gmail']);
        expect(connectorLists(apps, 'nothing').browse).toEqual([]);
    });
});

describe('the browse shelves', () => {
    it('groups apps by category in the catalogue order, unknown categories after, none last', () => {
        const entries = [
            { slug: 'drive', label: 'Google Drive', category: 'file management & storage' },
            { slug: 'notion', label: 'Notion', category: 'Notes' },
            { slug: 'gmail', label: 'Gmail', category: 'Email' },
            { slug: 'loose', label: 'Loose' },
            { slug: 'outlook', label: 'Outlook', category: 'email' },
        ].map(app => ({ key: app.slug, app }));

        const shelves = shelvesOf(entries);

        expect(shelves.map(s => s.label)).toEqual(['Email', 'Files and storage', 'Notes', 'Others']);
        expect(shelves[0].items.map(e => e.app.slug)).toEqual(['gmail', 'outlook']);
    });
});

describe('open-all remote catalogue', () => {
    it('loads shelves and live searches via /account/composio/catalogue when openAll is active', async () => {
        apiGet.mockReset();
        composioCatalogueView();
        expect(registered?.name).toBe('composioCatalogue');

        const vm = registered.factory(apps, {}, { openAll: true });
        expect(vm.openAll).toBe(true);
        expect(vm.isConnected('gmail')).toBe(true);
        expect(vm.isConnected('notion')).toBe(false);
        expect(MIN_SEARCH).toBe(3);

        apiGet.mockResolvedValueOnce({
            data: {
                items: [{ slug: 'hubspot', label: 'HubSpot', connected: false, writes: true }],
                next_cursor: 'c2',
                total: 40,
            },
        });
        await vm.loadShelf(vm.remoteShelves[0]);
        expect(apiGet).toHaveBeenCalledWith('/account/composio/catalogue?q=&category=', { errorHandler: false });
        expect(vm.remoteShelves[0].items.map(item => item.slug)).toEqual(['hubspot']);
        expect(vm.hasMoreRemote(vm.remoteShelves[0])).toBe(true);

        apiGet.mockResolvedValueOnce({
            data: {
                items: [{ slug: 'linear', label: 'Linear', connected: false, writes: true }],
                next_cursor: null,
                total: 1,
            },
        });
        vm.q = 'lin';
        await vm.searchRemote();
        expect(apiGet).toHaveBeenLastCalledWith('/account/composio/catalogue?q=lin', { errorHandler: false });
        expect(vm.remoteResults.map(item => item.slug)).toEqual(['linear']);
        expect(vm.remoteTotal).toBe(1);
    });
});
