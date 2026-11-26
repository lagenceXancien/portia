// @vitest-environment jsdom

import { beforeEach, afterEach, describe, expect, it, vi } from 'vitest';

// The provider is never called: the API client is stubbed.
vi.mock('../../resources/assets/js/app/api', () => ({ default: { post: vi.fn() } }));
vi.mock('../../resources/assets/js/base/toast', () => ({ toast: { error: vi.fn() } }));

import api from '../../resources/assets/js/app/api';
import { toast } from '../../resources/assets/js/base/toast';
import { promptTools } from '../../resources/assets/js/app/prompt-tools.js';

function studio(prompt, refs = {}) {
    return { ...promptTools, prompt, $refs: refs };
}

describe('prompt tools', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        api.post.mockReset();
        toast.error.mockReset();
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('keeps the old prompt and writes the new one through the history-entering replacement', async () => {
        const replaceText = vi.fn();
        const s = studio('a red fox', { prompt: { replaceText } });
        api.post.mockResolvedValue({ data: { prompt: 'A red fox at dawn' } });

        await s.enhance();

        expect(api.post).toHaveBeenCalledWith('/ai/prompts', { mode: 'enhance', tool: 'image', prompt: 'a red fox' });
        expect(replaceText).toHaveBeenCalledWith('A red fox at dawn');
        expect(s.prompt).toBe('A red fox at dawn');
        expect(s.promptUndoState).toEqual({ previous: 'a red fox', next: 'A red fox at dawn' });
        expect(s.canUndoPrompt()).toBe(true);
        expect(s.promptMode).toBeNull();
    });

    it('undoes to the old prompt, and the link goes away', async () => {
        const replaceText = vi.fn();
        const s = studio('a red fox', { prompt: { replaceText } });
        api.post.mockResolvedValue({ data: { prompt: 'A red fox at dawn' } });
        await s.enhance();

        s.undoPrompt();

        expect(s.prompt).toBe('a red fox');
        expect(replaceText).toHaveBeenLastCalledWith('a red fox');
        expect(s.canUndoPrompt()).toBe(false);
    });

    it('puts the focus back on the field after Undo', async () => {
        const focus = vi.fn();
        const s = studio('a red fox', { prompt: { replaceText: vi.fn(), focus } });
        api.post.mockResolvedValue({ data: { prompt: 'A red fox at dawn' } });
        await s.enhance();

        s.undoPrompt();

        expect(focus).toHaveBeenCalledTimes(1);
    });

    it('Surprise me on an empty field remembers an empty prompt', async () => {
        const s = studio(null, { prompt: { replaceText: vi.fn() } });
        api.post.mockResolvedValue({ data: { prompt: 'A lighthouse' } });

        await s.surprise();

        expect(api.post).toHaveBeenCalledWith('/ai/prompts', { mode: 'generate', tool: 'image' });
        expect(s.promptUndoState.previous).toBe('');
        s.undoPrompt();
        expect(s.prompt).toBe('');
    });

    it('drops the Undo link on the first keystroke', async () => {
        const s = studio('a red fox', { prompt: { replaceText: vi.fn() } });
        api.post.mockResolvedValue({ data: { prompt: 'A red fox at dawn' } });
        await s.enhance();

        s.prompt = 'A red fox at dawn!';

        expect(s.canUndoPrompt()).toBe(false);
    });

    it('drops the Undo link after about ten seconds', async () => {
        const s = studio('a red fox', { prompt: { replaceText: vi.fn() } });
        api.post.mockResolvedValue({ data: { prompt: 'A red fox at dawn' } });
        await s.enhance();

        vi.advanceTimersByTime(9000);
        expect(s.canUndoPrompt()).toBe(true);
        vi.advanceTimersByTime(1500);
        expect(s.canUndoPrompt()).toBe(false);
    });

    it('leaves the prompt intact when the API fails', async () => {
        const replaceText = vi.fn();
        const s = studio('a red fox', { prompt: { replaceText } });
        api.post.mockRejectedValue(new Error('network'));

        await s.enhance();

        expect(s.prompt).toBe('a red fox');
        expect(replaceText).not.toHaveBeenCalled();
        expect(s.promptUndoState).toBeNull();
        expect(s.promptMode).toBeNull();
        expect(toast.error).toHaveBeenCalled();
    });

    it('leaves the prompt intact on an empty answer', async () => {
        const replaceText = vi.fn();
        const s = studio('a red fox', { prompt: { replaceText } });
        api.post.mockResolvedValue({ data: {} });

        await s.enhance();

        expect(s.prompt).toBe('a red fox');
        expect(replaceText).not.toHaveBeenCalled();
    });

    it('does nothing to enhance an empty prompt', async () => {
        const s = studio('  ');
        await s.enhance();
        expect(api.post).not.toHaveBeenCalled();
    });
});
