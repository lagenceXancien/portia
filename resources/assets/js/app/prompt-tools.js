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
            input.focus?.();
            return;
        }

        this.writePrompt(state.previous);
        input?.focus?.();
    },

    /** Counts every drop of the state, so a request can tell one happened while it ran. */
    promptUndoEpoch: 0,

    forgetPromptUndo() {
        clearTimeout(this.promptUndoTimer);
        this.promptUndoTimer = 0;
        this.promptUndoState = null;
        this.promptUndoEpoch += 1;
    },

    /** Offer "Undo" for the delay. */
    offerPromptUndo(state) {
        clearTimeout(this.promptUndoTimer);
        this.promptUndoState = state;
        this.promptUndoTimer = setTimeout(() => this.forgetPromptUndo(), this.promptUndoDelay);
    },

    /**
     * Drop "Undo" for good: on submit, when a template is applied, on a real
     * keystroke in the field. Given a keydown, a bare modifier does not count:
     * Shift or Ctrl alone writes nothing.
     */
    clearPromptUndo(event = null) {
        // Moving around the text, or out of it, changes nothing: « Undo » stays.
        if (event && ['Shift', 'Control', 'Alt', 'Meta', 'Tab', 'Escape', 'ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown',
            'Home', 'End', 'PageUp', 'PageDown', 'CapsLock'].includes(event.key)) {
            return;
        }

        this.forgetPromptUndo();
    },

    /**
     * The state goes as soon as the prompt is not what the replacement wrote,
     * so restoring the same text later cannot bring "Undo" back to overwrite
     * what came in between.
     */
    syncPromptUndo(value) {
        if (this.promptUndoState && value !== this.promptUndoState.next) {
            this.forgetPromptUndo();
        }
    },

    /** Called once by the tools row (media-composer.twig): watch the prompt and the template. */
    watchPromptUndo() {
        this.$watch('prompt', (value) => this.syncPromptUndo(value));
        this.$watch('selectedTemplate', () => this.clearPromptUndo());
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

        // "Undo" cannot be clicked under a running request. The earlier one is
        // put back below only if the request fails and nothing else dropped it.
        const earlier = this.promptUndoState;
        this.forgetPromptUndo();
        const epoch = this.promptUndoEpoch;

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

            this.offerPromptUndo({ previous, next });
        } catch (e) {
            if (earlier && epoch === this.promptUndoEpoch && this.prompt === earlier.next) {
                this.offerPromptUndo(earlier);
            }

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
