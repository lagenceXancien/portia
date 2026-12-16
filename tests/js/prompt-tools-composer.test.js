// @vitest-environment jsdom

import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import * as lexical from 'lexical';

// The provider is never called: the API client is stubbed.
vi.mock('../../resources/assets/js/app/api', () => ({ default: { post: vi.fn() } }));
vi.mock('../../resources/assets/js/base/toast', () => ({ toast: { error: vi.fn() } }));

import api from '../../resources/assets/js/app/api';
import { promptTools } from '../../resources/assets/js/app/prompt-tools.js';
import { ComposerInputElement } from '../../resources/assets/js/base/composer-input-element.js';

/*
 * The prompt tools driven against the real <x-composer-input> (real Lexical in
 * jsdom), wired the way media-composer.twig wires them: `:value="prompt"` and
 * `@input="prompt = $event.target.value"`. Only /ai/prompts is stubbed.
 */
const settle = () => new Promise((resolve) => setTimeout(resolve, 20));

async function mount({ pattern = null } = {}) {
    const el = document.createElement('x-composer-input');
    if (pattern) {
        el.setAttribute('pattern', pattern);
    }
    document.body.appendChild(el);
    await new Promise((resolve) => el.addEventListener('ready', resolve, { once: true }));

    const studio = { ...promptTools, prompt: '', $refs: { prompt: el } };
    el.addEventListener('input', (event) => {
        studio.prompt = event.target.value;
    });

    return { el, studio };
}

async function type(el, text) {
    el._editor.update(() => {
        lexical.$getRoot().selectEnd();
        lexical.$getSelection().insertText(text);
    });
    await settle();
}

// Insert wherever the caret is, without moving it first.
async function typeAtCaret(el, text) {
    el._editor.update(() => {
        lexical.$getSelection().insertText(text);
    });
    await settle();
}

async function lineBreak(el) {
    el._editor.update(() => {
        lexical.$getRoot().selectEnd();
        lexical.$getSelection().insertLineBreak();
    });
    await settle();
}

const ctrlZ = async (el) => {
    el._editor.dispatchCommand(lexical.UNDO_COMMAND, undefined);
    await settle();
};

const tagTexts = (el) => el._editor.getEditorState().read(() => lexical.$getRoot()
    .getAllTextNodes()
    .filter((node) => node.getType() === 'composer-tag')
    .map((node) => node.getTextContent()));

const answer = (prompt) => api.post.mockResolvedValueOnce({ data: { prompt } });

describe('prompt tools on the real composer', () => {
    beforeAll(() => {
        customElements.define('x-composer-input', ComposerInputElement);
    });

    beforeEach(() => {
        api.post.mockReset();
    });

    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('Enhance then the Undo link puts back the exact text, line breaks included', async () => {
        const { el, studio } = await mount();
        await type(el, 'a red fox');
        await lineBreak(el);
        await type(el, '  in the snow ');
        const typed = 'a red fox\n  in the snow ';
        expect(studio.prompt).toBe(typed);

        answer('A red fox crossing a snowy field at dawn');
        await studio.enhance();
        await settle();
        expect(el.value).toBe('A red fox crossing a snowy field at dawn');
        expect(studio.canUndoPrompt()).toBe(true);

        studio.undoPrompt();
        await settle();
        expect(el.value).toBe(typed);
        expect(studio.prompt).toBe(typed);
        expect(studio.canUndoPrompt()).toBe(false);
    });

    it('one Ctrl+Z after Enhance restores the prompt and its reference tags, and retires the Undo link', async () => {
        const { el, studio } = await mount({ pattern: '[@#](?:image)\\d+' });
        await type(el, 'the cat of @image1 on a sofa');
        expect(tagTexts(el)).toEqual(['@image1']);

        answer('A ginger cat lying on a velvet sofa');
        await studio.enhance();
        await settle();
        expect(tagTexts(el)).toEqual([]);

        await ctrlZ(el);
        expect(el.value).toBe('the cat of @image1 on a sofa');
        expect(tagTexts(el)).toEqual(['@image1']);
        // The input event reached the host, so the link goes with it.
        expect(studio.prompt).toBe('the cat of @image1 on a sofa');
        expect(studio.canUndoPrompt()).toBe(false);
    });

    it('the Undo link restores the reference tags too', async () => {
        const { el, studio } = await mount({ pattern: '[@#](?:image)\\d+' });
        await type(el, 'the cat of @image1');

        answer('A ginger cat');
        await studio.enhance();
        await settle();
        studio.undoPrompt();
        await settle();

        expect(el.value).toBe('the cat of @image1');
        expect(tagTexts(el)).toEqual(['@image1']);
    });

    it('two replacements in a row: Undo goes back one step, two Ctrl+Z reach the original', async () => {
        const { el, studio } = await mount();
        await type(el, 'a fox');

        answer('A red fox');
        await studio.enhance();
        await settle();
        answer('A red fox crossing a snowy field at dawn');
        await studio.enhance();
        await settle();

        expect(studio.promptUndoState).toEqual({ previous: 'A red fox', next: 'A red fox crossing a snowy field at dawn' });

        await ctrlZ(el);
        expect(el.value).toBe('A red fox');
        await ctrlZ(el);
        expect(el.value).toBe('a fox');
        expect(studio.prompt).toBe('a fox');
    });

    it('after the Undo link, a Ctrl+Z goes further back instead of redoing the replacement', async () => {
        const { el, studio } = await mount();
        await type(el, 'a fox');

        answer('A red fox');
        await studio.enhance();
        await settle();
        studio.undoPrompt();
        await settle();
        expect(el.value).toBe('a fox');

        await ctrlZ(el);
        expect(el.value).not.toBe('A red fox');
        expect(el.value).toBe('');
    });

    it('leaves the caret at the end of the replacement', async () => {
        const { el, studio } = await mount();
        await type(el, 'a fox');
        // Caret somewhere else first: at the start.
        el._editor.update(() => lexical.$getRoot().selectStart());
        await settle();

        answer('A red fox');
        await studio.enhance();
        await settle();
        await typeAtCaret(el, '!');

        expect(el.value).toBe('A red fox!');
    });

    it('focuses the field after a replacement', async () => {
        const { el, studio } = await mount();
        const focus = vi.spyOn(el._editor, 'focus');

        answer('A lighthouse');
        await studio.surprise();

        expect(focus).toHaveBeenCalled();
    });

    it('the Undo link gives the focus back to the real field', async () => {
        const { el, studio } = await mount();
        await type(el, 'a fox');
        answer('A red fox');
        await studio.enhance();
        await settle();

        // The click on "Undo" took the focus away from the field.
        const focus = vi.spyOn(el, 'focus');
        studio.undoPrompt();
        await settle();

        expect(el.value).toBe('a fox');
        expect(focus).toHaveBeenCalled();
    });
});

describe('prompt tools timing', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        api.post.mockReset();
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    const studio = (prompt) => ({ ...promptTools, prompt, $refs: { prompt: { replaceText: vi.fn() } } });

    it('a second replacement gets its own ten seconds of Undo', async () => {
        const s = studio('a fox');
        answer('A red fox');
        await s.enhance();
        vi.advanceTimersByTime(6000);

        answer('A red fox at dawn');
        await s.enhance();
        vi.advanceTimersByTime(6000);

        // 12 s after the first, 6 s after the second: still on offer.
        expect(s.canUndoPrompt()).toBe(true);
        s.undoPrompt();
        expect(s.prompt).toBe('A red fox');
    });

    it('a second click while the first request runs sends nothing more', async () => {
        const s = studio('a fox');
        let resolve;
        api.post.mockReturnValueOnce(new Promise((r) => { resolve = r; }));

        const first = s.enhance();
        await s.enhance();
        await s.surprise();
        resolve({ data: { prompt: 'A red fox' } });
        await first;

        expect(api.post).toHaveBeenCalledTimes(1);
        expect(s.promptUndoState).toEqual({ previous: 'a fox', next: 'A red fox' });
    });

    it('an API error after a replacement keeps the earlier Undo', async () => {
        const s = studio('a fox');
        answer('A red fox');
        await s.enhance();

        api.post.mockRejectedValueOnce(new Error('network'));
        await s.enhance();

        expect(s.prompt).toBe('A red fox');
        expect(s.canUndoPrompt()).toBe(true);
        s.undoPrompt();
        expect(s.prompt).toBe('a fox');
    });

    it('the Undo put back after an API error still goes after ten seconds', async () => {
        const s = studio('a fox');
        answer('A red fox');
        await s.enhance();

        api.post.mockRejectedValueOnce(new Error('network'));
        await s.enhance();
        expect(s.canUndoPrompt()).toBe(true);

        vi.advanceTimersByTime(10500);
        expect(s.canUndoPrompt()).toBe(false);
        expect(s.promptUndoState).toBeNull();
    });

    it('Undo drops the state and its timer, not just the display', async () => {
        const s = studio('a fox');
        answer('A red fox');
        await s.enhance();

        s.undoPrompt();

        expect(s.promptUndoState).toBeNull();
        expect(s.promptUndoTimer).toBe(0);
        expect(vi.getTimerCount()).toBe(0);
    });
});
