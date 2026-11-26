import { describe, expect, it, vi } from 'vitest';

vi.mock('../../resources/assets/js/base/translate.js', () => ({
  __: (message) => message,
  p__: (context, message) => message,
}));

import { folderTreeRows, openTowards } from '../../resources/assets/js/app/folder-tree.js';

const entries = [
  { id: 't1', type: 'team', name: 'Lucioles', path: 'Lucioles', ancestor_ids: [], parent_id: null },
  { id: 'p1', type: 'project', name: 'Promo', path: 'Promo', ancestor_ids: [], parent_id: null, owner_id: 'me', count: 4 },
  { id: 'v1', type: 'project', name: 'Visuels', path: 'Promo / Visuels', ancestor_ids: ['p1'], parent_id: 'p1', owner_id: 'me', count: 0 },
  { id: 'r1', type: 'project', name: 'Réseaux sociaux', path: 'Promo / Visuels / Réseaux sociaux', ancestor_ids: ['p1', 'v1'], parent_id: 'v1', owner_id: 'me', count: 8 },
  { id: 'x1', type: 'project', name: 'Versions refusées', path: 'Promo / Visuels / Versions refusées', ancestor_ids: ['p1', 'v1'], parent_id: 'v1', owner_id: 'me', restricted: true, count: 3 },
  { id: 's1', type: 'project', name: 'Chez Awa', path: 'Chez Awa', ancestor_ids: [], parent_id: null, owner_id: 'awa' },
  { id: 'f1', type: 'project', name: 'Fête', path: 'Lucioles / Fête', ancestor_ids: ['t1'], parent_id: 't1', owner_id: 'awa' },
];

const shape = (rows) => rows.map((row) => (row.kind === 'label' ? `# ${row.name}` : `${'  '.repeat(row.depth)}${row.name}${row.hasChildren ? (row.open ? ' ⌄' : ' ›') : ''}${row.count ? ` ${row.count}` : ''}${row.restricted ? ' 🔒' : ''}`));

describe('the one project and folder picker (mockup « Ranger dans… »)', () => {
  it('groups mine, shared and each team, folds what is not open and unfolds towards a place', () => {
    expect(shape(folderTreeRows(entries, { me: 'me' }))).toEqual([
      '# Mine', 'Promo › 4',
      '# Shared with me', 'Chez Awa',
      '# Lucioles', 'Fête',
    ]);

    const open = openTowards(entries, 'r1');
    expect(shape(folderTreeRows(entries, { me: 'me', open, recent: ['v1'] }))).toEqual([
      '# Recent', 'Visuels',
      '# Mine', 'Promo ⌄ 4', '  Visuels ⌄', '    Réseaux sociaux 8', '    Versions refusées 3 🔒',
      '# Shared with me', 'Chez Awa',
      '# Lucioles', 'Fête',
    ]);
  });

  it('lists a search flat, with each match’s path', () => {
    const rows = folderTreeRows(entries, { me: 'me', query: 'vis' });
    expect(rows.map((row) => [row.name, row.path])).toEqual([
      ['Visuels', 'Promo › Visuels'],
      ['Réseaux sociaux', 'Promo › Visuels › Réseaux sociaux'],
      ['Versions refusées', 'Promo › Visuels › Versions refusées'],
    ]);
  });
});
