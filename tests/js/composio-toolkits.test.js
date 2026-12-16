import { describe, expect, it, vi } from 'vitest';

let registered = null;

vi.mock('alpinejs', () => ({ default: { data: (name, factory) => { registered = { name, factory }; } } }));
vi.mock('../../resources/assets/js/admin/api.js', () => ({ default: { get: vi.fn().mockResolvedValue({ data: { data: [] } }) } }));
vi.mock('../../resources/assets/js/base/translate.js', () => ({ p__: (context, text) => text }));
import { composioToolkitsView, filterOpen, rowFromCatalogue, SHELVES } from '../../resources/assets/js/admin/composio-toolkits.js';

describe('rowFromCatalogue', () => {
    const gmail = { slug: 'gmail', name: 'Gmail', logo: 'https://logos.composio.dev/api/gmail' };

    it('opens a toolkit for reading, with the enabled auth configuration', () => {
        const row = rowFromCatalogue(gmail, [{ id: 'ac_off', enabled: false }, { id: 'ac_on', enabled: true }]);
        expect(row).toEqual({ slug: 'gmail', name: 'Gmail', logo: gmail.logo, description: '', category: '', mode: 'read', auth_config_id: 'ac_on' });
    });

    it('leaves the auth configuration empty when Composio has none enabled', () => {
        expect(rowFromCatalogue(gmail, [{ id: 'ac_off', enabled: false }]).auth_config_id).toBe('');
        expect(rowFromCatalogue(gmail, undefined).auth_config_id).toBe('');
    });
});

describe('filterOpen', () => {
    const rows = [
        { slug: 'gmail', name: 'Gmail', mode: 'read', auth_config_id: 'ac_1' },
        { slug: 'outlook', name: 'Outlook', mode: 'write', auth_config_id: 'ac_2' },
        { slug: 'notion', name: 'Notion', mode: 'off', auth_config_id: ' ' },
    ];
    const slugs = (list) => list.map(row => row.slug);

    it('keeps the toolkits a chip asks for', () => {
        expect(slugs(filterOpen(rows, 'all', ''))).toEqual(['gmail', 'outlook', 'notion']);
        expect(slugs(filterOpen(rows, 'setup', ''))).toEqual(['notion']);
        expect(slugs(filterOpen(rows, 'write', ''))).toEqual(['outlook']);
        expect(slugs(filterOpen(rows, 'off', ''))).toEqual(['notion']);
    });

    it('narrows them with the search, by name or identifier', () => {
        expect(slugs(filterOpen(rows, 'all', ' OUT '))).toEqual(['outlook']);
        expect(slugs(filterOpen(rows, 'setup', 'gmail'))).toEqual([]);
    });
});

describe('SHELVES', () => {
    it('starts with the whole catalogue and never repeats a category', () => {
        const ids = SHELVES.map(([id]) => id);
        expect(ids[0]).toBe('');
        expect(new Set(ids).size).toBe(ids.length);
    });
});

describe('composioToolkitsView openAll mode', () => {
    it('initializes openAll and defaultMode and opens the override modal on selection when openAll is on', async () => {
        composioToolkitsView();
        globalThis.window = { modal: { open: vi.fn(), close: vi.fn() } };

        const vm = registered.factory([], { openAll: true, defaultMode: 'read' });
        expect(vm.openAll).toBe(true);
        expect(vm.defaultMode).toBe('read');

        await vm.open({ slug: 'slack', name: 'Slack' });
        expect(vm.rows.map(r => r.slug)).toEqual(['slack']);
        expect(vm.current?.slug).toBe('slack');
        expect(globalThis.window.modal.open).toHaveBeenCalledWith('composio-toolkit-modal');
    });
});
