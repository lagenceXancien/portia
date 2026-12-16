// @vitest-environment jsdom

import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vitest';

/*
 * Static structure check of media-composer.twig: the Twig is not rendered (no
 * PHP in Vitest). Twig tags are stripped and the markup parsed, so the checks
 * are about where the elements sit in the tree and what they are wired to,
 * not about substrings. The visual "under the text" check stays in
 * tests/e2e/prompt-tools-undo.spec.ts.
 */
function composer() {
    const source = readFileSync(resolve(__dirname, '../../resources/views/snippets/media-composer.twig'), 'utf8')
        .replace(/\{#[\s\S]*?#\}/g, '')
        .replace(/\{%[\s\S]*?%\}/g, '')
        .replace(/\{\{[\s\S]*?\}\}/g, 'x');
    const host = document.createElement('div');
    host.innerHTML = source;
    // The composer lives in an Alpine <template x-if>.
    const root = host.querySelector('template');
    return root ? root.content : host;
}

describe('media-composer.twig prompt tools', () => {
    const dom = composer();
    const input = dom.querySelector('x-composer-input');
    const field = input.parentElement;

    it('keeps Surprise me, Enhance and Undo out of the field and its scroll box', () => {
        for (const hook of ['data-prompt-surprise', 'data-prompt-enhance', 'data-prompt-undo']) {
            const button = dom.querySelector(`[${hook}]`);
            expect(button, hook).not.toBeNull();
            expect(input.contains(button), `${hook} inside x-composer-input`).toBe(false);
            expect(field.contains(button), `${hook} inside the field's scroll box`).toBe(false);
        }
        expect(dom.querySelector('[data-placeholder-overlay], [data-trailing-action]')).toBeNull();
    });

    it('puts the tools row right under the field', () => {
        const row = dom.querySelector('[data-prompt-tools]');
        expect(row.previousElementSibling).toBe(field);
    });

    it('wires each button to its own action and visibility rule', () => {
        const attr = (hook, name) => dom.querySelector(`[${hook}]`).getAttribute(name);

        expect(attr('data-prompt-surprise', '@click')).toBe('surprise()');
        expect(attr('data-prompt-surprise', 'x-show')).toBe('!prompt');
        expect(attr('data-prompt-enhance', '@click')).toBe('enhance()');
        expect(attr('data-prompt-enhance', 'x-show')).toBe("(prompt || '').trim().length >= 3");
        expect(attr('data-prompt-undo', '@click')).toBe('undoPrompt()');
        expect(attr('data-prompt-undo', 'x-show')).toBe('canUndoPrompt()');
    });
});
