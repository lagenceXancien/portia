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
import { agentStatusLabel, answerStep, isDecision, isIncident, isLate, isQuestion, openTaskCard, processKind, taskIconSpec, waitsForAnswer } from './task-pane.js';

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

/** Adapts a waiting Agent mission from /api/missions?waiting=1 into a unified task row (UX PR 4). */
export function agentAsTask(mission) {
    const status = String(mission?.status || '');
    const label = String(mission?.agent_label || '').trim() || __('Agent');
    return {
        id: `mission:${mission.id}`,
        is_agent_mission: true,
        mission_id: mission.id,
        mission,
        title: label,
        description: String(mission?.prompt || ''),
        status: 'waiting',
        priority: 'normal',
        due_at: null,
        folder_id: mission?.folder_id || null,
        folder_name: String(mission?.folder || ''),
        folder_parent_name: '',
        created_at: mission?.created_at || null,
        metadata: {
            agent_waiting_status: status,
            agent_asks: String(mission?.asks || ''),
            conversation_id: mission?.conversation_id || null,
            mission_id: mission.id,
        },
    };
}

/** Adapts an open operational alert from /api/operational-alerts into a unified task row (PR B). */
export function alertAsTask(alert) {
    const meta = alert?.meta && typeof alert.meta === 'object' ? alert.meta : {};
    const type = String(alert?.type || 'webhook_failed');
    const failedCount = Math.max(1, Number(meta.failed_count || 1));
    return {
        id: `alert:${alert.id}`,
        is_operational_alert: true,
        alert_id: alert.id,
        alert,
        title: String(alert?.title || __('Action required')),
        description: String(alert?.summary || ''),
        status: 'waiting',
        priority: 'urgent',
        due_at: null,
        folder_id: null,
        folder_name: String(meta.process_name || ''),
        folder_parent_name: '',
        created_at: alert?.updated_at || alert?.created_at || null,
        metadata: {
            alert_type: type,
            process_name: String(meta.process_name || ''),
            failed_count: failedCount,
        },
    };
}

/** The task kept by the search and the filters chosen. */
export function matches(task, query = '', filters = {}) {
    const words = String(query || '').trim().toLowerCase();
    const haystack = [
        task.title,
        folderPath(task),
        task.metadata?.process_name || '',
        task.is_agent_mission ? (task.metadata?.agent_asks || '') : '',
        (task.is_agent_mission || task.is_operational_alert) ? (task.description || '') : '',
    ].join(' ').toLowerCase();
    if (words && !haystack.includes(words)) {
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
        if (task.folder_id && folderPath(task)) {
            folders.set(task.folder_id, folderPath(task));
        }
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
        agents: [],
        alerts: [],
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
                if (view === 'todo') {
                    const [tasksRes, agentsRes, alertsRes] = await Promise.all([
                        api.get('/work-folder-tasks/mine', { view }, { errorHandler: false }),
                        api.get('/missions', { waiting: 1 }, { errorHandler: false }).catch(() => ({ data: { data: [] } })),
                        api.get('/operational-alerts', {}, { errorHandler: false }).catch(() => ({ data: { data: [] } })),
                    ]);
                    this.lists.todo = tasksRes.data?.data || [];
                    this.agents = (agentsRes.data?.data || []).map(agentAsTask);
                    this.alerts = (alertsRes.data?.data || []).map(alertAsTask);
                } else {
                    const response = await api.get('/work-folder-tasks/mine', { view }, { errorHandler: false });
                    this.lists[view] = response.data?.data || [];
                }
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

        allForView(view = this.view) {
            return view === 'todo' ? [...this.alerts, ...this.agents, ...this.lists.todo] : this.lists[view];
        },

        count(view) {
            return this.allForView(view).length;
        },

        shown() {
            return this.allForView(this.view).filter((task) => matches(task, this.query, this.filters));
        },

        isAttention(task) {
            return Boolean(task?.is_operational_alert || task?.is_agent_mission || isDecision(task) || isQuestion(task) || isIncident(task));
        },

        decisions() {
            return this.view === 'todo' ? this.shown().filter((task) => this.isAttention(task)) : [];
        },

        groups() {
            const attention = this.view === 'todo' ? this.shown().filter((task) => this.isAttention(task)) : [];
            const plain = this.view === 'todo' ? this.shown().filter((task) => !this.isAttention(task)) : this.shown();
            const labels = {
                late: p__('task-group', 'Late'),
                today: p__('task-group', 'Today'),
                week: p__('task-group', 'This week'),
                later: p__('task-group', 'Later'),
                none: p__('task-group', 'No date'),
            };

            const dateGroups = GROUPS
                .map((key) => ({ key, label: labels[key], tasks: plain.filter((task) => dueGroup(task) === key) }))
                .filter((group) => group.tasks.length > 0 || (group.key === 'today' && this.view === 'todo' && !this.filtered()));

            return attention.length > 0
                ? [{ key: 'attention', label: p__('task-group', 'To decide'), tasks: attention }, ...dateGroups]
                : dateGroups;
        },

        toggle(key) {
            this.collapsed = { ...this.collapsed, [key]: !this.collapsed[key] };
            try {
                localStorage.setItem(STORE, JSON.stringify(this.collapsed));
            } catch { /* kept for this visit only */ }
        },

        choices() {
            return filterChoices(this.allForView(this.view));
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

        /** The task's state, unified across plain tasks, process decisions, incidents, operational alerts, and waiting Agents. */
        stateLabel(task) {
            if (task?.is_operational_alert) {
                const type = task.metadata?.alert_type;
                if (type === 'connector_disconnected') return __('To reconnect');
                if (type === 'credits_low') return __('Low credits');
                const count = Number(task.metadata?.failed_count || 1);
                return count > 1 ? `${__('Failed')} · ${count}` : __('Failed');
            }
            if (task?.is_agent_mission) {
                return agentStatusLabel(task.metadata?.agent_waiting_status) || p__('input-value', 'Pending');
            }
            if (isIncident(task)) {
                return task.metadata?.process_incident?.blocked ? __('Blocked') : __('Incident');
            }
            if (isDecision(task) || isQuestion(task)) {
                return p__('task-group', 'To decide');
            }
            return {
                todo: p__('input-value', 'To do'),
                in_progress: p__('input-value', 'In progress'),
                waiting: p__('input-value', 'Pending'),
                done: p__('input-value', 'Done'),
                cancelled: p__('input-value', 'Canceled'),
            }[task.status] || '';
        },

        stateTone(task) {
            if (task?.is_operational_alert || isIncident(task) || task?.metadata?.agent_waiting_status === 'waiting_budget') {
                return 'bg-failure/10 text-failure';
            }
            return 'bg-intermediate text-content-dimmed';
        },

        rowIcon(task) {
            return taskIconSpec(task);
        },

        rowSubtitle(task) {
            if (task?.is_operational_alert) {
                return String(task.description || '').trim();
            }
            if (task?.is_agent_mission) {
                const asks = String(task.metadata?.agent_asks || '').trim();
                const first = String(task.description || '').split('\n')[0].trim();
                const prompt = first && !/^(?:l['’]utilisateur|the user)\b/i.test(first) ? first : '';
                return asks || prompt;
            }
            const process = stepLabel(task);
            if (process && String(task.title || '').toLowerCase().includes(process.toLowerCase())) {
                return '';
            }
            return process;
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
            return Boolean(task?.is_operational_alert || task?.is_agent_mission) || waitsForAnswer(task);
        },

        openTask(task) {
            this.openTaskId = task.id;
            if (task?.is_operational_alert) {
                openTaskCard({ id: task.id, alertId: task.alert_id, alert: task.alert });
                return;
            }
            if (task?.is_agent_mission) {
                openTaskCard({ id: task.id, missionId: task.mission_id, mission: task.mission });
                return;
            }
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
            const finalNote = choice === 'no' && !canRefuse && !note ? p__('button', 'Answer: no') : note;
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
