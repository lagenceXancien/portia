import { describe, expect, it } from 'vitest';
import { componentNamesInMarkup } from '../../resources/assets/js/base/alpine-islands.js';

describe('components named by fetched markup', () => {
    it('finds the on-demand chat of the floating panel, not inline objects', () => {
        const html = '<div x-data="chat(&quot;gpt&quot;, [])"><div x-data="{ open: false }"></div><div x-data=" questions()"></div></div>';
        expect([...componentNamesInMarkup(html)]).toEqual(['chat', 'questions']);
    });
});
