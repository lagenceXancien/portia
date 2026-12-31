'use strict';

import api from './api';
import { toast } from '../base/toast';
import { confirmWindow } from '../base/confirm';
import { __, p__ } from '../base/translate';
import { accessSummary } from './access-summary.js';
import { isLate, taskIconSpec, waitsForAnswer } from './task-pane.js';
import { runChatHref } from './process-runs.js';
import { openProjectShare } from './project-share.js';
import { folderTreeRows, openTowards, recentPlaces, rememberPlace } from './folder-tree.js';

/**
 * A project's page (lot 3 of « Projets », 18/11): « Tout » holds what the project holds, its folders first,
 * « À faire » its tasks by date, « À savoir » what the AI reads before it creates. Its workflows advance in the
 * Chat (lot 11 of « Projets »): « À faire » says where. Spread into workFolderDetail. Drawn after the mockup
 * QTuRkuFQ… (screens Tout, À faire, À savoir, Ranger, Projet vide, Téléphone).
 */
export const PROJECT_TABS = ['all', 'todo', 'know'];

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
  activity: 'todo',
  // The project's processes panel (lot 11.4 of « Projets »): its workflows advance in the Chat, « À faire » says so.
  processes: 'todo',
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
  conversation: 'message-dots',
  canvas: 'layout-board',
  source: 'world',
  file: 'paperclip',
  assistant: 'robot',
  preset: 'template',
  voice: 'microphone-2',
  client_presentation: 'presentation',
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
const locale = () => (typeof document === 'undefined' ? undefined : document.documentElement.lang || undefined);

/** « 0:15 »: a video's length, when its settings say it. */
export function clipLength(seconds) {
  const value = Math.round(Number(seconds) || 0);

  return value > 0 ? `${Math.floor(value / 60)}:${String(value % 60).padStart(2, '0')}` : '';
}

/** A Library item filed in the folder, as a card of « Tout ». */
/** A creation, not a note nor a conversation without a message (the Editor's, opened beside a text). */
export function isCreation(item) {
  return item.object !== 'memory' && !(item.object === 'conversation' && !item.message_count);
}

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
    // A video without its cover shows its first frame.
    video: item.object === 'video' && !image ? (item.output_file?.url || null) : null,
    length: item.object === 'video' ? clipLength(item.params?.duration) : '',
    // A creation downloads through the route that names it (#449); anything else from where it is stored.
    file: item.output_file?.download_url || item.output_file?.url || null,
    downloadName: item.output_file?.download_url ? (item.output_file.download_name || '') : null,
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
    video: null,
    length: '',
    file: null,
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

/** « Ven. 20 nov. » in the coming week, « 14 nov. » otherwise, the year only when it is not this one. */
/** « 15 nov. », the year said only when it is not this one (mockups « À savoir », « Tout »). */
export function shortDay(at, now = new Date(), lang = locale()) {
  const value = typeof at === 'object' && at !== null ? (at.timestamp ?? at.date ?? null) : at;
  if (value === null || value === undefined || value === '') return '';
  const day = typeof value === 'number' ? new Date(value * 1000) : new Date(value);
  if (Number.isNaN(day.getTime())) return '';

  return new Intl.DateTimeFormat(lang, {
    day: 'numeric', month: 'short', ...(day.getFullYear() === now.getFullYear() ? {} : { year: 'numeric' }),
  }).format(day);
}

export function taskDayText(timestamp, now = new Date(), lang = locale()) {
  if (!timestamp) return '';
  const day = new Date(Number(timestamp) * 1000);
  const today = new Date(now);
  today.setHours(0, 0, 0, 0);
  const start = new Date(day);
  start.setHours(0, 0, 0, 0);
  const days = Math.round((start - today) / 86400000);
  const options = { day: 'numeric', month: 'short' };
  if (days >= 0 && days < 7) options.weekday = 'short';
  if (day.getFullYear() !== today.getFullYear()) options.year = 'numeric';
  const text = new Intl.DateTimeFormat(lang, options).format(day);

  return text.charAt(0).toUpperCase() + text.slice(1);
}

export const projectPage = () => ({
  contentFilter: 'all',
  dragging: null,
  dropTarget: null,
  showDoneTasks: false,
  summaryEditing: false,
  summaryDraft: '',
  childCounts: {},
  projectCredits: null,
  selected: [],
  rangerTargets: [],
  rangerQuery: '',
  rangerTarget: null,
  rangerPreview: null,
  rangerBusy: false,
  // The tree of « Ranger dans… » (mockup): the paths list, teams included, and what is unfolded.
  rangerEntries: [],
  rangerOpen: {},
  rangerNewName: '',
  rangerNewOpen: false,
  rootFolder: null,
  noteDraft: '',
  projectLogo: null,
  dropping: false,
  importing: false,
  importFailure: '',
  // « Avec le style du projet » in « Créer » (lot 8): off each time the page opens.
  withStyle: false,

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

  /** A folder shared alone (lot 5): its guest sees it and its folders, not the project above, nor its tasks. */
  sharedAlone() {
    return Boolean(this.folder?.nested && !this.folder?.parent && !this.folder?.root_project?.id);
  },

  /** « Tout › Visuels › Réseaux sociaux »: the folders from the project down to this one. */
  projectTrail() {
    if (!this.inSubfolder()) return [];
    const ancestors = this.ancestors();
    const start = ancestors.findIndex((folder) => String(folder.id) === String(this.rootProject().id));

    return start < 0 ? [] : ancestors.slice(start + 1);
  },

  /** « Projets › Promo de Noël »: down to the project; its folders show in « Tout »'s path. */
  headerPath() {
    if (!this.inSubfolder()) return [...this.ancestors(), { id: this.folder.id, name: this.folder.name, current: true }];
    const ancestors = this.ancestors();
    const root = ancestors.findIndex((folder) => String(folder.id) === String(this.rootProject().id));

    return root < 0 ? ancestors : ancestors.slice(0, root + 1);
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

  /** The project's style (lot 8): its kit, as « À savoir » shows it and « Avec le style du projet » adds it. */
  styleKit() {
    return this.folder?.client_profile?.brand_kit || {};
  },

  hasStyle() {
    const kit = this.styleKit();
    return Boolean((kit.colors || []).length || (kit.files || []).length || (kit.fonts || []).length
      || [kit.tone, kit.tagline, kit.legal, kit.instructions].some((text) => String(text || '').trim()));
  },

  /**
   * Files dropped on the project or chosen with « Ajouter un fichier » (mockup « Projet tout neuf »): an image or a
   * video is imported and filed here; a document becomes a page of the project. Anything else is said, not lost.
   */
  async importFiles(files) {
    const list = [...(files || [])];
    if (!list.length || this.importing) return;
    this.importing = true;
    this.importFailure = '';
    const refused = [];
    for (const file of list) {
      const kind = file.type.startsWith('image/') ? 'images' : (file.type.startsWith('video/') ? 'videos' : 'document');
      try {
        const body = new FormData();
        body.append('file', file);
        body.append('work_folder_id', this.folder.id);
        if (kind === 'document') {
          if (!/\.(pdf|docx?|odt|txt|md|html?)$/i.test(file.name)) throw new Error('kind');
          // One request: the page is created with the file's text, never empty first (recette 11/12).
          body.append('title', file.name.replace(/\.[^.]+$/, ''));
          await api.post('/editor/documents', body, { errorHandler: false });
        } else {
          await api.post(`/library/${kind}`, body, { errorHandler: false });
        }
      } catch {
        refused.push(file.name);
      }
    }
    this.importing = false;
    if (refused.length) {
      this.importFailure = __('These files could not be added: :names. Images, videos and documents (PDF, Word, text) are accepted.').replace(':names', refused.join(', '));
    }
    if (refused.length < list.length) { this.fetchFiledItems(); this.fetchLinks(); }
  },

  /** « Pour bien démarrer » (mockup « Projet tout neuf »): its aim said, its style given, someone invited. */
  startSteps() {
    return [Boolean(this.folder.summary), this.hasStyle(), Boolean(this.projectScope() && this.projectScope() !== 'PRIVATE')];
  },

  /** The logo is one of the project's images: its picture is read once. */
  loadStyleLogo() {
    const id = (this.styleKit().files || []).find((file) => file.role === 'logo')?.id;
    if (!id) {
      this.projectLogo = null;
      return Promise.resolve();
    }

    return api.get(`/library/images/${id}`, {}, { errorHandler: false })
      .then((response) => {
        this.projectLogo = { id, url: response.data?.output_file?.url || null };
      })
      .catch(() => {
        this.projectLogo = null;
      });
  },

  /** What the header and the folder cards count, once the folder is read. */
  loadProjectExtras() {
    if (!this.isProjectPage()) return;
    this.fetchChildCounts();
    if (!this.inSubfolder()) this.loadStyleLogo();
    // A folder's header speaks of its project: who sees it, what it costs.
    if (this.inSubfolder()) {
      api.get(`/work-folders/${this.rootProject().id}`, {}, { errorHandler: false })
        .then((response) => {
          this.rootFolder = response.data;
        })
        .catch(() => {});
    }
    api.get(`/work-folders/${this.rootProject().id}/consumption`, { period: 'all' }, { errorHandler: false })
      .then((response) => {
        this.projectCredits = Number(response.data?.total || 0);
      })
      .catch(() => {
        this.projectCredits = null;
      });
  },

  // « Visuels 8 »: what each folder holds, read for the first twelve.
  fetchChildCounts() {
    this.children.slice(0, 12).forEach((child) => {
      api.get('/library', { work_folder: child.id, limit: 50 }, { errorHandler: false })
        .then((response) => {
          const count = (response.data?.data || []).filter(isCreation).length;
          this.childCounts = { ...this.childCounts, [child.id]: count >= 50 ? '50+' : count };
        })
        .catch(() => {});
    });
  },

  /** « Vous seul », « Partagé », « Tout l'espace »: who sees the project (a folder inherits it, not shares it). */
  projectScope() {
    const project = this.inSubfolder() ? this.rootFolder : this.folder;
    // A team's project is seen by the team (lot 4 of « Projets »).
    if (project?.parent?.type === 'team') return 'TEAM';

    return project?.access?.scope || null;
  },

  accessText() {
    if (this.inSubfolder() && this.folder.restricted) return __('Reserved to certain people');
    if (this.projectScope() === 'TEAM') {
      return __('Team « :name »').replace(':name', (this.inSubfolder() ? this.rootFolder : this.folder)?.parent?.name || '');
    }

    return { WORKSPACE: __('The whole workspace'), RESTRICTED: __('Shared'), PRIVATE: __('Only you') }[this.projectScope()] || '';
  },

  accessIcon() {
    if (this.inSubfolder() && this.folder.restricted) return 'ti-lock';
    return { WORKSPACE: 'ti-building', RESTRICTED: 'ti-users', TEAM: 'ti-users' }[this.projectScope()] || 'ti-lock';
  },

  /** The name at the top: the project's, a folder showing in « Tout »'s path, as in the mockup. */
  projectName() {
    return this.inSubfolder() ? (this.rootFolder?.name || this.rootProject().name) : this.folder.name;
  },

  /** Vague 2 (22/11): what was made, without the conversations, which have their own compact row. */
  creationCards() {
    return this.visibleCards().filter((card) => card.object !== 'conversation');
  },

  /** Visual media creations that carry an actual image or video thumbnail. */
  visualCreationCards() {
    return this.creationCards().filter((card) => Boolean(card.image || card.video));
  },

  /** Documents, texts, audio, presentations and links rendered as compact horizontal Claude-style cards. */
  documentCreationCards() {
    return this.creationCards().filter((card) => !card.image && !card.video);
  },

  creationCount() {
    return this.projectCards().filter((card) => card.object !== 'conversation').length;
  },

  conversationCards() {
    return this.visibleCards().filter((card) => card.object === 'conversation');
  },

  /** The project changes when what it holds changes: the latest of its own date and its cards'. */
  changedAt() {
    const own = this.folder?.updated_at || this.folder?.created_at;
    const ownSeconds = typeof own === 'object' && own
      ? Number(own.timestamp ?? (Date.parse(own.date) / 1000)) || 0
      : Number(own) || 0;

    return Math.max(ownSeconds, ...this.projectCards().map((card) => Number(card.at) || 0));
  },

  creationsText() {
    const count = this.projectCards().filter((card) => card.object !== 'conversation').length;
    if (count === 0) return __('No creation yet');

    return count === 1 ? __('1 creation') : __(':count creations').replace(':count', count);
  },

  childMeta(child) {
    const raw = this.childCounts[child.id];
    const countText = raw === undefined
      ? ''
      : (raw === 0
        ? __('No creation yet')
        : (raw === 1 ? __('1 creation') : __(':count creations').replace(':count', raw)));
    const day = this.cardDay(child?.updated_at || child?.created_at);

    return [countText, day].filter(Boolean).join(' · ');
  },

  creditsText() {
    const value = new Intl.NumberFormat(locale(), { maximumFractionDigits: 0 }).format(this.projectCredits || 0);

    return value === '1' ? __('1 credit used') : __(':count credits used').replace(':count', value);
  },

  /** Everything the folder holds, the latest first: filed creations, then what is only linked. */
  projectCards() {
    // Empty conversations (the Editor's, opened with a text) are not creations.
    const filed = this.filedItems
      .filter(isCreation)
      .map((item) => ({ ...filedCard(item), movable: this.folder?.access?.capabilities?.edit !== false }));
    const ids = new Set(filed.map((card) => String(card.id)));
    const canvases = this.visualStudioProjects.map((project) => ({
      key: `canvas-${project.id}`,
      id: project.id,
      title: project.title || __('Untitled'),
      object: 'canvas',
      kind: 'image',
      icon: ICONS.canvas,
      image: null,
      video: null,
      length: '',
      file: null,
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
    const label = { conversation: __('Conversation'), client_presentation: p__('button', 'Presentation') }[card.object] || kinds[card.kind] || '';

    return [label, this.cardDay(card.at)].filter(Boolean).join(' · ');
  },

  /** Clean stem for Claude-style document rows: strips a trailing file extension shown separately as an inline tag. */
  cardDisplayTitle(card) {
    const raw = String(card?.title || '');
    return raw.replace(/\.(md|pdf|docx?|odt|txt|html?|csv|json|xml|ya?ml)$/i, '') || raw;
  },

  /** Subtle inline uppercase tag for Claude-style document rows (e.g. MD, PDF, or concise kind fallback). */
  cardTag(card) {
    const ext = String(card?.title || '').match(/\.(md|pdf|docx?|odt|txt|html?|csv|json|xml|ya?ml)$/i);
    if (ext) return ext[1].toUpperCase();

    const kinds = {
      image: __('Image'),
      video: __('Video'),
      text: __('Text'),
      sound: __('Sound'),
    };
    return { client_presentation: p__('button', 'Presentation') }[card?.object] || kinds[card?.kind] || '';
  },

  cardDay(at) {
    if (!at) return '';
    if (typeof at === 'object') at = at.timestamp ?? at.date ?? null;
    const day = new Date(at * 1000);
    const today = new Date();
    today.setHours(0, 0, 0, 0);
    const start = new Date(day);
    start.setHours(0, 0, 0, 0);
    const days = Math.round((today - start) / 86400000);
    if (days === 0) return __('today');
    if (days === 1) return __('yesterday');

    return shortDay(at);
  },

  changedLabel(at) {
    const day = this.cardDay(at);
    if (day === __('today')) return __('Changed today');
    if (day === __('yesterday')) return __('Changed yesterday');

    return __('Changed on :date').replace(':date', day);
  },

  // Several creations at once: ⇧ + click, or the box on a card; then « Ranger dans… », « Télécharger », « Supprimer ».
  isSelected(card) {
    return this.selected.includes(card.key);
  },

  toggleSelect(card) {
    if (!card.movable) return;
    this.selected = this.isSelected(card)
      ? this.selected.filter((key) => key !== card.key)
      : [...this.selected, card.key];
  },

  clickCard(card, event) {
    if (!card.movable || (!event.shiftKey && this.selected.length === 0)) return;
    event.preventDefault();
    this.toggleSelect(card);
  },

  selectedCards() {
    return this.projectCards().filter((card) => this.selected.includes(card.key));
  },

  selectionText() {
    const count = this.selected.length;

    return count === 1 ? __('1 selected') : __(':count selected').replace(':count', count);
  },

  downloadSelected() {
    const files = this.selectedCards().filter((card) => card.file);
    if (files.length === 0) {
      toast.error(__('Nothing to download in this selection.'));
      return;
    }
    files.forEach((card) => {
      const link = document.createElement('a');
      link.href = card.file;
      link.download = card.downloadName ?? card.title;
      document.body.appendChild(link);
      link.click();
      link.remove();
    });
  },

  async deleteSelected() {
    const cards = this.selectedCards();
    const confirmed = await confirmWindow({
      heading: cards.length === 1 ? __('Delete 1 creation?') : __('Delete :count creations?').replace(':count', cards.length),
      message: __('They go to the trash, where they can be restored for a while.'),
      confirm: __('Delete'),
    });
    if (!confirmed) return;

    const results = await Promise.allSettled(cards.map((card) => api.delete(`/library/${card.id}`)));
    const gone = new Set(cards.filter((card, index) => results[index].status === 'fulfilled').map((card) => String(card.id)));
    this.filedItems = this.filedItems.filter((item) => !gone.has(String(item.id)));
    this.selected = [];
    toast.show(__('Sent to the trash.'), 'ti ti-trash');
  },

  /** « Ranger N créations »: a project, or a folder inside one, the access change said before. */
  openRanger() {
    this.rangerQuery = '';
    this.rangerTarget = null;
    this.rangerPreview = null;
    this.rangerNewOpen = false;
    window.modal.open('project-ranger');
    api.get('/work-folders/paths').then((response) => {
      this.rangerEntries = response.data?.data || [];
      this.rangerTargets = this.rangerEntries.filter((folder) => folder.type !== 'team');
      // Where things are now shows unfolded.
      this.rangerOpen = { ...openTowards(this.rangerEntries, this.folder.id), [this.folder.id]: true };
    });
  },

  rangerRows() {
    return folderTreeRows(this.rangerEntries, { me: this.myId(), query: this.rangerQuery, open: this.rangerOpen, recent: recentPlaces() });
  },

  chooseRangerRow(row) {
    this.chooseRanger(row.folder);
  },

  toggleRanger(row) {
    this.rangerOpen = { ...this.rangerOpen, [row.id]: !this.rangerOpen[row.id] };
  },

  /** « + Nouveau dossier dans « … » »: made in the folder chosen, then chosen. */
  async createRangerFolder() {
    const name = this.rangerNewName.trim();
    const parent = this.rangerTarget;
    if (!name || !parent || this.rangerBusy) return;
    this.rangerBusy = true;
    try {
      const made = (await api.post('/work-folders', { type: 'project', parent_id: parent.id, name }, { errorHandler: false })).data;
      const entry = { id: made.id, name: made.name, type: 'project', path: `${parent.path} / ${made.name}`,
        ancestor_ids: [...(parent.ancestor_ids || []), parent.id], parent_id: parent.id, owner_id: this.myId(), restricted: false, count: 0 };
      this.rangerEntries = [...this.rangerEntries, entry];
      this.rangerTargets = [...this.rangerTargets, entry];
      this.rangerOpen = { ...this.rangerOpen, [parent.id]: true };
      this.rangerNewName = '';
      this.rangerNewOpen = false;
      this.rangerBusy = false;
      this.chooseRanger(entry);
    } catch (error) {
      this.rangerBusy = false;
      toast.error(error?.response?.data?.message || __('The folder could not be made. Try again.'));
    }
  },

  rangerHeading() {
    const count = this.selected.length;

    return count === 1 ? __('File 1 creation') : __('File :count creations').replace(':count', count);
  },

  chooseRanger(folder) {
    this.rangerTarget = folder;
    this.rangerPreview = null;
    const first = this.selectedCards()[0];
    if (!first) return;
    api.post(`/access/library_item/${first.id}/move-preview`, { folder_id: folder.id }, { errorHandler: false })
      .then((response) => {
        if (this.rangerTarget?.id === folder.id) this.rangerPreview = response.data;
      })
      .catch(() => {});
  },

  isHere(target) {
    return String(target?.id) === String(this.folder.id);
  },

  rangerPath(target) {
    return String(target?.path || target?.name || '').split(' / ').join(' › ');
  },

  rangerSummary() {
    return this.rangerPreview ? accessSummary(this.rangerPreview) : __('Checking who will see it…');
  },

  async confirmRanger() {
    const target = this.rangerTarget;
    if (!target || this.rangerBusy) return;
    this.rangerBusy = true;
    const cards = this.selectedCards();
    let filed = 0;
    for (const card of cards) {
      try {
        const preview = (await api.post(`/access/library_item/${card.id}/move-preview`, { folder_id: target.id })).data;
        await api.post(`/access/library_item/${card.id}/move`, { folder_id: target.id, fingerprint: preview.fingerprint });
        filed += 1;
      } catch (error) {
        // The others still go; the count says how many did.
      }
    }
    const moved = new Set(cards.map((card) => String(card.id)));
    if (String(target.id) !== String(this.folder.id)) {
      this.filedItems = this.filedItems.filter((item) => !moved.has(String(item.id)));
      this.links = this.links.filter((link) => !moved.has(String(link.resource_id)));
    }
    this.rangerBusy = false;
    this.selected = [];
    if (filed > 0) rememberPlace(target.id);
    window.modal.close('project-ranger');
    if (filed === cards.length) {
      toast.success(__('Filed in « :name ».').replace(':name', target.name));
    } else {
      toast.error(__(':done of :total filed. Access changed in the meantime, or the move was refused.')
        .replace(':done', filed).replace(':total', cards.length));
    }
    this.fetchChildCounts();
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
      this.selected = this.selected.filter((key) => key !== card.key);
      toast.success(__('Filed in « :name ».').replace(':name', folder.name));
      this.fetchChildCounts();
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

  taskIcon(task) {
    return taskIconSpec(task);
  },

  /** The conversation of each workflow I launched here (lot 11.4 of « Projets »): its steps are answered there. */
  runChats: {},

  async loadRunChats() {
    try {
      const data = (await api.get(`/work-folders/${this.folder.id}/processes`, {}, { errorHandler: false })).data;
      this.runChats = Object.fromEntries((data.runs || []).map((run) => [run.id, runChatHref(run, data.me)]));
    } catch {
      this.runChats = {};
    }
  },

  /** Where a process's step is answered: the conversation it is followed in (mine, when I did not launch it). */
  taskChat(task) {
    return this.runChats[task.metadata?.process_run] || '';
  },

  taskDay(task) {
    return taskDayText(task?.due_at);
  },

  taskLine(task) {
    // Several people (24/11): the others than me, by name.
    const others = (task.assignees?.length ? task.assignees : [task.assignee])
      .filter((person) => person?.id && String(person.id) !== String(this.myId()))
      .map((person) => person.name);
    const processName = String(task.metadata?.process_name || '').trim();
    const titleHasProcess = processName && String(task.title || '').toLowerCase().includes(processName.toLowerCase());

    return [
      processName && !titleHasProcess ? processName : null,
      others.length ? __('For :name').replace(':name', others.join(', ')) : null,
      ...this.taskAttachedLinks(task).map((link) => link.title || link.resolved_title).filter(Boolean),
    ].filter(Boolean).join(' · ');
  },

  /** « Ajouter une tâche… » : the words say the date and the priority; the task is the writer's. */
  addTask() {
    if (!this.taskModel.title.trim()) return;
    this.taskModel.assignee_id ||= this.myId();
    this.createTask();
  },

  /** A note of one line, as the mockup writes them; the window stays for a longer one. */
  addNote() {
    const text = this.noteDraft.trim();
    if (!text || this.isProcessing) return;
    this.isProcessing = true;
    api.post(this.endpoint('items'), { type: 'note', title: text.slice(0, 255), body: text })
      .then((response) => {
        this.items.unshift(response.data);
        this.noteDraft = '';
      })
      .finally(() => {
        this.isProcessing = false;
      });
  },

  /** « Vous, le 15 nov. » or « Awa, le 15 nov. ». */
  noteMeta(item) {
    const mine = item.user?.id && String(item.user.id) === String(this.myId());
    const who = mine ? __('You') : (item.user?.first_name || item.user?.name || '');
    const date = shortDay(item?.updated_at || item?.created_at);

    return who && date ? __(':who, on :date').replace(':who', who).replace(':date', date) : (who || date);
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

  /** « Crédits utilisés » (lot 6): what the AI made in the whole project, its folders and conversations included. */
  openConsumption() {
    const project = this.rootFolder || this.rootProject();
    window.dispatchEvent(new CustomEvent('project-consumption-open', { detail: { id: project.id, name: project.name } }));
  },

  /** Confided to a team from « Partager » (lot 5): the header and the path say so. */
  reloadFolder() {
    return api.get(`/work-folders/${this.folder.id}`)
      .then((response) => { this.folder = { ...response.data, title: response.data.name }; })
      .then(() => this.loadProjectExtras());
  },

  /** « Partager » (lot 5): the project's window, or in a folder « Qui voit ce dossier ? ». */
  shareProject() {
    const teamOf = (project) => (project?.parent?.type === 'team' ? project.parent : null);
    if (this.inSubfolder() || this.sharedAlone()) {
      const root = this.inSubfolder() ? (this.rootFolder || this.rootProject()) : null;
      openProjectShare({
        kind: 'folder', id: this.folder.id, name: this.folder.name, project: root, team: teamOf(root),
      });
      return;
    }
    openProjectShare({ kind: 'project', id: this.folder.id, name: this.folder.name, team: teamOf(this.folder) });
  },
});
