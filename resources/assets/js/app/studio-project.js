import api from './api.js';
import { folderTreeRows, openTowards, recentPlaces, rememberPlace } from './folder-tree.js';

/**
 * A project's style (lot 8 of « Projets »), read from the project above a folder: `{ logo }` when it has one, else null.
 */
export function readProjectStyle(id) {
  const read = (folderId) => api.get(`/work-folders/${folderId}`, {}, { errorHandler: false }).then((response) => response.data);

  return read(id)
    .then((folder) => (folder?.root_project?.id && folder.root_project.id !== folder.id ? read(folder.root_project.id) : folder))
    .then((project) => {
      const kit = project?.client_profile?.brand_kit || {};
      const logo = (kit.files || []).find((file) => file.role === 'logo')?.id || null;
      const has = Boolean(logo || (kit.colors || []).length || String(kit.tone || '').trim()
        || [kit.tagline, kit.legal, kit.instructions].some((text) => String(text || '').trim()));

      return has ? { logo } : null;
    })
    .catch(() => null);
}

/**
 * The project a Studio files what it makes in (lot 2 of « Projets », 18/11): one per page, sent with each
 * creation as `work_folder_id`, which the server checks. `?work_folder_id=` opens a Studio with it chosen.
 * A team holds no creation, so it is not offered.
 */
export function studioProjectStore() {
  return {
    id: null,
    name: '',
    path: '',
    projects: [],
    // The paths list with its teams, and what is unfolded: the one picker's tree (mockup « Ranger dans… »).
    entries: [],
    unfolded: {},
    query: '',
    loading: false,
    loaded: false,
    // The chosen project's style, and « Style du projet » (lot 8): off until turned on, or opened with it from « Créer ».
    style: null,
    withStyle: false,

    // Called by the Studio's chip, so only a Studio page reads its address.
    fromAddress() {
      const id = new URLSearchParams(window.location.search).get('work_folder_id');
      if (!id || this.id) {
        return;
      }

      const withStyle = new URLSearchParams(window.location.search).get('project_style') === '1';
      this.load().then(() => {
        const project = this.projects.find((candidate) => candidate.id === id);
        if (project) {
          this.choose(project, withStyle);
        }
      });
    },

    load() {
      if (this.loaded || this.loading) {
        return Promise.resolve();
      }

      this.loading = true;
      return api.get('/work-folders/paths')
        .then((response) => {
          this.entries = response.data.data || [];
          this.projects = this.entries.filter((folder) => folder.type !== 'team');
          this.loaded = true;
        })
        .catch(() => {
          this.projects = [];
        })
        .finally(() => {
          this.loading = false;
        });
    },

    open() {
      this.query = '';
      this.load().then(() => {
        if (this.id) this.unfolded = { ...openTowards(this.entries, this.id) };
      });
      window.modal.open('studio-project');
    },

    rows() {
      const me = window.Alpine?.store('user')?.id || '';
      return folderTreeRows(this.entries, { me, query: this.query, open: this.unfolded, recent: recentPlaces() });
    },

    toggle(row) {
      this.unfolded = { ...this.unfolded, [row.id]: !this.unfolded[row.id] };
    },

    chooseRow(row) {
      rememberPlace(row.id);
      return this.choose(row.folder);
    },

    isHere() {
      return false;
    },

    filtered() {
      const query = this.query.trim().toLocaleLowerCase();
      return query
        ? this.projects.filter((project) => `${project.name} ${project.path}`.toLocaleLowerCase().includes(query))
        : this.projects;
    },

    choose(project, withStyle = false) {
      this.id = project.id;
      this.name = project.name;
      this.path = project.path;
      this.style = null;
      this.withStyle = false;
      window.modal?.close();

      return this.loadStyle(project.id, withStyle);
    },

    /** The project's style, read from the project: its logo, if any; nothing when it has none. */
    loadStyle(id, withStyle = false) {
      return readProjectStyle(id).then((style) => {
        if (this.id !== id) return;
        this.style = style;
        this.withStyle = Boolean(style) && withStyle;
      });
    },

    clear() {
      this.id = null;
      this.name = '';
      this.path = '';
      this.style = null;
      this.withStyle = false;
      window.modal?.close();
    },
  };
}

/**
 * Files a creation made elsewhere (the Editor, the Visual Studio) in a project, as « Ranger » does: the move is
 * previewed then confirmed, so its access and its credits follow it, not a bare link (« Projets », 19/11).
 */
export async function fileInProject(itemId, folderId) {
  const preview = (await api.post(`/access/library_item/${itemId}/move-preview`, { folder_id: folderId }, { errorHandler: false })).data;
  await api.post(`/access/library_item/${itemId}/move`, { folder_id: folderId, fingerprint: preview.fingerprint }, { errorHandler: false });
}

/** What a Studio adds to what it sends: the chosen project (and « Style du projet » when on), or nothing. */
export function studioProjectField(store) {
  if (!store?.id) return {};

  return store.withStyle && store.style ? { work_folder_id: store.id, project_style: 1 } : { work_folder_id: store.id };
}
