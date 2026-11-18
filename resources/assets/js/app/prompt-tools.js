'use strict';

import api from './api';
import { toast } from '../base/toast';
import { __ } from '../base/translate';

/**
 * The composer's two prompt tools, shared by the Imagine and Video views the
 * same way `toolTemplates` is -- spread into the Alpine component.
 *
 * Both call POST /api/ai/prompts. "Enhance" rewrites what the user typed;
 * "Surprise me" in an empty composer asks for a prompt outright. Neither keeps
 * a list of canned prompts: the 51 hardcoded strings this replaces lived in a
 * Twig `{% set samples %}` block, were never translated, and only ever existed
 * for the Imagine tool.
 *
 * Both replace the whole prompt, so the old one is never lost: the composer
 * element enters Lexical's history for the write (one Ctrl+Z brings it back)
 * and "Undo" restores it for a few seconds.
 */
export const promptTools = {
    /**
     * Which prompt tool is running -- 'enhance', 'generate', or null.
     *
     * A single boolean was not enough: the two buttons trade places on
     * emptiness, so each has to know whether *it* is the one working.
     */
    promptMode: null,

    /** Which tool the prompt is for. Overridden by the Video view. */
    promptTool: 'image',

    /** How long the "Undo" link stays after a replacement. */
    promptUndoDelay: 10000,

    /** The last replacement, { previous, next }, while "Undo" is on offer. */
    promptUndoState: null,

    /** Handle for the timer that retires the "Undo" link. */
    promptUndoTimer: 0,

    /**
     * Whether "Undo" shows: right after a replacement, and only while the
     * prompt is still exactly what the replacement wrote. The first keystroke
     * (or a Ctrl+Z, or a Remix) changes it and the link goes.
     */
    canUndoPrompt() {
        return !!this.promptUndoState && this.prompt === this.promptUndoState.next;
    },

    /** Put the prompt back as it was before the replacement. */
    undoPrompt() {
        const state = this.promptUndoState;

        if (!state) {
            return;
        }

        this.forgetPromptUndo();

        // The field's own undo, the very step Ctrl+Z takes: a second Ctrl+Z
        // then goes further back instead of bringing the replacement back. A
        // plain field has no history and is just set.
        const input = this.$refs.prompt;

        if (typeof input?.undo === 'function' && input.undo()) {
            return;
        }

        this.writePrompt(state.previous);
    },

    forgetPromptUndo() {
        clearTimeout(this.promptUndoTimer);
        this.promptUndoTimer = 0;
        this.promptUndoState = null;
    },

    /**
     * Write a deliberate replacement into the composer. The element enters
     * Lexical's history for it; a plain field has no history and is just set.
     */
    writePrompt(value) {
        const input = this.$refs.prompt;

        if (input && typeof input.replaceText === 'function') {
            input.replaceText(value);
        }

        this.prompt = value;
    },

    /** Rewrite the prompt in the composer into a fuller one. */
    async enhance() {
        if (!(this.prompt || '').trim()) {
            return;
        }

        await this.composePrompt('enhance', this.prompt);
    },

    /** Ask for a prompt outright, for an empty composer. */
    async surprise() {
        await this.composePrompt('generate');
    },

    async composePrompt(mode, prompt = null) {
        if (this.promptMode) {
            return;
        }

        this.promptMode = mode;

        try {
            const response = await api.post('/ai/prompts', {
                mode,
                tool: this.promptTool,
                ...(prompt === null ? {} : { prompt }),
            });

            const next = response.data?.prompt;

            if (!next) {
                throw new Error('empty prompt');
            }

            // Kept only once the write has gone through: an API error above
            // leaves the prompt, and any earlier "Undo", untouched.
            const previous = this.prompt || '';

            this.writePrompt(next);

            this.forgetPromptUndo();
            this.promptUndoState = { previous, next };
            this.promptUndoTimer = setTimeout(() => this.forgetPromptUndo(), this.promptUndoDelay);
        } catch (e) {
            // The api client toasts the server's own message when there is
            // one. When there is not -- a bare 404 because an admin switched
            // the feature off mid-session, or a malformed response -- it
            // stays silent, and a button that does nothing looks broken.
            if (!e?.response?.data?.message) {
                toast.error(__('Could not write a prompt. Please try again.'));
            }
        } finally {
            this.promptMode = null;
        }
    },
};
