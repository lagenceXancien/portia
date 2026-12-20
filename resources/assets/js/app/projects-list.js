'use strict';

import api from './api';
import { toast } from '../base/toast';
import { __, p__ } from '../base/translate';
import { folderMover, inviteToTeam } from './work-folder.js';
import { filedCard, isCreation } from './project-page.js';
import { offerTrashUndo, showDeferredTrashUndo, trashRunsNotice } from './process-runs.js';

/** A project left or came back (20/12): the sidebar's recent projects and its « My tasks » count follow. */
const foldersChanged = () => ['work-folders-changed', 'task-changed']
  .forEach((name) => window.dispatchEvent(new CustomEvent(name)));

/**
 * « Projets » (lot 4 of « Projets », mockup « Mes projets », 18/11): the person's projects first, then one section
 * per team, each a card showing three of its latest creations, how many it holds, what they cost, who sees it and
 * when it changed. « Personnel » stays out: its tasks are in Mes tâches. A project is made for oneself or for a team;
 * a team is a name and people, managed in its own window.
 */
const VIEW_KEY = 'projects.view';

const readView = () => {
  try {
    return window.localStorage?.getItem(VIEW_KEY) === 'list' ? 'list' : 'cards';
  } catch (error) {
    return 'cards';
  }
};

/** The names « Personnel » has had: hidden from the list (its tasks are in Mes tâches). */
export const personalNames = () => [p__('heading', 'Personal'), p__('heading', 'My tasks'), 'My tasks', 'Mes tâches', 'Personnel'];

/** Three of a project's latest creations, as its card shows them; what has no picture shows its icon. */
export function coverOf(items) {
  return items
    .filter(isCreation)
    .slice(0, 3)
    .map(filedCard);
}

export const projectsList = () => ({
  ...folderMover(),
  view: typeof window === 'undefined' ? 'cards' : readView(),
  trash: false,
  sort: 'recent',
  query: '',
  searchOpen: false,
  activeTab: 'all',
  selectedTeamId: '',
  loading: true,
  mine: [],
  shared: [],
  teams: [],
  teamProjects: {},
  trashed: [],
  cards: {},
  unfiled: 0,
  canCreateTeam: false,
  isProcessing: false,
  projectModel: { name: '', team_id: '', summary: '', prepare: false },
  preparation: null,
  teamModel: { name: '', emails: [] },
  teamEmailDraft: '',
  managed: null,
  managedName: '',
  trashTarget: null,
  ...trashRunsNotice(),
  purgeTarget: null,
  deletingId: null,

  init() {
    const params = new URLSearchParams(window.location.search);
    this.trash = params.get('show') === 'trash' || params.get('view') === 'trash';
    this.load();
    this.loadUnfiled();
    showDeferredTrashUndo(() => this.load());
    // A team is made by the workspace's owner and managers (trou n°7).
    api.get('/work-folders/paths', {}, { errorHandler: false })
      .then((response) => {
        this.canCreateTeam = response.data?.can_create_team === true;
      })
      .catch(() => {});
    if (params.has('create')) {
      window.requestAnimationFrame(() => {
        if (params.get('type') === 'team') this.openNewTeam(); else this.openNewProject(params.get('parent_id') || '');
      });
    }
    window.shortcuts?.bind('create', () => this.openNewProject());
    // Back from a project just made: the browser shows the list it kept, without it.
    window.addEventListener('avatawork:bfcache-restored', () => this.load());
  },

  setView(view) {
    this.view = view;
    try {
      window.localStorage?.setItem(VIEW_KEY, view);
    } catch (error) {
      // A private window keeps no preference; the view still changes.
    }
  },

  sortParam() {
    return this.sort === 'name' ? 'name:asc' : 'recent:desc';
  },

  async load() {
    this.loading = true;
    try {
      if (this.trash) {
        const response = await api.get('/work-folders', { view: 'trash', limit: 100 });
        const list = response.data.data || [];
        // A folder whose parent is in the trash too comes back with it: only the top of what was deleted shows.
        const ids = new Set(list.map((folder) => folder.id));
        this.trashed = list.filter((folder) => !ids.has(folder.parent?.id));
        return;
      }
      const [projects, teams] = await Promise.all([
        api.get('/work-folders', { root: 1, type: 'project', limit: 100, sort: this.sortParam() }),
        api.get('/work-folders', { root: 1, type: 'team', limit: 100, sort: 'name:asc' }),
      ]);
      const me = String(window.Alpine?.store('user')?.id || '');
      const personal = personalNames();
      const roots = (projects.data.data || [])
        .filter((project) => !(String(project.owner?.id || '') === me && personal.includes(project.name)));
      this.mine = roots.filter((project) => String(project.owner?.id || '') === me);
      this.shared = roots.filter((project) => String(project.owner?.id || '') !== me);
      this.teams = teams.data.data || [];
      const lists = await Promise.all(this.teams.map((team) => api.get('/work-folders', {
        parent_id: team.id, type: 'project', limit: 100, sort: this.sortParam(),
      }).then((response) => response.data.data || []).catch(() => [])));
      this.teamProjects = Object.fromEntries(this.teams.map((team, index) => [team.id, lists[index]]));
    } finally {
      this.loading = false;
    }
    // A team's former page leads here (lot 10 of « Projets »): select its tab directly.
    const hash = typeof window === 'undefined' ? '' : window.location.hash;
    if (hash.startsWith('#team-')) {
      const targetId = hash.slice('#team-'.length);
      if (this.teams.some((team) => String(team.id) === targetId)) {
        this.selectTeamTab(targetId);
        return;
      }
    }
    this.reconcileActiveTab();
  },

  /** Direct tabs when there are up to 4 teams; a single « Teams » tab with a selector beyond that. */
  useDirectTeamTabs() {
    return this.teams.length > 0 && this.teams.length <= 4;
  },

  hasTabsBeyondMine() {
    return this.shared.length > 0 || this.teams.length > 0;
  },

  reconcileActiveTab() {
    if (!this.hasTabsBeyondMine()) {
      this.activeTab = 'mine';
      return;
    }
    if (this.activeTab === 'shared' && this.shared.length === 0) {
      this.activeTab = 'all';
      return;
    }
    if (this.activeTab.startsWith('team:')) {
      const id = this.activeTab.slice('team:'.length);
      if (!this.teams.some((team) => String(team.id) === id)) {
        this.activeTab = 'all';
      } else if (!this.useDirectTeamTabs()) {
        this.selectedTeamId = id;
        this.activeTab = 'teams';
      }
      return;
    }
    if (this.activeTab === 'teams') {
      if (this.teams.length === 0) {
        this.activeTab = 'all';
      } else if (this.useDirectTeamTabs()) {
        this.activeTab = `team:${this.selectedTeamId || this.teams[0].id}`;
      } else if (!this.teams.some((team) => String(team.id) === String(this.selectedTeamId))) {
        this.selectedTeamId = String(this.teams[0].id);
      }
    }
  },

  setTab(tab) {
    this.activeTab = tab;
    if (tab === 'teams' && this.teams.length > 0 && !this.teams.some((team) => String(team.id) === String(this.selectedTeamId))) {
      this.selectedTeamId = String(this.teams[0].id);
    }
  },

  selectTeamTab(teamId) {
    const id = String(teamId || '');
    if (!id) return;
    if (this.useDirectTeamTabs()) {
      this.activeTab = `team:${id}`;
    } else {
      this.selectedTeamId = id;
      this.activeTab = 'teams';
    }
  },

  activeTeam() {
    if (this.activeTab.startsWith('team:')) {
      const id = this.activeTab.slice('team:'.length);
      return this.teams.find((team) => String(team.id) === id) || null;
    }
    if (this.activeTab === 'teams') {
      return this.teams.find((team) => String(team.id) === String(this.selectedTeamId)) || this.teams[0] || null;
    }
    return null;
  },

  activeTeamId() {
    return this.activeTeam()?.id || '';
  },

  openSearch() {
    this.searchOpen = true;
    this.$nextTick?.(() => this.$refs?.query?.focus());
  },

  closeSearch() {
    this.query = '';
    this.searchOpen = false;
  },

  /** All accessible projects (mine, shared, teams) merged and sorted for the unified Claude-like « All » tab. */
  allShown() {
    const byId = new Map();
    const push = (project) => {
      if (project?.id && !byId.has(project.id)) byId.set(project.id, project);
    };
    this.mine.forEach(push);
    this.shared.forEach(push);
    this.teams.forEach((team) => {
      (this.teamProjects[team.id] || []).forEach((project) => {
        const withTeam = project?.parent?.type === 'team' && project.parent?.name
          ? project
          : { ...project, parent: { id: team.id, name: team.name, type: 'team' } };
        push(withTeam);
      });
    });
    const list = [...byId.values()].filter((project) => this.matches(project));
    if (this.sort === 'name') {
      return list.sort((a, b) => String(a.name || '').localeCompare(String(b.name || ''), undefined, { sensitivity: 'base' }));
    }
    return list.sort((a, b) => Number(b.updated_at || b.created_at || 0) - Number(a.updated_at || a.created_at || 0));
  },

  /** Projects shown in the currently selected tab. */
  currentProjects() {
    if (this.activeTab === 'mine') return this.mineShown();
    if (this.activeTab === 'shared') return this.sharedShown();
    const team = this.activeTeam();
    if (team) return this.teamShown(team);
    return this.allShown();
  },

  /** Concise creation count for compact Claude-like project cards. */
  cardCountText(project) {
    const count = this.card(project).count;
    if (count === null || count === undefined || count === 0) return '';
    return count === 1 ? __('1 creation') : __(':count creations').replace(':count', count);
  },

  /** First real image cover for compact card icon tile, or null to show a clean folder icon. */
  cardThumbnail(project) {
    const hit = (this.card(project).cover || []).find((tile) => Boolean(tile?.image));
    return hit ? hit.image : null;
  },

  /** Discreet scope badge label (team name or « Shared »), omitted when already inside that team's tab. */
  cardScopeBadge(project) {
    if (project?.parent?.type === 'team') {
      if (this.activeTeam() && String(this.activeTeam().id) === String(project.parent.id)) return '';
      return project.parent.name || __('The team');
    }
    if (this.sharedBy(project)) return __('Shared');
    if (project?.access?.scope === 'WORKSPACE' || project?.access?.scope === 'RESTRICTED') return __('Shared');
    return '';
  },

  changeSort(sort) {
    this.sort = sort;
    this.load();
  },

  // « 12 créations sans projet » : what is filed nowhere yet.
  loadUnfiled() {
    api.get('/library/count', { work_folder: 'none' }, { errorHandler: false })
      .then((response) => {
        this.unfiled = Number(response.data?.count || 0);
      })
      .catch(() => {
        this.unfiled = 0;
      });
  },

  matches(project) {
    const query = this.query.trim().toLowerCase();

    return !query || String(project.name || '').toLowerCase().includes(query);
  },

  mineShown() {
    return this.mine.filter((project) => this.matches(project));
  },

  sharedShown() {
    return this.shared.filter((project) => this.matches(project));
  },

  teamShown(team) {
    return (this.teamProjects[team.id] || []).filter((project) => this.matches(project));
  },

  nothingFound() {
    return Boolean(this.query.trim()) && this.mineShown().length === 0 && this.sharedShown().length === 0
      && this.teams.every((team) => this.teamShown(team).length === 0);
  },

  /** A card's creations, count and credits, read once when it shows. */
  loadCard(project) {
    if (this.cards[project.id]) return;
    this.cards = { ...this.cards, [project.id]: { cover: [], count: null, credits: null } };
    const set = (patch) => {
      this.cards = { ...this.cards, [project.id]: { ...this.cards[project.id], ...patch } };
    };
    api.get('/library', { work_folder: project.id, limit: 8, sort: 'updated_at:desc' }, { errorHandler: false })
      .then((response) => set({ cover: coverOf(response.data.data || []) }))
      .catch(() => {});
    api.get('/library/count', { work_folder: project.id }, { errorHandler: false })
      .then((response) => set({ count: Number(response.data?.count || 0) }))
      .catch(() => {});
    api.get(`/work-folders/${project.id}/consumption`, { period: 'all' }, { errorHandler: false })
      .then((response) => set({ credits: Number(response.data?.total || 0) }))
      .catch(() => {});
  },

  card(project) {
    return this.cards[project.id] || { cover: [], count: null, credits: null };
  },

  cardMeta(project) {
    const card = this.card(project);
    const parts = [];
    if (card.count !== null) {
      parts.push(card.count === 0 ? __('No creation yet') : (card.count === 1 ? __('1 creation') : __(':count creations').replace(':count', card.count)));
    }
    if (card.credits) {
      parts.push(__(':count credits').replace(':count', new Intl.NumberFormat(document.documentElement.lang || undefined, { maximumFractionDigits: 0 }).format(card.credits)));
    }

    return parts.join(' · ');
  },

  // A team's project is seen by the team: its access comes from the team, not from a share of its own.
  accessText(project) {
    if (project.parent?.type === 'team') return __('The team');
    // Someone else's project: who shared it, not its audience seen from its owner (« Vous seul » was read, 24/11).
    if (this.sharedBy(project)) return __('Shared by :name').replace(':name', this.sharedBy(project));

    return { WORKSPACE: __('The whole workspace'), RESTRICTED: __('Shared') }[project.access?.scope] || __('Only you');
  },

  /** The owner's name when the project is someone else's, else ''. */
  sharedBy(project) {
    const me = String(window.Alpine?.store('user')?.id || '');
    const owner = project.owner;
    if (!owner || !me || String(owner.id) === me) return '';

    return owner.name || owner.email || __('someone');
  },

  accessIcon(project) {
    if (project.parent?.type === 'team') return 'ti-users';
    if (this.sharedBy(project)) return 'ti-user-share';

    return { WORKSPACE: 'ti-building', RESTRICTED: 'ti-users' }[project.access?.scope] || 'ti-lock';
  },

  dayText(at) {
    if (!at) return '';
    const day = new Date(Number(at) * 1000);
    const today = new Date();
    today.setHours(0, 0, 0, 0);
    const start = new Date(day);
    start.setHours(0, 0, 0, 0);
    const days = Math.round((today - start) / 86400000);
    if (days === 0) return __('Today');
    if (days === 1) return __('Yesterday');
    const options = { day: 'numeric', month: 'short' };
    if (day.getFullYear() !== today.getFullYear()) options.year = 'numeric';

    return new Intl.DateTimeFormat(document.documentElement.lang || undefined, options).format(day);
  },

  // « Nouveau projet »: a name is enough; for oneself or for a team, and what it is about if one wants. « Préparer le
  // projet avec l'IA » is on when offered (mockup « Nouveau projet », lot 9 of « Projets »).
  openNewProject(teamId = '') {
    this.projectModel = { name: '', team_id: teamId, summary: '', prepare: Boolean(this.$refs?.prepareOption) };
    this.preparation = null;
    window.modal.open('new-project');
  },

  projectFor() {
    return this.teams.find((team) => String(team.id) === String(this.projectModel.team_id)) || null;
  },

  createProject() {
    if (this.isProcessing || !this.projectModel.name.trim()) return;
    this.isProcessing = true;
    return api.post('/work-folders', {
      type: 'project',
      name: this.projectModel.name.trim(),
      summary: this.projectModel.summary.trim(),
      parent_id: this.projectModel.team_id || '',
    })
      .then((response) => {
        const href = response.data.href || `/app/work-folders/${response.data.id}`;
        if (this.projectModel.prepare) return this.prepareProject(response.data.id, href);
        window.location.href = href;
      })
      .finally(() => {
        this.isProcessing = false;
      });
  },

  /** What the AI put in the new project, ticked; the window stays open until « Ouvrir le projet ». */
  async prepareProject(id, href) {
    this.preparation = { state: 'working', id, href };
    try {
      const data = (await api.post(`/work-folders/${id}/preparation`, {}, { errorHandler: false })).data;
      this.preparation = {
        state: 'ready', id, href,
        text: { ...data.text, keep: true },
        tasks: (data.tasks || []).map((task) => ({ ...task, keep: true })),
      };
    } catch (error) {
      this.preparation = { state: 'failed', id, href, message: error?.response?.data?.message || __('The AI could not prepare the project. Nothing was debited.') };
    }
  },

  /** What is unticked leaves the project (the text to the trash), then the project opens. */
  async openPrepared() {
    const { state, id, href, text, tasks } = this.preparation;
    if (state === 'working' || this.isProcessing) return;
    this.isProcessing = true;
    if (state === 'ready') {
      await Promise.allSettled([
        ...tasks.filter((task) => !task.keep).map((task) => api.delete(`/work-folder-tasks/${task.id}`, { errorHandler: false })),
        ...(text.keep ? [] : [api.delete(`/library/${text.id}`, { errorHandler: false })]),
      ]);
    }
    window.location.href = href;
  },

  // « Nouvelle équipe »: a name, then its people, in « Gérer l'équipe ».
  openNewTeam() {
    this.teamModel = { name: '', emails: [] };
    this.teamEmailDraft = '';
    window.modal.open('new-team');
  },

  /** An address typed in « Inviter » becomes a chip (mockup « Nouvelle équipe »). */
  addTeamEmail() {
    const emails = this.teamEmailDraft.split(/[\s,;]+/).map((email) => email.trim().toLowerCase()).filter((email) => email.includes('@'));
    this.teamModel.emails = [...new Set([...this.teamModel.emails, ...emails])];
    this.teamEmailDraft = '';
  },

  /** No project yet, nor any shared or in a team (mockup « Projets, première visite »). */
  firstVisit() {
    return !this.loading && !this.trash && !this.query.trim() && this.mine.length === 0 && this.shared.length === 0 && this.teams.length === 0;
  },

  createTeam() {
    if (this.isProcessing || !this.teamModel.name.trim()) return;
    this.isProcessing = true;
    this.addTeamEmail();
    const emails = [...this.teamModel.emails];
    api.post('/work-folders', { type: 'team', name: this.teamModel.name.trim() })
      .then(async (response) => {
        // Its people, invited as « Gérer l'équipe » does.
        if (emails.length) {
          const access = (await api.get(`/access/work_folder/${response.data.id}`, {}, { errorHandler: false }).catch(() => ({ data: {} }))).data || {};
          const refused = await inviteToTeam(response.data.id, emails.join(' '), access.workspace_members || [], Boolean(access.can_invite));
          if (refused.length) toast.error(__('These addresses could not be invited: :list.').replace(':list', refused.join(', ')));
        }
        window.modal.close('new-team');
        this.teams = [...this.teams, response.data].sort((a, b) => String(a.name).localeCompare(String(b.name)));
        this.teamProjects = { ...this.teamProjects, [response.data.id]: [] };
        this.selectTeamTab(response.data.id);
        toast.success(__('Team created.'));
        this.manageTeam(response.data);
      })
      .finally(() => {
        this.isProcessing = false;
      });
  },

  manageTeam(team) {
    this.managed = team;
    this.managedName = team.name;
    window.modal.open('manage-team');
  },

  renameTeam() {
    const name = this.managedName.trim();
    if (!this.managed || !name || name === this.managed.name) return;
    api.patch(`/work-folders/${this.managed.id}`, { name })
      .then((response) => {
        this.teams = this.teams.map((team) => (team.id === response.data.id ? response.data : team));
        this.managed = response.data;
      });
  },

  afterMove() {
    this.load();
  },

  confirmTrash(folder) {
    this.trashTarget = folder;
    window.modal.open('work-folder-trash-modal');
  },

  deleteFolder(folder) {
    if (!folder || this.isProcessing) return;
    this.isProcessing = true;
    api.delete(`/work-folders/${folder.id}`)
      .then((response) => {
        window.modal.close();
        // Its runs are paused with it (18/12); « Undo » brings both back as they were.
        offerTrashUndo(folder.id, response.data?.paused_runs || [], () => { this.load(); foldersChanged(); });
        this.managed = null;
        this.load();
        foldersChanged();
      })
      .finally(() => {
        this.isProcessing = false;
      });
  },

  restoreFolder(folder) {
    api.post(`/access/work_folder/${folder.id}/restore`)
      .then(() => {
        toast.success(__('Restored.'));
        this.load();
        foldersChanged();
      });
  },

  askPurgeFolder(folder) {
    this.purgeTarget = folder;
    window.modal.open('work-folder-delete-modal');
  },

  purgeFolder(folder) {
    if (!folder) return;
    api.delete(`/access/work_folder/${folder.id}/permanent`)
      .then(() => {
        window.modal.close();
        this.load();
      });
  },
});
