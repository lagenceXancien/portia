'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';
import { __ } from '../base/translate';

const blankFolder = () => ({
  type: 'client',
  name: '',
  summary: '',
  parent_id: '',
  website: '',
  industry: '',
  primary_need: '',
});

const blankWorkSystemDraft = () => ({
  root_name: '',
  profile: '',
  prompt: '',
  context: '',
  deadline: '',
});

const blankItem = () => ({
  type: 'note',
  title: '',
  body: '',
  is_done: false,
  due_at: '',
});

const memoryItemTypes = ['note', 'artifact'];

const blankTask = () => ({
  title: '',
  description: '',
  status: 'todo',
  priority: 'normal',
  due_at: '',
  remind_at: '',
});

const blankFolderProfile = () => ({
  name: '',
  summary: '',
  status: 'active',
  website: '',
  industry: '',
  primary_need: '',
});

const blankLink = () => ({
  type: 'library_item',
  resource_id: '',
  title: '',
});

const blankWebImport = () => ({
  url: '',
  search: '',
  limit: 50,
  include_subdomains: false,
  ignore_query_parameters: true,
  create_monitor: false,
  save_initial_source: true,
  frequency_minutes: 1440,
});

const linkResourceSources = {
  library_item: {
    endpoint: '/library',
    params: { limit: 50, sort: 'updated_at:desc' },
  },
  conversation: {
    endpoint: '/library/conversations',
    params: { limit: 50 },
  },
  source: {
    endpoint: '/sources',
    params: { limit: 50, type: 'link' },
  },
  assistant: {
    endpoint: '/assistants',
    params: { limit: 50, all: true },
  },
  file: {
    endpoint: '/sources',
    params: { limit: 50, type: 'file' },
  },
};

const blankPerson = () => ({
  name: '',
  email: '',
  phone: '',
  role: '',
  notes: '',
  is_primary: false,
});

const blankInspector = () => ({
  children: [],
  tasks: [],
  items: [],
  links: [],
  people: [],
});

export function workFolderView() {
  Alpine.data('workFolders', () => ({
    folders: [],
    rootFolders: [],
    selectedFolderId: null,
    selectedFolder: null,
    view: 'recent',
    sort: 'recent',
    isLoading: true,
    isLoadingMore: false,
    hasMore: false,
    nextCursor: '',
    fetchRequestId: 0,
    inspectorLoading: false,
    inspectorRequestId: 0,
    inspector: blankInspector(),
    isProcessing: false,
    isGeneratingSystem: false,
    isApplyingSystem: false,
    workSystemGenerationStep: 0,
    workSystemGenerationTimer: null,
    deletingId: null,
    openMenuId: null,
    query: '',
    creationMode: 'manual',
    workSystemStep: 1,
    model: blankFolder(),
    systemDraftModel: blankWorkSystemDraft(),
    systemDraft: null,
    systemDraftCatalog: [],
    systemBlueprintJson: '',

    init() {
      const params = new URLSearchParams(window.location.search);
      const requestedView = params.get('view') || this.viewFromLegacyType(params.get('type')) || this.view;
      this.view = this.normalizeView(requestedView);
      this.query = params.get('query') || '';
      if (requestedView !== this.view || params.has('type')) {
        this.replaceUrl();
      }
      this.fetch({ reset: true });
      this.fetchRootFolders();
      this.$watch('query', () => {
        this.replaceUrl();
        this.fetch({ reset: true });
      });

      if (params.has('create')) {
        window.requestAnimationFrame(() => {
          this.openCreate(params.get('type') || 'client', params.get('parent_id') || '');
        });
      }
    },

    fetch({ reset = true } = {}) {
      if (!reset && (!this.hasMore || this.isLoadingMore)) {
        return Promise.resolve();
      }

      const requestId = ++this.fetchRequestId;

      if (reset) {
        this.isLoading = true;
        this.nextCursor = '';
        this.hasMore = false;
        this.openMenuId = null;
      } else {
        this.isLoadingMore = true;
      }

      return api.get('/work-folders', this.params({ reset }))
        .then((response) => {
          if (requestId !== this.fetchRequestId) {
            return null;
          }

          const folders = response.data.data || [];
          this.folders = reset ? folders : [...this.folders, ...folders];
          this.hasMore = Boolean(response.data.has_more);
          this.nextCursor = response.data.next_cursor || '';

          if (reset) {
            const selected = this.selectedFolderId
              ? this.folders.find((folder) => folder.id === this.selectedFolderId)
              : null;

            this.selectFolder(selected || this.folders[0] || null, { force: !selected });
          } else if (!this.selectedFolder && this.folders.length > 0) {
            this.selectFolder(this.folders[0], { force: true });
          }

          return null;
        })
        .finally(() => {
          if (requestId === this.fetchRequestId) {
            this.isLoading = false;
            this.isLoadingMore = false;
          }
        });
    },

    loadMore() {
      return this.fetch({ reset: false });
    },

    fetchRootFolders() {
      api.get('/work-folders', { type: 'client', limit: 100, sort: 'name:asc' })
        .then((response) => {
          this.rootFolders = (response.data.data || [])
            .sort((a, b) => String(a.name || '').localeCompare(String(b.name || '')));
        });
    },

    params({ reset = true } = {}) {
      const params = {
        limit: 50,
        include_stats: 1,
        sort: this.sort,
        view: this.view,
      };

      if (this.query.trim()) {
        params.query = this.query.trim();
      }

      if (!reset && this.nextCursor) {
        params.starting_after = this.nextCursor;
      }

      return params;
    },

    views() {
      return [
        {
          id: 'actionable',
          label: __('À traiter'),
          icon: 'ti ti-list-check',
          description: __('Dossiers avec tâches ouvertes, objets ou signaux récents.'),
        },
        {
          id: 'recent',
          label: __('Récents'),
          icon: 'ti ti-clock',
          description: __('Derniers dossiers actifs, du plus récent au plus ancien.'),
        },
        {
          id: 'clients',
          label: __('Clients'),
          icon: 'ti ti-building',
          description: __('Dossiers clients racines et leur contexte de travail.'),
        },
        {
          id: 'projects',
          label: __('Tous les projets'),
          icon: 'ti ti-folders',
          description: __('Tous les dossiers projet, classés ou non.'),
        },
        {
          id: 'unfiled',
          label: __('Non classés'),
          icon: 'ti ti-inbox',
          description: __('Projets sans client parent à ranger plus tard.'),
        },
        {
          id: 'all',
          label: __('Tous'),
          icon: 'ti ti-layout-list',
          description: __('Tous les dossiers, paginés pour garder la page rapide.'),
        },
      ];
    },

    currentView() {
      return this.views().find((view) => view.id === this.view) || this.views()[0];
    },

    currentViewLabel() {
      return this.currentView().label;
    },

    currentViewDescription() {
      return this.currentView().description;
    },

    setView(view) {
      const nextView = this.normalizeView(view);
      if (nextView === this.view) {
        return;
      }

      this.view = nextView;
      this.replaceUrl();
      this.fetch({ reset: true });
    },

    setType(type) {
      this.setView(this.viewFromLegacyType(type) || 'all');
    },

    normalizeView(view) {
      if (view === 'systems') {
        return 'clients';
      }

      const views = ['actionable', 'recent', 'clients', 'projects', 'unfiled', 'all'];
      return views.includes(view) ? view : 'actionable';
    },

    viewFromLegacyType(type) {
      return {
        client: 'clients',
        project: 'projects',
        system: 'clients',
      }[type] || null;
    },

    replaceUrl() {
      const params = new URLSearchParams(window.location.search);
      params.delete('type');

      if (this.view && this.view !== 'recent') {
        params.set('view', this.view);
      } else {
        params.delete('view');
      }

      if (this.query.trim()) {
        params.set('query', this.query.trim());
      } else {
        params.delete('query');
      }

      const query = params.toString();
      window.history.replaceState({}, '', query ? `${window.location.pathname}?${query}` : window.location.pathname);
    },

    selectFolder(folder, { force = false } = {}) {
      if (!folder) {
        this.selectedFolderId = null;
        this.selectedFolder = null;
        this.inspectorLoading = false;
        this.inspector = blankInspector();
        return;
      }

      const changed = this.selectedFolderId !== folder.id;
      this.selectedFolderId = folder.id;
      this.selectedFolder = folder;

      if (changed || force) {
        this.fetchInspector(folder);
      }
    },

    fetchInspector(folder) {
      const requestId = ++this.inspectorRequestId;
      this.inspectorLoading = true;
      this.inspector = blankInspector();
      const clientId = this.folderClientId(folder);

      const requests = {
        children: api.get(`/work-folders/${folder.id}/children`, { limit: 4 }),
        links: api.get(`/work-folders/${folder.id}/links`, { limit: 3 }),
      };

      if (folder.type === 'project') {
        requests.tasks = api.get(`/work-folders/${folder.id}/tasks`, { limit: 4, open: 1 });
        requests.items = api.get(`/work-folders/${folder.id}/items`, { limit: 3 });
      }

      if (clientId) {
        requests.people = api.get(`/work-folders/${clientId}/contacts`, { limit: 3 });
      }

      return Promise.allSettled(Object.entries(requests).map(([key, promise]) => (
        promise.then((response) => [key, response.data.data || []])
      )))
        .then((results) => {
          if (requestId !== this.inspectorRequestId || this.selectedFolderId !== folder.id) {
            return;
          }

          const inspector = blankInspector();
          results.forEach((result) => {
            if (result.status === 'fulfilled') {
              const [key, data] = result.value;
              inspector[key] = data;
            }
          });

          this.inspector = inspector;
        })
        .finally(() => {
          if (requestId === this.inspectorRequestId) {
            this.inspectorLoading = false;
          }
        });
    },

    inspectorIsEmpty() {
      return !this.inspectorLoading
        && this.inspector.children.length === 0
        && this.inspector.tasks.length === 0
        && this.inspector.items.length === 0
        && this.inspector.links.length === 0
        && this.inspector.people.length === 0;
    },

    openSelectedInChat() {
      if (!this.selectedFolderId) {
        return;
      }

      window.location.href = `/app/chat?work_folder_id=${this.selectedFolderId}`;
    },

    stat(folder, key) {
      return Number(folder?.stats?.[key] || 0);
    },

    statLabel(folder, key, singular, plural) {
      const count = this.stat(folder, key);
      return `${count} ${count > 1 ? plural : singular}`;
    },

    folderClientId(folder) {
      if (folder?.type === 'client') {
        return folder.id;
      }

      return folder?.parent?.type === 'client' ? folder.parent.id : null;
    },

    activityAt(folder) {
      return folder?.stats?.last_activity_at || folder?.updated_at || folder?.created_at || null;
    },

    personInitials(person) {
      return String(person?.name || person?.email || '?')
        .trim()
        .split(/\s+/)
        .slice(0, 2)
        .map((part) => part.charAt(0))
        .join('')
        .toUpperCase();
    },

    inspectorLinkCategoryDefinitions() {
      return [
        {
          id: 'conversations',
          label: __('Conversations'),
          description: __('Conversations de chat liées au dossier.'),
          icon: 'ti ti-message-circle',
          iconKey: 'chat',
          color: 'bg-linear-to-br from-[#00A6FB] to-[#006ABF]',
        },
        {
          id: 'documents',
          label: __('Documents'),
          description: __('Documents liés au dossier.'),
          icon: 'ti ti-writing',
          iconKey: 'writer',
          color: 'bg-linear-to-br from-[#FCBF49] to-[#F77F00]',
        },
        {
          id: 'images',
          label: __('Images'),
          description: __('Images liées au dossier.'),
          icon: 'ti ti-photo',
          iconKey: 'imagine',
          color: 'bg-linear-to-br from-[#E6C0FE] to-[#984CF8]',
        },
        {
          id: 'videos',
          label: __('Vidéos'),
          description: __('Vidéos liées au dossier.'),
          icon: 'ti ti-player-play',
          iconKey: 'video',
          color: 'bg-linear-to-br from-[#FF188F] to-[#F38383]',
        },
        {
          id: 'transcriptions',
          label: __('Réunions'),
          description: __('Transcriptions, synthèses et comptes rendus liés au dossier.'),
          icon: 'ti ti-headphones',
          iconKey: 'transcriber',
          color: 'bg-linear-to-br from-[#30C862] to-[#00A6FB]',
        },
        {
          id: 'speeches',
          label: __('Voix off'),
          description: __('Voix générées liées au dossier.'),
          icon: 'ti ti-microphone',
          iconKey: 'voiceover',
          color: 'bg-linear-to-br from-[#BCE143] to-[#30C862]',
        },
        {
          id: 'isolated_voices',
          label: __('Voix isolées'),
          description: __('Voix nettoyées liées au dossier.'),
          icon: 'ti ti-wave-sine',
          iconKey: 'voice-isolator',
          color: 'bg-linear-to-br from-[#6283FB] to-[#C883F3]',
        },
        {
          id: 'classifications',
          label: __('Classifications'),
          description: __('Rapports de classification liés au dossier.'),
          icon: 'ti ti-list-details',
          iconKey: 'classifier',
          color: 'bg-linear-to-br from-[#E562FB] to-[#F8C06D]',
        },
        {
          id: 'compositions',
          label: __('Musiques'),
          description: __('Musiques, effets sonores et pistes liés au dossier.'),
          icon: 'ti ti-music',
          iconKey: 'composer',
          color: 'bg-linear-to-br from-[#600989] to-[#CF83F3]',
        },
        {
          id: 'sources',
          label: __('Sources'),
          description: __('Sources et liens de référence.'),
          icon: 'ti ti-database',
          color: 'bg-linear-to-br from-[#64748B] to-[#111827]',
        },
        {
          id: 'assistants',
          label: __('Assistants'),
          description: __('Assistants liés au dossier.'),
          icon: 'ti ti-robot',
          color: 'bg-linear-to-br from-[#14B8A6] to-[#0F766E]',
        },
        {
          id: 'files',
          label: __('Fichiers'),
          description: __('Fichiers attachés au dossier.'),
          icon: 'ti ti-file',
          color: 'bg-linear-to-br from-[#94A3B8] to-[#475569]',
        },
        {
          id: 'library',
          label: __('Bibliothèque'),
          description: __('Autres éléments de bibliothèque.'),
          icon: 'ti ti-files',
          color: 'bg-linear-to-br from-[#A78BFA] to-[#6D28D9]',
        },
      ];
    },

    inspectorLinkCategoryId(link) {
      const object = link?.metadata?.resource_object || link?.resolved_object || '';

      if (link?.type === 'conversation' || object === 'conversation') {
        return 'conversations';
      }

      if (link?.type === 'assistant' || object === 'assistant') {
        return 'assistants';
      }

      if (link?.type === 'source' || object === 'link_unit') {
        return 'sources';
      }

      if (link?.type === 'file' || object === 'file_unit') {
        return 'files';
      }

      return {
        document: 'documents',
        code_document: 'documents',
        image: 'images',
        video: 'videos',
        transcription: 'transcriptions',
        speech: 'speeches',
        isolated_voice: 'isolated_voices',
        classification: 'classifications',
        composition: 'compositions',
      }[object] || (link?.type === 'library_item' ? 'documents' : 'library');
    },

    inspectorLinkCategory(link) {
      const definitions = this.inspectorLinkCategoryDefinitions();

      return definitions
        .find((category) => category.id === this.inspectorLinkCategoryId(link))
        || definitions[definitions.length - 1];
    },

    inspectorLinkTitle(link) {
      return link?.resolved_title
        || link?.title
        || link?.resource_id
        || __('Objet lié');
    },

    inspectorLinkMeta(link) {
      return link?.resolved_description
        || link?.type_label
        || this.inspectorLinkCategory(link)?.label
        || link?.type
        || __('Objet lié');
    },

    inspectorLinkHref(link) {
      if (link?.href) {
        return link.href;
      }

      if (link?.metadata?.resource_href) {
        return link.metadata.resource_href;
      }

      const sourceQuery = link?.type === 'file' ? '?type=file' : '?type=link';

      return {
        conversation: `/app/chat/${link?.resource_id || ''}`,
        assistant: `/app/assistants/${link?.resource_id || ''}`,
        source: `/app/sources${sourceQuery}`,
        file: `/app/sources${sourceQuery}`,
        library_item: '/app/library',
      }[link?.type] || '#';
    },

    inspectorLinkIsOpenable(link) {
      const href = this.inspectorLinkHref(link);
      return Boolean(href && href !== '#' && !href.endsWith('/'));
    },

    inspectorLinkIcon(link) {
      const object = link?.metadata?.resource_object || link?.resolved_object || '';

      return {
        document: 'ti ti-writing',
        code_document: 'ti ti-code',
        image: 'ti ti-photo',
        video: 'ti ti-player-play',
        transcription: 'ti ti-headphones',
        conversation: 'ti ti-message-circle',
        link_unit: 'ti ti-link',
        file_unit: 'ti ti-file-description',
      }[object] || this.inspectorLinkIconFallback(link?.type);
    },

    inspectorLinkIconFallback(type) {
      return {
        library_item: 'ti ti-files',
        conversation: 'ti ti-messages',
        source: 'ti ti-database',
        assistant: 'ti ti-robot',
        file: 'ti ti-file',
      }[type] || 'ti ti-link';
    },

    openCreate(type = 'client', parentId = '') {
      this.creationMode = 'manual';
      this.model = { ...blankFolder(), type, parent_id: parentId };
      this.resetWorkSystemDraft();
      window.modal.open('create-work-folder');
    },

    openCreateWithAi() {
      this.creationMode = 'ai';
      this.model = blankFolder();
      this.resetWorkSystemDraft();
      this.workSystemStep = 1;
      window.modal.open('create-work-folder');
    },

    setCreationMode(mode) {
      this.creationMode = mode === 'ai' ? 'ai' : 'manual';
      if (this.creationMode === 'ai') {
        this.workSystemStep = 1;
      }
    },

    workSystemSteps() {
      return [
        { id: 1, label: __('Cadrage'), hint: __('Besoin'), icon: 'ti ti-target-arrow' },
        { id: 2, label: __('Contexte'), hint: __('Contraintes'), icon: 'ti ti-adjustments-horizontal' },
        { id: 3, label: __('Brouillon'), hint: __('Validation'), icon: 'ti ti-checkup-list' },
      ];
    },

    setWorkSystemStep(step) {
      this.workSystemStep = Math.min(3, Math.max(1, Number(step) || 1));
    },

    workSystemProgressPercent() {
      const totalSteps = this.workSystemSteps().length - 1;

      if (totalSteps <= 0) {
        return '0%';
      }

      return `${((this.workSystemStep - 1) / totalSteps) * 100}%`;
    },

    nextWorkSystemStep() {
      if (!this.canAdvanceWorkSystemStep()) {
        return;
      }

      this.setWorkSystemStep(this.workSystemStep + 1);
    },

    previousWorkSystemStep() {
      this.setWorkSystemStep(this.workSystemStep - 1);
    },

    canAdvanceWorkSystemStep() {
      if (this.workSystemStep === 1) {
        return this.systemDraftModel.prompt.trim().length > 0;
      }

      return true;
    },

    toggleMenu(folder) {
      this.openMenuId = this.openMenuId === folder.id ? null : folder.id;
    },

    create() {
      if (this.isProcessing) {
        return;
      }

      this.isProcessing = true;
      api.post('/work-folders', this.payload({
        ...this.model,
        parent_id: this.model.type === 'project' ? this.model.parent_id : '',
      }))
        .then((response) => {
          toast.success(__('Dossier créé.'));
          window.location.href = response.data.href || `/app/work-folders/${response.data.id}`;
        })
        .finally(() => {
          this.isProcessing = false;
        });
    },

    generateWorkSystemDraft() {
      if (this.isGeneratingSystem || !this.systemDraftModel.prompt.trim()) {
        return;
      }

      this.isGeneratingSystem = true;
      this.startWorkSystemGenerationProgress();
      api.post('/work-systems/drafts', this.payload(this.systemDraftModel))
        .then((response) => {
          this.systemDraft = response.data.blueprint || null;
          this.systemDraftCatalog = response.data.catalog || [];
          this.systemBlueprintJson = JSON.stringify(this.systemDraft, null, 2);
          this.workSystemStep = 3;
          toast.success(__('Brouillon généré.'));
        })
        .finally(() => {
          this.isGeneratingSystem = false;
          this.stopWorkSystemGenerationProgress();
        });
    },

    startWorkSystemGenerationProgress() {
      this.stopWorkSystemGenerationProgress();
      this.workSystemGenerationStep = 0;
      this.workSystemGenerationTimer = window.setInterval(() => {
        this.workSystemGenerationStep = (this.workSystemGenerationStep + 1) % this.workSystemGenerationMessages().length;
      }, 2400);
    },

    stopWorkSystemGenerationProgress() {
      if (this.workSystemGenerationTimer) {
        window.clearInterval(this.workSystemGenerationTimer);
        this.workSystemGenerationTimer = null;
      }
    },

    workSystemGenerationMessages() {
      return [
        __('Analyse du besoin et du contexte...'),
        __('Identification des étapes du dossier...'),
        __('Organisation des tâches et livrables...'),
        __('Préparation du brouillon à valider...'),
      ];
    },

    workSystemGenerationMessage() {
      const messages = this.workSystemGenerationMessages();
      return messages[this.workSystemGenerationStep] || messages[0];
    },

    applyWorkSystemDraft() {
      if (this.isApplyingSystem || !this.systemBlueprintJson.trim()) {
        return;
      }

      const blueprint = this.normalizedSystemDraft();
      if (!blueprint) {
        return;
      }

      this.isApplyingSystem = true;
      api.post('/work-systems', { blueprint })
        .then((response) => {
          toast.success(__('Dossier client créé.'));
          window.location.href = response.data.root_folder_href || `/app/work-folders/${response.data.root_folder_id}`;
        })
        .finally(() => {
          this.isApplyingSystem = false;
        });
    },

    parseSystemBlueprint() {
      try {
        return JSON.parse(this.systemBlueprintJson);
      } catch (error) {
        toast.error(__('Le brouillon JSON est invalide.'));
        return null;
      }
    },

    normalizedSystemDraft() {
      if (this.systemDraft && typeof this.systemDraft === 'object') {
        return this.cloneWorkSystemDraft(this.systemDraft);
      }

      return this.parseSystemBlueprint();
    },

    cloneWorkSystemDraft(draft) {
      if (!draft || typeof draft !== 'object') {
        return null;
      }

      try {
        return JSON.parse(JSON.stringify(draft));
      } catch (error) {
        return null;
      }
    },

    workSystemTypeLabel(type) {
      const labels = {
        phase: __('Phase'),
        task: __('Tâche'),
        checklist: __('Checklist'),
        note: __('Note'),
        document: __('Document'),
        deliverable: __('Livrable'),
        contact_role: __('Rôle'),
        deadline: __('Échéance'),
        decision: __('Décision'),
        risk: __('Risque'),
        resource: __('Ressource'),
      };

      return labels[type] || type || __('Élément');
    },

    workSystemPhases() {
      const blocks = Array.isArray(this.systemDraft?.blocks) ? this.systemDraft.blocks : [];
      return blocks.filter((block) => block?.type === 'phase');
    },

    workSystemBlocksForPhase(phaseKey) {
      const blocks = Array.isArray(this.systemDraft?.blocks) ? this.systemDraft.blocks : [];
      return blocks.filter((block) => block?.type !== 'phase' && block?.parent_key === phaseKey);
    },

    workSystemUngroupedBlocks() {
      const blocks = Array.isArray(this.systemDraft?.blocks) ? this.systemDraft.blocks : [];
      const phaseKeys = new Set(this.workSystemPhases().map((phase) => phase.key));
      return blocks.filter((block) => block?.type !== 'phase' && !phaseKeys.has(block?.parent_key));
    },

    resetWorkSystemDraft() {
      this.systemDraftModel = blankWorkSystemDraft();
      this.systemDraft = null;
      this.systemDraftCatalog = [];
      this.systemBlueprintJson = '';
      this.workSystemStep = 1;
      this.isGeneratingSystem = false;
      this.stopWorkSystemGenerationProgress();
      this.isApplyingSystem = false;
    },

    deleteFolder(folder) {
      if (this.deletingId) {
        return;
      }

      this.openMenuId = null;
      this.deletingId = folder.id;
      api.delete(`/work-folders/${folder.id}`)
        .then(() => {
          this.folders = this.folders.filter((item) => item.id !== folder.id);
          if (this.selectedFolderId === folder.id) {
            this.selectFolder(this.folders[0] || null, { force: true });
          }
          toast.show(__('Dossier supprimé.'), 'ti ti-trash');
        })
        .finally(() => {
          this.deletingId = null;
        });
    },

    payload(model) {
      return Object.entries(model).reduce((payload, [key, value]) => {
        if (value === '' || value === null || value === undefined) {
          return payload;
        }
        payload[key] = value;
        return payload;
      }, {});
    },

    icon(folder) {
      return folder.type === 'client' ? 'ti ti-building' : 'ti ti-folders';
    },
  }));

  Alpine.data('workFolderDetail', (initialFolder, options = {}) => ({
    folder: initialFolder,
    visualStudioEnabled: Boolean(options.visualStudioEnabled),
    items: [],
    links: [],
    children: [],
    siblings: [],
    people: [],
    tasks: [],
    visualStudioProjects: [],
    taskLinks: {},
    childTaskCounts: {},
    childOpenTasks: [],
    taskDraftLinks: [],
    taskDueTouched: false,
    taskPriorityTouched: false,
    taskModel: blankTask(),
    taskEditModel: blankTask(),
    folderProfileModel: blankFolderProfile(),
    taskComposerOpen: false,
    taskFilter: 'open',
    activePanel: 'tasks',
    isProcessing: false,
    deletingId: null,
    childProjectModel: {
      name: '',
      summary: '',
    },
    itemModel: blankItem(),
    linkModel: blankLink(),
    webImportModel: blankWebImport(),
    webImportPreview: [],
    webImportSelectedUrls: [],
    webImportJob: null,
    webImportPreviewed: false,
    webImportLimitOptions: [10, 25, 50, 100],
    webImportFilterPresets: [
      { label: 'Blog', value: 'blog' },
      { label: 'Tarifs', value: 'tarifs' },
      { label: 'Documentation', value: 'docs' },
      { label: 'Actualités', value: 'actualites' },
      { label: 'Produits', value: 'produits' },
    ],
    webMonitorFrequencyOptions: [
      { label: 'Toutes les 12h', value: 720 },
      { label: 'Chaque jour', value: 1440 },
      { label: 'Chaque semaine', value: 10080 },
      { label: 'Chaque mois', value: 43200 },
    ],
    linkResources: [],
    linkResourceQuery: '',
    linkResourcesType: null,
    selectedLinkResourceIds: [],
    selectedLinkResourceMeta: [],
    personModel: blankPerson(),
    currentItem: null,
    viewItem: null,
    currentLink: null,
    currentLinkCategoryId: null,
    currentTaskForLink: null,
    currentTask: null,
    currentPerson: null,
    loading: {
      items: true,
      links: true,
      children: true,
      childTasks: false,
      siblings: true,
      people: true,
      tasks: true,
      visualStudioProjects: true,
      linkResources: false,
      presentation: false,
      webImport: false,
    },

    init() {
      this.fetchItems();
      this.fetchLinks();
      this.fetchChildren();
      this.fetchSiblings();
      this.fetchPeople();
      this.fetchTasks();
      if (this.visualStudioEnabled) {
        this.fetchVisualStudioProjects();
      } else {
        this.loading.visualStudioProjects = false;
      }
      this.$watch('linkModel.type', () => {
        this.linkModel.resource_id = '';
        this.linkModel.title = '';
        this.linkResourceQuery = '';
        this.selectedLinkResourceIds = [];
        this.selectedLinkResourceMeta = [];
        this.fetchLinkResources(true);
      });
      this.$watch('linkResourceQuery', () => {
        this.fetchLinkResources(true);
      });
    },

    endpoint(collection, id = null) {
      const path = `/work-folders/${this.folder.id}/${collection}`;
      return id ? `${path}/${id}` : path;
    },

    clientCompanyId() {
      if (this.folder.type === 'client') {
        return this.folder.id;
      }

      return this.folder.parent?.type === 'client'
        ? this.folder.parent.id
        : null;
    },

    folderDetailIcon() {
      return this.folder.type === 'client' ? 'ti-building' : 'ti-folders';
    },

    folderContextText() {
      return this.folder.client_profile?.primary_need
        || this.folder.summary
        || this.folder.client_profile?.summary
        || __('Aucun contexte enregistré pour ce dossier.');
    },

    openTasksCount() {
      return this.tasks.filter((task) => task.status !== 'done' && task.status !== 'cancelled').length;
    },

    totalOpenChildTasks() {
      return Object.values(this.childTaskCounts).reduce((total, count) => total + (Number(count) || 0), 0);
    },

    childOpenTasksCount() {
      return this.childOpenTasks.length || this.totalOpenChildTasks();
    },

    childTaskCount(child) {
      return Number(this.childTaskCounts[child?.id] || 0);
    },

    childTaskCountLabel(child) {
      const count = this.childTaskCount(child);
      return count === 1 ? __('1 tâche') : __('%s tâches').replace('%s', count);
    },

    normalizedLabel(value) {
      return String(value || '')
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase();
    },

    childIcon(child) {
      return this.isGeneralChild(child) ? 'ti ti-inbox' : 'ti ti-folder';
    },

    isGeneralChild(child) {
      return this.normalizedLabel(child?.name).trim() === 'general';
    },

    projectSiblings() {
      if (this.siblings.length > 0) {
        return this.siblings;
      }

      return this.folder.parent ? [this.folder] : [];
    },

    compactProjectSiblings(limit = 4) {
      const siblings = this.projectSiblings();
      const current = siblings.find((sibling) => String(sibling.id) === String(this.folder.id)) || this.folder;
      const others = siblings
        .filter((sibling) => String(sibling.id) !== String(this.folder.id))
        .slice(0, Math.max(0, limit - 1));

      return current ? [current, ...others] : others;
    },

    hiddenProjectSiblingsCount() {
      return Math.max(0, this.projectSiblings().length - this.compactProjectSiblings().length);
    },

    overflowCountLabel(count) {
      return count === 1 ? __('+ 1 autre') : __('+ %s autres').replace('%s', count);
    },

    parentFolderHref() {
      if (!this.folder.parent) {
        return null;
      }

      return this.folder.parent.href || `/app/work-folders/${this.folder.parent.id}`;
    },

    parentFolderName() {
      return this.folder.parent?.name || __('Client');
    },

    personInitials(person) {
      const source = person?.name || person?.role || person?.email || '';
      const initials = String(source)
        .trim()
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part.charAt(0).toUpperCase())
        .join('');

      return initials || 'RC';
    },

    compactPeople(limit = 2) {
      return [...this.people]
        .sort((a, b) => Number(Boolean(b.is_primary)) - Number(Boolean(a.is_primary)))
        .slice(0, limit);
    },

    hiddenPeopleCount() {
      return Math.max(0, this.people.length - this.compactPeople().length);
    },

    openPeopleList() {
      window.modal.open('work-folder-people-list');
    },

    openEditFolderProfile() {
      this.folderProfileModel = {
        name: this.folder.name || '',
        summary: this.folder.summary || '',
        status: this.folder.status || 'active',
        website: this.folder.client_profile?.website || '',
        industry: this.folder.client_profile?.industry || '',
        primary_need: this.folder.client_profile?.primary_need || '',
      };
      window.modal.open('work-folder-profile');
    },

    saveFolderProfile() {
      if (this.isProcessing) {
        return;
      }

      this.isProcessing = true;
      api.patch(`/work-folders/${this.folder.id}`, this.payload(this.folderProfileModel))
        .then((response) => {
          this.folder = response.data;
          window.modal.close('work-folder-profile');
          toast.success(__('Dossier sauvegardé.'));
        })
        .finally(() => {
          this.isProcessing = false;
        });
    },

    openPresentation() {
      if (this.loading.presentation) {
        return;
      }

      this.loading.presentation = true;
      api.post(`/work-folders/${this.folder.id}/presentations`, {})
        .then((response) => {
          window.location.href = `/app/presentations/${response.data.id}`;
        })
        .finally(() => {
          this.loading.presentation = false;
        });
    },

    openWebImport() {
      this.webImportModel = {
        ...blankWebImport(),
        url: this.folder.client_profile?.website
          ? this.normalizeWebsite(this.folder.client_profile.website)
          : '',
      };
      this.webImportPreview = [];
      this.webImportSelectedUrls = [];
      this.webImportJob = null;
      this.webImportPreviewed = false;
      window.modal.open('work-folder-web-import');
    },

    resetWebImportPreview() {
      this.webImportPreview = [];
      this.webImportSelectedUrls = [];
      this.webImportJob = null;
      this.webImportPreviewed = false;
    },

    setWebImportFilterPreset(value) {
      this.webImportModel.search = value;
      this.resetWebImportPreview();
    },

    setWebImportLimit(value) {
      this.webImportModel.limit = Number(value);
      this.resetWebImportPreview();
    },

    setWebMonitorFrequency(value) {
      this.webImportModel.frequency_minutes = Number(value);
    },

    previewWebImport() {
      if (this.loading.webImport || !this.webImportModel.url.trim()) {
        return;
      }

      this.loading.webImport = true;
      this.webImportPreviewed = false;
      api.post(`/work-folders/${this.folder.id}/web-import/preview`, this.payload(this.webImportModel))
        .then((response) => {
          this.webImportPreview = response.data.links || [];
          this.webImportSelectedUrls = this.webImportPreview
            .slice(0, Math.min(this.webImportPreview.length, 25))
            .map((item) => item.url)
            .filter(Boolean);
          this.webImportPreviewed = true;
          toast.success(__('URLs trouvees.'));
        })
        .finally(() => {
          this.loading.webImport = false;
        });
    },

    toggleWebImportUrl(url, checked = null) {
      if (!url) {
        return;
      }

      const shouldSelect = checked ?? !this.webImportSelectedUrls.includes(url);
      if (shouldSelect && !this.webImportSelectedUrls.includes(url)) {
        this.webImportSelectedUrls = [...this.webImportSelectedUrls, url];
        return;
      }

      if (!shouldSelect) {
        this.webImportSelectedUrls = this.webImportSelectedUrls.filter((item) => item !== url);
      }
    },

    selectAllWebImportUrls() {
      this.webImportSelectedUrls = this.webImportPreview
        .map((item) => item.url)
        .filter(Boolean);
    },

    importSelectedWebUrls() {
      if (this.loading.webImport || this.webImportSelectedUrls.length === 0) {
        return;
      }

      this.loading.webImport = true;
      api.post(`/work-folders/${this.folder.id}/web-import/crawl`, {
        ...this.payload(this.webImportModel),
        selected_urls: this.webImportSelectedUrls,
      })
        .then((response) => {
          if (this.webImportModel.create_monitor) {
            return this.createWebMonitor().then(() => response);
          }
          return response;
        })
        .then((response) => {
          const results = response.data.results || [];
          const created = results.filter((item) => item.status === 'created').length;
          this.fetchLinks();
          window.modal.close('work-folder-web-import');
          toast.success(created > 0 ? __('Sources web importees.') : __('Sources deja liees.'));
        })
        .finally(() => {
          this.loading.webImport = false;
        });
    },

    createWebMonitor() {
      if (!this.webImportModel.url.trim()) {
        return Promise.resolve(null);
      }

      return api.post(`/work-folders/${this.folder.id}/web-monitors`, this.payload({
        url: this.webImportModel.url,
        title: this.webImportModel.search || '',
        frequency_minutes: this.webImportModel.frequency_minutes,
        save_initial_source: this.webImportModel.save_initial_source,
      }));
    },

    fetchItems() {
      if (this.folder.type !== 'project') {
        this.items = [];
        this.loading.items = false;
        return;
      }

      this.loading.items = true;
      api.get(this.endpoint('items'), { limit: 100 })
        .then((response) => {
          this.items = response.data.data || [];
        })
        .finally(() => {
          this.loading.items = false;
        });
    },

    fetchLinks() {
      this.loading.links = true;
      api.get(this.endpoint('links'), { limit: 100 })
        .then((response) => {
          this.links = response.data.data || [];
        })
        .finally(() => {
          this.loading.links = false;
        });
    },

    fetchChildren() {
      if (this.folder.type !== 'client') {
        this.children = [];
        this.childTaskCounts = {};
        this.childOpenTasks = [];
        this.loading.children = false;
        this.loading.childTasks = false;
        return;
      }

      this.loading.children = true;
      api.get(`/work-folders/${this.folder.id}/children`, { limit: 100 })
        .then((response) => {
          this.children = response.data.data || [];
          this.childTaskCounts = {};
          this.childOpenTasks = [];
          this.fetchChildTaskCounts();
        })
        .finally(() => {
          this.loading.children = false;
        });
    },

    fetchSiblings() {
      if (this.folder.type !== 'project' || !this.folder.parent?.id) {
        this.siblings = [];
        this.loading.siblings = false;
        return;
      }

      this.loading.siblings = true;
      api.get('/work-folders', {
        parent_id: this.folder.parent.id,
        type: 'project',
        limit: 100,
        sort: 'name:asc',
      })
        .then((response) => {
          const siblings = response.data.data || [];
          this.siblings = siblings.length > 0 ? siblings : [this.folder];
        })
        .catch(() => {
          this.siblings = [this.folder];
        })
        .finally(() => {
          this.loading.siblings = false;
        });
    },

    fetchChildTaskCounts() {
      if (this.children.length === 0) {
        this.childTaskCounts = {};
        this.childOpenTasks = [];
        this.loading.childTasks = false;
        return;
      }

      this.loading.childTasks = true;
      Promise.all(this.children.map((child) => {
        return api.get(`/work-folders/${child.id}/tasks`, { limit: 100, open: 1 })
          .then((response) => {
            const tasks = (response.data.data || []).map((task) => ({
              ...task,
              work_folder_id: child.id,
              work_folder_name: child.name,
              work_folder_href: child.href || `/app/work-folders/${child.id}`,
            }));

            return { id: child.id, count: tasks.length, tasks };
          })
          .catch(() => ({ id: child.id, count: 0, tasks: [] }));
      })).then((results) => {
        const childOrder = new Map(this.children.map((child, index) => [String(child.id), index]));

        this.childTaskCounts = results.reduce((carry, item) => ({
          ...carry,
          [item.id]: item.count,
        }), {});
        this.childOpenTasks = results
          .flatMap((item) => item.tasks)
          .sort((a, b) => {
            const folderDelta = (childOrder.get(String(a.work_folder_id)) ?? 0)
              - (childOrder.get(String(b.work_folder_id)) ?? 0);

            return folderDelta || (this.taskSortValue(a) - this.taskSortValue(b));
          });
      }).finally(() => {
        this.loading.childTasks = false;
      });
    },

    fetchPeople() {
      const companyId = this.clientCompanyId();
      if (!companyId) {
        this.people = [];
        this.loading.people = false;
        return;
      }

      this.loading.people = true;
      api.get(`/work-folders/${companyId}/contacts`, { limit: 100 })
        .then((response) => {
          this.people = response.data.data || [];
        })
        .finally(() => {
          this.loading.people = false;
        });
    },

    fetchTasks() {
      if (this.folder.type !== 'project') {
        this.tasks = [];
        this.loading.tasks = false;
        return;
      }

      this.loading.tasks = true;
      api.get(this.endpoint('tasks'), { limit: 100 })
        .then((response) => {
          this.tasks = response.data.data || [];
          this.taskLinks = {};
          this.tasks.forEach((task) => this.fetchTaskLinks(task));
        })
        .finally(() => {
          this.loading.tasks = false;
        });
    },

    fetchVisualStudioProjects() {
      if (!this.visualStudioEnabled || this.folder.type !== 'project') {
        this.visualStudioProjects = [];
        this.loading.visualStudioProjects = false;
        return;
      }

      this.loading.visualStudioProjects = true;
      api.get('/visual-studio/projects', { limit: 100 })
        .then((response) => {
          const projects = response.data.data || [];
          this.visualStudioProjects = projects.filter((project) => {
            return String(project?.metadata?.work_folder_id || '') === String(this.folder.id || '');
          });
        })
        .finally(() => {
          this.loading.visualStudioProjects = false;
        });
    },

    fetchTaskLinks(task) {
      if (!task?.id) {
        return Promise.resolve([]);
      }

      return api.get(`/work-folder-tasks/${task.id}/links`, { limit: 50 })
        .then((response) => {
          this.taskLinks = {
            ...this.taskLinks,
            [task.id]: response.data.data || [],
          };

          return this.taskLinks[task.id];
        })
        .catch(() => {
          this.taskLinks = {
            ...this.taskLinks,
            [task.id]: [],
          };

          return [];
        });
    },

    taskAttachedLinks(task) {
      return task?.id ? (this.taskLinks[task.id] || []) : [];
    },

    taskLevelLinks() {
      return this.tasks.flatMap((task) => {
        return this.taskAttachedLinks(task).map((link) => ({
          ...link,
          task_id: task.id,
          task_title: task.title || __('Tâche'),
        }));
      });
    },

    openTaskComposer() {
      if (this.folder.type !== 'project') {
        return;
      }

      this.taskComposerOpen = true;
      this.$nextTick(() => this.$refs.taskTitle?.focus());
    },

    cancelTaskComposer() {
      this.taskComposerOpen = false;
      this.taskModel = blankTask();
      this.taskDraftLinks = [];
      this.taskDueTouched = false;
      this.taskPriorityTouched = false;
    },

    createTask() {
      if (this.isProcessing || this.folder.type !== 'project') {
        return;
      }

      const payload = this.taskPayload();
      if (!payload.title) {
        toast.error(__('Task title is required.'));
        this.$refs.taskTitle?.focus();
        return;
      }

      this.isProcessing = true;
      const draftLinks = [...this.taskDraftLinks];

      api.post(this.endpoint('tasks'), payload)
        .then(async (response) => {
          const task = response.data;
          this.tasks.unshift(task);
          this.taskLinks = {
            ...this.taskLinks,
            [task.id]: [],
          };

          if (draftLinks.length > 0) {
            await this.attachDraftLinksToTask(task, draftLinks);
          }

          this.taskModel = blankTask();
          this.taskDraftLinks = [];
          this.taskDueTouched = false;
          this.taskPriorityTouched = false;
          this.taskComposerOpen = false;
          toast.success(__('Tâche créée.'));
        })
        .finally(() => {
          this.isProcessing = false;
        });
    },

    openTaskDraftLinkPicker() {
      if (this.folder.type !== 'project') {
        return;
      }

      this.currentLink = null;
      this.currentTaskForLink = {
        id: '__draft__',
        title: this.taskModel.title || __('Nouvelle tâche'),
        isDraft: true,
      };
      this.linkModel = blankLink();
      this.linkResourceQuery = '';
      this.selectedLinkResourceIds = [];
      this.selectedLinkResourceMeta = [];
      this.fetchLinkResources(true);
      window.modal.open('work-folder-link');
    },

    attachDraftLinksToTask(task, draftLinks) {
      if (!task?.id || draftLinks.length === 0) {
        return Promise.resolve([]);
      }

      return Promise.all(draftLinks.map((link) => {
        return api.post(`/work-folder-tasks/${task.id}/links`, this.payload({
          type: link.type,
          resource_id: link.resource_id,
          title: link.title,
          metadata: link.metadata || null,
        }));
      }))
        .then((responses) => {
          const attached = responses.map((response) => response.data);
          this.taskLinks = {
            ...this.taskLinks,
            [task.id]: [
              ...(this.taskLinks[task.id] || []),
              ...attached,
            ],
          };

          return attached;
        })
        .catch(() => {
          toast.error(__('La tâche a été créée, mais certains objets n’ont pas pu être attachés.'));
          return [];
        });
    },

    taskPayload() {
      const parsed = this.parseTaskTitle(this.taskModel.title);
      const payload = {
        title: parsed.title,
        description: this.taskModel.description,
        status: this.taskModel.status,
        priority: !this.taskPriorityTouched && this.taskModel.priority === 'normal' && parsed.priority
          ? parsed.priority
          : this.taskModel.priority,
        due_at: this.taskDueTouched
          ? (this.taskModel.due_at || '')
          : (this.taskModel.due_at || parsed.due_at || ''),
        remind_at: this.taskModel.remind_at,
      };

      return this.payload(payload);
    },

    openEditTask(task) {
      if (!task?.id) {
        return;
      }

      this.currentTask = task;
      this.taskEditModel = {
        title: task.title || '',
        description: task.description || '',
        status: task.status || 'todo',
        priority: task.priority || 'normal',
        due_at: this.dateInputValue(task.due_at),
        remind_at: this.dateInputValue(task.remind_at),
      };
      window.modal.open('work-folder-task-edit');
    },

    saveTask() {
      if (this.isProcessing || !this.currentTask?.id) {
        return;
      }

      const payload = {
        title: String(this.taskEditModel.title || '').trim(),
        description: this.taskEditModel.description || '',
        status: this.taskEditModel.status || 'todo',
        priority: this.taskEditModel.priority || 'normal',
        due_at: this.taskEditModel.due_at || '',
        remind_at: this.taskEditModel.remind_at || '',
      };

      if (!payload.title) {
        toast.error(__('Le titre de la tâche est obligatoire.'));
        return;
      }

      this.isProcessing = true;
      api.patch(`/work-folder-tasks/${this.currentTask.id}`, payload)
        .then((response) => {
          this.tasks = this.tasks.map((task) => task.id === response.data.id ? response.data : task);
          this.currentTask = null;
          this.taskEditModel = blankTask();
          window.modal.close('work-folder-task-edit');
          toast.success(__('Tâche mise à jour.'));
        })
        .finally(() => {
          this.isProcessing = false;
        });
    },

    parseTaskTitle(value) {
      const originalTitle = String(value || '').trim();
      let title = originalTitle;
      let priority = null;
      let dueAt = null;

      title = title.replace(/\bp([1-4])\b/gi, (_match, level) => {
        priority = {
          1: 'urgent',
          2: 'high',
          3: 'normal',
          4: 'low',
        }[level] || priority;

        return '';
      });

      const patterns = [
        { regex: /\b(aujourd'hui|aujourdhui|today)\b/i, date: () => new Date() },
        { regex: /\b(demain|tomorrow)\b/i, date: () => this.addDays(new Date(), 1) },
        { regex: /\b(lundi|mardi|mercredi|jeudi|vendredi|samedi|dimanche|monday|tuesday|wednesday|thursday|friday|saturday|sunday)\b/i, date: (match) => this.nextWeekday(match[1]) },
        { regex: /\b(\d{4}-\d{2}-\d{2})\b/i, date: (match) => this.parseDateParts(match[1]) },
        { regex: /\b(\d{1,2})\/(\d{1,2})(?:\/(\d{4}))?\b/i, date: (match) => this.parseDateParts(match[3] || new Date().getFullYear(), match[2], match[1]) },
        { regex: /\b(\d{1,2})\s+(janvier|février|fevrier|mars|avril|mai|juin|juillet|août|aout|septembre|octobre|novembre|décembre|decembre)\b/i, date: (match) => this.parseMonthName(match[1], match[2]) },
      ];

      for (const pattern of patterns) {
        const match = title.match(pattern.regex);
        if (match) {
          dueAt = this.isoDate(pattern.date(match));
          title = title.replace(pattern.regex, '');
          break;
        }
      }

      title = title.replace(/\s{2,}/g, ' ').trim();

      return { title: title || originalTitle, priority, due_at: dueAt };
    },

    addDays(date, days) {
      const copy = new Date(date);
      copy.setDate(copy.getDate() + days);
      return copy;
    },

    nextWeekday(name) {
      const weekdays = {
        dimanche: 0,
        sunday: 0,
        lundi: 1,
        monday: 1,
        mardi: 2,
        tuesday: 2,
        mercredi: 3,
        wednesday: 3,
        jeudi: 4,
        thursday: 4,
        vendredi: 5,
        friday: 5,
        samedi: 6,
        saturday: 6,
      };

      const target = weekdays[this.normalizeDateToken(name)];
      const date = this.startOfToday();
      if (target === undefined) {
        return date;
      }

      let days = target - date.getDay();
      if (days <= 0) {
        days += 7;
      }

      return this.addDays(date, days);
    },

    normalizeDateToken(value) {
      return String(value || '')
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase();
    },

    parseDateParts(year, month = null, day = null) {
      if (month === null && day === null) {
        return new Date(`${year}T00:00:00`);
      }

      return new Date(Number(year), Number(month) - 1, Number(day));
    },

    parseMonthName(day, monthName) {
      const months = {
        janvier: 0,
        février: 1,
        fevrier: 1,
        mars: 2,
        avril: 3,
        mai: 4,
        juin: 5,
        juillet: 6,
        août: 7,
        aout: 7,
        septembre: 8,
        octobre: 9,
        novembre: 10,
        décembre: 11,
        decembre: 11,
      };

      const now = new Date();
      const month = months[String(monthName || '').toLowerCase()];
      if (month === undefined) {
        return now;
      }

      const date = new Date(now.getFullYear(), month, Number(day));
      if (date < this.startOfToday()) {
        date.setFullYear(date.getFullYear() + 1);
      }

      return date;
    },

    isoDate(date) {
      if (!(date instanceof Date) || Number.isNaN(date.getTime())) {
        return null;
      }

      const year = date.getFullYear();
      const month = String(date.getMonth() + 1).padStart(2, '0');
      const day = String(date.getDate()).padStart(2, '0');
      return `${year}-${month}-${day}`;
    },

    startOfToday() {
      const today = new Date();
      today.setHours(0, 0, 0, 0);
      return today;
    },

    filteredTasks() {
      return this.tasks.filter((task) => {
        if (this.taskFilter === 'done') {
          return task.status === 'done';
        }

        if (this.taskFilter === 'waiting') {
          return task.status === 'waiting';
        }

        if (this.taskFilter === 'today') {
          return task.status !== 'done' && this.isSameDay(task.due_at, new Date());
        }

        if (this.taskFilter === 'upcoming') {
          return task.status !== 'done' && this.isAfterToday(task.due_at);
        }

        return task.status !== 'done' && task.status !== 'cancelled';
      });
    },

    taskEmptyMessage() {
      const messages = {
        open: __('Capturez une tâche pour lancer le travail dans un document.'),
        today: __('Aucune tâche prévue aujourd’hui. Ajoutez une date à une tâche pour la voir ici.'),
        upcoming: __('Les tâches avec une échéance future apparaîtront ici.'),
        waiting: __('Les tâches en attente resteront regroupées ici.'),
        done: __('Les tâches terminées resteront consultables ici.'),
      };

      return messages[this.taskFilter] || messages.open;
    },

    isSameDay(timestamp, date) {
      if (!timestamp) {
        return false;
      }

      const current = new Date(timestamp * 1000);
      return current.getFullYear() === date.getFullYear()
        && current.getMonth() === date.getMonth()
        && current.getDate() === date.getDate();
    },

    isAfterToday(timestamp) {
      if (!timestamp) {
        return false;
      }

      const current = new Date(timestamp * 1000);
      current.setHours(0, 0, 0, 0);
      return current > this.startOfToday();
    },

    dateInputValue(value) {
      if (!value) {
        return '';
      }

      if (Number.isFinite(Number(value))) {
        return String(Number(value));
      }

      const date = new Date(value);
      if (!(date instanceof Date) || Number.isNaN(date.getTime())) {
        return '';
      }

      return String(Math.floor(Date.UTC(
        date.getFullYear(),
        date.getMonth(),
        date.getDate(),
        0, 0, 0, 0
      ) / 1000));
    },

    toggleTaskDone(task) {
      const status = task.status === 'done' ? 'todo' : 'done';
      api.patch(`/work-folder-tasks/${task.id}`, { status })
        .then((response) => {
          this.tasks = this.tasks.map((current) => current.id === task.id ? response.data : current);
        });
    },

    moveTask(task, direction) {
      if (!task?.id || ![-1, 1].includes(direction)) {
        return;
      }

      const ordered = [...this.tasks].sort((a, b) => this.taskSortValue(a) - this.taskSortValue(b));
      const index = ordered.findIndex((current) => current.id === task.id);
      const nextIndex = index + direction;

      if (index < 0 || nextIndex < 0 || nextIndex >= ordered.length) {
        return;
      }

      const [moved] = ordered.splice(index, 1);
      ordered.splice(nextIndex, 0, moved);
      this.tasks = ordered.map((current, order) => ({
        ...current,
        sort_order: order,
      }));

      Promise.all(this.tasks.map((current) => {
        return api.patch(`/work-folder-tasks/${current.id}/reorder`, {
          sort_order: current.sort_order,
        });
      })).catch(() => {
        this.fetchTasks();
      });
    },

    taskSortValue(task) {
      return Number.isFinite(Number(task?.sort_order)) ? Number(task.sort_order) : 0;
    },

    deleteTask(task) {
      this.deletingId = task.id;
      api.delete(`/work-folder-tasks/${task.id}`)
        .then(() => {
          this.tasks = this.tasks.filter((current) => current.id !== task.id);
          const { [task.id]: _removed, ...links } = this.taskLinks;
          this.taskLinks = links;
          toast.show(__('Tâche supprimée.'), 'ti ti-trash');
        })
        .finally(() => {
          this.deletingId = null;
        });
    },

    openTaskDocument(task) {
      if (task.document_href) {
        window.location.href = task.document_href;
      }
    },

    openCreateChildProject() {
      if (this.folder.type !== 'client') {
        return;
      }

      this.childProjectModel = {
        name: '',
        summary: '',
      };
      window.modal.open('work-folder-child-project');
    },

    createChildProject() {
      if (this.isProcessing || this.folder.type !== 'client') {
        return;
      }

      this.isProcessing = true;
      api.post('/work-folders', this.payload({
        type: 'project',
        parent_id: this.folder.id,
        name: this.childProjectModel.name,
        summary: this.childProjectModel.summary,
      }))
        .then((response) => {
          this.children.unshift(response.data);
          window.modal.close('work-folder-child-project');
          toast.success(__('Projet créé dans ce dossier client.'));
          window.location.href = response.data.href || `/app/work-folders/${response.data.id}`;
        })
        .finally(() => {
          this.isProcessing = false;
        });
    },

    openCreateItem(type = 'note') {
      this.currentItem = null;
      this.itemModel = { ...blankItem(), type: memoryItemTypes.includes(type) ? type : 'note' };
      window.modal.open('work-folder-item');
      this.$nextTick(() => this.$refs.itemTitle?.focus());
    },

    openViewItem(item) {
      this.viewItem = item;
      window.modal.open('work-folder-item-view');
    },

    openEditItem(item) {
      this.currentItem = item;
      this.itemModel = {
        type: item.type || 'note',
        title: item.title || '',
        body: this.memoryItemReadableBody(item),
        is_done: Boolean(item.is_done),
        due_at: this.dateInput(item.due_at),
      };
      window.modal.open('work-folder-item');
      this.$nextTick(() => this.$refs.itemTitle?.focus());
    },

    saveItem() {
      if (this.isProcessing) {
        return;
      }

      const model = this.currentItem
        ? this.itemModel
        : {
          ...this.itemModel,
          type: memoryItemTypes.includes(this.itemModel.type) ? this.itemModel.type : 'note',
        };
      const request = this.currentItem
        ? api.post(this.endpoint('items', this.currentItem.id), this.payload(model))
        : api.post(this.endpoint('items'), this.payload(model));

      this.isProcessing = true;
      request
        .then((response) => {
          if (this.currentItem) {
            this.items = this.items.map((item) => item.id === response.data.id ? response.data : item);
            if (this.viewItem?.id === response.data.id) {
              this.viewItem = response.data;
            }
          } else {
            this.items.unshift(response.data);
          }
          this.currentItem = null;
          this.itemModel = blankItem();
          window.modal.close('work-folder-item');
          toast.success(__('Mémoire sauvegardée.'));
        })
        .finally(() => {
          this.isProcessing = false;
        });
    },

    toggleItem(item) {
      api.post(this.endpoint('items', item.id), { is_done: !item.is_done })
        .then((response) => {
          this.items = this.items.map((current) => current.id === item.id ? response.data : current);
        });
    },

    deleteItem(item) {
      this.deleteResource('items', item);
    },

    openCreateLink(task = null) {
      this.currentLink = null;
      this.currentTaskForLink = task;
      this.linkModel = blankLink();
      this.linkResourceQuery = '';
      this.selectedLinkResourceIds = [];
      this.selectedLinkResourceMeta = [];
      this.fetchLinkResources(true);
      window.modal.open('work-folder-link');
    },

    openEditLink(link) {
      this.currentLink = link;
      this.linkModel = {
        type: link.type || 'library_item',
        resource_id: link.resource_id || '',
        title: link.title || '',
      };
      this.linkResourceQuery = '';
      this.selectedLinkResourceIds = link.resource_id ? [link.resource_id] : [];
      this.selectedLinkResourceMeta = [];
      this.fetchLinkResources(true);
      window.modal.open('work-folder-link');
    },

    saveLink() {
      if (this.isProcessing) {
        return;
      }

      if (this.currentLink) {
        const resource = this.getSelectedLinkResources()[0];
        const model = {
          type: this.linkModel.type,
          resource_id: resource?.id || this.linkModel.resource_id,
          title: this.linkModel.title || this.linkResourceTitle(resource),
          metadata: resource ? this.linkResourceMetadata(resource, this.linkModel.type) : (this.currentLink.metadata || null),
        };

        if (!model.resource_id) {
          toast.error(__('Sélectionnez un objet disponible.'));
          return;
        }

        this.isProcessing = true;
        api.post(this.endpoint('links', this.currentLink.id), this.payload(model))
          .then((response) => {
            this.links = this.links.map((link) => link.id === response.data.id ? response.data : link);
            this.resetLink();
            window.modal.close('work-folder-link');
            toast.success(__('Objet lié.'));
          })
          .finally(() => {
            this.isProcessing = false;
          });
        return;
      }

      this.createSelectedLinks();
    },

    resetLink() {
      this.currentLink = null;
      this.currentTaskForLink = null;
      this.linkModel = blankLink();
      this.linkResources = [];
      this.linkResourcesType = null;
      this.linkResourceQuery = '';
      this.selectedLinkResourceIds = [];
      this.selectedLinkResourceMeta = [];
    },

    fetchLinkResources(reset = false) {
      const source = linkResourceSources[this.linkModel.type];

      if (!source) {
        return;
      }

      if (!reset && this.loading.linkResources) {
        return;
      }

      if (!reset && this.linkResourcesType === this.linkModel.type && this.linkResources.length > 0) {
        return;
      }

      this.loading.linkResources = true;
      this.linkResourcesType = this.linkModel.type;

      const params = { ...source.params };
      const query = this.linkResourceQuery.trim();
      const requestType = this.linkModel.type;
      const requestQuery = query;

      if (query) {
        params.query = query;
      }

      api.get(source.endpoint, params)
        .then((response) => {
          if (requestType !== this.linkModel.type || requestQuery !== this.linkResourceQuery.trim()) {
            return;
          }

          this.linkResources = response.data.data || [];
          this.selectedLinkResourceMeta = this.selectedLinkResourceIds
            .map((id) => {
              return this.linkResources.find((resource) => resource.id === id)
                || this.selectedLinkResourceMeta.find((resource) => resource.id === id);
            })
            .filter(Boolean);
        })
        .catch(() => {
          this.linkResources = [];
        })
        .finally(() => {
          this.loading.linkResources = false;
        });
    },

    createSelectedLinks() {
      const resources = this.getSelectedLinkResources()
        .filter((resource) => !this.isLinkResourceLinked(resource));

      if (resources.length === 0) {
        toast.error(__('Sélectionnez au moins un objet disponible.'));
        return;
      }

      const linkedTask = this.currentTaskForLink;

      if (linkedTask?.isDraft) {
        const staged = resources.map((resource) => ({
          type: this.linkModel.type,
          resource_id: resource.id,
          title: this.linkResourceTitle(resource),
          metadata: this.linkResourceMetadata(resource, this.linkModel.type),
        }));

        this.taskDraftLinks = [
          ...this.taskDraftLinks,
          ...staged.filter((resource) => {
            return !this.taskDraftLinks.some((current) => {
              return current.type === resource.type
                && current.resource_id === resource.resource_id;
            });
          }),
        ];

        this.resetLink();
        window.modal.close('work-folder-link');
        toast.success(resources.length === 1
          ? __('Objet prêt à être attaché à la tâche.')
          : __('Objets prêts à être attachés à la tâche.'));
        return;
      }

      this.isProcessing = true;
      Promise.all(resources.map((resource) => {
        const endpoint = linkedTask
          ? `/work-folder-tasks/${linkedTask.id}/links`
          : this.endpoint('links');

        return api.post(endpoint, this.payload({
          type: this.linkModel.type,
          resource_id: resource.id,
          title: this.linkResourceTitle(resource),
          metadata: this.linkResourceMetadata(resource, this.linkModel.type),
        }));
      }))
        .then((responses) => {
          if (linkedTask) {
            const attached = responses.map((response) => response.data);
            this.taskLinks = {
              ...this.taskLinks,
              [linkedTask.id]: [
                ...(this.taskLinks[linkedTask.id] || []),
                ...attached,
              ],
            };
          } else {
            responses
              .map((response) => response.data)
              .reverse()
              .forEach((link) => this.links.unshift(link));
          }

          this.resetLink();
          window.modal.close('work-folder-link');
          toast.success(resources.length === 1
            ? (linkedTask ? __('Objet attaché à la tâche.') : __('Objet lié.'))
            : (linkedTask ? __('Objets attachés à la tâche.') : __('Objets liés.')));
        })
        .finally(() => {
          this.isProcessing = false;
        });
    },

    getSelectedLinkResources() {
      return this.selectedLinkResourceIds
        .map((id) => {
          return this.linkResources.find((resource) => resource.id === id)
            || this.selectedLinkResourceMeta.find((resource) => resource.id === id);
        })
        .filter(Boolean);
    },

    isLinkResourceSelected(resource) {
      return this.selectedLinkResourceIds.includes(resource.id);
    },

    isLinkResourceLinked(resource) {
      if (this.currentTaskForLink?.isDraft) {
        return this.taskDraftLinks.some((link) => {
          return link.type === this.linkModel.type
            && link.resource_id === resource.id;
        });
      }

      if (this.currentTaskForLink) {
        return this.taskAttachedLinks(this.currentTaskForLink).some((link) => {
          return link.type === this.linkModel.type
            && link.resource_id === resource.id;
        });
      }

      return this.links.some((link) => {
        return link.type === this.linkModel.type
          && link.resource_id === resource.id
          && (!this.currentLink || link.id !== this.currentLink.id);
      });
    },

    toggleLinkResource(resource, checked = null) {
      if (this.isLinkResourceLinked(resource)) {
        return;
      }

      const shouldSelect = checked ?? !this.isLinkResourceSelected(resource);

      if (this.currentLink) {
        this.selectedLinkResourceIds = shouldSelect ? [resource.id] : [];
        this.selectedLinkResourceMeta = shouldSelect ? [resource] : [];
        this.linkModel.resource_id = shouldSelect ? resource.id : '';
        this.linkModel.title = shouldSelect ? this.linkResourceTitle(resource) : '';
        return;
      }

      if (shouldSelect && !this.isLinkResourceSelected(resource)) {
        this.selectedLinkResourceIds = [...this.selectedLinkResourceIds, resource.id];
        this.selectedLinkResourceMeta = [...this.selectedLinkResourceMeta, resource];
        return;
      }

      if (!shouldSelect) {
        this.selectedLinkResourceIds = this.selectedLinkResourceIds
          .filter((id) => id !== resource.id);
        this.selectedLinkResourceMeta = this.selectedLinkResourceMeta
          .filter((item) => item.id !== resource.id);
      }
    },

    deleteLink(link) {
      this.deleteResource('links', link);
    },

    openCreatePerson() {
      if (!this.clientCompanyId()) {
        return;
      }

      this.currentPerson = null;
      this.personModel = blankPerson();
      window.modal.open('work-folder-person');
    },

    openEditPerson(person) {
      this.currentPerson = person;
      this.personModel = {
        name: person.name || '',
        email: person.email || '',
        phone: person.phone || '',
        role: person.role || '',
        notes: person.notes || '',
        is_primary: Boolean(person.is_primary),
      };
      window.modal.open('work-folder-person');
    },

    savePerson() {
      if (this.isProcessing || !this.clientCompanyId()) {
        return;
      }

      const base = `/work-folders/${this.clientCompanyId()}/contacts`;
      const request = this.currentPerson
        ? api.post(`${base}/${this.currentPerson.id}`, this.payload(this.personModel))
        : api.post(base, this.payload(this.personModel));

      this.isProcessing = true;
      request
        .then((response) => {
          if (this.currentPerson) {
            this.people = this.people.map((person) => person.id === response.data.id ? response.data : person);
          } else {
            this.people.unshift(response.data);
          }
          this.currentPerson = null;
          this.personModel = blankPerson();
          window.modal.close('work-folder-person');
          toast.success(__('Contact client sauvegardé.'));
        })
        .finally(() => {
          this.isProcessing = false;
        });
    },

    deleteResource(collection, resource) {
      this.deletingId = resource.id;
      api.delete(this.endpoint(collection, resource.id))
        .then(() => {
          this[collection] = this[collection].filter((item) => item.id !== resource.id);
          toast.show(__('Élément supprimé.'), 'ti ti-trash');
        })
        .finally(() => {
          this.deletingId = null;
        });
    },

    payload(model) {
      return Object.entries(model).reduce((payload, [key, value]) => {
        if (value === '' || value === null || value === undefined) {
          return payload;
        }
        payload[key] = value;
        return payload;
      }, {});
    },

    dateInput(value) {
      if (!value) {
        return '';
      }
      return String(value);
    },

    normalizeWebsite(value) {
      const url = String(value || '').trim();
      if (!url) {
        return '#';
      }

      return /^https?:\/\//i.test(url) ? url : `https://${url}`;
    },

    formatDate(value) {
      if (!value) {
        return __('Aucune date');
      }
      return new Intl.DateTimeFormat(
        document.documentElement.lang || undefined,
        { dateStyle: 'medium' }
      ).format(new Date(value * 1000));
    },

    formatDateTime(value) {
      if (!value) {
        return __('Aucune date');
      }
      return new Intl.DateTimeFormat(
        document.documentElement.lang || undefined,
        { dateStyle: 'medium', timeStyle: 'short' }
      ).format(new Date(value * 1000));
    },

    visualStudioProjectHref(project) {
      return `/app/visual-studio?project=${encodeURIComponent(project.id)}`;
    },

    visualStudioProjectStats(project) {
      const flow = project?.flow || {};
      const nodes = Array.isArray(flow.nodes) ? flow.nodes.length : 0;
      const edges = Array.isArray(flow.edges) ? flow.edges.length : 0;
      return `${nodes} noeuds / ${edges} liens`;
    },

    visualStudioProjectDate(project) {
      return this.formatDateTime(project?.updated_at || project?.created_at || null);
    },

    taskStatusLabel(task) {
      return {
        todo: __('À faire'),
        in_progress: __('En cours'),
        waiting: __('En attente'),
        done: __('Terminée'),
        cancelled: __('Annulée'),
      }[task?.status] || task?.status_label || task?.status || __('À faire');
    },

    taskPriorityLabel(task) {
      return {
        low: __('Basse'),
        normal: __('Normale'),
        high: __('Haute'),
        urgent: __('Urgente'),
      }[task?.priority] || task?.priority_label || task?.priority || __('Normale');
    },

    taskPriorityClass(task) {
      return {
        low: 'text-content-dimmed',
        normal: 'text-content-dimmed',
        high: 'text-warning',
        urgent: 'text-failure',
      }[task?.priority] || 'text-content-dimmed';
    },

    taskPriorityIcon(task) {
      return {
        low: 'ti-arrow-down',
        normal: 'ti-flag-3',
        high: 'ti-arrow-up',
        urgent: 'ti-alert-triangle',
      }[task?.priority] || 'ti-flag-3';
    },

    linkResourceTitle(resource) {
      if (!resource) {
        return '';
      }

      return resource.title
        || resource.name
        || resource.file?.name
        || resource.url
        || resource.id;
    },

    linkResourceDescription(resource) {
      if (!resource) {
        return '';
      }

      if (resource.object === 'assistant') {
        return resource.description || resource.expertise || resource.model || resource.id;
      }

      if (resource.object === 'conversation') {
        return this.formatDateTime(resource.updated_at || resource.created_at);
      }

      if (resource.object === 'file_unit') {
        return resource.file?.name || resource.file?.extension || resource.id;
      }

      if (resource.object === 'link_unit') {
        return resource.url || resource.id;
      }

      return resource.object || resource.id;
    },

    linkResourceIcon(resource) {
      if (resource?.object === 'file_unit') {
        return 'ti ti-file-description';
      }

      if (resource?.object === 'link_unit') {
        return 'ti ti-link';
      }

      return this.linkIcon(this.linkModel.type);
    },

    linkCategoryDefinitions() {
      return [
        {
          id: 'conversations',
          label: __('Conversations'),
          description: __('Conversations de chat liées au dossier.'),
          icon: 'ti ti-message-circle',
          iconKey: 'chat',
          color: 'bg-linear-to-br from-[#00A6FB] to-[#006ABF]',
        },
        {
          id: 'documents',
          label: __('Documents'),
          description: __('Documents liés au dossier.'),
          icon: 'ti ti-writing',
          iconKey: 'writer',
          color: 'bg-linear-to-br from-[#FCBF49] to-[#F77F00]',
        },
        {
          id: 'images',
          label: __('Images'),
          description: __('Images liées au dossier.'),
          icon: 'ti ti-photo',
          iconKey: 'imagine',
          color: 'bg-linear-to-br from-[#E6C0FE] to-[#984CF8]',
        },
        {
          id: 'videos',
          label: __('Vidéos'),
          description: __('Vidéos liées au dossier.'),
          icon: 'ti ti-player-play',
          iconKey: 'video',
          color: 'bg-linear-to-br from-[#FF188F] to-[#F38383]',
        },
        {
          id: 'transcriptions',
          label: __('Réunions'),
          description: __('Transcriptions, synthèses et comptes rendus liés au dossier.'),
          icon: 'ti ti-headphones',
          iconKey: 'transcriber',
          color: 'bg-linear-to-br from-[#30C862] to-[#00A6FB]',
        },
        {
          id: 'speeches',
          label: __('Voix off'),
          description: __('Voix générées liées au dossier.'),
          icon: 'ti ti-microphone',
          iconKey: 'voiceover',
          color: 'bg-linear-to-br from-[#BCE143] to-[#30C862]',
        },
        {
          id: 'isolated_voices',
          label: __('Voix isolées'),
          description: __('Voix nettoyées liées au dossier.'),
          icon: 'ti ti-wave-sine',
          iconKey: 'voice-isolator',
          color: 'bg-linear-to-br from-[#6283FB] to-[#C883F3]',
        },
        {
          id: 'classifications',
          label: __('Classifications'),
          description: __('Rapports de classification liés au dossier.'),
          icon: 'ti ti-list-details',
          iconKey: 'classifier',
          color: 'bg-linear-to-br from-[#E562FB] to-[#F8C06D]',
        },
        {
          id: 'compositions',
          label: __('Musiques'),
          description: __('Musiques, effets sonores et pistes liés au dossier.'),
          icon: 'ti ti-music',
          iconKey: 'composer',
          color: 'bg-linear-to-br from-[#600989] to-[#CF83F3]',
        },
        {
          id: 'sources',
          label: __('Sources'),
          description: __('Sources et liens de référence.'),
          icon: 'ti ti-database',
          color: 'bg-linear-to-br from-[#64748B] to-[#111827]',
        },
        {
          id: 'assistants',
          label: __('Assistants'),
          description: __('Assistants liés au dossier.'),
          icon: 'ti ti-robot',
          color: 'bg-linear-to-br from-[#14B8A6] to-[#0F766E]',
        },
        {
          id: 'files',
          label: __('Fichiers'),
          description: __('Fichiers attachés au dossier.'),
          icon: 'ti ti-file',
          color: 'bg-linear-to-br from-[#94A3B8] to-[#475569]',
        },
        {
          id: 'library',
          label: __('Bibliothèque'),
          description: __('Autres éléments de bibliothèque.'),
          icon: 'ti ti-files',
          color: 'bg-linear-to-br from-[#A78BFA] to-[#6D28D9]',
        },
      ];
    },

    linkCategoryId(link) {
      const object = link?.metadata?.resource_object || link?.resolved_object || '';

      if (link?.type === 'conversation' || object === 'conversation') {
        return 'conversations';
      }

      if (link?.type === 'assistant' || object === 'assistant') {
        return 'assistants';
      }

      if (link?.type === 'source' || object === 'link_unit') {
        return 'sources';
      }

      if (link?.type === 'file' || object === 'file_unit') {
        return 'files';
      }

      return {
        document: 'documents',
        code_document: 'documents',
        image: 'images',
        video: 'videos',
        transcription: 'transcriptions',
        speech: 'speeches',
        isolated_voice: 'isolated_voices',
        classification: 'classifications',
        composition: 'compositions',
      }[object] || (link?.type === 'library_item' ? 'documents' : 'library');
    },

    linkCategories() {
      return this.linkCategoryDefinitions()
        .map((category) => ({
          ...category,
          count: this.links.filter((link) => this.linkCategoryId(link) === category.id).length,
        }))
        .filter((category) => category.count > 0);
    },

    linkCategoryLinks(categoryId = null) {
      const id = categoryId || this.currentLinkCategoryId;
      return this.links.filter((link) => this.linkCategoryId(link) === id);
    },

    openLinkCategory(category) {
      this.currentLinkCategoryId = category?.id || category;
      window.modal.open('work-folder-link-category');
    },

    currentLinkCategory() {
      return this.linkCategoryDefinitions()
        .find((category) => category.id === this.currentLinkCategoryId) || null;
    },

    linkCategoryCountLabel(count) {
      return count === 1 ? __('1 objet') : `${count} ${__('objets')}`;
    },

    linkResourceMetadata(resource, type = null) {
      if (!resource) {
        return null;
      }

      return {
        resource_object: resource.object || null,
        resource_href: this.linkResourceHref(resource, type || this.linkModel.type),
        source_url: resource.url || null,
      };
    },

    linkResourceHref(resource, type = null) {
      const resourceType = type || this.linkModel.type;
      const object = resource?.object || '';
      const id = resource?.id || '';

      if (!id) {
        return '';
      }

      if (resourceType === 'source' && resource?.url) {
        return resource.url;
      }

      if (resourceType === 'conversation' || object === 'conversation') {
        return `/app/chat/${id}`;
      }

      if (resourceType === 'assistant' || object === 'assistant') {
        return `/app/assistants/${id}`;
      }

      if (resourceType === 'source' || object === 'link_unit') {
        return '/app/sources?type=link';
      }

      if (resourceType === 'file' || object === 'file_unit') {
        return '/app/sources?type=file';
      }

      return {
        document: `/app/editor/${id}`,
        code_document: `/app/coder/${id}`,
        image: `/app/imagine/${id}`,
        video: `/app/video/${id}`,
        transcription: `/app/transcriber/${id}`,
        conversation: `/app/chat/${id}`,
      }[object] || `/app/library`;
    },

    linkHref(link) {
      if (link?.href) {
        return link.href;
      }

      if (link?.metadata?.resource_href) {
        return link.metadata.resource_href;
      }

      const sourceQuery = link?.type === 'file'
        ? '?type=file'
        : '?type=link';

      return {
        conversation: `/app/chat/${link.resource_id}`,
        assistant: `/app/assistants/${link.resource_id}`,
        source: `/app/sources${sourceQuery}`,
        file: `/app/sources${sourceQuery}`,
        library_item: '/app/library',
      }[link?.type] || '#';
    },

    isLinkOpenable(link) {
      const href = this.linkHref(link);
      return Boolean(href && href !== '#');
    },

    linkItemIcon(link) {
      const object = link?.metadata?.resource_object || link?.resolved_object || '';

      return {
        document: 'ti ti-writing',
        code_document: 'ti ti-code',
        image: 'ti ti-photo',
        video: 'ti ti-player-play',
        transcription: 'ti ti-headphones',
        conversation: 'ti ti-message-circle',
        link_unit: 'ti ti-link',
        file_unit: 'ti ti-file-description',
      }[object] || this.linkIcon(link?.type);
    },

    memoryItemTypeLabel(item) {
      return {
        note: __('Note'),
        task: __('Élément legacy'),
        artifact: __('Production IA'),
      }[item?.type] || item?.type_label || item?.type || __('Élément');
    },

    memoryItemDate(item) {
      const date = item?.updated_at || item?.created_at || null;
      return date ? this.formatDate(date) : '';
    },

    memoryItemPlainText(item) {
      return this.memoryItemReadableBody(item)
        .replace(/```[\s\S]*?```/g, ' ')
        .replace(/`([^`]+)`/g, '$1')
        .replace(/^#{1,6}\s+/gm, '')
        .replace(/^\s*[-*+]\s+/gm, '')
        .replace(/^\s*\d+\.\s+/gm, '')
        .replace(/[*_~>#\[\]()]/g, '')
        .replace(/\s+/g, ' ')
        .trim();
    },

    memoryItemReadableBody(item) {
      let text = String(typeof item === 'string' ? item : item?.body || '').trim();

      if (!text) {
        return '';
      }

      text = text
        .replace(/\r\n?/g, '\n')
        .replace(/^[ \t]*```[a-z0-9_-]*[ \t]*$/gmi, '')
        .replace(/^[ \t]*#{1,6}[ \t]*(.+?)[ \t]*#*[ \t]*$/gmu, '$1')
        .replace(/^[ \t]{0,3}>[ \t]?/gm, '')
        .replace(/^[ \t]*[-*+][ \t]+/gm, '- ')
        .replace(/^[ \t]*(\d+)[.)][ \t]+/gm, '$1. ')
        .replace(/!\[([^\]]*)\]\(([^)]+)\)/gu, '$1 ($2)')
        .replace(/\[([^\]]+)\]\(([^)]+)\)/gu, '$1 ($2)')
        .replace(/\*\*([^*\n]+)\*\*/gu, '$1')
        .replace(/__([^_\n]+)__/gu, '$1')
        .replace(/\*([^*\n]+)\*/gu, '$1')
        .replace(/_([^_\n]+)_/gu, '$1')
        .replace(/~~([^~\n]+)~~/gu, '$1')
        .replace(/`([^`\n]+)`/gu, '$1')
        .replace(/^[ \t]*[-*_]{3,}[ \t]*$/gm, '')
        .replace(/[ \t]+\n/g, '\n')
        .replace(/\n{3,}/g, '\n\n')
        .trim();

      const element = document.createElement('textarea');
      element.innerHTML = text;

      return element.value;
    },

    memoryItemExcerpt(item) {
      const text = this.memoryItemPlainText(item);

      if (!text) {
        return __('Aucun contenu.');
      }

      return text.length > 180 ? `${text.slice(0, 177)}...` : text;
    },

    memoryItemModalTitle() {
      if (this.currentItem) {
        return __('Modifier l’élément');
      }

      return this.itemModel.type === 'artifact'
        ? __('Ajouter une production IA')
        : __('Ajouter une note');
    },

    itemIcon(type) {
      return {
        note: 'ti ti-note',
        task: 'ti ti-checkbox',
        artifact: 'ti ti-sparkles',
      }[type] || 'ti ti-notes';
    },

    linkIcon(type) {
      return {
        library_item: 'ti ti-files',
        conversation: 'ti ti-messages',
        source: 'ti ti-database',
        assistant: 'ti ti-robot',
        file: 'ti ti-file',
      }[type] || 'ti ti-link';
    },
  }));
}
