// @vitest-environment jsdom
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';

// #447: when a reference card moves, the prompt field rewrites its tags and puts
// its caret back where it was, without taking the keyboard: it may be on the
// card's arrow. In Firefox, Lexical gives the focus to its field when it places
// a caret there (to keep the caret visible after a drag), unless told not to.
// So this file runs Lexical as in Firefox: the browser is read once, when
// Lexical loads, hence before any import. jsdom cannot focus a contenteditable,
// so the field's call to focus() is what is watched.
vi.hoisted(() => {
    Object.defineProperty(window.navigator, 'userAgent', {
        value: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:132.0) Gecko/20100101 Firefox/132.0',
        configurable: true,
    });
});

import * as lexical from 'lexical';
import { ComposerInputElement } from '../../resources/assets/js/base/composer-input-element.js';

const settle = (ms = 20) => new Promise(done => setTimeout(done, ms));

beforeAll(() => {
    customElements.define('x-composer-input', ComposerInputElement);
});

afterEach(() => {
    document.body.innerHTML = '';
});

async function mount(text) {
    const field = document.createElement('x-composer-input');
    field.setAttribute('pattern', '[@#](?:image)\\d+');
    const button = document.createElement('button');
    button.textContent = 'Move forward';
    document.body.append(field, button);
    await new Promise(done => field.addEventListener('ready', done, { once: true }));

    field.focus();
    field._editor.update(() => lexical.$getSelection().insertText(text));
    await settle();
    // The caret two letters in, then the keyboard on the arrow.
    field._editor.update(() => lexical.$getRoot().getFirstChild().getFirstChild().select(2, 2));
    await settle();
    button.focus();

    const editable = field.querySelector('.composer-input-editable');

    return { field, button, takes: vi.spyOn(editable, 'focus') };
}

describe('the field after a reference card moved, in Firefox', () => {
    it('Lexical does take the focus when it places a caret (or the test below would prove nothing)', async () => {
        const { field, takes } = await mount('Show @image1 then @image2');
        expect(lexical.IS_FIREFOX).toBe(true);

        field._editor.update(() => lexical.$getRoot().selectStart());
        await settle();

        expect(takes).toHaveBeenCalled();
    });

    it('keeps its caret but leaves the keyboard where it is, on the card\'s arrow', async () => {
        const { field, button, takes } = await mount('Show @image1 then @image2');

        field.rewriteText('Show @image2 then @image1');
        await settle();

        expect(takes).not.toHaveBeenCalled();
        expect(document.activeElement).toBe(button);
        expect(field.value).toBe('Show @image2 then @image1');
        expect(field._editor.getEditorState().read(() => {
            const selection = lexical.$getSelection();

            return [selection.anchor.getNode().getTextContent(), selection.anchor.offset, selection.isCollapsed()];
        })).toEqual(['Show ', 2, true]);
    });
});
