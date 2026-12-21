'use strict';

/**
 * « My tasks », A.1.2 (22/11/2026): the Chat's Agents waiting for me, an answer,
 * an approval or credits, each one opened in its conversation where its card is.
 */

import Alpine from 'alpinejs';
import api from './api';
import { __ } from '../base/translate';
import { refusedForGood } from './agent-thread.js';

const WHY = () => ({
    waiting_approval: __('Waits for your approval to go on.'),
    waiting_user: __('Waits for your answer to go on.'),
    waiting_budget: __('Has used its whole budget: add credits for it to go on.'),
});

/** What it asks to do, when the Agent said it (08/12). */
const asks = agent => (agent.status === 'waiting_approval' && agent.asks ? __('Asks your approval: :what').replace(':what', agent.asks) : '');

const WAITING = ['waiting_approval', 'waiting_user', 'waiting_budget'];
const LIVE = ['queued', 'running', 'reconciliation'];

/** Where a work is read: its conversation, else its page. */
function hrefOf(agent) {
    return agent.conversation_id ? `/app/chat/${agent.conversation_id}` : `/app/missions?mission_id=${agent.id}`;
}

export function agentsWaitingView() {
    Alpine.data('agentsWaiting', () => ({
        agents: [],

        async init() {
            try {
                const response = await api.get('/missions?waiting=1');
                this.agents = response.data?.data ?? [];
            } catch {
                this.agents = [];
            }
        },

        why(agent) {
            return asks(agent) || WHY()[agent.status] || '';
        },

        href: hrefOf,
    }));

    /**
     * The Chat's right panel, « Agents at work » (A.1.3, 22/11): this person's Agents
     * across projects, the ones waiting for them first, then the busy ones, then
     * what ended within seven days. A row opens the work's conversation.
     */
    Alpine.data('agentsAtWork', () => ({
        rows: [],
        // Chat V2 (23/11): « To do », the tasks given to me, beside the Agents; an Agent's own step is already a row above.
        todo: [],
        loaded: false,
        loading: false,
        showAll: false,

        async load() {
            if (this.loading) {
                return;
            }
            this.loading = true;
            try {
                const [rows, tasks] = await Promise.all([
                    api.get('/missions', { at_work: 1 }, { errorHandler: false }).then((r) => r.data?.data ?? null).catch(() => null),
                    api.get('/work-folder-tasks/mine', { view: 'todo' }, { errorHandler: false }).then((r) => r.data?.data ?? null).catch(() => null),
                ]);
                if (Array.isArray(rows)) {
                    this.rows = rows;
                }
                if (Array.isArray(tasks)) {
                    this.todo = tasks.filter((task) => !task.metadata?.agent_mission);
                }
            } finally {
                this.loading = false;
                this.loaded = true;
            }
        },

        taskHref(task) {
            return `/app/work-folders/${task.folder_id}?tab=todo`;
        },

        /** « Projet · pour le 28 nov. » : where it lives and when it is due. */
        taskMeta(task) {
            const due = task.due_at ? __('due :date').replace(':date', new Date(task.due_at * 1000)
                .toLocaleDateString(document.documentElement.lang || undefined, { day: 'numeric', month: 'short' })) : '';
            return [task.folder_name, due].filter(Boolean).join(' · ');
        },

        yours() { return this.rows.filter((row) => WAITING.includes(row.status)); },
        // A check that ended on a provider's error is an end, not work in progress (A.1.5).
        busy() { return this.rows.filter((row) => LIVE.includes(row.status) && !(row.status === 'reconciliation' && refusedForGood(row.error))); },
        ended() { return this.rows.filter((row) => !WAITING.includes(row.status) && !this.busy().includes(row)); },

        initials(row) {
            const words = (row.agent_label || __('Agent')).trim().split(/\s+/);
            return (words[0][0] + (words[1]?.[0] || words[0][1] || '')).toUpperCase();
        },

        title(row) {
            const first = (row.prompt || '').split('\n')[0].trim();
            if (row.agent_label && (!first || /^(?:l['’]utilisateur|the user)\b/i.test(first))) {
                return row.agent_label;
            }
            return first || row.agent_label || __('Agent');
        },

        state(row) {
            if (WAITING.includes(row.status)) { return asks(row) || WHY()[row.status]; }
            if (row.status === 'reconciliation' && refusedForGood(row.error)) { return __('Did not finish'); }
            if (row.status === 'reconciliation') { return __('Portia is checking what was done'); }
            if (LIVE.includes(row.status)) { return __('Working'); }
            if (row.status === 'succeeded') { return __('Done'); }
            if (row.status === 'cancelled') { return __('Stopped'); }
            return __('Did not finish');
        },

        /** Whose conversation a waiting row is (21/12): one from another chat read as this chat's stale state. */
        where(row, current) {
            if (!row.conversation_id) { return ''; }
            return row.conversation_id === current ? __('This conversation') : __('Another conversation');
        },

        when(row) {
            const at = (row.finished_at || row.created_at) * 1000;
            return new Date(at).toLocaleDateString(document.documentElement.lang || undefined, { day: 'numeric', month: 'short' });
        },

        credits(row) {
            return Math.round(Number(row.committed_credits) || 0);
        },

        /** A cap only when the person signed one: an automatic slice is no limit to show. */
        cap(row) {
            return !row.auto_budget && Number(row.credit_cap) > 0 ? Math.round(Number(row.credit_cap)) : null;
        },

        share(row) {
            const cap = this.cap(row);
            return cap ? Math.min(100, Math.round((this.credits(row) / cap) * 100)) : 0;
        },

        href: hrefOf,
    }));
}
