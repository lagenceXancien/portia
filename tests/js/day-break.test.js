import { describe, expect, it } from 'vitest';
import { dayBreakLabel } from '../../resources/assets/js/app/day-break.js';

const at = (y, m, d, h = 12) => Math.floor(new Date(y, m - 1, d, h).getTime() / 1000);
const now = new Date(2026, 11, 18, 15);

describe('date line of the thread', () => {
    it('says nothing inside one day, nor above a thread that starts today', () => {
        expect(dayBreakLabel(at(2026, 12, 17, 9), at(2026, 12, 17, 18), now, 'fr')).toBe('');
        expect(dayBreakLabel(null, at(2026, 12, 18), now, 'fr')).toBe('');
        expect(dayBreakLabel(undefined, new Date(2026, 11, 18, 14).toISOString(), now, 'fr')).toBe('');
    });

    it('names the day where it changes', () => {
        expect(dayBreakLabel(at(2026, 12, 17), at(2026, 12, 18), now, 'fr')).toBe('Aujourd’hui');
        expect(dayBreakLabel(at(2026, 12, 10), at(2026, 12, 17), now, 'fr')).toBe('Hier');
        expect(dayBreakLabel(null, at(2026, 12, 10), now, 'fr')).toBe('Jeudi 10 décembre');
        expect(dayBreakLabel(null, at(2025, 12, 10), now, 'fr')).toBe('Mercredi 10 décembre 2025');
    });

    it('stays quiet on a date it cannot read', () => {
        expect(dayBreakLabel(at(2026, 12, 17), 'nope', now, 'fr')).toBe('');
        expect(dayBreakLabel('nope', at(2026, 12, 18), now, 'fr')).toBe('');
    });
});
