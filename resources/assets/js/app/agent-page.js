'use strict';

import Alpine from 'alpinejs';
import api from './api.js';
import { __, p__ } from '../base/translate';
import { friendlyError, statusLabel } from './missions.js';

/** An Agent's own page (lot 6, 25/12): its works, its Routines and its memories, as this reader may see them. */
export function agentPageView() {
    Alpine.data('agentPage', (agent) => ({
        agent,
        statusLabel,
        works: null,
        next: null,
        routines: null,
        memories: null,
        journal: null,
        journalNext: null,
        undoing: null,
        busy: false,

        init() {
            this.more();
            this.moreJournal();
            this.read('/missions/triggers').then((rows) => {
                this.routines = rows.filter((row) => row.payload?.mission?.agent_id === agent.id);
            });
            // ponytail: the first 100 memories the reader sees; a filter on the server if a workspace keeps more.
            this.read('/library/memories', { limit: 100 }).then((rows) => {
                this.memories = rows.filter((row) => row.agent?.id === agent.id);
            });
        },

        async read(path, params = {}) {
            try {
                return (await api.get(path, params)).data?.data || [];
            } catch {
                return [];
            }
        },

        async more() {
            this.busy = true;
            try {
                const { data } = await api.get('/missions', { agent: agent.id, offset: this.next || 0 });
                this.works = [...(this.works || []), ...(data?.data || [])];
                this.next = data?.next_offset || null;
            } catch {
                this.works ||= [];
            } finally {
                this.busy = false;
            }
        },

        async moreJournal() {
            try {
                const asked = { agent: agent.id, ...(this.journalNext ? { before: this.journalNext } : {}) };
                const { data } = await api.get('/missions/journal', asked);
                this.journal = [...(this.journal || []), ...(data?.data || [])];
                this.journalNext = data?.next || null;
            } catch {
                this.journal ||= [];
            }
        },

        /** « Done · you allowed it »: how an action ended, and who let it go. */
        outcome(action) {
            const how = {
                done: p__('process', 'Done'), undone: p__('journal', 'Undone'), rejected: p__('process', 'Refused'),
                failed: __('Did not succeed'), reconciliation: __('To be checked'),
            }[action.status];
            const who = action.status === 'rejected' ? '' : {
                you: __('you allowed it'), someone: __('a colleague allowed it'),
            }[action.decided];

            return [how, who].filter(Boolean).join(' · ');
        },

        async undo(action) {
            this.undoing = action.id;
            try {
                const { data } = await api.post(`/missions/${action.work_id}/operations/${action.id}/undo`, {}, { errorHandler: false });
                Object.assign(action, data);
            } catch (error) {
                window.toast?.error(friendlyError(error));
            } finally {
                this.undoing = null;
            }
        },

        /** The lines on screen, as a table to keep or to hand over. */
        exportJournal() {
            const cell = (value) => {
                // A spreadsheet runs what starts like a formula: an Agent's words must not.
                const text = String(value ?? '').replace(/^(?=[=+\-@\t\r])/, "'");

                return `"${text.replaceAll('"', '""')}"`;
            };
            const lines = [[__('Date'), __('Agent'), __('Action'), __('Result')],
                ...this.journal.map((row) => [new Date(row.at * 1000).toLocaleString(), row.agent, row.what, this.outcome(row)])];
            const file = new Blob([`\uFEFF${lines.map((line) => line.map(cell).join(';')).join('\r\n')}`], { type: 'text/csv' });
            const link = document.createElement('a');
            link.href = URL.createObjectURL(file);
            link.download = `${agent.name}.csv`;
            link.click();
            URL.revokeObjectURL(link.href);
        },

        href(work) {
            return work.conversation_id ? `/app/chat/${work.conversation_id}` : `/app/missions?mission_id=${work.id}`;
        },
    }));
}
