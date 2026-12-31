// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import * as lexical from 'lexical';

// #447, the prompt field after a reference card moved (owner's decision of
// 30/11): the tags are renumbered in the field, and the field forgets its undo
// history -- Ctrl+Z must not bring the old numbers back under the new order.
// What is typed after the move is undone as usual. The caret stays where it was.
//
// The real <x-composer-input> (Lexical and its history), bound as the composer
// binds it (the tag is read from media-composer.twig), next to the real cards,
// on the real Video Studio. Ctrl+Z is the key, pressed in the field.
vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: { get: vi.fn(() => new Promise(() => {})), post: vi.fn(() => new Promise(() => {})), delete: vi.fn() },
}));
vi.mock('../../resources/assets/js/base/toast.js', () => ({
    toast: { show: vi.fn(), success: vi.fn(), error: vi.fn() },
}));
vi.mock('../../resources/assets/js/app/last-used.js', () => ({
    lastUsed: { getLastUsed: vi.fn(() => null), setLastUsed: vi.fn() },
}));

const storage = new Map();
vi.stubGlobal('localStorage', {
    getItem: key => (storage.has(key) ? storage.get(key) : null),
    setItem: (key, value) => storage.set(key, String(value)),
    removeItem: key => storage.delete(key),
    clear: () => storage.clear(),
});
URL.createObjectURL = vi.fn(file => `blob:${file.name}`);
URL.revokeObjectURL = vi.fn();

import Alpine from 'alpinejs';
import { studioProjectStore } from '../../resources/assets/js/app/studio-project.js';
import Tooltip from '@ryangjchandler/alpine-tooltip/dist/module.esm.js';
import { videoView } from '../../resources/assets/js/app/video.js';
import { ComposerInputElement } from '../../resources/assets/js/base/composer-input-element.js';

const read = file => readFileSync(resolve(process.cwd(), file), 'utf8');

const plain = twig => twig
    .replace(/\{#[\s\S]*?#\}/g, '')
    .replace(/\{\{\s*p?__\((?:'[^']*',\s*)?'([^']*)'\)(?:\|e\('js'\))?\s*\}\}/g, '$1')
    .replace(/\{%[\s\S]*?%\}/g, '');

/** The composer's own field tag, with what video.twig hands the snippet. */
function fieldHtml() {
    const field = read('resources/views/snippets/media-composer.twig').match(/<x-composer-input[\s\S]*?<\/x-composer-input>/);
    if (!field || !field[0].includes(':value="prompt"') || !field[0].includes('x-ref="prompt"')) {
        throw new Error('The composer no longer binds its field as this test reads it: update this test.');
    }
    if (!read('resources/views/templates/app/video.twig').includes("pattern: 'tagPattern()'")) {
        throw new Error('The Video Studio no longer hands tagPattern() to its composer: update this test.');
    }

    return plain(field[0]
        .replace('{{ placeholder }}', "''")
        .replace('{{ pattern }}', 'tagPattern()')
        .replace(/@keydown\.enter="\{\{[^}]*\}\}"/, ''));
}

const html = () => `<div>${plain(read('resources/views/snippets/composer-reference-cards.twig'))}${fieldHtml()}</div>`;

const services = [{
    key: 'svc',
    name: 'Svc',
    models: [{
        key: 'video/a',
        name: 'A',
        granted: true,
        config: { frames: { limit: 12, mime: ['image/png'], reference_tag: 'Image', reference_mode: 'image_urls' } },
    }],
}];

const settle = (ms = 20) => new Promise(done => setTimeout(done, ms));
// Lexical's history merges a keystroke into the one before it within 300 ms.
const pause = () => settle(320);

let started = false;

beforeAll(() => {
    customElements.define('x-composer-input', ComposerInputElement);
});

afterEach(() => {
    document.body.innerHTML = '';
    storage.clear();
});

async function mount(count, prompt) {
    if (!started) {
        window.Alpine = Alpine;
        Alpine.store('studioProject', studioProjectStore());
        Alpine.plugin(Tooltip);
        videoView();
        Alpine.start();
        started = true;
    }

    window.__services = services;
    const host = document.createElement('div');
    host.setAttribute('x-data', 'video(null, window.__services, null, {})');
    host.innerHTML = html();
    document.body.appendChild(host);
    await settle();

    const studio = Alpine.$data(host);
    studio.frameItems = 'abcdefghijkl'.slice(0, count).split('').map(name => (
        { source: 'file', file: new File(['x'], `${name}.png`, { type: 'image/png' }) }
    ));
    await settle();

    const field = host.querySelector('x-composer-input');
    if (!field._editor) {
        await new Promise(done => field.addEventListener('ready', done, { once: true }));
    }

    field.focus();
    if (prompt) {
        await type(field, prompt);
    }

    return { host, studio, field };
}

/** What typing does: an ordinary Lexical update, where the caret is. */
async function type(field, text) {
    field._editor.update(() => lexical.$getSelection().insertText(text));
    await settle();
}

/** The point at that many characters into the text, found here and not by the element. */
function pointAt(offset) {
    let at = 0;

    for (const node of lexical.$getRoot().getFirstChild().getChildren()) {
        const size = node.getTextContentSize();

        if (lexical.$isTextNode(node) && offset <= at + size) {
            return [node.getKey(), offset - at, 'text'];
        }

        at += size;
    }

    throw new Error(`No text at ${offset}`);
}

/** The caret put at a place of the text, or a selection from one place to another. */
async function select(field, from, to = from) {
    field._editor.update(() => {
        const selection = lexical.$createRangeSelection();
        selection.anchor.set(...pointAt(from));
        selection.focus.set(...pointAt(to));
        lexical.$setSelection(selection);
    });
    await settle();
}

/** The key itself, pressed in the field: Lexical reads it and runs its undo. */
async function press(field, key, extra = {}) {
    field.querySelector('.composer-input-editable').dispatchEvent(new KeyboardEvent('keydown', {
        key, code: `Key${key.toUpperCase()}`, ctrlKey: true, bubbles: true, cancelable: true, ...extra,
    }));
    await settle();
}

const ctrlZ = field => press(field, 'z');
const shown = field => field.querySelector('.composer-input-editable').textContent;
const tagsShown = field => [...field.querySelectorAll('.composer-tag')].map(el => el.textContent);
const cards = host => [...host.querySelectorAll('[data-reference-card]')];
const pictures = host => cards(host).map(el => el.querySelector('img').getAttribute('src').replace(/^blob:|\.png$/g, ''));
const arrow = (el, direction) => el.querySelector(`[data-reference-move="${direction}"]`);

/** The focus is put back on the arrow once the card is drawn again: waited for, not timed. */
const focused = button => vi.waitFor(() => {
    expect(button()).toBeTruthy();
    expect(document.activeElement).toBe(button());
});

/** A card dragged with the pointer and let go on another. */
async function drag(source, target) {
    const data = new Map();
    const transfer = {
        files: [],
        get types() {
            return [...data.keys()];
        },
        setData: (kind, value) => data.set(kind, String(value)),
        getData: kind => data.get(kind) ?? '',
        clearData: () => data.clear(),
        setDragImage: () => {},
    };
    const fire = (target_, kind) => {
        const event = new Event(kind, { bubbles: true, cancelable: true });
        Object.defineProperty(event, 'dataTransfer', { value: transfer });
        target_.dispatchEvent(event);

        return event;
    };

    fire(source, 'dragstart');
    await settle();
    expect(fire(target, 'dragover').defaultPrevented, 'the card takes the drop').toBe(true);
    fire(target, 'drop');
    fire(source.isConnected ? source : document.body, 'dragend');
    await settle();
}

/** The pictures of the request submit() builds, in their order, without leaving the page. */
async function sentFrames(studio) {
    studio.postBatch = vi.fn(() => new Promise(() => {}));
    studio.rememberModel = vi.fn();
    studio.isProcessing = false;
    await studio.submit();
    expect(studio.postBatch, 'the request leaves').toHaveBeenCalledTimes(1);
    studio.isProcessing = false;

    return studio.postBatch.mock.calls[0][1].getAll('frames[]').map(file => file.name.replace('.png', ''));
}

/** Where the caret is, shown by typing a mark there. */
async function mark(field) {
    await type(field, '|');

    return field.value;
}

describe('Ctrl+Z after a reference card moved', () => {
    it('the key does undo typing in this field (or the tests below would prove nothing)', async () => {
        const { field, studio } = await mount(3, 'a cat');
        await pause();
        await type(field, ' sleeps');
        expect(studio.prompt).toBe('a cat sleeps');

        await ctrlZ(field);

        expect(field.value).toBe('a cat');
        expect(studio.prompt).toBe('a cat');
    });

    it('after a drag: the new numbers stay, in the field and in the prompt, however many times it is pressed', async () => {
        const { host, field, studio } = await mount(3, 'The dog of @image1 meets @image3');
        expect(tagsShown(field)).toEqual(['@image1', '@image3']);

        await drag(cards(host)[2], cards(host)[0]);

        expect(pictures(host)).toEqual(['c', 'a', 'b']);
        expect(studio.prompt).toBe('The dog of @image2 meets @image1');
        expect(shown(field)).toBe('The dog of @image2 meets @image1');
        expect(tagsShown(field)).toEqual(['@image2', '@image1']);

        for (let times = 0; times < 3; times++) {
            await ctrlZ(field);

            expect(field.value).toBe('The dog of @image2 meets @image1');
            expect(shown(field)).toBe('The dog of @image2 meets @image1');
            expect(studio.prompt).toBe('The dog of @image2 meets @image1');
        }

        expect(pictures(host)).toEqual(['c', 'a', 'b']);
    });

    it('nor does redo bring the old numbers back', async () => {
        const { host, field, studio } = await mount(3, '@image1 then @image2');
        await drag(cards(host)[1], cards(host)[0]);

        await ctrlZ(field);
        await press(field, 'y');
        await press(field, 'z', { shiftKey: true });

        expect(field.value).toBe('@image2 then @image1');
        expect(studio.prompt).toBe('@image2 then @image1');
    });

    it('a redo waiting from before the move is forgotten too: its text has the old numbers', async () => {
        const { host, field, studio } = await mount(3, '@image1 then @image2');
        await pause();
        await type(field, ' and @image1');
        await ctrlZ(field);
        expect(field.value).toBe('@image1 then @image2');

        await drag(cards(host)[1], cards(host)[0]);
        expect(field.value).toBe('@image2 then @image1');

        await press(field, 'y');
        expect(field.value).toBe('@image2 then @image1');
        await press(field, 'z', { shiftKey: true });
        expect(field.value).toBe('@image2 then @image1');
        expect(studio.prompt).toBe('@image2 then @image1');
    });

    it('after a move with the card\'s arrow: the same, and the keyboard stays on the arrow', async () => {
        const { host, field, studio } = await mount(3, '@image1 then @image2');
        const button = arrow(cards(host)[0], 1);
        button.focus();
        button.click();
        await settle();

        expect(pictures(host)).toEqual(['b', 'a', 'c']);
        expect(shown(field)).toBe('@image2 then @image1');
        await focused(() => arrow(cards(host)[1], 1));

        await ctrlZ(field);

        expect(field.value).toBe('@image2 then @image1');
        expect(studio.prompt).toBe('@image2 then @image1');
    });

    it('what is typed after the move is undone as usual, and no further back', async () => {
        const { host, field, studio } = await mount(3, 'The dog of @image1 meets @image3');
        await drag(cards(host)[2], cards(host)[0]);
        await pause();

        await type(field, ' at dawn');
        expect(studio.prompt).toBe('The dog of @image2 meets @image1 at dawn');

        await ctrlZ(field);
        expect(field.value).toBe('The dog of @image2 meets @image1');
        expect(studio.prompt).toBe('The dog of @image2 meets @image1');

        await ctrlZ(field);
        expect(field.value).toBe('The dog of @image2 meets @image1');
        expect(shown(field)).toBe('The dog of @image2 meets @image1');
        expect(studio.prompt).toBe('The dog of @image2 meets @image1');
    });

    it('a second move forgets what was typed after the first: its numbers are those of an order that is gone', async () => {
        const { host, field, studio } = await mount(3, '@image1 then @image2');
        await drag(cards(host)[1], cards(host)[0]);
        await pause();
        await type(field, ' and @image3');
        await drag(cards(host)[2], cards(host)[0]);
        expect(studio.prompt).toBe('@image3 then @image2 and @image1');

        await ctrlZ(field);

        expect(field.value).toBe('@image3 then @image2 and @image1');
        expect(studio.prompt).toBe('@image3 then @image2 and @image1');
    });

    it('a field the caret has left forgets its history all the same', async () => {
        const { host, field, studio } = await mount(3, 'a cat');
        await pause();
        await type(field, ' near @image1');
        field._editor.update(() => lexical.$setSelection(null));
        await settle();

        await drag(cards(host)[1], cards(host)[0]);
        expect(shown(field)).toBe('a cat near @image2');

        await ctrlZ(field);

        expect(field.value).toBe('a cat near @image2');
        expect(studio.prompt).toBe('a cat near @image2');
    });

    it('a move the prompt does not cite leaves the history alone: the typing is still undone', async () => {
        const { host, field, studio } = await mount(3, 'a cat');
        await pause();
        await type(field, ' near @image3');

        await drag(cards(host)[1], cards(host)[0]);
        // The move did happen (or the history would be left alone by a drag that does nothing).
        expect(pictures(host)).toEqual(['b', 'a', 'c']);
        expect(await sentFrames(studio)).toEqual(['b', 'a', 'c']);
        expect(studio.prompt).toBe('a cat near @image3');

        await ctrlZ(field);
        expect(field.value).toBe('a cat');
    });
});

describe('the caret after a reference card moved', () => {
    it('stays where it was, in the middle of the text, when the tags keep their length', async () => {
        const { host, field } = await mount(3, 'The dog of @image1 meets @image3 at dawn');
        await select(field, 'The dog of @image1 meets'.length);

        await drag(cards(host)[2], cards(host)[0]);

        expect(await mark(field)).toBe('The dog of @image2 meets| @image1 at dawn');
    });

    it('at the end of the text, it is still at the end', async () => {
        const { host, field } = await mount(3, 'The dog of @image1 meets @image3');

        await drag(cards(host)[2], cards(host)[0]);

        expect(await mark(field)).toBe('The dog of @image2 meets @image1|');
    });

    it('follows the text when a tag before it gets longer: @image9 becomes @image10', async () => {
        const { host, field } = await mount(10, 'Show @image9 and then @image10 twice');
        await select(field, 'Show @image9 and'.length);

        await drag(cards(host)[8], cards(host)[9]);

        expect(pictures(host).slice(8)).toEqual(['j', 'i']);
        expect(await mark(field)).toBe('Show @image10 and| then @image9 twice');
    });

    it('and when it gets shorter: @image10 becomes @image9', async () => {
        const { host, field } = await mount(10, 'Show @image10 and then @image9 twice');
        await select(field, 'Show @image10 and'.length);

        await drag(cards(host)[8], cards(host)[9]);

        expect(await mark(field)).toBe('Show @image9 and| then @image10 twice');
    });

    it('past two tags that changed length the other way round, it has not moved in the words', async () => {
        const { host, field } = await mount(10, 'Show @image9 and then @image10 twice');
        await select(field, 'Show @image9 and then @image10 tw'.length);

        await drag(cards(host)[8], cards(host)[9]);

        expect(await mark(field)).toBe('Show @image10 and then @image9 tw|ice');
    });

    it('before every tag, it does not move', async () => {
        const { host, field } = await mount(10, 'Show @image9 and then @image10 twice');
        await select(field, 2);

        await drag(cards(host)[8], cards(host)[9]);

        expect(await mark(field)).toBe('Sh|ow @image10 and then @image9 twice');
    });

    it('right after a tag that got longer, it is still right after it', async () => {
        const { host, field } = await mount(10, 'Show @image9 and then @image10 twice');
        await select(field, 'Show @image9'.length);

        await drag(cards(host)[8], cards(host)[9]);

        expect(await mark(field)).toBe('Show @image10| and then @image9 twice');
    });

    it('on the second line of a prompt, it stays on that line', async () => {
        const { host, field } = await mount(10, 'Show @image9');
        field._editor.update(() => lexical.$getSelection().insertLineBreak());
        await type(field, 'then @image10 twice');
        await select(field, 'Show @image9'.length);
        field._editor.update(() => {
            // Onto the second line: the text after the line break, four letters in.
            const second = lexical.$getRoot().getFirstChild().getChildren().find(node => node.getTextContent() === 'then ');
            second.select(4, 4);
        });
        await settle();

        await drag(cards(host)[8], cards(host)[9]);

        expect(await mark(field)).toBe('Show @image10\nthen| @image9 twice');
    });

    it('on an empty line between two lines, it stays on that line', async () => {
        const { host, field } = await mount(10, 'Show @image9');
        field._editor.update(() => lexical.$getSelection().insertLineBreak());
        field._editor.update(() => lexical.$getSelection().insertLineBreak());
        await type(field, 'then @image10 twice');
        field._editor.update(() => {
            // Between the two line breaks: no text there, a place of the paragraph.
            const paragraph = lexical.$getRoot().getFirstChild();
            const first = paragraph.getChildren().findIndex(node => lexical.$isLineBreakNode(node));
            paragraph.select(first + 1, first + 1);
        });
        await settle();

        await drag(cards(host)[8], cards(host)[9]);

        expect(await mark(field)).toBe('Show @image10\n|\nthen @image9 twice');
    });

    it('at the very start of the second line, it stays there', async () => {
        const { host, field } = await mount(10, 'Show @image9');
        field._editor.update(() => lexical.$getSelection().insertLineBreak());
        await type(field, 'then @image10 twice');
        field._editor.update(() => {
            lexical.$getRoot().getFirstChild().getChildren().find(node => node.getTextContent() === 'then ').select(0, 0);
        });
        await settle();

        await drag(cards(host)[8], cards(host)[9]);

        expect(await mark(field)).toBe('Show @image10\n|then @image9 twice');
    });

    it('in a second paragraph (the value reads two line breaks between them), it keeps its place in the words', async () => {
        const { host, field, studio } = await mount(10, 'Show @image9');
        field._editor.update(() => {
            const paragraph = lexical.$createParagraphNode();
            const text = lexical.$createTextNode('then @image10 twice');
            paragraph.append(text);
            lexical.$getRoot().append(paragraph);
            text.select(4, 4);
        });
        await settle();
        expect(studio.prompt).toBe('Show @image9\n\nthen @image10 twice');
        field._editor.update(() => {
            lexical.$getRoot().getLastChild().getChildren().find(node => node.getTextContent() === 'then ').select(4, 4);
        });
        await settle();

        await drag(cards(host)[8], cards(host)[9]);

        expect(await mark(field)).toBe('Show @image10\n\nthen| @image9 twice');
    });

    it('a selection keeps its two ends around the same words', async () => {
        const { host, field } = await mount(10, 'Show @image9 and then @image10 twice');
        await select(field, 'Show @image9 '.length, 'Show @image9 and then'.length);

        await drag(cards(host)[8], cards(host)[9]);

        // Typing over a selection replaces it.
        expect(await mark(field)).toBe('Show @image10 | @image9 twice');
    });

    it('with the card\'s arrow too, though the keyboard is on the arrow', async () => {
        const { host, field } = await mount(10, 'Show @image9 and then @image10 twice');
        await select(field, 'Show @image9 and'.length);
        const button = arrow(cards(host)[8], 1);
        button.focus();
        button.click();
        await settle();

        await focused(() => arrow(cards(host)[9], -1));
        expect(await mark(field)).toBe('Show @image10 and| then @image9 twice');
    });

    it('a field that was never entered has no caret to keep, and shows the new numbers', async () => {
        const { host, field, studio } = await mount(3, '');
        field._editor.update(() => lexical.$setSelection(null));
        studio.prompt = '@image1 then @image2';
        await settle();

        await drag(cards(host)[1], cards(host)[0]);

        expect(shown(field)).toBe('@image2 then @image1');
        expect(field._editor.getEditorState().read(() => lexical.$getSelection())).toBeNull();
    });

    it('a place the new text does not have is brought back inside it', async () => {
        const { field } = await mount(3, 'The dog of @image1');

        field.rewriteText('The dog of @image2', () => 500);
        await settle();
        expect(await mark(field)).toBe('The dog of @image2|');

        field.rewriteText('The cat of @image2', () => -3);
        await settle();
        expect(await mark(field)).toBe('|The cat of @image2');
    });

    it('a field whose editor is not there yet just takes the text', () => {
        const field = document.createElement('x-composer-input');

        field.rewriteText('@image2 then @image1', place => place);

        expect(field.value).toBe('@image2 then @image1');
    });
});
