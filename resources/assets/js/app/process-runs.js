'use strict';

import api from './api';
import { toast } from '../base/toast';
import { confirmWindow } from '../base/confirm';
import { __, p__ } from '../base/translate';
import { openTaskCard } from './task-pane.js';
import { BLOCKS, blockTitle, stepName, waitEvents } from './process-blocks.js';
import { readingOrder } from './process-layout.js';
import { dayOfStamp, dayText, stampOfDay } from './folder-sheet.js';

/*
 * A process run, read and answered (trou n°13): the project's Processes panel, the Chat's unified workflow participant,
 * and the Chat's dedicated right side pane share this one component, so a step reads and answers the same everywhere.
 */

const edgePort = (edge) => edge?.port || 'next';

const liveOutgoingEdges = (run, node, step, outgoing, visited = null, looped = null) => {
  if (step?.status === 'skipped') return [];
  // An « If » still ahead whose question is already answered (audit 22/12): only the way it will take is to come.
  if (!step?.status && node?.expects) return outgoing.filter((edge) => edgePort(edge) === node.expects);
  if (step?.status === 'done') {
    if (step.port) {
      const isContainer = ['together', 'each', 'share'].includes(node?.type);
      const taken = outgoing.filter((edge) => {
        const port = edgePort(edge);
        if (port === step.port) return true;
        return isContainer && ['next', 'each'].includes(port);
      });
      // Loop-back branch (e.g. "À clarifier" or approval refusal returning to an earlier visited step):
      // while the run is still active/blocked, keep downstream forward branches visible so progress
      // does not falsely collapse from e.g. 6/40 steps down to 6/7 steps.
      const isLoopBack = (
        !['done', 'cancelled'].includes(run?.status)
        && taken.length > 0
        && (
          (visited && taken.every((edge) => edge.to && visited.has(edge.to)))
          || (looped && node?.id && looped.has(node.id))
        )
      );
      if (isLoopBack) {
        if (looped && node?.id) looped.add(node.id);
        return outgoing.filter((edge) => edgePort(edge) !== 'failed');
      }
      return taken;
    }
    return outgoing.filter((edge) => edgePort(edge) !== 'failed');
  }
  return outgoing.filter((edge) => edgePort(edge) !== 'failed');
};

function reachableGraph(run) {
  const nodes = run?.nodes || [];
  const edges = run?.edges || [];
  const steps = run?.steps || {};
  const byId = new Map(nodes.map((node) => [node.id, node]));
  const start = nodes.find((node) => node.type === 'start')?.id;
  const looped = new Set();
  if (!start) {
    return { reachable: new Set(nodes.map((node) => node.id)), looped };
  }

  const visited = new Set();
  const queue = [start];
  while (queue.length) {
    const id = queue.shift();
    if (!id || visited.has(id)) continue;
    visited.add(id);

    const node = byId.get(id);
    const step = stoppedWithRun(run, steps[id] || null);
    const outgoing = edges.filter((edge) => edge.from === id);
    const follow = liveOutgoingEdges(run, node, step, outgoing, visited, looped);

    follow.forEach((edge) => {
      if (edge.to && !visited.has(edge.to)) queue.push(edge.to);
    });
  }

  // Never hide a step that genuinely executed or is currently active/blocked.
  Object.entries(steps).forEach(([id, raw]) => {
    const step = stoppedWithRun(run, raw || null);
    if (step?.status && step.status !== 'skipped' && !step.not_asked) {
      visited.add(id);
    }
  });

  return { reachable: visited, looped };
}

/**
 * Node IDs on the real path of a run: follows taken decision ports once a step finishes,
 * keeps downstream branches when a decision loops back to an earlier step while active,
 * hides untriggered `failed` fallback branches unless taken, and always preserves any step
 * that actually ran or is active/blocked.
 */
export function reachableNodeIds(run) {
  return reachableGraph(run).reachable;
}

/**
 * Chronological topological order of a run's blocks along its live edges:
 * follows only taken ports once a decision step finishes, ignores cycle back-edges
 * (such as approval refusal or "À clarifier" loops), and ensures every merge/convergence
 * step appears after all of its on-path predecessors.
 */
export function liveReadingOrder(run) {
  const fallback = readingOrder(run);
  const nodes = run?.nodes || [];
  const edges = run?.edges || [];
  const steps = run?.steps || {};
  const start = nodes.find((node) => node.type === 'start')?.id;
  if (!start) return fallback;

  const byId = new Map(nodes.map((node) => [node.id, node]));
  const { reachable, looped } = reachableGraph(run);

  // Build live outgoing adjacency (non-'after' edges first, matching readingOrder).
  const liveOut = new Map();
  reachable.forEach((id) => {
    const node = byId.get(id);
    const step = stoppedWithRun(run, steps[id] || null);
    const outgoing = edges.filter((edge) => edge.from === id);
    const follow = liveOutgoingEdges(run, node, step, outgoing, null, looped)
      .filter((edge) => edge.to && edge.to !== id && reachable.has(edge.to));
    const ordered = [
      ...follow.filter((edge) => edge.port !== 'after'),
      ...follow.filter((edge) => edge.port === 'after'),
    ];
    liveOut.set(id, ordered.map((edge) => edge.to));
  });

  // Discovery order along live edges + cycle-free DAG forward edges via DFS.
  const seq = new Map();
  let seqCounter = 0;
  const bfsQueue = [start];
  while (bfsQueue.length) {
    const id = bfsQueue.shift();
    if (!id || seq.has(id)) continue;
    seq.set(id, seqCounter++);
    (liveOut.get(id) || []).forEach((to) => {
      if (!seq.has(to)) bfsQueue.push(to);
    });
  }
  reachable.forEach((id) => {
    if (!seq.has(id)) seq.set(id, seqCounter++);
  });

  const dagOut = new Map([...reachable].map((id) => [id, new Set()]));
  const inDeg = new Map([...reachable].map((id) => [id, 0]));
  const visited = new Set();
  const onStack = new Set();

  const dfs = (u) => {
    visited.add(u);
    onStack.add(u);
    for (const v of (liveOut.get(u) || [])) {
      if (onStack.has(v)) continue; // Ignore cycle back-edge (e.g. refusal loop).
      if (!dagOut.get(u).has(v)) {
        dagOut.get(u).add(v);
        inDeg.set(v, (inDeg.get(v) || 0) + 1);
      }
      if (!visited.has(v)) dfs(v);
    }
    onStack.delete(u);
  };
  dfs(start);
  reachable.forEach((id) => {
    if (!visited.has(id)) dfs(id);
  });

  // Kahn's topological sort breaking ties by live discovery order.
  const ready = [...reachable].filter((id) => (inDeg.get(id) || 0) === 0);
  const topoIds = [];
  const emitted = new Set();
  while (ready.length) {
    ready.sort((a, b) => (seq.get(a) ?? 0) - (seq.get(b) ?? 0));
    const u = ready.shift();
    if (emitted.has(u)) continue;
    emitted.add(u);
    topoIds.push(u);
    for (const v of (dagOut.get(u) || [])) {
      const nextDeg = (inDeg.get(v) || 0) - 1;
      inDeg.set(v, nextDeg);
      if (nextDeg === 0) ready.push(v);
    }
  }
  reachable.forEach((id) => {
    if (!emitted.has(id)) topoIds.push(id);
  });

  const onPathNodes = topoIds
    .map((id) => byId.get(id))
    .filter((node) => node && node.type !== 'start' && node.type !== 'end');

  // Cluster by phase in first-seen topological order so each phase stays contiguous.
  const phases = new Map();
  let key = '';
  onPathNodes.forEach((node) => {
    // A block without a phase stays in the one it follows (audit 22/12), instead of a group of its own.
    key = (node.config?.phase || '').trim().toLowerCase() || key;
    phases.set(key, [...(phases.get(key) || []), node]);
  });
  const orderedOnPath = [...phases.values()].flat();
  const onPathIds = new Set(orderedOnPath.map((node) => node.id));
  const offPathNodes = fallback.filter((node) => !onPathIds.has(node.id));

  return [...orderedOnPath, ...offPathNodes];
}

const isOnPathItem = (item, reachable) => {
  if (!item?.node) return false;
  if (item.step?.not_asked || item.step?.status === 'skipped') return false;
  return !reachable || reachable.has(item.node.id);
};

/**
 * Groups a run's on-path steps into collapsible phases and separates off-path/untaken branches.
 * Active and blocked phases open by default; completed and future phases start collapsed.
 */
export function runPhases(items, run = null) {
  const reachable = run ? reachableNodeIds(run) : null;
  const onPath = [];
  const offPath = [];
  items.forEach((item) => {
    if (isOnPathItem(item, reachable)) onPath.push(item);
    else offPath.push(item);
  });

  const rawPhases = [];
  onPath.forEach((item) => {
    const title = String(item.node?.item || item.node?.config?.phase || '').trim();
    const norm = title.toLowerCase();
    const prev = rawPhases.at(-1);
    if (prev && (prev.norm === norm || (!norm && !prev.each))) {
      prev.items.push(item);
    } else {
      rawPhases.push({ norm, title, each: Boolean(item.node?.item), items: [item] });
    }
  });

  const phases = rawPhases.map((group, index) => {
    const counted = group.items.filter((item) => !['milestone'].includes(item.node.type));
    const done = counted.filter((item) => ['done', 'skipped'].includes(item.step?.status) || item.step?.not_asked).length;
    const total = counted.length;
    const hasBlocked = group.items.some((item) => item.step?.status === 'blocked');
    const hasActive = group.items.some((item) => item.step?.status === 'active');
    const allDone = total > 0 ? done === total : group.items.every((item) => item.step?.status === 'done');
    const status = hasBlocked ? 'blocked' : hasActive ? 'active' : allDone ? 'done' : 'todo';
    return {
      key: `${index}:${group.norm || 'steps'}`,
      index,
      title: group.title,
      items: group.items,
      done,
      total,
      status,
      defaultOpen: ['active', 'blocked'].includes(status) || (rawPhases.length === 1 && onPath.length <= 8),
    };
  });

  const activeIdx = phases.findIndex((phase) => ['blocked', 'active'].includes(phase.status));
  const activePhaseIndex = activeIdx >= 0
    ? activeIdx
    : (run?.status === 'done' && phases.length > 0 ? phases.length - 1 : Math.max(0, phases.findIndex((phase) => phase.status !== 'done')));

  return {
    phases,
    onPath,
    offPath,
    hiddenCount: offPath.length,
    hasNamedPhases: phases.some((phase) => Boolean(phase.title)),
    activePhaseIndex,
  };
}

/** A run's progress along its real path: its steps done, the one under way, how many in all, and percentage. */
export function runProgress(items, run = null) {
  const reachable = run ? reachableNodeIds(run) : null;
  const scoped = run ? items.filter((item) => isOnPathItem(item, reachable)) : items;
  const counted = scoped.filter((item) => !['milestone'].includes(item.node.type));
  const done = counted.filter((item) => ['done', 'skipped'].includes(item.step?.status) || item.step?.not_asked).length;
  const current = counted.find((item) => ['active', 'blocked'].includes(item.step?.status)) || null;
  const total = counted.length;
  const percent = run?.status === 'done' ? 100 : (total > 0 ? Math.min(100, Math.round((done / total) * 100)) : 0);

  return { items: counted, done, total, current, percent };
}

/**
 * What a folder's trash would pause (18/12), for the window that confirms the deletion: how many runs, the first
 * one's name and progress, what waits for the reader and how many Agents are at work. Null when nothing runs.
 */
export async function runsUnderTrash(folderId) {
  try {
    const data = (await api.get(`/work-folders/${folderId}/processes`, { under: 1 }, { errorHandler: false })).data;
    const runs = data.runs || [];
    if (!runs.length) return null;
    const items = (run) => liveReadingOrder(run).map((node) => ({ node, step: run.steps?.[node.id] || null }));
    const first = runProgress(items(runs[0]), runs[0]);
    const active = runs.flatMap(items).filter((item) => item.step?.status === 'active');
    return {
      count: runs.length,
      name: runs[0].name,
      done: first.done,
      total: first.total,
      // An Agent that asks waits for its person; only the server knows which Agents are at work right now.
      mine: active.filter((item) => (item.node.type !== 'agent' || item.step.asking) && (item.step.assignee === data.me || (item.step.assignees || []).includes(data.me))).length,
      agents: data.agents_at_work || 0,
    };
  } catch {
    return null;
  }
}

/** For the pages that send a folder to the trash: `trashRuns` is what the window says will be paused. */
export const trashRunsNotice = () => ({
  trashRuns: null,
  async loadTrashRuns(folder) {
    this.trashRuns = null;
    if (folder?.id) this.trashRuns = await runsUnderTrash(folder.id);
  },
});

/** A deletion undone at once: the folder comes back and its runs go on, as if nothing had happened. */
export async function undoTrash(folderId, pausedRuns = []) {
  await api.post(`/access/work_folder/${folderId}/restore`);
  await Promise.all(pausedRuns.map((id) => api.post(`/processes/runs/${id}/resume`, { node: '' }, { errorHandler: false }).catch(() => {})));
}

const UNDO_KEY = 'trash-undo';

/** What follows a folder sent to the trash: the message, and « Undo » which brings it and its runs back. */
export function offerTrashUndo(folderId, pausedRuns, done) {
  toast.show(
    pausedRuns.length === 0 ? __('Sent to the trash.') : (pausedRuns.length === 1 ? __('Sent to the trash. Its process is paused.') : __('Sent to the trash. Its processes are paused.')),
    'ti ti-trash',
    { label: __('Undo'), run: () => undoTrash(folderId, pausedRuns).then(done) },
  );
}

/** A project deleted from its own page leaves for another one (18/12): the message waits for it there. */
export function deferTrashUndo(folderId, pausedRuns) {
  sessionStorage.setItem(UNDO_KEY, JSON.stringify({ id: folderId, paused: pausedRuns }));
}

/** Shows the message a deletion left for this page, once. */
export function showDeferredTrashUndo(done) {
  try {
    const kept = JSON.parse(sessionStorage.getItem(UNDO_KEY) || 'null');
    sessionStorage.removeItem(UNDO_KEY);
    if (kept?.id) offerTrashUndo(kept.id, kept.paused || [], done);
  } catch {
    sessionStorage.removeItem(UNDO_KEY);
  }
}

/** Still under way: shown first. Done, stopped: set apart, unfolded on demand. */
export function isPastRun(run) {
  return !['active', 'blocked'].includes(run?.status);
}

/**
 * A run stopped by hand stops its steps under way (09/11). A run stopped before
 * that left them « active »: they read as stopped too.
 */
export function stoppedWithRun(run, step) {
  return run?.status === 'cancelled' && ['active', 'blocked'].includes(step?.status) ? { ...step, status: 'stopped' } : step;
}

const shortDay = (timestamp) => new Date(timestamp * 1000).toLocaleDateString(document.documentElement.lang || undefined, { day: 'numeric', month: 'short' });

// Due another day: not « now », and after what waits today (essai 17/12).
const dueLater = (step) => Number(step?.due_at) > 0 && new Date(step.due_at * 1000).toDateString() !== new Date().toDateString() && step.due_at * 1000 > Date.now();

// « Since 2 days · reminder on 24 Nov » (lot 4, 16/11): how long a step under way has waited, its next reminder.
const waitedText = (step) => {
  if (!step?.started_at) return '';
  const days = Math.floor((Date.now() / 1000 - step.started_at) / 86400);
  const since = days < 1 ? __('since today') : days === 1 ? __('since 1 day') : __('since :count days', { ':count': days });
  const remind = step.remind_at
    ? __('reminder on :date', { ':date': shortDay(step.remind_at) })
    : '';
  return [since, remind].filter(Boolean).join(' · ');
};

/**
 * Where a process is followed in the Chat (20/11): whoever launched it, the conversation it came from; anyone else,
 * a conversation of their own, made on the first visit.
 */
export function runChatHref(run, me) {
  return run.conversation_id && run.launcher_id === me
    ? `/app/chat/${run.conversation_id}`
    : `/app/processes/runs/${run.id}/chat`;
}

export const folderProcesses = (initialFolderId) => ({
  folderId: initialFolderId || '',
  chatHref(run) {
    return runChatHref(run, this.me);
  },
  // The Agents at work on the project (22/11): one line each, followed in the Chat.
  agentHref(line) {
    return `/app/agents/works/${line.mission_id}/chat`;
  },
  runs: [],
  agents: [],
  me: null,
  loading: true,
  busy: false,
  q: '',
  filter: 'all',
  reasons: {},
  presentDates: {},
  candidates: [],
  candidatesLoaded: false,
  candidatesFolder: null,
  reassigning: null,
  reassignTo: '',
  _onTaskChanged: null,
  _onRunsOpen: null,
  _retries: 0,
  _retryTimer: null,

  init() {
    this.load();
    // A step answered or ticked in the task card moves the run on (lot 1, 09/11).
    this._onTaskChanged = (event) => {
      const metadata = event.detail?.task?.metadata;
      if (metadata?.process_run || metadata?.agent_mission) this.load();
    };
    this._onRunsOpen = () => this.load();
    window.addEventListener('task-changed', this._onTaskChanged);
    window.addEventListener('project-runs-open', this._onRunsOpen);
  },

  destroy() {
    clearTimeout(this._retryTimer);
    if (this._onTaskChanged) {
      window.removeEventListener('task-changed', this._onTaskChanged);
      this._onTaskChanged = null;
    }
    if (this._onRunsOpen) {
      window.removeEventListener('project-runs-open', this._onRunsOpen);
      this._onRunsOpen = null;
    }
  },

  notifyRunUpdated(run) {
    if (typeof window === 'undefined' || typeof window.dispatchEvent !== 'function') return;
    window.dispatchEvent(new CustomEvent('process-run-updated', {
      detail: {
        runId: run?.id || this.runId || '',
        folderId: run?.folder_id || this.folderId || '',
      },
    }));
  },

  currentRuns() {
    return this.runs.filter((run) => !isPastRun(run));
  },

  sortedCurrentRuns() {
    const rank = (run) => (run.status === 'blocked' ? 0 : (this.runWaitsForMe(run) ? 1 : 2));
    return [...this.currentRuns()].sort((a, b) => rank(a) - rank(b));
  },

  blockedRunsCount() {
    return this.currentRuns().filter((run) => run.status === 'blocked').length;
  },

  waitingRunsCount() {
    const runs = this.currentRuns().filter((run) => run.status !== 'blocked' && this.runWaitsForMe(run)).length;
    const waitingAgents = (this.agents || []).filter((line) => line.waiting).length;
    return runs + waitingAgents;
  },

  activeWorkTotal() {
    return this.currentRuns().length + (this.agents || []).length;
  },

  /** Paused with their project in the trash (18/12): they wait for « Resume ». */
  pausedRuns() {
    return this.runs.filter((run) => run.status === 'paused');
  },

  async resumeRun(run) {
    if (this.busy) return;
    this.busy = true;
    try {
      await api.post(`/processes/runs/${run.id}/resume`, { node: '' }, { errorHandler: false });
      await this.load();
      this.notifyRunUpdated(run);
    } catch (error) {
      toast.error(error?.response?.data?.message || __('The request didn’t go through. Your input has been kept: you can try again.'));
    } finally {
      this.busy = false;
    }
  },

  filteredCurrentRuns() {
    const query = String(this.q || '').trim().toLowerCase();
    return this.sortedCurrentRuns().filter((run) => {
      if (this.filter === 'blocked' && run.status !== 'blocked') return false;
      if (this.filter === 'waiting' && (run.status === 'blocked' || !this.runWaitsForMe(run))) return false;
      if (!query) return true;
      return `${run.name || ''} ${this.bannerStepLine(run)}`.toLowerCase().includes(query);
    });
  },

  filteredAgents() {
    if (this.filter === 'blocked') return [];
    const query = String(this.q || '').trim().toLowerCase();
    return (this.agents || []).filter((line) => {
      if (this.filter === 'waiting' && !line.waiting) return false;
      if (!query) return true;
      return String(line.agent || '').toLowerCase().includes(query);
    });
  },

  openProjectRunsPane() {
    if (typeof window !== 'undefined') {
      window.dispatchEvent(new CustomEvent('project-runs-open'));
      window.sidebar?.open('project-runs');
    }
  },

  closeRunsPane() {
    window.sidebar?.close();
  },

  isPast(run) {
    return isPastRun(run);
  },

  progress(run) {
    return runProgress(this.steps(run), run);
  },

  phasesInfo(run) {
    return runPhases(this.steps(run), run);
  },

  /** The step is in the reader's hands: theirs to answer, or theirs to follow when someone outside has the answer. */
  given(item) {
    const step = item.step;
    if (item.node?.type === 'agent' && !step?.asking) return false;
    return step?.status === 'active' && (step.assignee === this.me || (step.assignees || []).includes(this.me));
  },

  /** The step waits for the person reading: said plainly, as « À vous » (screen 19). Never an answer only a client has. */
  mine(item) {
    return item.node?.type !== 'client' && this.given(item);
  },

  dot(item) {
    if (['done', 'skipped'].includes(item.step?.status) || item.step?.not_asked) return 'done';
    return ['active', 'blocked'].includes(item.step?.status) ? 'now' : 'todo';
  },

  stepDot(item) {
    if (item.step?.status === 'blocked') return 'blocked';
    return this.dot(item);
  },

  /**
   * What a step says beside it: « À vous, maintenant » on the reader's, with what it waits for when that says more
   * than who has it (« waiting for the answers », « meeting planned … »).
   */
  meta(item) {
    if (!this.mine(item)) return this.stateLabel(item);
    const plain = [__('With :name', { ':name': item.step.assignee_name || '' }), p__('process', 'Under way')];
    const label = this.stepLabel(item);
    const when = dueLater(item.step) ? __('Yours, due on :date', { ':date': shortDay(item.step.due_at) }) : p__('process', 'Yours, now');
    return [when, plain.includes(label) ? '' : label].filter(Boolean).join(' · ');
  },

  /** The phase under way (audit 22/12): said instead of a step count, whose total moves with each choice. */
  phaseName(run) {
    if (!run || !['active', 'blocked'].includes(run.status)) return '';
    const info = this.phasesInfo(run);
    return info.phases[info.activePhaseIndex]?.title || '';
  },

  /** What the card in the thread says under the run's name. */
  cardLine(run) {
    const phase = this.phaseName(run);
    if (!phase) return this.summaryLine(run);
    return [run.status === 'blocked' ? this.runLabel(run) : '', phase].filter(Boolean).join(' · ');
  },

  /**
   * What the run has produced so far, the latest first: its Agents' reports and files, its steps' documents. The
   * report a step already shows on its own is left out.
   */
  stepDocuments(run, item) {
    const seen = new Set([item?.step?.prior_report?.id]);
    return [...(run?.history || [])].reverse().flatMap((entry) => {
      const step = run.steps?.[entry.node];
      const node = (run.nodes || []).find((one) => one.id === entry.node);
      const own = step?.document_id && node ? [{ id: step.document_id, title: this.title(node) }] : [];
      return [...(step?.report?.deliverables || []), ...own];
    }).filter((row) => row?.id && !seen.has(row.id) && seen.add(row.id)).slice(0, 8);
  },

  /** Compact progress summary line for the Chat thread and right side pane. */
  summaryLine(run) {
    if (!run) return '';
    const p = this.progress(run);
    const info = this.phasesInfo(run);
    const parts = [];
    if (['done', 'cancelled', 'blocked', 'paused'].includes(run.status)) {
      parts.push(this.runLabel(run));
    }
    if (info.hasNamedPhases && info.phases.length > 1 && ['active', 'blocked'].includes(run.status)) {
      parts.push(__('Phase :current of :total', { ':current': info.activePhaseIndex + 1, ':total': info.phases.length }));
    }
    if (p.total > 0) {
      parts.push(__(':done of :total steps', { ':done': p.done, ':total': p.total }));
    }
    return parts.join(' · ') || this.runLabel(run);
  },

  /** Calm 1-line live status when the process is moving on someone else or an Agent. */
  liveSummary(run) {
    if (!run || this.isPast(run)) return '';
    const current = this.progress(run).current;
    if (!current) return '';
    const detail = current.node?.type === 'agent' ? this.stepLabel(current) : this.meta(current);
    return [this.title(current.node), detail].filter(Boolean).join(' · ');
  },

  /** Its Agent is stopped on a question of whoever reads: shown as their turn, not as work under way (essai 17/12). */
  agentAsksMe(run) {
    const step = run && !this.isPast(run) ? this.progress(run).current?.step : null;
    return Boolean(step?.asking) && (step.assignees || [step.assignee]).includes(this.me);
  },

  /** Whether an active run has an on-path step currently waiting on the person reading. */
  runWaitsForMe(run) {
    if (!run || run.status !== 'active') return false;
    return this.phasesInfo(run).onPath.some((item) => (
      this.given(item)
      || ((item.step?.missing_access || []).length > 0 && run.launcher_id === this.me)
      || (item.node.type === 'client' && item.step?.status === 'active' && run.launcher_id === this.me)
    ));
  },

  /** Concise 1-line phase + active step context for the Project banner. */
  bannerStepLine(run) {
    if (!run) return '';
    const info = this.phasesInfo(run);
    const current = this.progress(run).current;
    const phaseTitle = info.hasNamedPhases ? (info.phases[info.activePhaseIndex]?.title || '') : '';
    if (!current) return this.summaryLine(run);
    const head = [phaseTitle, this.title(current.node)].filter(Boolean).join(' — ');
    if (run.status === 'blocked') {
      return [head, this.reason(current.step?.reason, current.step)].filter(Boolean).join(' · ');
    }
    if (this.mine(current)) return head;
    const status = this.stepLabel(current);
    return [head, status].filter(Boolean).join(' · ');
  },

  // The task behind a step, opened in the card on the right (lot 1, 09/11).
  stepTask(item) {
    return item.step?.task_id || (item.step?.task_ids || []).find(Boolean) || '';
  },

  openStepTask(item) {
    const id = this.stepTask(item);
    if (id) {
      openTaskCard({ id });
    }
  },

  async load() {
    if (!this.folderId) {
      this.loading = false;
      return;
    }
    let again = false;
    try {
      const data = (await api.get(`/work-folders/${this.folderId}/processes`, {}, { errorHandler: false })).data;
      if (!Array.isArray(data?.runs)) throw new Error('Unreadable answer');
      this.runs = data.runs;
      this.agents = data.agents || [];
      this.me = data.me;
      this._retries = 0;
    } catch (error) {
      // One read lost on the way is not a process gone: asked again before saying so, or the pane said « can no
      // longer be read » for good (23/12). A refusal (4xx) is an answer.
      const status = error?.response?.status || 0;
      if (!this.runs.length && this._retries < 3 && (status < 400 || status === 429 || status >= 500)) {
        this._retries += 1;
        clearTimeout(this._retryTimer);
        this._retryTimer = setTimeout(() => this.load(), 1000 * this._retries);
        again = true;
        return;
      }
      toast.error(error?.response?.data?.message || __('The request didn’t go through. Your input has been kept: you can try again.'));
    } finally {
      this.loading = again;
    }
  },

  /** A step may come back (a refusal redone): what was typed the last time is not its new answer (essai 17/12). */
  forgetAnswer(run, nodeId) {
    delete this.reasons[run.id + nodeId];
    delete this.presentDates[run.id + nodeId];
    delete this.mails[run.id + nodeId];
  },

  async answer(run, nodeId, action) {
    if (this.busy) return;
    const reason = (this.reasons[run.id + nodeId] || '').trim();
    if (action === 'refuse' && reason === '') {
      toast.error(__('Say why you refuse: the person who redoes the step will read it.'));
      return;
    }
    if (action === 'cancel' && !await confirmWindow({ heading: p__('heading', 'Stop the process'), message: __('Stop this process? Its open tasks will be cancelled.'), confirm: p__('button', 'Stop'), danger: false })) return;
    // An approval that shows a mail (lot 2, 15/11): « Send » sends it as corrected, then approves.
    const mail = action === 'approve' ? this.mailFor(run, nodeId) : null;
    this.busy = true;
    try {
      await api.post(`/processes/runs/${run.id}/${action}`, { node: nodeId, reason, ...(mail ? { mail } : {}) }, { errorHandler: false });
      this.forgetAnswer(run, nodeId);
      if (mail) toast.success(__('Mail sent. The process goes on.'));
      await this.load();
      this.notifyRunUpdated(run);
    } catch (error) {
      toast.error(error?.response?.data?.message || __('The request didn’t go through. Your input has been kept: you can try again.'));
    } finally {
      this.busy = false;
    }
  },

  /** The mail an approval waiting for me shows (lot 11.2), copied once so its corrections stay while it is read again. */
  mails: {},

  mailFor(run, nodeId) {
    const mail = run?.steps?.[nodeId]?.mail;
    if (!mail) return null;
    this.mails[run.id + nodeId] ??= { ...mail };
    return this.mails[run.id + nodeId];
  },

  // A step added before another, on this folder only (08/11).
  adding: null,

  startAdding(run, nodeId) {
    this.adding = { run: run.id, node: nodeId, label: '', who: 'me', due_days: 0 };
  },

  async addStep(run) {
    if (this.busy || !this.adding?.label.trim()) return;
    this.busy = true;
    try {
      const { node, label, who, due_days } = this.adding;
      await api.post(`/processes/runs/${run.id}/add`, { node, label, who, due_days: Number(due_days) || 0 }, { errorHandler: false });
      this.adding = null;
      await this.load();
      this.notifyRunUpdated(run);
    } catch (error) {
      toast.error(error?.response?.data?.message || __('The request didn’t go through. Your input has been kept: you can try again.'));
    } finally {
      this.busy = false;
    }
  },

  /** The answers of an « Ask » step (08/11). */
  async fillAsked(run, nodeId, values) {
    if (this.busy) return;
    this.busy = true;
    try {
      await api.post(`/processes/runs/${run.id}/fill`, { node: nodeId, answers: values }, { errorHandler: false });
      await this.load();
      this.notifyRunUpdated(run);
    } catch (error) {
      toast.error(error?.response?.data?.message || __('The request didn’t go through. Your input has been kept: you can try again.'));
    } finally {
      this.busy = false;
    }
  },

  /** Optional and on-demand steps (08/11): skipped, or asked for before they are reached. */
  async adapt(run, nodeId, action) {
    if (this.busy) return;
    this.busy = true;
    try {
      await api.post(`/processes/runs/${run.id}/${action}`, { node: nodeId }, { errorHandler: false });
      await this.load();
      this.notifyRunUpdated(run);
    } catch (error) {
      toast.error(error?.response?.data?.message || __('The request didn’t go through. Your input has been kept: you can try again.'));
    } finally {
      this.busy = false;
    }
  },

  /** A presentation delivered live in a meeting (08/12), with date and optional note. */
  async presentedLive(run, nodeId) {
    if (this.busy) return;
    const date = (this.presentDates[run.id + nodeId] || '').trim();
    if (!date) {
      toast.error(__('Choose the date of the meeting.'));
      return;
    }
    this.busy = true;
    try {
      const note = (this.reasons[run.id + nodeId] || '').trim();
      await api.post(`/processes/runs/${run.id}/present`, { node: nodeId, date, note }, { errorHandler: false });
      this.forgetAnswer(run, nodeId);
      await this.load();
      this.notifyRunUpdated(run);
    } catch (error) {
      toast.error(error?.response?.data?.message || __('The request didn’t go through. Your input has been kept: you can try again.'));
    } finally {
      this.busy = false;
    }
  },

  /** An answer received outside Portia (08/11), with what was said. */
  async clientAnswered(run, nodeId, answer) {
    if (this.busy) return;
    this.busy = true;
    try {
      const rawNote = (this.reasons[run.id + nodeId] || '').trim();
      const canRefuse = (run.edges || []).some((edge) => edge.from === nodeId && edge.port === 'refused');
      const finalAnswer = answer === 'refused' && !canRefuse ? 'no' : answer;
      const note = answer === 'refused' && !canRefuse && !rawNote ? p__('button', 'Answer: no') : rawNote;
      await api.post(`/processes/runs/${run.id}/client`, { node: nodeId, answer: finalAnswer, note }, { errorHandler: false });
      this.forgetAnswer(run, nodeId);
      await this.load();
      this.notifyRunUpdated(run);
    } catch (error) {
      toast.error(error?.response?.data?.message || __('The request didn’t go through. Your input has been kept: you can try again.'));
    } finally {
      this.busy = false;
    }
  },

  /** The blocks in the chronological order of this run's live path, each phase in one piece. */
  steps(run) {
    const listed = liveReadingOrder(run);
    // « For each » (08/11): the blocks of one item kept together.
    const grouped = [];
    listed.forEach((node) => {
      if (grouped.includes(node)) return;
      grouped.push(...(node.item ? listed.filter((one) => one.each === node.each && one.item === node.item) : [node]));
    });
    // The name of its phase (07/11), or the item it is for, on the first block of each run of them.
    const heading = (node) => node?.item || node?.config?.phase || '';
    return grouped.map((node, index, nodes) => ({
      node,
      step: stoppedWithRun(run, run.steps[node.id] || null),
      asked: (run.asked || []).includes(node.id),
      phase: heading(node) !== heading(nodes[index - 1]) ? heading(node) : '',
    }));
  },

  /** A date answered on the calendar (11/11): kept as a day, shown day first. */
  stampDay: (stamp) => dayOfStamp(stamp),
  dayStamp: (day) => stampOfDay(day),

  icon(node) {
    // A task under way in a run (11/11): an empty box, since the editor's checkbox reads as done.
    if (node.type === 'task') return 'ti ti-square-rounded';
    return 'ti ti-' + (BLOCKS[node.type]?.icon || 'point');
  },

  title(node) {
    if (node.type === 'each') return `${blockTitle('each')} : ${stepName(node)}`;
    return stepName(node);
  },

  /**
   * Whoever launched answers in another's place, unless the block forbids them (06/11): the server
   * refuses it, so the buttons are not offered.
   */
  stands(run, item) {
    return run.launcher_id === this.me && !(item.step?.forbidden || []).includes(this.me);
  },

  async loadCandidates(run = null) {
    const targetFolder = run?.task_folder_id || run?.folder_id || this.folderId;
    if (!targetFolder || (this.candidatesLoaded && this.candidatesFolder === targetFolder)) return;
    this.candidatesFolder = targetFolder;
    this.candidatesLoaded = true;
    try {
      const response = await api.get(`/work-folders/${targetFolder}/tasks/assignees`, {}, { errorHandler: false });
      this.candidates = response.data.data || [];
    } catch {
      this.candidatesLoaded = false;
    }
  },

  canReassign(run, item) {
    if (!run || !['active', 'blocked'].includes(run.status)) return false;
    if (item.step?.status === 'active') return Boolean(this.stepTask(item));
    return item.step?.status === 'blocked' && ['no_folder_access', 'no_one', 'forbidden'].includes(item.step?.reason);
  },

  startReassign(run, nodeId) {
    const key = `${run.id}:${nodeId}`;
    this.reassigning = this.reassigning === key ? null : key;
    this.reassignTo = '';
    if (this.reassigning) this.loadCandidates(run);
  },

  async reassignStep(run, nodeId) {
    if (this.busy || !this.reassignTo) return;
    this.busy = true;
    try {
      await api.post(`/processes/runs/${run.id}/reassign`, { node: nodeId, person: this.reassignTo }, { errorHandler: false });
      toast.success(__('Step reassigned.'));
      this.reassigning = null;
      this.reassignTo = '';
      await this.load();
      this.notifyRunUpdated(run);
    } catch (error) {
      toast.error(error?.response?.data?.message || __('The request didn’t go through. Your input has been kept: you can try again.'));
    } finally {
      this.busy = false;
    }
  },

  async grantStepAccess(run, item) {
    if (this.busy) return;
    const ids = (item.step?.missing_access || []).map((person) => person.id).filter(Boolean);
    this.busy = true;
    try {
      await api.post(`/processes/runs/${run.id}/grant`, { node: item.node.id, user_ids: ids }, { errorHandler: false });
      toast.success(__('Project shared. The process goes on.'));
      // Clear cached assignees/candidates so designate, share, and reassign immediately see newly granted members.
      this.candidatesLoaded = false;
      this.candidates = [];
      await this.load();
      this.notifyRunUpdated(run);
    } catch (error) {
      toast.error(error?.response?.data?.message || __('The request didn’t go through. Your input has been kept: you can try again.'));
    } finally {
      this.busy = false;
    }
  },

  missingNames(item) {
    return (item.step?.missing_access || []).map((person) => person.name).filter(Boolean).join(', ');
  },

  canChoose(run, item) {
    const waits = item.step?.assignees ? item.step.assignees.includes(this.me) : item.step?.assignee === this.me;
    return run.status === 'active' && item.node.type === 'choice' && item.step?.status === 'active'
      && (waits || this.stands(run, item));
  },

  /** One of the named answers of a choice (05/11): the process follows that answer's arrow. */
  async choose(run, nodeId, option) {
    if (this.busy) return;
    this.busy = true;
    try {
      await api.post(`/processes/runs/${run.id}/choose`, { node: nodeId, option }, { errorHandler: false });
      await this.load();
      this.notifyRunUpdated(run);
    } catch (error) {
      toast.error(error?.response?.data?.message || __('The request didn’t go through. Your input has been kept: you can try again.'));
    } finally {
      this.busy = false;
    }
  },

  canDesignate(run, item) {
    const waits = item.step?.assignees ? item.step.assignees.includes(this.me) : item.step?.assignee === this.me;
    return run.status === 'active' && item.node.type === 'designate' && item.step?.status === 'active'
      && (waits || this.stands(run, item));
  },

  canShare(run, item) {
    const waits = item.step?.assignees ? item.step.assignees.includes(this.me) : item.step?.assignee === this.me;
    return run.status === 'active' && item.node.type === 'share' && item.step?.status === 'active' && !item.step.shared
      && (waits || this.stands(run, item));
  },

  /** The tasks a « Share out » step hands out (11/11): the process goes on once all of them are done. */
  async share(run, nodeId, rows, wait = true) {
    if (this.busy) return;
    this.busy = true;
    try {
      const tasks = rows.filter((row) => row.title.trim() || row.person);
      await api.post(`/processes/runs/${run.id}/share`, { node: nodeId, tasks, wait }, { errorHandler: false });
      await this.load();
      this.notifyRunUpdated(run);
    } catch (error) {
      toast.error(error?.response?.data?.message || __('The request didn’t go through. Your input has been kept: you can try again.'));
    } finally {
      this.busy = false;
    }
  },

  /** The person a « Designate » step picks (05/11): the blocks given to its role go to them. */
  async designate(run, nodeId, person) {
    if (this.busy) return;
    this.busy = true;
    try {
      await api.post(`/processes/runs/${run.id}/designate`, { node: nodeId, person }, { errorHandler: false });
      await this.load();
      this.notifyRunUpdated(run);
    } catch (error) {
      toast.error(error?.response?.data?.message || __('The request didn’t go through. Your input has been kept: you can try again.'));
    } finally {
      this.busy = false;
    }
  },

  canAnswer(run, item) {
    // Given to several people (06/11): each still waited for answers their own.
    const waits = item.step?.assignees ? item.step.assignees.includes(this.me) : item.step?.assignee === this.me;
    return run.status === 'active' && item.node.type === 'approval' && item.step?.status === 'active'
      && (waits || this.stands(run, item));
  },

  // What the step is at, then how long it has waited and when it reminds (lot 4, 16/11).
  stateLabel(item) {
    return [this.stepLabel(item), item.step?.status === 'active' && waitedText(item.step)].filter(Boolean).join(' · ');
  },

  stepLabel(item) {
    const step = item.step;
    if (!step && item.node.config?.on_demand) {
      return item.asked ? p__('process', 'Asked for') : p__('process', 'On demand: not asked for');
    }
    if (!step && item.node.added) return __('Added to this folder by :name', { ':name': item.node.added.by });
    if (!step) return p__('process', 'Not reached');
    if (step.not_asked) return p__('process', 'Not asked for: left out');
    if (step.skipped) return __('Skipped by :name', { ':name': step.skipped.by });
    // Stopped by hand (09/11): the step stops with the run, its task closed.
    if (step.status === 'stopped') return p__('process', 'Stopped with the process');
    if (step.status === 'blocked') return this.reason(step.reason, step);
    // It could not go on and took the way written for it (verrou 6, 08/12).
    // Its first sentence only: the advice that follows (try again, skip) is for a stopped step.
    if (step.port === 'failed') {
      const text = this.reason(step.reason, step);
      return __('Failed, went on by the way planned: :reason', { ':reason': step.reason_detail ? text : text.split(/(?<=\.)\s/)[0] });
    }
    // Another block of a « first to come » ended first (06/11).
    if (step.status === 'skipped') return p__('process', 'No longer needed');
    if (step.status === 'active' && item.node.config?.when && !step.opened) {
      return __('Opens when: :event', { ':event': (Object.fromEntries(waitEvents())[item.node.config.when] || '').toLowerCase() });
    }
    if (step.status === 'active') {
      // An answer awaited from whoever the process names (19/11), « the client » being only one of them.
      if (item.node.type === 'client') {
        return item.node.config?.from ? __('Waiting for the answer of :who', { ':who': item.node.config.from }) : __('Waiting for an answer');
      }
      // Its Agent asked something (recette 08/12): the question waits in « My tasks », for the step's owner.
      if (item.node.type === 'agent' && step.asking) {
        if ((step.assignees || [step.assignee]).includes(this.me)) return __('The Agent is waiting for your answer');
        return step.assignee_name
          ? __('The Agent waits for :name, in My tasks', { ':name': step.assignee_name })
          : p__('process', 'The Agent waits for an answer, in My tasks');
      }
      // Its turn ended (18/12): it is woken later, or the run takes the step up in a moment.
      if (item.node.type === 'agent' && step.agent_state === 'waiting') return p__('process', 'The Agent has done its part and waits for what comes next');
      if (item.node.type === 'agent' && step.agent_state === 'done') return p__('process', 'The Agent has finished, what follows is on its way');
      if (item.node.type === 'agent') {
        return step.assignee_name
          ? __('The Agent is working (for :name)', { ':name': step.assignee_name })
          : p__('process', 'The Agent is working');
      }
      if (item.node.type === 'wait') return p__('process', 'Waiting');
      // « At the same time » (07/11): its blocks are under way.
      if (item.node.type === 'together') return p__('process', 'Waiting for all its blocks');
      // 08/11: what the folder must get for the block to end.
      if (item.node.type === 'meeting' && step.meet_at) {
        const when = new Date(step.meet_at * 1000).toLocaleString(document.documentElement.lang || undefined, { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
        return __('With :name: meeting planned :when', { ':name': step.assignee_name || '', ':when': when });
      }
      if (item.node.type === 'meeting') return __('With :name: waiting for the meeting’s transcript', { ':name': step.assignee_name || '' });
      if (item.node.type === 'document') return __('With :name: waiting for the document', { ':name': step.assignee_name || '' });
      if (item.node.type === 'ask') return __('With :name: waiting for the answers', { ':name': step.assignee_name || '' });
      if (item.node.type === 'present') return __('With :name: waiting for the presentation to be sent', { ':name': step.assignee_name || '' });
      if (item.node.type === 'each' && item.node.config?.enough > 0) {
        return __(':started of :count started, goes on once :enough are over', { ':started': item.step.started ?? 0, ':count': (item.step.items || []).length, ':enough': item.node.config.enough });
      }
      if (item.node.type === 'each') {
        return __(':started of :count started', { ':started': item.step.started ?? 0, ':count': (item.step.items || []).length });
      }
      return step.assignee_name ? __('With :name', { ':name': step.assignee_name }) : p__('process', 'Under way');
    }
    // « If » (07/11): the answer it found.
    if (item.node.type === 'if') return step.port === 'yes' ? p__('process', 'Yes') : p__('process', 'No');
    if (item.node.type === 'milestone') return p__('process', 'Reached');
    if (item.node.type === 'ask' && step.filled) return __('Answered by :name', { ':name': step.filled.by });
    if (item.node.type === 'present' && step.presented) {
      const day = String(step.presented.date || '').replace(/^(\d{4})-(\d{2})-(\d{2})$/, '$3/$2/$1');
      return __('Presented in a meeting on :date by :name', { ':date': day, ':name': step.presented.by || '' });
    }
    // « Folder » (08/11): what it made.
    if (item.node.type === 'folder') {
      const opened = step.folder_name ? __('Folder opened: :name', { ':name': step.folder_name }) : '';
      const made = (step.made || []).length ? __('Subfolders made: :names', { ':names': step.made.join(', ') }) : '';
      const opens = step.gained_all ? __('Put in :team: the whole workspace gains access', { ':team': step.team })
        : __('Put in :team: :count people of this team gain access', { ':team': step.team, ':count': step.gained });
      const team = step.team ? (step.gained ? opens : __('Put in :team', { ':team': step.team })) : '';
      return [opened, made, team].filter(Boolean).join(' · ') || p__('process', 'Done');
    }
    // No answer in time (08/11): the way written for it.
    if (item.node.type === 'client' && step.silent) {
      if (step.port === 'refused') return __('No answer in time: goes on as refused');
      return step.port === 'yes' ? __('No answer in time: goes on as approved') : __('No answer in time: goes on as changes asked');
    }
    // Noted by hand (08/11): say who.
    if (item.node.type === 'client' && step.answer) {
      if (step.port === 'refused') return __('Refused, noted by :name', { ':name': step.answer.by });
      return step.port === 'yes'
        ? __('Approved, noted by :name', { ':name': step.answer.by })
        : __('Changes asked, noted by :name', { ':name': step.answer.by });
    }
    // What was answered (audit 22/12): « Done » forgot the reader's own choice.
    const picked = item.node.type === 'choice' && item.node.config?.options?.[Number(String(step.port || '').replace('option-', ''))];
    if (picked) return __('Answer: :answer', { ':answer': picked });
    if (item.node.type === 'designate' && step.designated) return __('Assigned to :name', { ':name': step.designated });
    if (step.port === 'yes') return p__('process', 'Approved');
    if (step.port === 'no' || step.port === 'refused') return p__('process', 'Refused');
    return p__('process', 'Done');
  },

  isInfoRequest(step = null) {
    if (!step || !['agent_failed', 'agent_blocked'].includes(step.reason)) return false;
    const detail = String(step.reason_detail || '').trim();
    if (!detail) return false;
    return detail.includes('?') || detail.length >= 45;
  },

  blockedNotice(step = null) {
    if (!step) return '';
    if (this.isInfoRequest(step)) return String(step.reason_detail || '').trim();
    return this.reason(step.reason, step);
  },

  replyToBlockedStep(run, item) {
    window.dispatchEvent(new CustomEvent('chat-reply-step', {
      detail: {
        runId: run?.id || null,
        nodeId: item?.node?.id || null,
        stepLabel: item?.node ? this.title(item.node) : '',
      },
    }));
  },

  reason(code, step = null) {
    if ((code === 'agent_failed' || code === 'agent_blocked') && step?.reason_detail) {
      return __('Agent failed: :reason', { ':reason': step.reason_detail });
    }
    return {
      no_one: __('No one can take this step: nobody holds the position, or the person cannot see the folder.'),
      no_folder_access: __('The person for this step cannot see this project. Share the project with them or reassign the step.'),
      forbidden: __('Everyone who could take this step is forbidden from it.'),
      agent_failed: __('The Agent could not finish. Look at its work in Agents, then try the step again or skip it.'),
      agent_blocked: __('Agent failed. Look at its work in Agents, then try the step again or skip it.'),
      agent_unavailable: __('Agents are not available in this workspace.'),
      task_missing: __('The step’s task was deleted.'),
      loop_limit: __('This step came back too many times.'),
      no_choice: __('The task was closed without picking an answer.'),
      no_document: __('The task was closed but no document came into the folder.'),
      no_answer: __('The task was closed without the answers.'),
      no_share: __('The task was closed without handing out any task.'),
      no_presentation: __('The task was closed but no presentation was sent to the client.'),
      folder_forbidden: __('Whoever launched may not add subfolders to this folder.'),
      team_missing: __('The team written in the block no longer exists.'),
      team_refused: __('The folder could not be put in the team: a team holds projects only, put there by someone who may move them.'),
    }[code] || __('The process stopped here.');
  },

  runLabel(run) {
    return {
      active: p__('process', 'Under way'),
      done: p__('process', 'Finished'),
      blocked: p__('process', 'Stopped'),
      cancelled: p__('process', 'Cancelled'),
      paused: p__('process', 'Paused'),
    }[run.status] || run.status;
  },

  date(timestamp) {
    return new Intl.DateTimeFormat(document.documentElement.lang || undefined, { dateStyle: 'medium' }).format(new Date(timestamp * 1000));
  },
});

// An Agent at work moves the run by itself. Any other step waits for someone, whose answer is told by an event here.
const movesAlone = (run) => Object.entries(run.steps || {}).some(([id, step]) => step?.status === 'active' && !step.asking
  && step.agent_state !== 'waiting' && (run.nodes || []).find((node) => node.id === id)?.type === 'agent');

/** Reads a run again while the page is looked at: often while it moves alone, once a minute otherwise (audit 22/12). */
const watchRun = (view, often) => {
  let read = Date.now();
  return setInterval(() => {
    const run = view.run;
    if (document.visibilityState !== 'visible' || !run || view.isPast(run)) return;
    if (!movesAlone(run) && Date.now() - read < 60000) return;
    read = Date.now();
    view.load();
  }, often);
};

/**
 * A workflow launched from the Chat (lot 11.1 of « Projets », unified UX PR 2): speaks as a peer participant with one
 * compact progress bar and only the reader's actionable steps inline; full collapsible phases live in the right pane.
 */
// `folded` (21/12): an earlier run's card docked under a later one opens folded, two unfolded cards hid the thread.
export const workflowCard = (part, folded = false) => {
  let launched = null;
  try {
    launched = JSON.parse(part?.result || '{}').run || null;
  } catch {
    launched = null;
  }
  const base = folderProcesses(launched?.folder_id || '');

  return {
    ...base,
    runId: launched?.id || '',
    launchedName: launched?.name || '',
    // The waiting step's gestures show at once; docked above the composer, its line can fold them.
    actionsOpen: !folded,
    _activeStepKey: '',
    menuOpen: false,
    timer: null,
    _onRunUpdated: null,
    _lastRunSignature: '',

    get run() {
      return this.runs.find((run) => run.id === this.runId) || null;
    },

    async load() {
      await base.load.call(this);
      const run = this.run;
      if (!run) return;
      // An Agent that has just finished (18/12): the run goes on now, not at the scheduler's next minute. Once per step.
      const finished = Object.entries(run.steps || {}).filter(([, s]) => s?.status === 'active' && s.agent_state === 'done')
        .map(([id, s]) => `${id}:${s.count || 1}`).join(',');
      if (finished && finished !== this._nudged && run.status === 'active') {
        this._nudged = finished;
        api.post(`/processes/runs/${run.id}/advance`, {}, { errorHandler: false }).then(() => base.load.call(this)).catch(() => {});
      }
      // Another step now waits: its gestures show again even if the previous ones were folded.
      const activeKey = this.yourTurnItems(run).map((item) => item.node.id).join(',');
      // Except long forms (essai 17/12): they covered the answer being read, and are filled just as well by saying it.
      if (activeKey !== this._activeStepKey) {
        this.actionsOpen = !folded && !this.yourTurnItems(run).every((item) => ['ask', 'share'].includes(item.node.type) && item.step?.status !== 'blocked');
      }
      this._activeStepKey = activeKey;
      const sig = `${run.status}:${Object.entries(run.steps || {}).map(([k, s]) => `${k}=${s?.status || ''}${s?.asking ? '?' : ''}`).sort().join(',')}`;
      if (this._lastRunSignature !== '' && sig !== this._lastRunSignature) {
        if (typeof window !== 'undefined' && typeof window.dispatchEvent === 'function') {
          window.dispatchEvent(new CustomEvent('process-thread-sync', { detail: { runId: this.runId } }));
        }
      }
      this._lastRunSignature = sig;
    },

    init() {
      if (!this.runId) {
        this.loading = false;
        return;
      }
      base.init.call(this);
      this._onRunUpdated = (event) => {
        if (event.detail?.runId === this.runId) this.load();
      };
      window.addEventListener('process-run-updated', this._onRunUpdated);
      // Read again while it runs and the page is looked at: a step done elsewhere shows here.
      this.timer = watchRun(this, 10000);
    },

    destroy() {
      clearInterval(this.timer);
      if (this._onRunUpdated) {
        window.removeEventListener('process-run-updated', this._onRunUpdated);
        this._onRunUpdated = null;
      }
      base.destroy.call(this);
    },

    /**
     * A step under way that whoever reads may answer inline here (lot 11.2): theirs, or one whoever launched answers
     * in another's place (06/11); the client's answer is noted by whoever launched.
     */
    actionable(item) {
      const run = this.run;
      // A stopped step (verrou 6, 08/12): tried again or skipped from here, or the only way out was to cancel.
      if (run?.status === 'blocked' && item.step?.status === 'blocked') return true;
      if (!run || run.status !== 'active' || item.step?.status !== 'active') return false;
      if ((item.step?.missing_access || []).length > 0 && run.launcher_id === this.me) return true;
      const theirs = this.given(item) || this.stands(run, item);
      return this.canChoose(run, item) || this.canShare(run, item) || this.canDesignate(run, item) || this.canAnswer(run, item)
        || (item.node.type === 'ask' && theirs)
        // What the step made, opened from « À vous »: the document to write, the meeting's decided tasks.
        || (['document', 'meeting', 'present'].includes(item.node.type) && theirs)
        || (item.node.type === 'client' && (this.given(item) || run.launcher_id === this.me))
        || (Boolean(item.node.config?.optional) && theirs);
    },

    /** Every on-path step waiting on the current reader, including plain human tasks they can open in 1 click. */
    yourTurnItems(run) {
      if (!run) return [];
      return this.phasesInfo(run).onPath.filter((item) => (
        this.actionable(item)
        || (run.status === 'active' && item.node.type === 'task' && this.mine(item) && Boolean(this.stepTask(item)))
      )).sort((left, right) => (Number(left.node.type === 'client') - Number(right.node.type === 'client'))
        || (Number(dueLater(left.step)) - Number(dueLater(right.step))));
    },

    /** Every step shown waits for someone outside: nothing to do yet but note their answer. */
    waitsOutside(run) {
      const items = this.yourTurnItems(run);
      return items.length > 0 && items.every((item) => item.node.type === 'client' && item.step?.status === 'active');
    },

    /** « À vous : … », or who the answer is awaited from, since when, and the next reminder. */
    turnLabel(run) {
      const first = this.yourTurnItems(run)[0];
      if (!first) return '';
      return this.waitsOutside(run) ? this.stateLabel(first) : __('Your turn: :step', { ':step': this.title(first.node) });
    },

    /** Stop the process (truthfully confirms that open tasks are cancelled, without a delete trash icon). */
    async stop() {
      this.menuOpen = false;
      if (this.busy || !await confirmWindow({ heading: p__('heading', 'Stop the process'), message: __('Stop this process? Its open tasks will be cancelled.'), confirm: p__('button', 'Stop'), danger: false })) return;
      this.busy = true;
      try {
        await api.post(`/processes/runs/${this.runId}/cancel`, { node: '' }, { errorHandler: false });
        await this.load();
        this.notifyRunUpdated(this.run || { id: this.runId, folder_id: this.folderId });
      } catch (error) {
        toast.error(error?.response?.data?.message || __('The request didn’t go through. Your input has been kept: you can try again.'));
      } finally {
        this.busy = false;
      }
    },
  };
};

/**
 * Dedicated Process detail view in the Chat's existing right side pane (UX PR 2):
 * collapsible phases (active/blocked open by default), off-path branch toggle, reassign, planning, and Stop.
 */
export const processSidePane = (initialTarget = null) => {
  const base = folderProcesses(initialTarget?.folderId || '');

  return {
    ...base,
    runId: initialTarget?.runId || '',
    fallbackName: initialTarget?.name || '',
    showOffPath: false,
    toggledPhases: {},
    timer: null,
    _onRunUpdated: null,

    get run() {
      return this.runs.find((run) => run.id === this.runId) || null;
    },

    init() {
      base.init.call(this);
      this._onRunUpdated = (event) => {
        if (event.detail?.runId === this.runId) this.load();
      };
      window.addEventListener('process-run-updated', this._onRunUpdated);
      this.timer = watchRun(this, 20000);
    },

    destroy() {
      clearInterval(this.timer);
      if (this._onRunUpdated) {
        window.removeEventListener('process-run-updated', this._onRunUpdated);
        this._onRunUpdated = null;
      }
      base.destroy.call(this);
    },

    syncTarget(target) {
      if (!target?.runId || !target?.folderId) return;
      if (target.runId === this.runId && target.folderId === this.folderId) return;
      this.runId = target.runId;
      this.folderId = target.folderId;
      this.fallbackName = target.name || '';
      this.showOffPath = false;
      this.toggledPhases = {};
      this.candidatesLoaded = false;
      this.candidates = [];
      this.reassigning = null;
      this.adding = null;
      this.runs = [];
      this._retries = 0;
      this.loading = true;
      this.load();
    },

    isPhaseOpen(phase) {
      if (!phase) return false;
      return Object.prototype.hasOwnProperty.call(this.toggledPhases, phase.key)
        ? Boolean(this.toggledPhases[phase.key])
        : Boolean(phase.defaultOpen);
    },

    togglePhase(key, currentOpen) {
      this.toggledPhases = { ...this.toggledPhases, [key]: !currentOpen };
    },

    async stop() {
      if (this.busy || !this.runId || !await confirmWindow({ heading: p__('heading', 'Stop the process'), message: __('Stop this process? Its open tasks will be cancelled.'), confirm: p__('button', 'Stop'), danger: false })) return;
      this.busy = true;
      try {
        await api.post(`/processes/runs/${this.runId}/cancel`, { node: '' }, { errorHandler: false });
        await this.load();
        this.notifyRunUpdated(this.run || { id: this.runId, folder_id: this.folderId });
      } catch (error) {
        toast.error(error?.response?.data?.message || __('The request didn’t go through. Your input has been kept: you can try again.'));
      } finally {
        this.busy = false;
      }
    },
  };
};
