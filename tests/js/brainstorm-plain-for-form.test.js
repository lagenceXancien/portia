// @vitest-environment jsdom
import { describe, expect, it } from 'vitest';
import { plainForForm } from '../../resources/assets/js/app/brainstorm.js';

describe('an answer handed to a studio form', () => {
    it('loses the marks of its layout, not its words', () => {
        expect(plainForForm('### Décor\n\n**Arrière-plan** : une cour.\n* des palmiers\n- un grill\n\n*Style réaliste et accueillant.*'))
            .toBe('Décor\n\nArrière-plan : une cour.\n- des palmiers\n- un grill\n\nStyle réaliste et accueillant.');
        expect(plainForForm('Format 2 * 3, sans étoile')).toBe('Format 2 * 3, sans étoile');
        expect(plainForForm(null)).toBe('');
    });
});
