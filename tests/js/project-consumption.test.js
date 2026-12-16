// @vitest-environment jsdom
import { describe, expect, it, vi } from 'vitest';

vi.mock('alpinejs', () => ({ default: { data: vi.fn() } }));
vi.mock('../../resources/assets/js/app/api.js', () => ({ default: { get: vi.fn() } }));
vi.mock('../../resources/assets/js/base/translate.js', () => ({
  __: (message) => message,
  p__: (context, message) => message,
}));

import { kindGroups, monthLabel } from '../../resources/assets/js/app/consumption.js';

describe('« Crédits utilisés » (lot 6 of « Projets »)', () => {
  it('gathers the kinds as the mockup says them, the largest first, with whole percents', () => {
    const groups = kindGroups([
      { kind: 'image', credits: 160 },
      { kind: 'video', credits: 150 },
      { kind: 'conversation', credits: 30 },
      { kind: 'transcription', credits: 10 },
      { kind: 'composition', credits: 20 },
      { kind: 'speech', credits: 10 },
      { kind: 'mystery', credits: 0 },
    ]);

    expect(groups.map((group) => [group.label, group.credits, group.percent, group.shade])).toEqual([
      ['Images', 160, 42, 'bg-content'],
      ['Videos', 150, 39, 'bg-content/60'],
      ['Texts and conversations', 40, 11, 'bg-content/35'],
      ['Voice and music', 30, 8, 'bg-content/20'],
    ]);
    // The largest share is the darkest, whatever its kind.
    expect(kindGroups([{ kind: 'image', credits: 1 }, { kind: 'video', credits: 9 }])[0]).toMatchObject({ id: 'video', shade: 'bg-content' });
  });

  it('keeps a kind it does not know under « Other » rather than losing it', () => {
    expect(kindGroups([{ kind: 'training', credits: 5 }]).map((group) => group.id)).toEqual(['other']);
  });

  it('names a month, with its year when it is not this one', () => {
    document.documentElement.lang = 'en-US';
    const now = new Date(2026, 10, 18);

    expect(monthLabel('2026-11', now)).toBe('November');
    expect(monthLabel('2025-10', now)).toBe('October 2025');
    expect(monthLabel('', now)).toBe('');
  });
});
