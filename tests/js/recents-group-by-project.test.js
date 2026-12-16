// @vitest-environment jsdom
import { describe, expect, it } from 'vitest';
import { groupByProject } from '../../resources/assets/js/app/recents.js';

describe('side bar conversations by project', () => {
    it('keeps the order a project was last used and puts loose conversations last', () => {
        const groups = groupByProject([
            { id: 1, work_folder: { id: 'a', name: 'Promo' } },
            { id: 2, work_folder: null },
            { id: 3, work_folder: { id: 'b', name: 'Shop' } },
            { id: 4, work_folder: { id: 'a', name: 'Promo' } },
        ]);

        expect(groups.map(g => [g.name, g.items.map(i => i.id)])).toEqual([['Promo', [1, 4]], ['Shop', [3]], [null, [2]]]);
    });
});
