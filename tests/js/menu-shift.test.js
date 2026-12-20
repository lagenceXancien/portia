import { describe, expect, it } from 'vitest';
import { menuShift } from '../../resources/assets/js/base/anchored.js';

// Lot F (20/12): a menu slides back on screen, 12 px from the edge.
describe('menuShift', () => {
    it('leaves a menu that fits where it is', () => {
        expect(menuShift({ left: 100, right: 300 }, 0, 1000)).toBe(0);
    });

    it('pulls back a menu cut on the right', () => {
        expect(menuShift({ left: 800, right: 1040 }, 0, 1000)).toBe(-52);
    });

    it('pushes in a menu cut on the left', () => {
        expect(menuShift({ left: -30, right: 200 }, 0, 1000)).toBe(42);
    });

    it('keeps the left edge when the menu is wider than the room', () => {
        expect(menuShift({ left: 0, right: 500 }, 0, 390)).toBe(12);
    });
});
