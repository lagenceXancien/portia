'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { ItemState, isInFlight } from './item-state';

/**
 * The card a mother conversation shows for the child it started (linked
 * conversations, 16/12). It reads the child until it has answered: the state
 * drives « In progress… » / « Done », and the child's last answer, cut short by
 * the server, comes back here as the note.
 */
export function linkedConversation() {
    Alpine.data('linkedConversation', (part) => {
        let result = {};
        try {
            result = JSON.parse(part?.result || '{}') || {};
        } catch (e) { /* An unreadable result reads as « continued here ». */ }

        return {
            childId: result.choice === 'new' ? result.conversation_id : null,
            title: result.title || '',
            model: result.model || '',
            state: ItemState.PROCESSING,
            note: '',
            timer: null,

            get running() {
                return isInFlight(this.state);
            },

            get failed() {
                return this.state === ItemState.FAILED;
            },

            init() {
                if (this.childId) {
                    this.read();
                }
            },

            destroy() {
                clearTimeout(this.timer);
            },

            async read() {
                try {
                    const response = await api.get(`/library/conversations/${this.childId}`, {}, { errorHandler: false, cache: 'no-store' });
                    const child = response.data || {};
                    this.state = child.state;
                    this.title = child.title || this.title;
                    // Plain words: the preview is the answer's markdown, cut short.
                    this.note = String(child.preview || '').replace(/[#*_`>|]+/g, '').replace(/\s+/g, ' ').trim();
                    // The sidebar row, when listed, follows the same reading.
                    if (this.$store.recents?.find(child.id)) {
                        this.$store.recents.upsert(child);
                    }
                } catch (e) {
                    // A child deleted since: nothing more to follow.
                    this.state = ItemState.COMPLETED;
                }

                if (this.running) {
                    this.timer = setTimeout(() => this.read(), 4000);
                }
            },
        };
    });
}
