// @vitest-environment jsdom

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import Alpine from 'alpinejs';

vi.mock('../../resources/assets/js/app/api', () => ({ default: { post: vi.fn() } }));
vi.mock('../../resources/assets/js/base/toast', () => ({ toast: { error: vi.fn() } }));

import api from '../../resources/assets/js/app/api';
import { promptTools } from '../../resources/assets/js/app/prompt-tools.js';

/*
 * The life of the Undo state, on real Alpine, wired the way media-composer.twig
 * wires it: the form clears on submit, the field on keydown, the tools row
 * watches the prompt and the template and clears when it is destroyed.
 */
const tick = async () => {
    await Promise.resolve();
    await Promise.resolve();
    await new Promise((resolve) => setTimeout(resolve, 0));
};

const answer = (prompt) => api.post.mockResolvedValueOnce({ data: { prompt } });

let root;
let studio;

async function mount() {
    Alpine.data('studio', () => ({ ...promptTools, prompt: 'a red fox', selectedTemplate: null, show: true }));
    root = document.createElement('div');
    root.innerHTML = `
        <div x-data="studio" id="studio">
            <form @submit.prevent="clearPromptUndo()">
                <input x-ref="prompt" @keydown="clearPromptUndo($event)">
                <template x-if="show">
                    <div x-data="{ init() { this.watchPromptUndo() }, destroy() { this.clearPromptUndo() } }"></div>
                </template>
            </form>
        </div>`;
    document.body.appendChild(root);
    Alpine.initTree(root);
    await tick();
    studio = Alpine.$data(root.querySelector('#studio'));

    return studio;
}

async function enhanced() {
    answer('A red fox at dawn');
    await studio.enhance();
    await tick();
    expect(studio.canUndoPrompt()).toBe(true);
}

describe('Undo state lifecycle', () => {
    beforeEach(() => {
        api.post.mockReset();
    });

    afterEach(() => {
        Alpine.destroyTree(root);
        root.remove();
        vi.useRealTimers();
    });

    it('keeps « Undo » while the caret only moves, and drops it on a typed key', async () => {
        await mount();
        await enhanced();
        const input = root.querySelector('input');

        for (const key of ['ArrowLeft', 'ArrowRight', 'Home', 'End', 'Tab', 'Escape']) {
            input.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true }));
        }
        await tick();
        expect(studio.canUndoPrompt()).toBe(true);

        input.dispatchEvent(new KeyboardEvent('keydown', { key: 'a', bubbles: true }));
        await tick();
        expect(studio.canUndoPrompt()).toBe(false);
    });

    it('drops the state, not just the display, when the prompt moves on, and typing the text back does not bring it back', async () => {
        await mount();
        await enhanced();

        studio.prompt = 'A red fox at dawn!';
        await tick();
        expect(studio.promptUndoState).toBeNull();

        studio.prompt = 'A red fox at dawn';
        await tick();
        expect(studio.canUndoPrompt()).toBe(false);
        studio.undoPrompt();
        expect(studio.prompt).toBe('A red fox at dawn');
    });

    it('is dropped on submit', async () => {
        await mount();
        await enhanced();

        root.querySelector('form').dispatchEvent(new Event('submit', { cancelable: true }));

        expect(studio.promptUndoState).toBeNull();
    });

    it('is dropped when a template is applied', async () => {
        await mount();
        await enhanced();

        studio.selectedTemplate = { id: 't1' };
        await tick();

        expect(studio.promptUndoState).toBeNull();
    });

    it('is dropped by a real keystroke in the field', async () => {
        await mount();
        await enhanced();

        root.querySelector('input').dispatchEvent(new KeyboardEvent('keydown', { key: 'a' }));

        expect(studio.promptUndoState).toBeNull();
    });

    it.each(['Shift', 'Control', 'Alt', 'Meta'])('is kept by a bare %s', async (key) => {
        await mount();
        await enhanced();

        root.querySelector('input').dispatchEvent(new KeyboardEvent('keydown', { key }));

        expect(studio.canUndoPrompt()).toBe(true);
    });

    it('is dropped when a new compose starts, so Undo cannot be clicked under the request', async () => {
        await mount();
        await enhanced();

        let resolve;
        api.post.mockReturnValueOnce(new Promise((r) => { resolve = r; }));
        const running = studio.enhance();

        expect(studio.promptUndoState).toBeNull();
        expect(studio.canUndoPrompt()).toBe(false);
        studio.undoPrompt();
        expect(studio.prompt).toBe('A red fox at dawn');

        resolve({ data: { prompt: 'Another fox' } });
        await running;
        expect(studio.promptUndoState).toEqual({ previous: 'A red fox at dawn', next: 'Another fox' });
    });

    it('an API error keeps the earlier Undo, but not past a keystroke during the request', async () => {
        await mount();
        await enhanced();

        api.post.mockRejectedValueOnce(new Error('network'));
        await studio.enhance();
        expect(studio.canUndoPrompt()).toBe(true);

        let reject;
        api.post.mockReturnValueOnce(new Promise((_, r) => { reject = r; }));
        const running = studio.enhance();
        root.querySelector('input').dispatchEvent(new KeyboardEvent('keydown', { key: 'x' }));
        reject(new Error('network'));
        await running;

        expect(studio.promptUndoState).toBeNull();
    });

    it('an API error does not bring Undo back over a prompt changed without a keystroke (a Remix) during the request', async () => {
        await mount();
        await enhanced();

        let reject;
        api.post.mockReturnValueOnce(new Promise((_, r) => { reject = r; }));
        const running = studio.enhance();
        studio.prompt = 'a remixed prompt';
        await tick();
        reject(new Error('network'));
        await running;

        expect(studio.promptUndoState).toBeNull();
        // Typing the old replacement back must not revive it either.
        studio.prompt = 'A red fox at dawn';
        await tick();
        expect(studio.canUndoPrompt()).toBe(false);
    });

    it('clears the timer when the composer is destroyed', async () => {
        await mount();
        vi.useFakeTimers();
        answer('A red fox at dawn');
        await studio.enhance();
        expect(studio.promptUndoTimer).not.toBe(0);
        expect(vi.getTimerCount()).toBeGreaterThan(0);

        studio.show = false;
        await Promise.resolve();
        await Promise.resolve();
        await vi.advanceTimersByTimeAsync(1);

        expect(studio.promptUndoState).toBeNull();
        expect(studio.promptUndoTimer).toBe(0);
        expect(vi.getTimerCount()).toBe(0);
    });
});
