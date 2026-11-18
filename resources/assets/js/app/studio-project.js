import api from './api.js';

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
    query: '',
    loading: false,
    loaded: false,

    // Called by the Studio's chip, so only a Studio page reads its address.
    fromAddress() {
      const id = new URLSearchParams(window.location.search).get('work_folder_id');
      if (!id || this.id) {
        return;
      }

      this.load().then(() => {
        const project = this.projects.find((candidate) => candidate.id === id);
        if (project) {
          this.choose(project);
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
          this.projects = (response.data.data || []).filter((folder) => folder.type !== 'team');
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
      this.load();
      window.modal.open('studio-project');
    },

    filtered() {
      const query = this.query.trim().toLocaleLowerCase();
      return query
        ? this.projects.filter((project) => `${project.name} ${project.path}`.toLocaleLowerCase().includes(query))
        : this.projects;
    },

    choose(project) {
      this.id = project.id;
      this.name = project.name;
      this.path = project.path;
      window.modal?.close();
    },

    clear() {
      this.id = null;
      this.name = '';
      this.path = '';
      window.modal?.close();
    },
  };
}

/** What a Studio adds to what it sends: the chosen project, or nothing. */
export function studioProjectField(store) {
  return store?.id ? { work_folder_id: store.id } : {};
}
