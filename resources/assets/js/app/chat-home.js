'use strict';

import api from './api';
import { __ } from '../base/translate';
import { answerStep, isDecision, isQuestion, processKind } from './task-pane.js';
import { folderProcesses, runProgress } from './process-runs.js';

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
        runs: [],
        suggested: [],
        me: null,
        busy: false,
        // The word of a refusal, by task; the task whose refusal is being written.
        reasons: {},
        refusing: null,

        async load() {
            if (this.loading) return;
            this.loading = true;
            try {
                const [tasks, mine] = await Promise.all([
                    api.get('/work-folder-tasks/mine', { view: 'todo' }, { errorHandler: false }).then((r) => r.data?.data || []).catch(() => []),
                    api.get('/processes/runs/mine', {}, { errorHandler: false }).then((r) => r.data || {}).catch(() => ({})),
                ]);
                this.tasks = tasks.filter((task) => isDecision(task) || isQuestion(task) || ['share', 'ask'].includes(processKind(task)));
                this.runs = mine.runs || [];
                this.suggested = mine.suggested || [];
                this.me = mine.me || null;
            } finally {
                this.loading = false;
                this.loaded = true;
            }
        },

        clientWaits() {
            return this.runs.filter((run) => run.client_waiting);
        },

        count() {
            return this.tasks.length + this.clientWaits().length;
        },

        /** The home replaces the Chat's welcome once something waits or runs. */
        shown() {
            return this.loaded && (this.count() > 0 || this.runs.length > 0);
        },

        progress(run) {
            return runProgress(reader.steps(run));
        },

        /** A segment of a run's bar: done, under way, or still to come. */
        dot(item) {
            if (['done', 'skipped'].includes(item.step?.status) || item.step?.not_asked) return 'done';
            return ['active', 'blocked'].includes(item.step?.status) ? 'now' : 'todo';
        },

        /** Where a task is answered in full: the conversation its workflow was launched from by me, else its project. */
        href(task) {
            const run = this.runs.find((one) => one.id === task.metadata?.process_run);
            return run?.conversation_id && run.launcher_id === this.me
                ? `/app/chat/${run.conversation_id}`
                : `/app/work-folders/${task.folder_id}?tab=todo`;
        },

        /** Whose answer a workflow waits for, as written in it (19/11): « l’assureur », « le client »… */
        awaitedFrom(run) {
            const node = (run.nodes || []).find((one) => one.type === 'client' && ['active', 'blocked'].includes(run.steps?.[one.id]?.status));
            return node?.config?.from || '';
        },

        runHref(run) {
            return run.conversation_id && run.launcher_id === this.me
                ? `/app/chat/${run.conversation_id}`
                : `/app/work-folders/${run.project.id}?tab=todo`;
        },

        /** Answered here: a plain approval (no mail to read first), a choice, a designation, an Agent's approval. */
        answersHere(task) {
            const kind = processKind(task);
            if (isQuestion(task) || ['share', 'ask'].includes(kind)) return false;
            return !(kind === 'approval' && task.metadata?.process_mail);
        },

        isAgent(task) {
            return Boolean(task.metadata?.agent_mission);
        },

        kind(task) {
            return processKind(task);
        },

        meta(task) {
            const from = this.isAgent(task) ? __('Agent work') : (task.metadata?.process_name ? `${__('Workflow')} ${task.metadata.process_name}` : '');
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
