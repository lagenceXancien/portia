import { describe, expect, it } from 'vitest';
import { dayOfStamp, dayText, stampOfDay } from '../../resources/assets/js/app/folder-sheet.js';

// The days of a process's date questions, read on Portia's calendar.
describe('a day on the calendar', () => {
    it('turns the calendar\'s stamp into a day, and back', () => {
        const midnight = Date.UTC(2026, 10, 30) / 1000;
        expect(dayOfStamp(midnight)).toBe('2026-11-30');
        expect(stampOfDay('2026-11-30')).toBe(midnight);
        expect(dayOfStamp(null)).toBe('');
        expect(stampOfDay('')).toBeNull();
        expect(dayText('2026-11-30')).toBe('30/11/2026');
        expect(dayText('bientôt')).toBe('bientôt');
    });
});
