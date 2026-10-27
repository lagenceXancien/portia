'use strict';

import api from './api';
import { __ } from '../base/translate.js';

/**
 * AX Brain › Associate the folder tree (AX Brain and SharePoint, lot 3).
 * The owner picks a followed library, says what each level is, makes
 * exceptions folder by folder, previews, then has the folders created and
 * bound. Each run reads the library again on the server: what SharePoint
 * gained since shows up as folders to create.
 */
export function axBrainTree(flags = {}, driveId = null) {
    return {
        platform: Boolean(flags.platform),
        driveId,
        overview: null,
        loading: true,
        tree: null,
        loadingTree: false,
        treeError: null,
        treeErrorCode: null,
        depth: 3,
        levels: ['team', 'client', 'project'],
        overrides: {},
        preview: null,
        busy: false,

        workspaceId() {
            return this.$store.workspace.id;
        },

        /** The libraries the owner can read: those of the sites Microsoft has confirmed. */
        get libraries() {
            const sites = this.overview?.sites || [];
            return sites
                .filter(site => site.state === 'ready' || site.state === 'read_only')
                .flatMap(site => site.libraries.map(library => ({ id: library.id, name: library.name, site: site.label })));
        },

        /** The tree as rows, parents first, each with its level. */
        get rows() {
            const rows = [];
            const walk = (folders, level, ignoredAbove) => {
                for (const folder of folders) {
                    const ignored = ignoredAbove || this.overrides[folder.id] === 'ignore';
                    rows.push({ id: folder.id, name: folder.name, path: folder.path, level, ignored });
                    walk(folder.children || [], level + 1, ignored);
                }
            };
            walk(this.tree?.folders || [], 1, false);
            return rows;
        },

        async load() {
            if (!this.platform) {
                this.loading = false;
                return;
            }
            try {
                const response = await api.get(`/workspaces/${this.workspaceId()}/microsoft/ax-brain`, {}, { errorHandler: false });
                this.overview = response.data;
            } catch (_) {
                this.overview = { sites: [] };
            } finally {
                this.loading = false;
            }
            if (this.driveId && !this.libraries.some(library => library.id === this.driveId)) {
                this.driveId = null;
            }
            if (this.driveId) {
                await this.loadTree();
            }
        },

        chooseLibrary(id) {
            if (this.driveId === id) return;
            this.driveId = id;
            this.overrides = {};
            this.preview = null;
            const url = new URL(window.location.href);
            url.searchParams.set('drive', id);
            window.history.replaceState({}, '', url);
            this.loadTree();
        },

        async loadTree() {
            if (!this.driveId) return;
            this.loadingTree = true;
            this.tree = null;
            this.treeError = null;
            this.treeErrorCode = null;
            this.preview = null;
            try {
                const response = await api.get(`/workspaces/${this.workspaceId()}/microsoft/drives/${this.driveId}/tree`, { depth: this.depth }, { errorHandler: false });
                this.tree = response.data;
            } catch (error) {
                this.treeErrorCode = error?.response?.data?.code || null;
                this.treeError = this.refusal(error);
            } finally {
                this.loadingTree = false;
            }
        },

        levelLabel(index) {
            if (index === this.levels.length - 1) return __('Level %s and below', index + 1);
            return __('Level %s', index + 1);
        },

        effectiveType(row) {
            const override = this.overrides[row.id];
            if (override && override !== 'ignore') return override;
            return this.levels[Math.min(row.level, this.levels.length) - 1];
        },

        setOverride(row, value) {
            if (value === '') {
                delete this.overrides[row.id];
            } else {
                this.overrides[row.id] = value;
            }
            this.preview = null;
        },

        typeLabel(type) {
            return { team: __('Team'), client: __('Client'), project: __('Project') }[type] || type;
        },

        choice() {
            return { levels: this.levels, overrides: this.overrides, depth: this.depth };
        },

        async runPreview() {
            this.busy = true;
            try {
                const response = await api.post(`/workspaces/${this.workspaceId()}/microsoft/drives/${this.driveId}/tree/preview`, this.choice(), { errorHandler: false });
                this.preview = response.data;
            } catch (error) {
                window.toast?.error(this.refusal(error));
            } finally {
                this.busy = false;
            }
        },

        async apply() {
            this.busy = true;
            try {
                const response = await api.post(
                    `/workspaces/${this.workspaceId()}/microsoft/drives/${this.driveId}/tree/apply`,
                    { ...this.choice(), confirmation: 'CREATE_AND_BIND' },
                    { errorHandler: false },
                );
                this.preview = response.data;
                window.modal?.close();
                window.toast?.success(__('The folders are created and bound to SharePoint.'));
            } catch (error) {
                window.toast?.error(this.refusal(error));
            } finally {
                this.busy = false;
            }
        },

        /** How many folders the run creates or would create, and binds. */
        toDo() {
            const folders = this.preview?.folders || {};
            const bindings = this.preview?.bindings || {};
            return (folders['to create'] || 0) + (bindings['to bind'] || 0);
        },

        summary() {
            if (!this.preview) return '';
            const folders = this.preview.folders || {};
            const bindings = this.preview.bindings || {};
            if (this.preview.mode === 'apply') {
                return __('%s folder(s) created, %s already there, %s bound, %s already bound.', folders.created || 0, folders.exists || 0, bindings.bound || 0, bindings['already bound'] || 0);
            }
            return __('%s folder(s) to create, %s already there, %s to bind, %s already bound.', folders['to create'] || 0, folders.exists || 0, bindings['to bind'] || 0, bindings['already bound'] || 0);
        },

        folderLabel(line) {
            return {
                exists: __('Exists'),
                'to create': __('To create'),
                created: __('Created'),
                error: __('Problem'),
            }[line.folder] || line.folder;
        },

        folderClass(line) {
            return { exists: '', 'to create': 'badge-info', created: 'badge-success', error: 'badge-failure' }[line.folder] || '';
        },

        bindingLabel(line) {
            return {
                'already bound': __('Already bound'),
                'to bind': __('To bind'),
                bound: __('Bound'),
                blocked: __('Blocked'),
                error: __('Problem'),
                '-': '',
            }[line.binding] ?? line.binding;
        },

        bindingClass(line) {
            return { 'already bound': '', 'to bind': 'badge-info', bound: 'badge-success', blocked: 'badge-alert', error: 'badge-failure' }[line.binding] || '';
        },

        refusal(error) {
            const code = error?.response?.data?.code;
            if (code === 'DELEGATED_IDENTITY_REQUIRED') return __('Link your Microsoft account in this workspace before reading the library.');
            if (code === 'SITE_UNAVAILABLE') return __('This SharePoint site is not active in the workspace.');
            if (code === 'TREE_CHOICE_INVALID') return __('Check the rules: each level is a team, a client or a project.');
            return error?.response?.data?.message || __('The library can’t be read right now.');
        },
    };
}
