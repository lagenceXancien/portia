// @vitest-environment jsdom

import { afterEach, beforeAll, describe, expect, it } from 'vitest';
import * as lexical from 'lexical';

import { ComposerInputElement } from '../../resources/assets/js/base/composer-input-element.js';

const settle = () => new Promise((resolve) => setTimeout(resolve, 20));

async function mount(value = '') {
    const el = document.createElement('x-composer-input');
    document.body.appendChild(el);
    await new Promise((resolve) => el.addEventListener('ready', resolve, { once: true }));
    if (value) {
        el.value = value;
        await settle();
    }
    return el;
}

// What typing does: an ordinary Lexical update (tracked by the history).
async function type(el, text) {
    el._editor.update(() => {
        lexical.$getRoot().selectEnd();
        lexical.$getSelection().insertText(text);
    });
    await settle();
}

const undo = async (el) => {
    el._editor.dispatchCommand(lexical.UNDO_COMMAND, undefined);
    await settle();
};

describe('x-composer-input replaceText', () => {
    beforeAll(() => {
        customElements.define('x-composer-input', ComposerInputElement);
    });

    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('brings the typed text back with one undo after a replacement', async () => {
        const el = await mount();
        await type(el, 'a red fox');
        expect(el.value).toBe('a red fox');

        el.replaceText('A red fox crossing a snowy field at dawn');
        await settle();
        expect(el.value).toBe('A red fox crossing a snowy field at dawn');

        await undo(el);
        expect(el.value).toBe('a red fox');
    });

    it('brings back a prompt that came from a Remix (a bound value)', async () => {
        const el = await mount();
        el.value = 'remixed prompt';
        await settle();

        el.replaceText('enhanced prompt');
        await settle();
        expect(el.value).toBe('enhanced prompt');

        await undo(el);
        expect(el.value).toBe('remixed prompt');
    });

    it('leaves the caret at the end of the replacement', async () => {
        const el = await mount();
        await type(el, 'first');
        // Caret elsewhere first: at the start of the old text.
        el._editor.update(() => lexical.$getRoot().selectStart());
        await settle();

        el.replaceText('second');
        await settle();
        // Insert where the caret is, without moving it.
        el._editor.update(() => lexical.$getSelection().insertText('!'));
        await settle();
        expect(el.value).toBe('second!');
    });

    it('undo() is the same step as Ctrl+Z, and reports whether it ran', async () => {
        const el = await mount();
        await type(el, 'typed');
        el.replaceText('replaced');
        await settle();

        expect(el.undo()).toBe(true);
        await settle();
        expect(el.value).toBe('typed');

        el.remove();
        expect(el.undo()).toBe(false);
    });

    it('keeps a bound value out of the history, as before', async () => {
        const el = await mount();
        await type(el, 'typed');
        el.value = 'bound';
        await settle();

        await undo(el);
        // The bound value was merged into the entry: undo goes past it.
        expect(el.value).not.toBe('bound');
    });
});
