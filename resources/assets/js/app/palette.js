'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { __, p__ } from '../base/translate';

/**
 * Lot 7 of « Projets » (18/11): the gestures that make Portia quick.
 *  - `palette`: ⌘K on every page finds a project, a creation or a conversation, and offers the actions at hand;
 *  - `navProjects`: the projects one worked on last, in the sidebar.
 */

/** « Personnel » holds one's own tasks: it is no project to open (lot 4). */
const personalNames = () => [p__('heading', 'Personal'), p__('heading', 'My tasks'), 'My tasks', 'Mes tâches', 'Personnel'];

/** The projects one sees, the latest first, « Personnel » apart. */
export function recentProjects(list, me) {
  const personal = personalNames();

  return (list || []).filter((project) => !(String(project.owner?.id || '') === String(me || '') && personal.includes(project.name)));
}

/** Where a creation opens, by its kind. */
const PAGES = {
  image: 'imagine', video: 'video', document: 'editor', transcription: 'transcriber', speech: 'voiceover',
  conversation: 'chat', isolated_voice: 'voice-isolator', classification: 'classifier', composition: 'composer',
};
const KIND_LABELS = {
  image: () => __('Image'), video: () => __('Video'), document: () => __('Text'), transcription: () => __('Transcription'),
  speech: () => __('Voice-over'), conversation: () => __('Conversation'), isolated_voice: () => __('Voice isolation'),
  classification: () => __('Classification'), composition: () => __('Music'),
};
const KIND_ICONS = {
  image: 'photo', video: 'movie', document: 'file-text', transcription: 'file-text', speech: 'microphone',
  conversation: 'message-circle', isolated_voice: 'wave-sine', classification: 'tags', composition: 'music',
};

/** A search's creations as palette rows: what the search API gives back, the kinds that open somewhere. */
export function creationRows(items) {
  return (items || [])
    .filter((item) => PAGES[item.object])
    .map((item) => ({
      key: `item-${item.id}`,
      icon: KIND_ICONS[item.object] || 'file',
      title: item.title || __('Untitled'),
      sub: KIND_LABELS[item.object]?.() || '',
      href: `app/${PAGES[item.object]}/${item.id}`,
    }));
}

/** Folders as palette rows: a project, or a folder said with its project. */
export function projectRows(folders, me) {
  return recentProjects(folders, me)
    .filter((folder) => folder.type === 'project')
    .map((folder) => ({
      key: `project-${folder.id}`,
      icon: 'folder',
      title: folder.name,
      sub: folder.parent?.type === 'project'
        ? __('Folder of « :name »').replace(':name', folder.parent.name)
        : (folder.parent?.type === 'team' ? __('Team « :name »').replace(':name', folder.parent.name) : __('Project')),
      href: `app/work-folders/${folder.id}`,
    }));
}

export function paletteView() {
  Alpine.data('palette', () => ({
    query: '',
    projects: [],
    creations: [],
    active: 0,
    loading: false,
    timer: null,
    asked: 0,

    init() {
      window.shortcuts?.bind('search', () => this.open());
      window.addEventListener('palette-open', () => this.open());
    },

    me() {
      return String(Alpine.store('user')?.id || '');
    },

    open() {
      this.query = '';
      this.creations = [];
      this.active = 0;
      window.modal.open('palette');
      const focus = () => this.$refs.input?.focus({ preventScroll: true });
      this.$nextTick(focus);
      setTimeout(focus, 250);
      this.search();
    },

    /** The page's own project, when one is open: its creations are a key away (see snippets/project/header.twig). */
    pageProject() {
      try {
        return JSON.parse(document.getElementById('palette-project')?.textContent || 'null');
      } catch {
        return null;
      }
    },

    actions() {
      const project = this.pageProject();
      const rows = (project?.create || []).map((tool) => ({
        key: `create-${tool.href}`,
        icon: tool.icon,
        title: __(':action in « :name »').replace(':action', tool.palette || tool.label).replace(':name', project.name),
        sub: '',
        href: tool.href,
      }));
      rows.push({ key: 'new-project', icon: 'plus', title: p__('button', 'New project'), sub: '', href: 'app/work-folders?create=1' });
      const query = this.query.trim().toLocaleLowerCase();

      return query ? rows.filter((row) => row.title.toLocaleLowerCase().includes(query)) : rows;
    },

    /** Every row, in the order they show: projects, creations, actions. */
    rows() {
      return [...this.projects, ...this.creations, ...this.actions()];
    },

    indexOf(row) {
      return this.rows().findIndex((item) => item.key === row.key);
    },

    typed() {
      clearTimeout(this.timer);
      this.timer = setTimeout(() => this.search(), 200);
    },

    /** Without a word, the latest projects; with one, the projects and creations that hold it. */
    search() {
      const query = this.query.trim();
      const asked = ++this.asked;
      this.loading = true;
      const folders = api.get('/work-folders', query
        ? { query, limit: 8, sort: 'recent:desc' }
        : { root: 1, type: 'project', limit: 8, sort: 'recent:desc' }, { errorHandler: false })
        .then((response) => response.data?.data || []).catch(() => []);
      const items = query
        // No `limit`: the search API types it as a number and the address gives text (strict types).
        ? api.get('/search', { query }, { errorHandler: false }).then((response) => response.data?.data || []).catch(() => [])
        : Promise.resolve([]);

      return Promise.all([folders, items]).then(([found, things]) => {
        if (asked !== this.asked) return;
        this.projects = projectRows(found, this.me()).slice(0, query ? 5 : 4);
        this.creations = creationRows(things).slice(0, 5);
        this.active = 0;
      }).finally(() => {
        if (asked === this.asked) this.loading = false;
      });
    },

    move(step) {
      const count = this.rows().length;
      if (count) this.active = (this.active + step + count) % count;
      this.$nextTick(() => this.$root.querySelector('[data-active="true"]')?.scrollIntoView({ block: 'nearest' }));
    },

    go(row = this.rows()[this.active]) {
      if (!row) return;
      window.location.href = row.href;
    },
  }));

  // The sidebar's latest projects (mockup « Mes projets »), the open one marked.
  Alpine.data('navProjects', () => ({
    projects: [],

    init() {
      api.get('/work-folders', { root: 1, type: 'project', limit: 6, sort: 'recent:desc' }, { errorHandler: false })
        .then((response) => {
          this.projects = recentProjects(response.data?.data, Alpine.store('user')?.id).slice(0, 4);
        })
        .catch(() => {});
    },

    isCurrent(project) {
      return window.location.pathname.endsWith(`/work-folders/${project.id}`);
    },
  }));
}
