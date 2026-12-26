'use strict';

import api from './api';
import { oneAtATime } from '../base/one-at-a-time.js';
import { __ } from '../base/translate';
import { answerStep, awaitsMe, isQuestion, processKind } from './task-pane.js';
import { folderProcesses, runChatHref, runProgress } from './process-runs.js';

/** The steps of a run in reading order, as its card reads them. */
const reader = folderProcesses('');

/**
 * What waits for me, read once per page (lot 11.3 of « Projets », screen 20): the Chat's home lists it and sets it
 * right there, the sidebar's « Chat » counts it. The decisions are those of « My tasks » (a process's step or an
 * Agent's approval), the answers awaited those of the workflows I launched.
 */
export function waitingStore() {
    return {
        loaded: false,
        loading: false,
        tasks: [],
        // The Chat's Agents waiting for me (A.1.3, 22/11): their answer, approval or credits.
        agents: [],
        alerts: [],
        runs: [],
        runsTotal: 0,
        blockedCount: 0,
        waitingCount: 0,
        suggested: [],
        // Whether I make processes (20/11): the owner, or whoever the owner allowed.
        makesProcesses: false,
        me: null,
        busy: false,
        // The word of a refusal, by task; the task whose refusal is being written.
        reasons: {},
        refusing: null,

        load: oneAtATime(async function () {
            this.loading = true;
            try {
                const [tasks, mine, agents, alerts] = await Promise.all([
                    api.get('/work-folder-tasks/mine', { view: 'todo' }, { errorHandler: false }).then((r) => r.data?.data || []).catch(() => []),
                    api.get('/processes/runs/mine', {}, { errorHandler: false }).then((r) => r.data || {}).catch(() => ({})),
                    api.get('/missions', { waiting: 1 }, { errorHandler: false }).then((r) => r.data?.data || []).catch(() => []),
                    api.get('/operational-alerts', {}, { errorHandler: false }).then((r) => r.data?.data || []).catch(() => []),
                ]);
                this.agents = agents;
                this.alerts = alerts;
                // An Agent that waits is one thing to answer, not its row and its task.
                const waiting = new Set(agents.map((agent) => agent.id));
                this.tasks = tasks.filter((task) => awaitsMe(task) && !waiting.has(task.metadata?.agent_mission));
                this.runs = mine.runs || [];
                this.runsTotal = Number(mine.total ?? this.runs.length);
                this.blockedCount = Number(mine.blocked_count ?? this.runs.filter((run) => run.status === 'blocked').length);
                this.waitingCount = Number(mine.waiting_count ?? this.runs.filter((run) => run.status !== 'blocked' && run.waits_for_me).length);
                this.suggested = mine.suggested || [];
                this.makesProcesses = mine.makes_processes === true;
                this.me = mine.me || null;
            } finally {
                this.loading = false;
                this.loaded = true;
            }
        }),

        openRunsPane() {
            if (typeof window !== 'undefined') {
                window.dispatchEvent(new CustomEvent('runs-pane-open'));
                window.sidebar?.open('runs');
            }
        },

        clientWaits() {
            // Avoid showing a duplicate client-wait card when a real client task already exists in Mes tâches.
            const coveredRuns = new Set(
                this.tasks
                    .filter((task) => processKind(task) === 'client' && task.metadata?.process_run)
                    .map((task) => task.metadata.process_run),
            );
            return this.runs.filter((run) => run.client_waiting && !coveredRuns.has(run.id));
        },

        count() {
            return this.tasks.length + this.clientWaits().length;
        },

        /** What the home, the Chat's header and its Tasks panel all count (audit 22/12: 1 here, 29 there). */
        attention() {
            return this.agents.length + this.tasks.length;
        },

        /** The navigation's number on « Mes tâches », where all of it is settled now (A.1.2-3): tasks, Agents and alerts. */
        navCount() {
            return this.count() + this.agents.length + this.alerts.length;
        },

        /** The home replaces the Chat's welcome once something waits or runs. */
        shown() {
            // Chat V2 (23/11): the Agents waiting for the person count too, as « Waits for you » shows them.
            return this.loaded && (this.navCount() > 0 || this.runsTotal > 0 || this.runs.length > 0);
        },

        progress(run) {
            return runProgress(reader.steps(run), run);
        },

        /** A segment of a run's bar: done, under way, or still to come. */
        dot(item) {
            if (['done', 'skipped'].includes(item.step?.status) || item.step?.not_asked) return 'done';
            return ['active', 'blocked'].includes(item.step?.status) ? 'now' : 'todo';
        },

        /** Where a task is answered in full: the conversation its process is followed in, else its project. */
        href(task) {
            const run = this.runs.find((one) => one.id === task.metadata?.process_run);
            return run ? this.runHref(run) : `/app/work-folders/${task.folder_id}?tab=todo`;
        },

        /** Whose answer a workflow waits for, as written in it (19/11): « l’assureur », « le client »… */
        awaitedFrom(run) {
            const node = (run.nodes || []).find((one) => one.type === 'client' && ['active', 'blocked'].includes(run.steps?.[one.id]?.status));
            return node?.config?.from || '';
        },

        runHref(run) {
            return runChatHref(run, this.me);
        },

        /** Answered here: a plain approval (no mail to read first), a choice, a designation, an Agent's approval. */
        answersHere(task) {
            const kind = processKind(task);
            if (isQuestion(task) || !['approval', 'choice', 'designate'].includes(kind)) return false;
            return !(kind === 'approval' && task.metadata?.process_mail);
        },

        taskIcon(task) {
            if (this.isAgent(task)) return 'ti-sparkles';
            return {
                client: 'ti-mail',
                access: 'ti-user-plus',
                incident: 'ti-alert-circle',
            }[processKind(task)] || 'ti-circle-check';
        },

        isAgent(task) {
            return Boolean(task.metadata?.agent_mission);
        },

        kind(task) {
            return processKind(task);
        },

        meta(task) {
            const from = this.isAgent(task) ? __('Agent work') : (task.metadata?.process_name || '');
            return [from, task.folder_name].filter(Boolean).join(' · ');
        },

        async answer(task, action, extra = {}) {
            if (this.busy) return;
            this.busy = true;
            try {
                if (await answerStep(task, action, { reason: this.reasons[task.id] || '', ...extra })) {
                    this.refusing = null;
                    await this.load();
                }
            } finally {
                this.busy = false;
            }
        },

        /** Refusing needs a word (the person who redoes the step reads it): the first click asks for it. */
        refuse(task) {
            if (this.refusing !== task.id) {
                this.refusing = task.id;
                return;
            }
            this.answer(task, 'refuse');
        },
    };
}

/**
 * Searchable, filterable, paginated right drawer (in existing #sidebar, data-pane="runs")
 * for browsing all live process runs from Projects › En cours (scales cleanly to 1,000+ runs).
 */
export function projectsRunsPane() {
    return {
        runs: [],
        me: null,
        total: 0,
        blockedCount: 0,
        waitingCount: 0,
        filteredTotal: 0,
        hasMore: false,
        q: '',
        filter: 'all',
        limit: 20,
        loading: false,
        loadingMore: false,
        loaded: false,
        _timer: null,
        _req: 0,
        _onOpen: null,

        init() {
            this._onOpen = () => this.fetchRuns(true);
            window.addEventListener('runs-pane-open', this._onOpen);
            if (window.sidebar?.isOpen('runs')) {
                this.fetchRuns(true);
            }
        },

        destroy() {
            clearTimeout(this._timer);
            if (this._onOpen) {
                window.removeEventListener('runs-pane-open', this._onOpen);
                this._onOpen = null;
            }
        },

        async setFilter(next) {
            if (this.filter === next && this.loaded) return;
            this.filter = next;
            await this.fetchRuns(true);
        },

        onQueryInput() {
            clearTimeout(this._timer);
            this._timer = setTimeout(() => this.fetchRuns(true), 200);
        },

        async clearQuery() {
            clearTimeout(this._timer);
            this.q = '';
            await this.fetchRuns(true);
        },

        async fetchRuns(reset = true) {
            const req = ++this._req;
            const offset = reset ? 0 : this.runs.length;
            if (reset) this.loading = true;
            else this.loadingMore = true;
            try {
                const response = await api.get('/processes/runs/mine', {
                    q: this.q.trim(),
                    filter: this.filter,
                    limit: this.limit,
                    offset,
                }, { errorHandler: false });
                if (req !== this._req) return;
                const data = response.data || {};
                const page = data.runs || [];
                this.me = data.me || this.me;
                this.runs = reset ? page : [...this.runs, ...page];
                this.total = Number(data.total ?? this.runs.length);
                this.blockedCount = Number(data.blocked_count ?? 0);
                this.waitingCount = Number(data.waiting_count ?? 0);
                this.filteredTotal = Number(data.filtered_total ?? this.runs.length);
                this.hasMore = Boolean(data.has_more);
            } finally {
                if (req === this._req) {
                    this.loading = false;
                    this.loadingMore = false;
                    this.loaded = true;
                }
            }
        },

        async loadMore() {
            if (!this.hasMore || this.loadingMore || this.loading) return;
            await this.fetchRuns(false);
        },

        progress(run) {
            return runProgress(reader.steps(run), run);
        },

        runHref(run) {
            return runChatHref(run, this.me);
        },

        close() {
            window.sidebar?.close();
        },
    };
}
