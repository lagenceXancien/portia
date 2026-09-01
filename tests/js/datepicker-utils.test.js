import { describe, expect, it } from 'vitest';
import {
    datePickerDateFromTimestamp,
    datePickerTimeFromDate,
    datePickerTimestamp,
    normalizeDatePickerTime,
} from '../../resources/assets/js/base/datepicker-utils.js';

describe('datepicker values', () => {
    it('keeps date-only selections anchored to the chosen calendar day', () => {
        const selected = new Date(2026, 6, 17);
        const timestamp = datePickerTimestamp(selected);
        const restored = datePickerDateFromTimestamp(timestamp);

        expect(timestamp).toBe(Date.UTC(2026, 6, 17) / 1000);
        expect(restored.getFullYear()).toBe(2026);
        expect(restored.getMonth()).toBe(6);
        expect(restored.getDate()).toBe(17);
    });

    it('combines the reminder date with the selected local time', () => {
        const selected = new Date(2026, 6, 17);
        const timestamp = datePickerTimestamp(selected, true, '14:30');
        const restored = datePickerDateFromTimestamp(timestamp, true);

        expect(restored.getFullYear()).toBe(2026);
        expect(restored.getMonth()).toBe(6);
        expect(restored.getDate()).toBe(17);
        expect(datePickerTimeFromDate(restored)).toBe('14:30');
    });

    it('rejects invalid times in favor of a safe default', () => {
        expect(normalizeDatePickerTime('25:90')).toBe('09:00');
        expect(normalizeDatePickerTime('08:05')).toBe('08:05');
    });
});
