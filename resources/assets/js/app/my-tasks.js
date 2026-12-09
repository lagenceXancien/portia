'use strict';

/**
 * « My tasks », lot 2 of the redesign (09/11/2026): the screen opened in the morning.
 *
 * Three tabs: what I must do, what I'm waiting on others for, what I did.
 * What I must do is read by moment: the decisions a process waits for first,
 * then late, today, this week, later, without a date. A task opens in the card
 * on the right (js/app/task-pane.js); one is added without leaving the list.
 */

import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';
import { __, p__ } from '../base/translate';
import { answerStep, isDecision, isIncident, isLate, isQuestion, openTaskCard, processKind, waitsForAnswer } from './task-pane.js';

export const GROUPS = ['late', 'today', 'week', 'later', 'none'];

const DAY = 86400000;

/** Where a task falls: late, today, within seven days, later, or without a date. */
export function dueGroup(task, now = new Date()) {
    if (!task?.due_at) {
        return 'none';
    }
    const today = new Date(now).setHours(0, 0, 0, 0);
    const due = task.due_at * 1000;
    if (due < today) {
        return 'late';
    }
    if (due < today + DAY) {
        return 'today';
    }

    return due < today + 7 * DAY ? 'week' : 'later';
}

/** « Client › Project », or the folder alone. */
export function folderPath(task) {
    return [task?.folder_parent_name, task?.folder_name].filter(Boolean).join(' › ');
}

/**
 * The process a task comes from, unless its folder already bears that name (recette 09/11: a process's
 * project is named after it, and « Essai X › Essai X · Essai X » said the same thing three times).
 */
export function stepLabel(task) {
    const name = String(task?.metadata?.process_name || '').trim();
    const same = (other) => String(other || '').trim().toLowerCase() === name.toLowerCase();

    return name && !same(task?.folder_name) && !same(task?.folder_parent_name) ? name : '';
}

/** The task kept by the search and the filters chosen. */
export function matches(task, query = '', filters = {}) {
    const words = String(query || '').trim().toLowerCase();
    if (words && !`${task.title} ${folderPath(task)} ${task.metadata?.process_name || ''}`.toLowerCase().includes(words)) {
        return false;
    }
    if (filters.folder && task.folder_id !== filters.folder) {
        return false;
    }
    if (filters.process && (task.metadata?.process_name || '') !== filters.process) {
        return false;
    }

    return !filters.priority || task.priority === filters.priority;
}

/** What the filters offer: the folders and processes of the tasks listed, once each. */
export function filterChoices(tasks) {
    const folders = new Map();
    const processes = new Set();
    tasks.forEach((task) => {
        folders.set(task.folder_id, folderPath(task));
        if (task.metadata?.process_name) {
            processes.add(task.metadata.process_name);
        }
    });

    return {
        folders: [...folders].map(([id, label]) => ({ id, label })).sort((left, right) => left.label.localeCompare(right.label)),
        processes: [...processes].sort((left, right) => left.localeCompare(right)),
    };
}

/** Today, as a task's due date is written (Y-m-d, local). */
export function todayDate(now = new Date()) {
    const day = new Date(now);

    return `${day.getFullYear()}-${String(day.getMonth() + 1).padStart(2, '0')}-${String(day.getDate()).padStart(2, '0')}`;
}

const STORE = 'my-tasks:collapsed';

function readCollapsed() {
    try {
        return JSON.parse(localStorage.getItem(STORE) || '{}') || {};
    } catch {
        return {};
    }
}

export function myTasksView() {
    Alpine.data('myTasks', () => ({
        view: 'todo',
        lists: { todo: [], waiting: [], done: [] },
        loaded: { todo: false, waiting: false, done: false },
        query: '',
        filters: { folder: '', process: '', priority: '' },
        menu: null,
        // The groups the person folded, remembered; none by default, so no task hides.
        collapsed: readCollapsed(),
        reasons: {},
        busy: false,
        openTaskId: null,
        adding: null,
        draft: '',
        saving: false,
        personal: null,

        init() {
            this.load('todo');
            this.load('waiting');
            // What the card saved or answered: the lists again, a step may have opened the next one.
            window.addEventListener('task-changed', () => {
                ['todo', 'waiting', 'done'].filter((view) => this.loaded[view]).forEach((view) => this.load(view));
            });
            window.addEventListener('sidebar-change', (event) => {
                if (!event.detail?.open || event.detail?.key !== 'task') {
                    this.openTaskId = null;
                }
            });
        },

        async load(view) {
            try {
                const response = await api.get('/work-folder-tasks/mine', { view }, { errorHandler: false });
                this.lists[view] = response.data.data || [];
            } catch {
                toast.error(__('The tasks could not be read. Reload the page to try again.'));
            } finally {
                this.loaded[view] = true;
            }
        },

        show(view) {
            this.view = view;
            this.menu = null;
            this.filters = { folder: '', process: '', priority: '' };
            if (!this.loaded[view]) {
                this.load(view);
            }
        },

        count(view) {
            return this.lists[view].length;
        },

        shown() {
            return this.lists[this.view].filter((task) => matches(task, this.query, this.filters));
        },

        decisions() {
            return this.view === 'todo' ? this.shown().filter((task) => isDecision(task) || isQuestion(task) || isIncident(task)) : [];
        },

        groups() {
            const plain = this.view === 'todo' ? this.shown().filter((task) => !isDecision(task) && !isQuestion(task) && !isIncident(task)) : this.shown();
            const labels = {
                late: p__('task-group', 'Late'),
                today: p__('task-group', 'Today'),
                week: p__('task-group', 'This week'),
                later: p__('task-group', 'Later'),
                none: p__('task-group', 'No date'),
            };

            return GROUPS
                .map((key) => ({ key, label: labels[key], tasks: plain.filter((task) => dueGroup(task) === key) }))
                .filter((group) => group.tasks.length > 0 || (group.key === 'today' && this.view === 'todo' && !this.filtered()));
        },

        toggle(key) {
            this.collapsed = { ...this.collapsed, [key]: !this.collapsed[key] };
            try {
                localStorage.setItem(STORE, JSON.stringify(this.collapsed));
            } catch { /* kept for this visit only */ }
        },

        choices() {
            return filterChoices(this.lists[this.view]);
        },

        filtered() {
            return Boolean(this.query.trim() || this.filters.folder || this.filters.process || this.filters.priority);
        },

        choose(filter, value) {
            this.filters = { ...this.filters, [filter]: this.filters[filter] === value ? '' : value };
            this.menu = null;
        },

        folderLabel(id) {
            return this.choices().folders.find((folder) => folder.id === id)?.label || '';
        },

        priorityLabel(priority) {
            return {
                urgent: p__('input-value', 'Urgent'),
                high: p__('input-value', 'Major'),
                normal: p__('input-value', 'Normal'),
                low: p__('input-value', 'Minor'),
            }[priority] || '';
        },

        priorityIcon(task) {
            return { urgent: 'ti-alert-square-rounded text-failure', high: 'ti-arrow-up text-alert' }[task.priority] || '';
        },

        path(task) {
            return folderPath(task);
        },

        late(task) {
            return isLate(task);
        },

        when(task) {
            if (!task.due_at) {
                return '';
            }
            const group = dueGroup(task);
            if (group === 'today') {
                return p__('task-group', 'Today');
            }
            const date = new Date(task.due_at * 1000);

            return new Intl.DateTimeFormat(document.documentElement.lang || undefined, { day: 'numeric', month: 'short' }).format(date);
        },

        /** The task's state, in the words of its card's « State » (Yves 24/11: shown in the list). */
        stateLabel(task) {
            return {
                todo: p__('input-value', 'To do'),
                in_progress: p__('input-value', 'In progress'),
                waiting: p__('input-value', 'Pending'),
                done: p__('input-value', 'Done'),
                cancelled: p__('input-value', 'Canceled'),
            }[task.status] || '';
        },

        doneOn(task) {
            return task.completed_at
                ? new Intl.DateTimeFormat(document.documentElement.lang || undefined, { day: 'numeric', month: 'short' }).format(new Date(task.completed_at * 1000))
                : '';
        },

        stepOf(task) {
            return stepLabel(task);
        },

        kind(task) {
            return processKind(task);
        },

        isDecision(task) {
            return isDecision(task);
        },

        waitsForAnswer(task) {
            return waitsForAnswer(task);
        },

        openTask(task) {
            this.openTaskId = task.id;
            openTaskCard({ id: task.id, task });
        },

        complete(task) {
            if (this.busy) return;
            // A task that waits for an answer opens instead (14/11, 17/11): ticked here, the Agent resumed
            // with nothing to read, or the process went on without a decision.
            if (waitsForAnswer(task)) {
                this.openTask(task);
                return;
            }
            this.busy = true;
            api.patch(`/work-folder-tasks/${task.id}`, { status: 'done' })
                .then(() => {
                    this.lists.todo = this.lists.todo.filter((current) => current.id !== task.id);
                    // A task ticked by mistake comes back in one click (18/11).
                    toast.show(__('Task completed.'), 'success', { label: __('Undo'), run: () => this.reopen(task) });
                    this.load('todo');
                    if (this.loaded.done) this.load('done');
                })
                .finally(() => {
                    this.busy = false;
                });
        },

        reopen(task) {
            api.patch(`/work-folder-tasks/${task.id}`, { status: 'todo' })
                .then(() => {
                    this.lists.done = this.lists.done.filter((current) => current.id !== task.id);
                    this.load('todo');
                });
        },

        // The same calls as the task card (js/app/task-pane.js).
        async respond(task, action, extra) {
            if (this.busy) return;
            this.busy = true;
            const done = await answerStep(task, action, extra);
            this.busy = false;
            if (done) {
                this.lists.todo = this.lists.todo.filter((current) => current.id !== task.id);
                this.load('todo');
            }
        },

        approve(task, action) {
            return this.respond(task, action, { reason: (this.reasons[task.id] || '').trim() });
        },

        clientReply(task, choice) {
            const note = (this.reasons[task.id] || '').trim();
            const canRefuse = Boolean(task.metadata?.process_client?.can_refuse);
            const answer = choice === 'yes' ? 'yes' : (choice === 'no' && canRefuse ? 'refused' : 'no');
            const finalNote = choice === 'no' && !canRefuse && !note ? __('The client said no') : note;
            return this.respond(task, 'client', { answer, note: finalNote });
        },

        // A task added from the list: in the person's own folder, given to them, dated by its group.
        startAdding(group = 'none') {
            this.adding = group;
            this.draft = '';
            this.$nextTick(() => document.querySelector('[data-quick-add]')?.focus());
        },

        async add() {
            const title = this.draft.trim();
            if (!title || this.saving) {
                return;
            }
            this.saving = true;
            try {
                this.personal ||= (await api.post('/work-folders/my-tasks', {
                    name: p__('heading', 'Personal'),
                    // Its name until 09/11: that folder is kept, renamed.
                    former: [p__('heading', 'My tasks'), 'My tasks', 'Mes tâches'],
                })).data;
                await api.post(`/work-folders/${this.personal.id}/tasks`, {
                    title,
                    assignee_id: Alpine.store('user')?.id || null,
                    due_at: this.adding === 'today' ? todayDate() : '',
                });
                this.draft = '';
                toast.success(__('Task added.'));
                await this.load('todo');
            } finally {
                this.saving = false;
            }
        },
    }));
}
