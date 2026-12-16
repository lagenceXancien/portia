// @vitest-environment jsdom
import { describe, expect, it } from 'vitest';
import { voiceLanguages } from '../../resources/assets/js/app/voiceover.js';

const langs = [{ code: 'ur-PK', name: 'Ourdou (Pakistan)' }, { code: 'en-US', name: 'Anglais' }, { code: 'fr-FR', name: 'Français' }];

describe('voice languages in the composer', () => {
    it('puts the account language first, named in that language, then the count', () => {
        expect(voiceLanguages(langs, 'fr-FR')).toBe('Français +2');
        expect(voiceLanguages(langs, 'de-DE')).toMatch(/^Englisch/);
        expect(voiceLanguages([], 'fr-FR')).toBe('');
    });
});
