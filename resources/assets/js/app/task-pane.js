'use strict';

/**
 * The task card (lot 1 of the redesign, 09/11/2026).
 *
 * One card for a task wherever it is opened — « My tasks », a folder's tasks,
 * a process step — in a pane of the V5 right panel, so the list stays in view.
 *
 *   open:    window event `task-open`    { id, task? }  (task: shown at once, then read again)
 *   changed: window event `task-changed` { task }       (lists replace or reload it)
 *
 * Properties are saved as soon as they change; the title and the text when
 * they lose the focus. A process's step (approval, choice, designation) is
 * answered here, with the same calls as « My tasks ».
 */

import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';
import { confirmWindow } from '../base/confirm';
import { __, p__ } from '../base/translate';
import { taskOrigin, withTaskOrigin } from './meeting-report.js';
import { blockTitle, waitEvents } from './process-blocks.js';
import { nextTranche, operationFields } from './agent-operations.js';
import { runMovesOn } from './process-moves.js';
import { friendlyError, statusLabel } from './missions.js';

/** The kinds of process step a person answers rather than ticks. */
export const DECISIONS = ['approval', 'choice', 'designate', 'client', 'access', 'share', 'ask'];

/** The process step a task stands for, or '' when it is a plain task. An Agent's approval reads as one (14/11). */
export function processKind(task) {
    const metadata = task?.metadata;

    return metadata?.process_run || metadata?.agent_mission ? String(metadata.process_kind || '') : '';
}

export function isDecision(task) {
    return DECISIONS.includes(processKind(task));
}

/** An Agent's question still open: it waits for an answer, written in the task's card (17/11). */
export function isQuestion(task) {
    return Boolean(task?.metadata?.agent_question) && !['done', 'cancelled'].includes(task?.status);
}

/** An incident task created when a process step stopped or an Agent hit a repeated error (08/12). */
export function isIncident(task) {
    return processKind(task) === 'incident' && !['done', 'cancelled'].includes(task?.status);
}

/** Someone waits for my answer: a decision, an Agent's question, an incident; not a task I simply have to do. */
export function awaitsMe(task) {
    return isDecision(task) || isQuestion(task) || isIncident(task);
}

/**
 * Subtle nature icon shared across « My tasks » and Project « À faire » rows (UX PR 4):
 * differentiates Agents, incidents, decisions, and waits without boxes or inline buttons.
 * Returns null for ordinary checkable tasks (which render the standard rounded square checkbox).
 */
export function taskIconSpec(task) {
    if (task?.is_operational_alert) {
        const type = task.metadata?.alert_type || task.alert?.type || '';
        if (type === 'connector_disconnected') return { icon: 'ti-plug-off', tone: 'text-failure' };
        if (type === 'credits_low') return { icon: 'ti-coins', tone: 'text-failure' };
        return { icon: 'ti-alert-triangle', tone: 'text-failure' };
    }
    if (task?.is_agent_mission || isQuestion(task) || (task?.metadata?.agent_mission && !['done', 'cancelled'].includes(task?.status))) {
        return { icon: 'ti-sparkles', tone: 'text-content-dimmed' };
    }
    if (isIncident(task)) {
        return { icon: 'ti-alert-circle', tone: 'text-failure' };
    }
    const kind = processKind(task);
    if (!kind || ['done', 'cancelled'].includes(task?.status)) {
        return null;
    }
    const map = {
        approval: 'ti-circle-check',
        choice: 'ti-circle-check',
        designate: 'ti-user-check',
        client: 'ti-mail',
        access: 'ti-user-plus',
        present: 'ti-presentation',
        meeting: 'ti-calendar-event',
        document: 'ti-file-text',
        wait: 'ti-clock',
    };
    return map[kind] ? { icon: map[kind], tone: 'text-content-dimmed' } : null;
}

/** Concise status label for a waiting Agent mission shown as a unified task row or in the task pane. */
export function agentStatusLabel(status) {
    return {
        waiting_approval: __('Approval needed'),
        waiting_user: __('Answer needed'),
        waiting_budget: __('Budget reached'),
    }[status] || '';
}

/**
 * A task that only closes with an answer (17/11): a decision, an Agent's question, a task an Agent gave,
 * or a blocked process incident.
 * Ticked or set to done, the process stopped, an approval passed without a reason, or the Agent waited
 * forever; so its box opens the card instead, everywhere.
 */
export function waitsForAnswer(task) {
    const open = !['done', 'cancelled'].includes(task?.status);
    const kind = processKind(task);
    // A decision never reopens by hand, even done: its process has already gone on.
    return isDecision(task)
        || isQuestion(task)
        || (isIncident(task) && Boolean(task?.metadata?.process_incident?.blocked))
        || (open && kind === 'wait' && Boolean(task?.metadata?.process_wait_event))
        || (open && kind === 'document' && Boolean(task?.metadata?.process_awaits_document))
        || (open && kind === 'present')
        || (Boolean(task?.metadata?.agent_mission) && open);
}

/** A timestamp (seconds) as the date pickers hold it: a string of seconds, or ''. */
export function pickerValue(value) {
    return value ? String(Math.trunc(Number(value))) : '';
}

/** The fields the card edits, read from a task. */
export function modelOf(task) {
    const origin = taskOrigin(task?.description);

    return {
        title: task?.title || '',
        description: origin.text,
        status: task?.status || 'todo',
        priority: task?.priority || 'normal',
        due_at: pickerValue(task?.due_at),
        remind_at: pickerValue(task?.remind_at),
        // Several people (24/11): everyone who has it, the assignee first.
        assignee_ids: (task?.assignees?.length ? task.assignees : [task?.assignee]).filter(Boolean).map((person) => person.id),
    };
}

/** What is sent to save the card: the same body the folder's task window sent. */
export function payloadOf(model, origin) {
    return {
        title: String(model.title || '').trim(),
        description: withTaskOrigin(origin, model.description),
        status: model.status || 'todo',
        priority: model.priority || 'normal',
        due_at: model.due_at || '',
        remind_at: model.remind_at || '',
        assignee_ids: [...(model.assignee_ids || [])],
    };
}

export function isLate(task, now = new Date()) {
    return Boolean(task?.due_at) && task.status !== 'done' && task.due_at * 1000 < new Date(now).setHours(0, 0, 0, 0);
}

/**
 * Opens a task in the card. The card is loaded on demand: a request made
 * before it is ready waits here, and the card takes it when it starts.
 */
let pending = null;

export function openTaskCard(detail) {
    pending = detail;
    window.dispatchEvent(new CustomEvent('task-open', { detail }));
}

const FAILED = () => __('The request didn’t go through. Your input has been kept: you can try again.');

/** A task to hand out: its name, who takes it, the day it is due and what is expected. */
const EMPTY_SHARE = { title: '', person: '', due: '', message: '' };

function todayIso() {
    const now = new Date();
    return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
}

/**
 * Answers a process step from its task: `approve` / `refuse` (with a reason),
 * `choose` (option index) or `designate` (person id). Resolves true once the
 * process has the answer; shows why it did not otherwise.
 */
export async function answerStep(task, action, extra = {}) {
    if (action === 'refuse' && !String(extra.reason || '').trim()) {
        toast.error(__('Say why you refuse: the person who redoes the step will read it.'));
        return false;
    }

    if (!task.metadata.agent_mission) runMovesOn(task.metadata.process_run, task.folder_id);
    try {
        // An approval an Agent asked for is answered on the task itself (14/11).
        await (task.metadata.agent_mission
            ? api.post(`/work-folder-tasks/${task.id}/decide`, { approve: action === 'approve', reason: extra.reason || '' }, { errorHandler: false })
            : api.post(
                `/processes/runs/${task.metadata.process_run}/${action}`,
                { node: task.metadata.process_node, ...extra },
                { errorHandler: false },
            ));
    } catch (error) {
        toast.error(error?.response?.data?.message || FAILED());
        return false;
    }

    toast.success({
        approve: extra.mail ? __('Mail sent. The process goes on.') : __('Approved.'),
        refuse: task.metadata.agent_mission ? __('Refused. The reason goes with it.') : __('Refused. The process follows the refusal arrow.'),
        choose: __('Answered. The process follows this answer.'),
        designate: __('Done. The blocks of this role go to the person you chose.'),
        retry: __('The step has been retried.'),
        give: __('Value noted. The step has been retried.'),
        resume_from: __('The process went back to the earlier step.'),
        pass: __('Step skipped. The process goes on.'),
        client: __('Answer noted. The process goes on.'),
        present: __('Presentation recorded. The process goes on.'),
        share: __('Tasks handed out. The process goes on.'),
        fill: __('Answers sent. The process goes on.'),
        grant: __('Project shared. The process goes on.'),
        reassign: __('Step reassigned.'),
    }[action] || __('Done'));

    return true;
}

/**
 * The questions an Agent asks in a task (17/11): the first, then its others, each with its offered
 * answers and room to write one's own. Empty for any other task.
 */
export function questionRows(task) {
    const asked = task?.metadata?.agent_question;
    if (!asked || asked.approval) {
        return [];
    }

    return [asked, ...(asked.more_questions || [])].map((row) => ({
        question: String(row.question || ''),
        options: (row.options || []).filter((option) => typeof option === 'string' && option.trim()),
        multiple: row.multiple === true,
        picked: [],
        text: '',
    }));
}

/** What the answer route takes, from the rows filled in; null while the first question has no answer. */
export function questionAnswer(task, rows) {
    const [first, ...more] = rows;
    if (!first || (!first.picked.length && !first.text.trim())) {
        return null;
    }
    const answer = (row) => ({ selected: row.picked, text: row.text.trim() });

    return { fingerprint: task.metadata.agent_question.fingerprint, ...answer(first), more: more.map(answer) };
}

/**
 * An action an Agent waits to have approved, asked in a task (verrou 1, 07/12): what it does and what it would
 * send, a line per field. Null for any other task.
 */
export function approvalOf(task) {
    const asked = task?.metadata?.agent_question;
    if (!asked?.approval) {
        return null;
    }

    return { action: String(asked.question || ''), details: (asked.details || []).filter((line) => typeof line === 'string' && line.trim()) };
}

/**
 * Approves or refuses that action from its task, on the route the chat uses. Resolves 'approved', 'refused',
 * 'closed' (already decided or no longer asked: the task closes) or null when it did not go through.
 */
export async function decideApproval(task, approve, reason = '') {
    const { mission_id: mission, operation_id: operation, fingerprint } = task.metadata.agent_question;
    const key = globalThis.crypto?.randomUUID ? crypto.randomUUID() : `decision-${Date.now()}`;
    try {
        const response = await api.post(`/missions/${mission}/operations/${operation}/decision`, { fingerprint, approve, reason: String(reason || '').trim() }, {
            errorHandler: false,
            headers: { 'Idempotency-Key': key },
        });
        const status = response.data?.status;
        if (status === 'closed') {
            toast.error(__('This action was already decided or is no longer asked.'));
            return 'closed';
        }
        toast.success(approve ? __('Allowed. The Agent goes on with its work.') : __('Refused. The Agent goes on without it.'));

        return approve ? 'approved' : 'refused';
    } catch (error) {
        toast.error(error?.response?.data?.message || FAILED());
        return null;
    }
}

/**
 * Answers an Agent's question from its task, on the route the chat uses. Resolves 'answered', 'closed'
 * (already answered or dropped: the task closes) or null when it did not go through.
 */
export async function answerQuestion(task, rows) {
    const body = questionAnswer(task, rows);
    if (!body) {
        toast.error(__('Choose an answer or write your own.'));
        return null;
    }
    const { mission_id: mission, operation_id: operation } = task.metadata.agent_question;
    const key = globalThis.crypto?.randomUUID ? crypto.randomUUID() : `answer-${Date.now()}`;
    try {
        const response = await api.post(`/missions/${mission}/operations/${operation}/answer`, body, {
            errorHandler: false,
            headers: { 'Idempotency-Key': key },
        });
        const status = response.data?.status === 'closed' ? 'closed' : 'answered';
        if (status === 'closed') {
            toast.error(__('This question was already answered or is no longer asked.'));
        } else {
            toast.success(__('Answer sent. The Agent goes on with its work.'));
        }

        return status;
    } catch (error) {
        toast.error(error?.response?.data?.message || FAILED());
        return null;
    }
}

export function taskPaneView() {
    Alpine.data('taskPane', () => ({
        task: null,
        agentMission: null,
        operationalAlert: null,
        alertAnswers: {},
        agentExtraBudget: '',
        agentAsked: [],
        model: modelOf(null),
        origin: null,
        askedTask: null,
        assignees: [],
        assigneesFolder: null,
        loading: false,
        busy: false,
        reason: '',
        /** What a stopped action misses, written from its incident (28/12). */
        missingValue: '',
        presentDate: '',
        reassignPerson: '',
        shareRows: [{ ...EMPTY_SHARE }, { ...EMPTY_SHARE }],
        askValues: {},
        askMissing: '',
        // The mail a process approval shows (lot 2, 15/11): corrected here, sent with « Send ».
        mail: null,
        // An Agent's questions (17/11): what the person picks and writes, per question.
        asked: [],
        // « Hand to an Agent » (lot 6, 25/12): the choice on screen, and the work once it is given.
        entrusting: null,
        entrustedWork: null,
        taskMenu: null,
        menuOpen: false,
        returnPane: null,
        telling: false,
        detailsOpen: true,
        detailsTaskId: null,
        saved: '',
        request: 0,

        init() {
            window.addEventListener('task-open', (event) => this.open(event.detail || {}));
            // Its step answered, skipped or passed elsewhere (audit 22/12): the card stopped at its old buttons.
            ['process-run-updated', 'process-thread-sync'].forEach((name) => {
                window.addEventListener(name, (event) => this.followRun(event.detail?.runId));
            });
            if (pending) {
                this.open(pending);
            } else if (window.sidebar?.isOpen('task')) {
                // A pane remembered from another visit has no task to show here.
                window.sidebar.close();
            }
            ['status', 'priority', 'due_at', 'remind_at', 'assignee_ids'].forEach((field) => {
                this.$watch(`model.${field}`, () => this.save());
            });
        },

        isSpecialTask(task = this.task) {
            if (!task) {
                return false;
            }
            return Boolean(
                isDecision(task)
                || isQuestion(task)
                || isIncident(task)
                || task.metadata?.agent_mission
                || ['wait', 'document', 'meeting', 'present'].includes(processKind(task)),
            );
        },

        async open({ id, task, missionId, mission, alertId, alert, returnPane } = {}) {
            const targetAlertId = alertId || alert?.id || (task?.is_operational_alert ? task.alert_id : null);
            const targetMissionId = missionId || mission?.id || (task?.is_agent_mission ? task.mission_id : null);
            const taskId = id || task?.id;
            if (!targetAlertId && !targetMissionId && !taskId) {
                return;
            }

            pending = null;
            const request = ++this.request;
            // Remember the right pane we came from (e.g. the Chat's Work/Process pane) so Back restores it cleanly.
            const activeKey = document.documentElement.dataset.sidebar
                ? (document.getElementById('sidebar')?.dataset.key || '')
                : '';
            if (returnPane !== undefined) {
                this.returnPane = returnPane || null;
            } else if (activeKey && activeKey !== 'task') {
                this.returnPane = activeKey === 'work' ? 'work' : null;
            } else if (!activeKey) {
                this.returnPane = null;
            }
            this.taskMenu = null;
            this.menuOpen = false;
            this.reason = '';
            this.presentDate = todayIso();
            this.reassignPerson = '';
            this.shareRows = [{ ...EMPTY_SHARE }, { ...EMPTY_SHARE }];
            this.askValues = {};
            this.askMissing = '';
            this.agentExtraBudget = '';

            if (targetAlertId) {
                this.task = null;
                this.agentMission = null;
                this.agentAsked = [];
                this.origin = null;
                this.detailsTaskId = null;
                const current = alert || task?.alert || null;
                this.operationalAlert = current ? { ...current } : null;
                this.syncAlertAnswers(this.operationalAlert);
                window.sidebar?.open('task');
                return;
            }

            this.operationalAlert = null;
            this.alertAnswers = {};

            if (targetMissionId) {
                this.task = null;
                this.origin = null;
                this.detailsTaskId = null;
                const preview = mission || task?.mission || null;
                this.agentMission = preview ? { ...preview } : null;
                this.agentExtraBudget = '';
                this.syncAgentQuestions(this.agentMission);
                window.sidebar?.open('task');

                this.loading = true;
                try {
                    const response = await api.get(`/missions/${targetMissionId}`, {}, { errorHandler: false });
                    if (request === this.request) {
                        const fresh = response.data || {};
                        // Keep folder context read from the list when detail view omits it.
                        this.agentMission = {
                            ...(preview?.folder ? { folder: preview.folder } : {}),
                            ...(preview?.folder_id ? { folder_id: preview.folder_id } : {}),
                            ...fresh,
                        };
                        if (this.agentStatus() === 'waiting_budget' && !this.agentExtraBudget) {
                            // Proposed, so that the button works in one click.
                            this.agentExtraBudget = String(nextTranche(this.agentMission));
                        }
                        this.syncAgentQuestions(this.agentMission);
                    }
                } catch {
                    if (request === this.request && !this.agentMission) {
                        toast.error(__('This task could not be opened. It may have been deleted.'));
                        this.close();
                    }
                } finally {
                    if (request === this.request) {
                        this.loading = false;
                    }
                }
                return;
            }

            this.agentMission = null;
            this.agentAsked = [];
            this.entrusting = null;
            this.entrustedWork = null;
            if (task) {
                this.fill(task);
            } else if (this.task?.id !== taskId) {
                this.task = null;
                this.detailsTaskId = null;
            }
            window.sidebar?.open('task');

            this.loading = true;
            try {
                const response = await api.get(`/work-folder-tasks/${taskId}`, {}, { errorHandler: false });
                if (request === this.request) {
                    this.fill(response.data);
                    this.readEntrusted();
                }
            } catch {
                if (request === this.request && !this.task) {
                    toast.error(__('This task could not be opened. It may have been deleted.'));
                    this.close();
                }
            } finally {
                if (request === this.request) {
                    this.loading = false;
                }
            }
        },

        /** The run of the task shown has moved: read the task again, and show it only if it closed or changed state. */
        async followRun(runId) {
            const task = this.task;
            if (!runId || this.telling || task?.metadata?.process_run !== runId || ['done', 'cancelled'].includes(task.status)
                || !window.sidebar?.isOpen('task')) {
                return;
            }
            try {
                const fresh = (await api.get(`/work-folder-tasks/${task.id}`, {}, { errorHandler: false })).data;
                if (this.task?.id === task.id && fresh?.id === task.id && fresh.status !== this.task.status) {
                    this.fill(fresh);
                }
            } catch {
                // The card keeps what it shows.
            }
        },

        /** A process's task closed without this person: its step was skipped or the process went on. */
        stepOver() {
            return this.task?.status === 'cancelled' && Boolean(this.kind());
        },

        fill(task) {
            const model = modelOf(task);
            const origin = taskOrigin(task.description).link;
            // Known as saved before the fields change, so their watchers find nothing to send.
            this.saved = JSON.stringify(payloadOf(model, origin));
            this.task = task;
            this.origin = origin;
            this.model = model;
            if (task?.id && this.detailsTaskId !== task.id) {
                this.detailsTaskId = task.id;
                this.detailsOpen = !this.isSpecialTask(task);
            }
            const mail = task.metadata?.process_mail;
            this.mail = mail && this.mail?.taskId !== task.id ? { taskId: task.id, to: mail.to, subject: mail.subject, body: mail.body } : (mail ? this.mail : null);
            if (this.askedTask !== task.id) {
                this.askedTask = task.id;
                this.asked = questionRows(task);
            }
            this.loadAssignees(task.folder_id);
        },

        back() {
            const target = this.returnPane;
            this.returnPane = null;
            if (target) {
                window.sidebar?.open(target);
            } else {
                window.sidebar?.close();
            }
        },

        close() {
            this.returnPane = null;
            window.sidebar?.close();
        },

        // Who the task can go to: the members who see its folder, read once per folder.
        loadAssignees(folderId) {
            if (!folderId || this.assigneesFolder === folderId) {
                return;
            }
            this.assigneesFolder = folderId;
            api.get(`/work-folders/${folderId}/tasks/assignees`, {}, { errorHandler: false })
                .then((response) => {
                    this.assignees = response.data.data || [];
                })
                .catch(() => {
                    this.assigneesFolder = null;
                });
        },

        /** The people who have the task, as the picker shows them: candidates first, then what the task knows. */
        assigneePeople() {
            const known = [...(this.task?.assignees || []), this.task?.assignee].filter(Boolean);
            return (this.model.assignee_ids || [])
                .map((id) => this.assignees.find((candidate) => candidate.id === id) || known.find((person) => person.id === id))
                .filter(Boolean);
        },

        assigneeName() {
            const people = this.assigneePeople();
            if (people.length === 0) return '';
            const first = people[0].name || people[0].email || '';
            return people.length === 1 ? first : `${first} +${people.length - 1}`;
        },

        /** Ticks or unticks a person; a new array, so the watch saves it. */
        toggleAssignee(id) {
            const ids = this.model.assignee_ids || [];
            this.model.assignee_ids = ids.includes(id) ? ids.filter((one) => one !== id) : [...ids, id];
        },

        async save() {
            if (!this.task) {
                return;
            }
            const payload = payloadOf(this.model, this.origin);
            if (!payload.title) {
                toast.error(__('The task title is required.'));
                this.model.title = this.task.title;
                return;
            }
            const body = JSON.stringify(payload);
            if (body === this.saved) {
                return;
            }
            this.saved = body;
            if (payload.status === 'done' && this.task.status !== 'done') runMovesOn(this.task.metadata?.process_run, this.task.folder_id);

            try {
                const response = await api.patch(`/work-folder-tasks/${this.task.id}`, payload);
                if (response.data?.id === this.task?.id) {
                    this.task = response.data;
                }
                this.changed(response.data);
            } catch {
                this.saved = '';
            }
        },

        /** A plain task still to do, not one a process or an Agent already leads. */
        canEntrust() {
            return !this.kind() && !this.task?.metadata?.agent_mission && !this.waitsForAnswer()
                && !['done', 'cancelled'].includes(this.task?.status) && !this.isEntrusted();
        },

        /** Its Agent is still on it; one that ended may be given the task again. */
        isEntrusted() {
            return Boolean(this.task?.metadata?.entrusted)
                && !['succeeded', 'failed', 'cancelled', 'partial'].includes(this.entrustedWork?.status);
        },

        entrustedLabel() {
            return this.entrustedWork ? statusLabel(this.entrustedWork.status) : '';
        },

        async readEntrusted() {
            const id = this.task?.metadata?.entrusted?.mission_id;
            if (!id) return;
            try {
                const work = (await api.get(`/missions/${id}`, {}, { errorHandler: false })).data;
                if (this.task?.metadata?.entrusted?.mission_id === id) this.entrustedWork = work;
            } catch { /* Given by someone else, in a work this reader may not open: its Agent's name is enough. */ }
        },

        async chooseEntrusted() {
            this.entrusting = { agents: null, agent: '', cap: 1000 };
            try {
                const agents = (await api.get('/missions/catalogue')).data?.agents || [];
                if (this.entrusting) Object.assign(this.entrusting, { agents, agent: agents[0]?.id || '' });
            } catch { this.entrusting = null; }
        },

        async entrust() {
            const id = this.task?.id;
            const { agent, cap } = this.entrusting || {};
            if (this.busy || !id || !agent || !(Number(cap) >= 1)) return;
            this.busy = true;
            try {
                const response = await api.post(`/work-folder-tasks/${id}/entrust`, { agent_id: agent, credit_cap: Number(cap) }, { errorHandler: false });
                if (this.task?.id === id) {
                    this.entrusting = null;
                    this.fill(response.data);
                    this.readEntrusted();
                }
                this.changed(response.data);
            } catch (error) {
                toast.error(friendlyError(error));
            } finally {
                this.busy = false;
            }
        },

        toggleDone() {
            this.model.status = this.model.status === 'done' ? 'todo' : 'done';
        },

        changed(task) {
            window.dispatchEvent(new CustomEvent('task-changed', { detail: { task } }));
            if (task?.metadata?.process_run) {
                // Told by this card, which already shows it.
                this.telling = true;
                window.dispatchEvent(new CustomEvent('process-run-updated', {
                    detail: { runId: task.metadata.process_run, folderId: task.folder_id || '' },
                }));
                this.telling = false;
            }
        },

        kind() {
            return processKind(this.task);
        },

        decision() {
            return isDecision(this.task);
        },

        incident() {
            return isIncident(this.task) ? (this.task.metadata?.process_incident || {}) : null;
        },

        processLabel() {
            const kind = this.kind();
            const { process_name: name, process_phase: phase, process_step: step } = this.task?.metadata || {};
            // Prefer the human-readable phase name so it never conflicts with the live on-path step counter.
            const where = phase || (step ? __('Step :current', { ':current': step }) : (kind ? blockTitle(kind) : ''));

            return [name, where].filter(Boolean).join(' · ');
        },

        // The workflow behind the task (lot 11.4 of « Projets »): its conversation when I launched it, else its participant thread.
        async showProcess() {
            // An Agent's task has no workflow to show (14/11): its work is in its conversation.
            if (!this.task?.folder_id || this.task?.metadata?.agent_mission) {
                return;
            }
            const runId = this.task.metadata?.process_run;
            let href = runId ? `/app/processes/runs/${runId}/chat` : '/app/chat';
            if (runId) {
                try {
                    const data = (await api.get('/processes/runs/mine', {}, { errorHandler: false })).data;
                    const run = (data.runs || []).find((one) => one.id === runId);
                    if (run?.conversation_id && run.launcher_id === data.me) {
                        href = `/app/chat/${run.conversation_id}`;
                    }
                } catch {
                    // Fallback to participant thread route.
                }
            }
            window.location.href = href;
        },

        async answer(action, extra = {}) {
            if (this.busy || !this.task) {
                return;
            }
            this.busy = true;
            const task = this.task;
            const mail = action === 'approve' && this.mail ? { mail: { to: this.mail.to, subject: this.mail.subject, body: this.mail.body } } : {};
            const done = await answerStep(task, action, action === 'approve' || action === 'refuse'
                ? { reason: this.reason.trim(), ...mail }
                : extra);
            this.busy = false;
            if (!done) {
                return;
            }
            this.reason = '';
            this.missingValue = '';
            this.presentDate = todayIso();
            this.reassignPerson = '';
            // Shown as answered at once (20/12): if the reload fails, the card no longer asks again.
            const answered = { ...task, status: 'done' };
            this.changed(answered);
            this.open({ id: task.id, task: answered });
        },

        // A task an Agent gave, done with what the Agent reads when it resumes (14/11).
        async replyAgent() {
            if (this.busy || !this.task) {
                return;
            }
            this.busy = true;
            const task = this.task;
            const user = Alpine.store('user') || {};
            const by = `${user.first_name || ''} ${user.last_name || ''}`.trim();
            try {
                const response = await api.patch(`/work-folder-tasks/${task.id}`, {
                    status: 'done',
                    metadata: { ...(task.metadata || {}), process_reason: this.reason.trim(), ...(by ? { process_by: by } : {}) },
                });
                this.reason = '';
                toast.success(__('Done. The Agent will read your answer.'));
                this.changed(response.data);
                this.open({ id: task.id, task: response.data });
            } catch (error) {
                toast.error(error?.response?.data?.message || FAILED());
            } finally {
                this.busy = false;
            }
        },

        /** An Agent's question still waiting for this person's answer. */
        question() {
            return isQuestion(this.task) && !this.task.metadata.agent_question.approval;
        },

        /** An Agent's action still waiting for this person's approval (verrou 1, 07/12): { action, details } or null. */
        approval() {
            return isQuestion(this.task) ? approvalOf(this.task) : null;
        },

        async sendDecision(approve) {
            if (this.busy || !this.task) {
                return;
            }
            this.busy = true;
            const task = this.task;
            const status = await decideApproval(task, approve, this.reason);
            this.busy = false;
            if (!status) {
                return;
            }
            this.reason = '';
            this.changed({ ...task, status: status === 'approved' ? 'done' : (status === 'refused' ? 'cancelled' : task.status) });
            this.open({ id: task.id });
        },

        waitsForAnswer() {
            return waitsForAnswer(this.task);
        },

        waitEventLabel() {
            const event = this.task?.metadata?.process_wait_event;
            if (!event) {
                return '';
            }
            return Object.fromEntries(waitEvents())[event] || event;
        },

        meetingDateLabel() {
            const ts = this.task?.metadata?.process_meet_at;
            if (!ts) {
                return '';
            }
            return new Date(ts * 1000).toLocaleString(document.documentElement.lang || undefined, {
                weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit',
            });
        },

        async clientReply(choice) {
            if (!this.task) {
                return;
            }
            const note = this.reason.trim();
            const canRefuse = Boolean(this.task.metadata?.process_client?.can_refuse);
            const answer = choice === 'yes' ? 'yes' : (choice === 'no' && canRefuse ? 'refused' : 'no');
            const finalNote = choice === 'no' && !canRefuse && !note ? p__('button', 'Answer: no') : note;
            await this.answer('client', { answer, note: finalNote });
        },

        async markMeetingHeld() {
            if (!this.task) {
                return;
            }
            this.model.status = 'done';
            await this.save();
        },

        async markPresentedLive() {
            if (!this.task) {
                return;
            }
            await this.answer('present', { date: this.presentDate, note: this.reason.trim() });
        },

        async submitShare() {
            if (!this.task) {
                return;
            }
            const tasks = (this.shareRows || [])
                .map((row) => ({
                    title: String(row?.title || '').trim(),
                    person: String(row?.person || '').trim(),
                    due: String(row?.due || ''),
                    message: String(row?.message || '').trim(),
                }))
                .filter((row) => row.title !== '' || row.person !== '');
            if (!tasks.length || tasks.some((row) => !row.title || !row.person)) {
                toast.error(__('Each task needs a name and a person of the step.'));
                return;
            }
            await this.answer('share', { tasks });
        },

        async submitAsk() {
            if (!this.task) {
                return;
            }
            // The empty question is marked where it stands: the server's refusal only shows as a floating message.
            this.askMissing = (this.task.metadata?.process_questions || [])
                .find((question) => !String(this.askValues[question.label] || '').trim())?.label || '';
            if (this.askMissing) {
                return;
            }
            await this.answer('fill', { answers: { ...(this.askValues || {}) } });
        },

        accessCandidates() {
            return this.assignees.length ? this.assignees : (this.task?.metadata?.process_candidates || []);
        },

        missingAccessNames() {
            return (this.task?.metadata?.process_missing_access || []).map((person) => person.name).filter(Boolean).join(', ');
        },

        async grantTaskAccess() {
            const ids = (this.task?.metadata?.process_missing_access || []).map((person) => person.id).filter(Boolean);
            await this.answer('grant', { user_ids: ids });
        },

        async reassignTaskStep() {
            if (!this.reassignPerson) {
                toast.error(__('Choose a person to reassign this step to.'));
                return;
            }
            await this.answer('reassign', { person: this.reassignPerson });
        },

        pick(row, option) {
            if (!row.multiple) {
                row.picked = row.picked[0] === option ? [] : [option];
                return;
            }
            row.picked = row.picked.includes(option) ? row.picked.filter((one) => one !== option) : [...row.picked, option];
        },

        async sendAnswer() {
            if (this.busy || !this.task) {
                return;
            }
            this.busy = true;
            const task = this.task;
            const status = await answerQuestion(task, this.asked);
            this.busy = false;
            if (!status) {
                return;
            }
            this.askedTask = null;
            this.changed({ ...task, status: status === 'answered' ? 'done' : task.status });
            this.open({ id: task.id });
        },

        late() {
            return isLate(this.task);
        },

        createdLine() {
            if (!this.task?.created_at) {
                return '';
            }
            const date = new Intl.DateTimeFormat(document.documentElement.lang || undefined, { dateStyle: 'medium' })
                .format(new Date(this.task.created_at * 1000));
            const by = this.task.user?.name || '';

            return by
                ? __('Created on :date by :name').replace(':date', date).replace(':name', by)
                : __('Created on :date').replace(':date', date);
        },

        // --- Waiting Agent mission inside the same right task pane (UX PR 4) ---

        agentStatus() {
            return this.agentMission?.execution_status || this.agentMission?.status || '';
        },

        agentStatusText() {
            return agentStatusLabel(this.agentStatus());
        },

        agentHref() {
            if (!this.agentMission) return '/app/chat';
            return this.agentMission.conversation_id
                ? `/app/chat/${this.agentMission.conversation_id}`
                : `/app/missions?mission_id=${this.agentMission.id}`;
        },

        agentOutOfCredits() {
            return this.agentStatus() === 'waiting_budget' && Boolean(this.agentMission?.out_of_credits);
        },

        agentSignedBudget() {
            return this.agentMission?.auto_budget === false;
        },

        agentBudgetSummary() {
            const cap = Math.round(Number(this.agentMission?.credit_cap) || 0);
            if (!cap) return '';
            const spent = Math.round(Number(this.agentMission?.committed_credits) || 0);
            return __(':spent credits of :cap').replace(':spent', String(spent)).replace(':cap', String(cap));
        },

        agentPendingApproval() {
            return (this.agentMission?.operations || []).find((op) => op.status === 'waiting_approval') || null;
        },

        agentApprovalDetails(op) {
            if (!op) return [];
            // The same readable rows as the chat's card (agent-operations.js): never keys or JSON.
            const rows = operationFields(op);
            if (Number(op.estimated_credits) > 0) {
                rows.push({ id: 'cost', key: __('Cost'), value: `~${Math.round(Number(op.estimated_credits))} ${__('credits')}`, long: false });
            }
            return rows;
        },

        agentPendingQuestion() {
            return (this.agentMission?.operations || []).find((op) => op.status === 'waiting_answer') || null;
        },

        syncAgentQuestions(mission) {
            const op = (mission?.operations || []).find((row) => row.status === 'waiting_answer');
            if (!op) {
                this.agentAsked = [];
                return;
            }
            const args = op.arguments || {};
            const list = [args, ...(Array.isArray(args.more_questions) ? args.more_questions : [])].filter((row) => row && row.question);
            this.agentAsked = list.map((row) => ({
                question: String(row.question || ''),
                options: (row.options || []).filter((option) => typeof option === 'string' && option.trim()),
                multiple: row.multiple === true,
                picked: [],
                text: '',
            }));
        },

        async continueAgentBudget() {
            if (this.busy || !this.agentMission) return;
            const amount = this.agentSignedBudget() ? Number(this.agentExtraBudget) : nextTranche(this.agentMission);
            if (!Number.isFinite(amount) || amount <= 0) return;

            this.busy = true;
            const id = this.agentMission.id;
            const key = globalThis.crypto?.randomUUID ? crypto.randomUUID() : `budget-${Date.now()}`;
            try {
                const response = await api.post(`/missions/${id}/budget`, {
                    additional_credits: amount,
                    accept_credit_cap: true,
                }, { errorHandler: false, headers: { 'Idempotency-Key': key } });
                this.agentExtraBudget = '';
                this.agentMission = { ...this.agentMission, ...(response.data || {}) };
                toast.success(__('Credits added. The Agent is resuming.'));
                this.changed({ id: `mission:${id}`, mission: this.agentMission });
                Alpine.store('waiting')?.load?.();
            } catch (error) {
                toast.error(error?.response?.data?.message || FAILED());
            } finally {
                this.busy = false;
            }
        },

        async stopAgentMission() {
            if (this.busy || !this.agentMission) return;
            const ok = await confirmWindow({
                heading: p__('heading', 'Stop this Agent'),
                message: __('It will stop its work where it stands. Everything it already made stays available.'),
                confirm: p__('button', 'Stop'),
                danger: false,
            });
            if (!ok) return;
            this.busy = true;
            const id = this.agentMission.id;
            const key = globalThis.crypto?.randomUUID ? crypto.randomUUID() : `cancel-${Date.now()}`;
            try {
                const response = await api.post(`/missions/${id}/cancel`, {}, {
                    errorHandler: false,
                    headers: { 'Idempotency-Key': key },
                });
                this.agentMission = { ...this.agentMission, ...(response.data || {}), status: 'cancelled' };
                toast.success(__('Agent stopped.'));
                this.changed({ id: `mission:${id}`, mission: this.agentMission });
                Alpine.store('waiting')?.load?.();
                this.close();
            } catch (error) {
                toast.error(error?.response?.data?.message || FAILED());
            } finally {
                this.busy = false;
            }
        },

        async decideAgentApproval(approve) {
            const op = this.agentPendingApproval();
            if (this.busy || !this.agentMission || !op) return;
            this.busy = true;
            const id = this.agentMission.id;
            const key = globalThis.crypto?.randomUUID ? crypto.randomUUID() : `decision-${Date.now()}`;
            try {
                await api.post(`/missions/${id}/operations/${op.id}/decision`, {
                    fingerprint: op.fingerprint,
                    approve,
                    reason: this.reason.trim(),
                }, { errorHandler: false, headers: { 'Idempotency-Key': key } });
                this.reason = '';
                toast.success(approve ? __('Allowed. The Agent goes on with its work.') : __('Refused. The Agent goes on without it.'));
                this.changed({ id: `mission:${id}`, mission: this.agentMission });
                Alpine.store('waiting')?.load?.();
                await this.open({ missionId: id, mission: this.agentMission });
            } catch (error) {
                toast.error(error?.response?.data?.message || FAILED());
            } finally {
                this.busy = false;
            }
        },

        async answerAgentQuestion() {
            const op = this.agentPendingQuestion();
            if (this.busy || !this.agentMission || !op) return;
            const [first, ...more] = this.agentAsked;
            if (!first || (!first.picked.length && !first.text.trim())) {
                toast.error(__('Choose an answer or write your own.'));
                return;
            }
            const format = (row) => ({ selected: row.picked, text: row.text.trim() });
            const body = { fingerprint: op.fingerprint, ...format(first), more: more.map(format) };

            this.busy = true;
            const id = this.agentMission.id;
            const key = globalThis.crypto?.randomUUID ? crypto.randomUUID() : `answer-${Date.now()}`;
            try {
                await api.post(`/missions/${id}/operations/${op.id}/answer`, body, {
                    errorHandler: false,
                    headers: { 'Idempotency-Key': key },
                });
                toast.success(__('Answer sent. The Agent goes on with its work.'));
                this.changed({ id: `mission:${id}`, mission: this.agentMission });
                Alpine.store('waiting')?.load?.();
                await this.open({ missionId: id, mission: this.agentMission });
            } catch (error) {
                toast.error(error?.response?.data?.message || FAILED());
            } finally {
                this.busy = false;
            }
        },

        agentCreatedLine() {
            if (!this.agentMission?.created_at) return '';
            const date = new Intl.DateTimeFormat(document.documentElement.lang || undefined, { dateStyle: 'medium' })
                .format(new Date(this.agentMission.created_at * 1000));
            return __('Created on :date').replace(':date', date);
        },

        // --- Operational alerts inside the same right task pane (PR B) ---

        syncAlertAnswers(alert) {
            const meta = alert?.meta || {};
            const initial = { ...(meta.mapped_answers || {}) };
            (Array.isArray(meta.missing) ? meta.missing : []).forEach((label) => {
                if (!(label in initial)) initial[label] = '';
            });
            this.alertAnswers = initial;
        },

        alertMissingFields() {
            const missing = this.operationalAlert?.meta?.missing;
            return Array.isArray(missing) ? missing : [];
        },

        alertMappedEntries() {
            const mapped = this.operationalAlert?.meta?.mapped_answers;
            if (!mapped || typeof mapped !== 'object') return [];
            return Object.entries(mapped).filter(([, value]) => value !== '' && value !== null && value !== undefined);
        },

        alertHasReplay() {
            const meta = this.operationalAlert?.meta || {};
            return this.operationalAlert?.type === 'webhook_failed' && Boolean(meta.process_id && meta.delivery_id);
        },

        alertHasExternalLink() {
            const href = String(this.operationalAlert?.href || '').trim();
            if (!href || this.alertHasReplay()) return false;
            return href !== '/app/tasks';
        },

        alertCreatedLine() {
            const ts = this.operationalAlert?.updated_at || this.operationalAlert?.created_at;
            if (!ts) return '';
            const date = new Intl.DateTimeFormat(document.documentElement.lang || undefined, { dateStyle: 'medium', timeStyle: 'short' })
                .format(new Date(Number(ts) * 1000));
            return __('Updated on :date').replace(':date', date);
        },

        async replayOperationalAlert() {
            if (this.busy || !this.alertHasReplay()) return;
            const meta = this.operationalAlert.meta;
            this.busy = true;
            try {
                const answers = {};
                Object.entries(this.alertAnswers || {}).forEach(([k, v]) => {
                    if (v !== '' && v !== null && v !== undefined) {
                        answers[k] = typeof v === 'string' ? v.trim() : v;
                    }
                });
                const payload = Object.keys(answers).length ? { answers } : {};
                const response = await api.post(
                    `/processes/${meta.process_id}/webhook/deliveries/${meta.delivery_id}/replay`,
                    payload,
                    { errorHandler: false },
                );
                if (response.data?.status === 'started') {
                    toast.success(__('Call replayed. The process has started.'));
                    this.changed({ id: `alert:${this.operationalAlert.id}`, alert: this.operationalAlert });
                    Alpine.store('waiting')?.load?.();
                    this.close();
                } else {
                    toast.error(response.data?.error_message || __('The call could not start the process.'));
                }
            } catch (error) {
                toast.error(error?.response?.data?.message || FAILED());
            } finally {
                this.busy = false;
            }
        },

        async dismissOperationalAlert() {
            if (this.busy || !this.operationalAlert?.id) return;
            this.busy = true;
            const id = this.operationalAlert.id;
            try {
                await api.post(`/operational-alerts/${id}/dismiss`, {}, { errorHandler: false });
                toast.success(__('Alert dismissed.'));
                this.changed({ id: `alert:${id}`, alert: this.operationalAlert });
                Alpine.store('waiting')?.load?.();
                this.close();
            } catch (error) {
                toast.error(error?.response?.data?.message || FAILED());
            } finally {
                this.busy = false;
            }
        },
    }));
}
