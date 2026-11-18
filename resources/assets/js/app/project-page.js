'use strict';

import api from './api';
import { toast } from '../base/toast';
import { confirmWindow } from '../base/confirm';
import { __ } from '../base/translate';
import { accessSummary } from './access-summary.js';
import { isLate, waitsForAnswer } from './task-pane.js';

/**
 * A project's page (lot 3 of « Projets », 18/11): « Tout » holds what the project holds, its folders first,
 * « À faire » its tasks by date, « À savoir » what the AI reads before it creates. The processes keep their panel
 * until the Chat runs them (lot « Workflows dans le Chat »). Spread into workFolderDetail.
 */
export const PROJECT_TABS = ['all', 'todo', 'know', 'processes'];

// The addresses of the former tabs (e-mails, notifications, the task card) open where their content went.
const FORMER_PANELS = {
  overview: 'all',
  contents: 'all',
  documents: 'all',
  canvas: 'all',
  links: 'all',
  tracking: 'all',
  consumption: 'all',
  tasks: 'todo',
  memory: 'know',
  activity: 'processes',
};

export function projectTabFromAddress(search = typeof window === 'undefined' ? '' : window.location?.search) {
  const params = new URLSearchParams(search || '');
  const asked = params.get('tab') || params.get('panel') || '';
  const tab = FORMER_PANELS[asked] || asked;

  return PROJECT_TABS.includes(tab) ? tab : 'all';
}

// What a Library object is, for the filters of « Tout ».
const KINDS = {
  image: 'image',
  video: 'video',
  document: 'text',
  editor_document: 'text',
  transcription: 'text',
  classification: 'text',
  speech: 'sound',
  composition: 'sound',
  isolated_voice: 'sound',
};

const ICONS = {
  image: 'photo',
  video: 'movie',
  document: 'file-text',
  editor_document: 'file-text',
  transcription: 'file-text',
  classification: 'tags',
  speech: 'microphone',
  composition: 'music',
  isolated_voice: 'wave-sine',
  conversation: 'message-circle',
  canvas: 'layout-board',
  source: 'world',
  file: 'paperclip',
  assistant: 'robot',
  preset: 'template',
  voice: 'microphone-2',
};

const PAGES = {
  image: 'imagine',
  video: 'video',
  document: 'editor',
  editor_document: 'editor',
  transcription: 'transcriber',
  speech: 'voiceover',
  conversation: 'chat',
  isolated_voice: 'voice-isolator',
  classification: 'classifier',
  composition: 'composer',
};

const stamp = (value) => Number(value || 0);

/** A Library item filed in the folder, as a card of « Tout ». */
export function filedCard(item) {
  const page = PAGES[item.object];
  const image = item.object === 'image' ? item.output_file?.url : (item.object === 'video' ? item.cover_image?.url : null);

  return {
    key: `item-${item.id}`,
    id: item.id,
    title: item.title || (KINDS[item.object] === 'text' ? __('Untitled document') : __('Untitled')),
    object: item.object,
    kind: KINDS[item.object] || 'other',
    icon: ICONS[item.object] || 'file',
    image: image || null,
    href: page ? `/app/${page}/${item.id}` : '/app/library',
    at: stamp(item.updated_at || item.created_at),
    movable: true,
  };
}

/** What is linked to the folder and not filed in it: a source, an assistant, a creation filed elsewhere… */
export function linkCard(link) {
  const object = link.resolved_object || link.type;

  return {
    key: `link-${link.id}`,
    id: link.resource_id,
    title: link.resolved_title || link.title || __('Untitled'),
    object,
    kind: KINDS[object] || 'other',
    icon: ICONS[object] || ICONS[link.type] || 'link',
    image: null,
    href: link.href || null,
    at: stamp(link.updated_at || link.created_at),
    movable: false,
  };
}

/** Today, this week, later or undated: where an open task stands. */
export function taskGroupOf(task, now = new Date()) {
  if (!task?.due_at) return 'none';
  if (isLate(task, now)) return 'late';

  const today = new Date(now);
  today.setHours(0, 0, 0, 0);
  const due = new Date(Number(task.due_at) * 1000);
  due.setHours(0, 0, 0, 0);
  const days = Math.round((due - today) / 86400000);

  if (days <= 0) return 'today';
  if (days < 7) return 'week';
  return 'later';
}

export const projectPage = () => ({
  contentFilter: 'all',
  dragging: null,
  dropTarget: null,
  showDoneTasks: false,
  summaryEditing: false,
  summaryDraft: '',

  /** A project, not a team: the folders under a project share its page. */
  isProjectPage() {
    return this.folder.type === 'project';
  },

  /** The project the page belongs to: itself, or the one above a folder. */
  rootProject() {
    return this.folder.root_project?.id ? this.folder.root_project : this.folder;
  },

  inSubfolder() {
    return String(this.rootProject().id) !== String(this.folder.id);
  },

  /** « Tout › Visuels › Réseaux sociaux »: the folders from the project down to this one. */
  projectTrail() {
    if (!this.inSubfolder()) return [];
    const ancestors = this.ancestors();
    const start = ancestors.findIndex((folder) => String(folder.id) === String(this.rootProject().id));

    return start < 0 ? [] : ancestors.slice(start + 1);
  },

  // A folder's tasks and notes are its project's (Yves, 17/11): its tabs lead there.
  projectTabHref(tab) {
    return `/app/work-folders/${this.rootProject().id}?tab=${tab}`;
  },

  openProjectTab(tab) {
    if (tab !== 'all' && this.inSubfolder()) {
      window.location.href = this.projectTabHref(tab);
      return;
    }
    this.activePanel = tab;
    if (typeof window !== 'undefined' && window.history?.replaceState) {
      const url = new URL(window.location.href);
      url.searchParams.delete('panel');
      if (tab === 'all') url.searchParams.delete('tab'); else url.searchParams.set('tab', tab);
      window.history.replaceState(window.history.state, '', url);
    }
  },

  /** Everything the folder holds, the latest first: filed creations, then what is only linked. */
  projectCards() {
    const filed = this.filedItems.filter((item) => item.object !== 'memory').map(filedCard);
    const ids = new Set(filed.map((card) => String(card.id)));
    const canvases = this.visualStudioProjects.map((project) => ({
      key: `canvas-${project.id}`,
      id: project.id,
      title: project.title || __('Untitled'),
      object: 'canvas',
      kind: 'image',
      icon: ICONS.canvas,
      image: null,
      href: this.visualStudioProjectHref(project),
      at: stamp(project.updated_at || project.created_at),
      movable: false,
    }));
    canvases.forEach((card) => ids.add(String(card.id)));
    const linked = this.links
      .filter((link) => link.is_available !== false && link.resource_id && !ids.has(String(link.resource_id)))
      .map(linkCard);

    return [...filed, ...canvases, ...linked].sort((a, b) => b.at - a.at);
  },

  visibleCards() {
    const cards = this.projectCards();

    return this.contentFilter === 'all' ? cards : cards.filter((card) => card.kind === this.contentFilter);
  },

  projectIsEmpty() {
    return this.children.length === 0 && this.projectCards().length === 0;
  },

  cardMeta(card) {
    const kinds = {
      image: __('Image'),
      video: __('Video'),
      text: __('Text'),
      sound: __('Sound'),
    };
    const label = card.object === 'conversation' ? __('Conversation') : (kinds[card.kind] || '');

    return [label, this.cardDay(card.at)].filter(Boolean).join(' · ');
  },

  cardDay(at) {
    if (!at) return '';
    const day = new Date(at * 1000);
    const today = new Date();
    today.setHours(0, 0, 0, 0);
    const start = new Date(day);
    start.setHours(0, 0, 0, 0);
    const days = Math.round((today - start) / 86400000);
    if (days === 0) return __('today');
    if (days === 1) return __('yesterday');

    return this.formatDate(at);
  },

  changedLabel(at) {
    const day = this.cardDay(at);
    if (day === __('today')) return __('Changed today');
    if (day === __('yesterday')) return __('Changed yesterday');

    return __('Changed on :date').replace(':date', day);
  },

  // Drag a creation onto a folder to file it there (the move tells first who gains or loses access).
  dragCard(card, event) {
    if (!card.movable) {
      event.preventDefault();
      return;
    }
    this.dragging = card;
    event.dataTransfer.effectAllowed = 'move';
    event.dataTransfer.setData('text/plain', card.title);
  },

  dragOver(folder, event) {
    if (!this.dragging || String(folder.id) === String(this.folder.id)) return;
    event.preventDefault();
    event.dataTransfer.dropEffect = 'move';
    this.dropTarget = folder.id;
  },

  dragEnd() {
    this.dragging = null;
    this.dropTarget = null;
  },

  async dropCard(folder) {
    const card = this.dragging;
    this.dragEnd();
    if (!card || String(folder.id) === String(this.folder.id)) return;

    try {
      const preview = (await api.post(`/access/library_item/${card.id}/move-preview`, { folder_id: folder.id })).data;
      if (preview.requires_confirmation) {
        const confirmed = await confirmWindow({
          heading: __('File in « :name »?').replace(':name', folder.name),
          message: accessSummary(preview),
          confirm: __('File'),
          danger: false,
        });
        if (!confirmed) return;
      }
      await api.post(`/access/library_item/${card.id}/move`, { folder_id: folder.id, fingerprint: preview.fingerprint });
      this.filedItems = this.filedItems.filter((item) => String(item.id) !== String(card.id));
      this.links = this.links.filter((link) => String(link.resource_id) !== String(card.id));
      toast.success(__('Filed in « :name ».').replace(':name', folder.name));
    } catch (error) {
      toast.error(__('Access changed in the meantime, or the move was refused. Try again.'));
    }
  },

  /** Open tasks by date, as Mes tâches says them; the done ones folded under. */
  taskGroups() {
    const labels = {
      late: __('Late'),
      today: __('Today'),
      week: __('This week'),
      later: __('Later'),
      none: __('No date'),
    };
    const open = this.tasks
      .filter((task) => !['done', 'cancelled'].includes(task.status))
      .sort((a, b) => (Number(a.due_at) || Infinity) - (Number(b.due_at) || Infinity));

    return Object.keys(labels)
      .map((key) => ({ key, label: labels[key], tasks: open.filter((task) => taskGroupOf(task) === key) }))
      .filter((group) => group.tasks.length > 0);
  },

  doneTasks() {
    return this.tasks.filter((task) => task.status === 'done');
  },

  taskWaits(task) {
    return waitsForAnswer(task);
  },

  taskLine(task) {
    const mine = task.assignee?.id && String(task.assignee.id) === String(this.myId());

    return [
      task.assignee && !mine ? task.assignee.name : null,
      ...this.taskAttachedLinks(task).map((link) => link.title || link.resolved_title).filter(Boolean),
    ].filter(Boolean).join(' · ');
  },

  /** « Ajouter une tâche… » : the words say the date and the priority; the task is the writer's. */
  addTask() {
    if (!this.taskModel.title.trim()) return;
    this.taskModel.assignee_id ||= this.myId();
    this.createTask();
  },

  editSummary() {
    this.summaryDraft = this.folder.summary || '';
    this.summaryEditing = true;
    this.$nextTick(() => this.$refs.projectSummary?.focus());
  },

  saveSummary() {
    const summary = this.summaryDraft.trim();
    if (summary === (this.folder.summary || '').trim()) {
      this.summaryEditing = false;
      return;
    }

    this.isProcessing = true;
    api.patch(`/work-folders/${this.folder.id}`, { summary })
      .then((response) => {
        this.folder = { ...response.data, title: response.data.name };
        this.summaryEditing = false;
        toast.success(__('Saved.'));
      })
      .finally(() => {
        this.isProcessing = false;
      });
  },

  shareProject() {
    window.openResourceAccessPanel?.('work_folder', this.rootProject().id);
  },
});
