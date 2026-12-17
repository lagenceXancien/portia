'use strict';

import Alpine from 'alpinejs';
import { appActionSentence, operationFields } from './agent-operations.js';

/**
 * The card the user answers when the model wants to use a connector tool
 * that needs approval.
 *
 * Shows what the tool would be called with before anything runs -- the
 * arguments are the model's, and may have been steered by what an earlier
 * tool returned, so the user judges the actual call, not the tool's name.
 *
 * The answer goes out through the same window events as the clarifying
 * questions card, for the same reason: the request that resumes the turn
 * needs the conversation's model and assistant, which only chat.js knows.
 * The server accepts only the decisions below; the call it makes uses the
 * arguments stored on the message, never anything sent back from here.
 */
export function connectorApproval() {
    Alpine.data('connectorApproval', (messageId, part) => ({
        messageId,
        part,
        isSubmitting: false,

        init() {
            // The composer is hidden while this is up; focus lands here so
            // Escape works straight away.
            this.$nextTick(() => this.$refs.card?.focus());
        },

        /** What the call would send, as label/value rows: never JSON. */
        get fields() {
            return operationFields({ arguments: this.part.params || {} });
        },

        /** What allowing it does, when the action's name tells. */
        get action() {
            return String(this.part.name).startsWith('composio__') ? appActionSentence(this.part.name) : null;
        },

        /**
         * A Composio action is only named by its English key ("Send email"):
         * the app's name alone, the rows say the rest.
         */
        get subtitle() {
            const name = this.getConnectorToolName(this.part);
            return String(this.part.name).startsWith('composio__') ? name.split(' : ')[0] : name;
        },

        /** "allow_once", "always" or "deny". */
        decide(decision) {
            if (this.isSubmitting) {
                return;
            }

            this.isSubmitting = decision;

            this.$dispatch('questions:submit', {
                messageId: this.messageId,
                payload: { decision },
            });
        },

        /**
         * Close the card without an answer: the call is refused and nothing
         * is generated, so the user takes the next turn in their own words.
         */
        dismiss() {
            if (this.isSubmitting) {
                return;
            }

            this.isSubmitting = 'dismiss';
            this.$dispatch('questions:dismiss', { messageId: this.messageId });
        },
    }));
}
