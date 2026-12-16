import { describe, expect, it, vi } from 'vitest';

vi.mock('../../resources/assets/js/app/agent-api.js', () => ({ default: { get: vi.fn(), post: vi.fn() } }));
import { searchEntries } from '../../resources/assets/js/app/agent-access.js';

describe('the search of the administrators\' journal (12/11)', () => {
    const entries = [
        { item: 'Valider la note', folder: 'Essai recette revue 10/11', admin: 'Yves Sieni', kind: 'library_item' },
        { item: 'Café Aurore (essai)', folder: 'Café Aurore (essai)', admin: 'Yves Sieni', kind: 'work_folder' },
        { item: 'DIGIDAN', folder: 'DIGIDAN', admin: 'Awa Koné', kind: 'work_folder' },
    ];
    const kind = (entry) => ({ work_folder: 'Dossier', library_item: 'Document' })[entry.kind];
    const items = (query) => searchEntries(entries, query, kind).map((entry) => entry.item);

    it('keeps everything when nothing is typed', () => {
        expect(searchEntries(entries, '  ')).toBe(entries);
    });

    it('reads without accents or capitals, over the folder, the item, the person and the kind', () => {
        expect(items('cafe')).toEqual(['Café Aurore (essai)']);
        expect(items('KONE')).toEqual(['DIGIDAN']);
        expect(items('recette')).toEqual(['Valider la note']);
        expect(items('document')).toEqual(['Valider la note']);
    });

    it('wants every word typed', () => {
        expect(items('yves dossier')).toEqual(['Café Aurore (essai)']);
        expect(items('yves digidan')).toEqual([]);
    });
});
