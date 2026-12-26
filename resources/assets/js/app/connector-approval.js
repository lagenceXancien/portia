'use strict';

import Alpine from 'alpinejs';
import { __ } from '../base/translate';
import { appActionSentence, lastingAllowed, operationFields } from './agent-operations.js';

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
        refusing: false,
        reason: '',
        // The card may land under a click meant for what was there: nothing is taken during its first second.
        armed: false,

        init() {
            // The composer is hidden while this is up; focus lands here so
            // Escape works straight away.
            this.$nextTick(() => this.$refs.card?.focus({ preventScroll: true }));
            setTimeout(() => { this.armed = true; }, 1000);
        },

        /** What the call would send, as label/value rows: never JSON. */
        get fields() {
            return operationFields({ arguments: this.part.params || {} });
        },

        /** The action's own name: the key of a personal connector's tool is generated and says nothing. */
        get actionName() {
            return this.config.connectorTools?.[this.part.name]?.action || this.part.name;
        },

        /** What allowing it does, always in words: from the call itself, else from the tool's name. */
        get action() {
            const tool = this.config.connectorTools?.[this.part.name];
            return appActionSentence(this.actionName, this.part.params)
                || (tool ? __('Allow “:action” in :app?').replace(':action', tool.name).replace(':app', tool.connector) : null);
        },

        /** « Always allow » is not offered for what cannot be undone; the server holds the same rule. */
        get lasting() {
            return lastingAllowed(this.actionName, this.part.params);
        },

        /**
         * A Composio action is only named by its English key ("Send email"):
         * the app's name alone, the rows say the rest.
         */
        get subtitle() {
            const name = this.getConnectorToolName(this.part);
            return String(this.part.name).startsWith('composio__') ? name.split(' : ')[0] : name;
        },

        /** "allow_once", "always" or "deny". Asked together with others, the answers leave once each has its own. */
        decide(decision) {
            if (this.isSubmitting || !this.armed) {
                return;
            }

            this.isSubmitting = decision;
            this.refusing = false;
            const reason = decision === 'deny' ? this.reason.trim() : '';

            this.$dispatch('questions:submit', {
                messageId: this.messageId,
                callId: this.part.id,
                payload: reason ? { decision, reason } : { decision },
            });
        },

        /** Answered, but others still wait: the person may change their mind until the last one. */
        get isHeld() {
            return !!this.isSubmitting && !!this.approvalAnswers?.[this.part.id];
        },

        reconsider() {
            this.isSubmitting = false;
            this.$dispatch('questions:reconsider', { callId: this.part.id });
        },

        /**
         * Close the card without an answer: the call is refused and nothing
         * is generated, so the user takes the next turn in their own words.
         */
        dismiss() {
            if (this.isSubmitting || !this.armed) {
                return;
            }

            this.isSubmitting = 'dismiss';
            this.$dispatch('questions:dismiss', { messageId: this.messageId });
        },
    }));
}
