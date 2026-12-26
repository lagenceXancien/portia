'use strict';

/**
 * « My tasks », A.1.2 (22/11/2026): the Chat's Agents waiting for me, an answer,
 * an approval or credits, each one opened in its conversation where its card is.
 */

import Alpine from 'alpinejs';
import api from './api';
import { oneAtATime } from '../base/one-at-a-time.js';
import { __ } from '../base/translate';
import { refusedForGood, serviceAway } from './agent-thread.js';
import { awaitsMe, isLate } from './task-pane.js';

const WHY = () => ({
    waiting_approval: __('Waits for your approval to go on.'),
    waiting_user: __('Waits for your answer to go on.'),
    waiting_budget: __('Its budget is not enough: add credits for it to go on.'),
});

/** What it asks to do, when the Agent said it (08/12). */
const asks = agent => (agent.status === 'waiting_approval' && agent.asks ? __('Asks your approval: :what').replace(':what', agent.asks) : '');

const WAITING = ['waiting_approval', 'waiting_user', 'waiting_budget'];
const LIVE = ['queued', 'running', 'reconciliation', 'paused'];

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
     * « Stop everything »: one's own works or, for the owner, all those of the workspace and its Routines. A stop is
     * final and this one takes several at once: it is pressed twice.
     */
    Alpine.data('stopEverything', (everyone = false) => ({
        armed: false,
        stopping: false,

        async stopAll() {
            if (!this.armed) {
                this.armed = true;
                return;
            }
            this.stopping = true;
            try {
                const { works, routines = 0 } = (await api.post('/missions/stop', { everyone })).data;
                const said = [
                    __('Works stopped: :count.').replace(':count', works),
                    ...(everyone ? [__('Routines paused: :count.').replace(':count', routines)] : []),
                ];
                window.toast?.success(said.join(' '));
                window.dispatchEvent(new CustomEvent('task-changed'));
            } catch (_) {
                window.toast?.error(__('Nothing was stopped. Try again.'));
            }
            this.armed = this.stopping = false;
        },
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
        showAllTodo: false,
        timer: null,

        init() {
            // Only an Agent at work changes the list by itself; the rest is told by an event (audit 22/12).
            this.timer = setInterval(() => {
                const shown = window.sidebar?.isOpen?.('work') && document.visibilityState === 'visible';
                if (shown && this.busy().length) { this.load(); }
            }, 30000);
        },

        destroy() {
            clearInterval(this.timer);
        },

        load: oneAtATime(async function () {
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
                    // An Agent's own step is already a row above; one of a process has only its task.
                    const listed = new Set(this.rows.map((row) => row.id));
                    this.todo = tasks.filter((task) => !task.metadata?.agent_mission
                        || (awaitsMe(task) && !listed.has(task.metadata.agent_mission)));
                }
            } finally {
                this.loading = false;
                this.loaded = true;
            }
        }),

        taskHref(task) {
            return `/app/work-folders/${task.folder_id}?tab=todo`;
        },

        /** « Projet · pour le 28 nov. » : where it lives and when it is due. */
        taskMeta(task) {
            const due = task.due_at ? __('due :date').replace(':date', new Date(task.due_at * 1000)
                .toLocaleDateString(document.documentElement.lang || undefined, { day: 'numeric', month: 'short' })) : '';
            return [task.folder_name, due].filter(Boolean).join(' · ');
        },

        late: (task) => isLate(task),
        awaits: (task) => awaitsMe(task),

        /**
         * The steps of the processes followed in this conversation (`runs`, their ids) come first, then what waits
         * for an answer, then the rest; in each, the late ones, the dated ones, then the others.
         */
        tasksOf(group, runs = []) {
            const groupOf = (task) => (runs.includes(task.metadata?.process_run) ? 'here' : (awaitsMe(task) ? 'yours' : 'todo'));
            return this.todo.filter((task) => groupOf(task) === group)
                .sort((left, right) => (left.due_at || Infinity) - (right.due_at || Infinity) || 0);
        },

        waitingIn(here, conversation) {
            return this.yours().filter((row) => Boolean(conversation && row.conversation_id === conversation) === here);
        },

        yours() { return this.rows.filter((row) => WAITING.includes(row.status)); },
        // A check that ended on a provider's error is an end, not work in progress (A.1.5).
        busy() { return this.rows.filter((row) => LIVE.includes(row.status) && !refusedForGood(row)); },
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
            if (refusedForGood(row)) { return __('Did not finish'); }
            if (LIVE.includes(row.status) && serviceAway(row)) { return __('Its service isn’t responding'); }
            if (row.status === 'reconciliation' && !row.repeated_error) { return __('Portia is checking what was done'); }
            if (row.status === 'paused') { return __('Paused'); }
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

        /** « 77 credits »: a number alone said nothing. */
        creditsText(row) {
            const cap = this.cap(row);
            return cap
                ? __(':spent credits of :cap').replace(':spent', this.credits(row)).replace(':cap', cap)
                : __(':count credits').replace(':count', this.credits(row));
        },

        share(row) {
            const cap = this.cap(row);
            return cap ? Math.min(100, Math.round((this.credits(row) / cap) * 100)) : 0;
        },

        href: hrefOf,
    }));
}
