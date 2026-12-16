'use strict';

import Alpine from 'alpinejs';
import api from './api';
import helper from '../redirect';
import { recentProjects } from './palette.js';

export function dashboardView() {
    Alpine.data('quickAccess', () => ({
        processing: false,
        showResults: false,
        results: [],
        prompt: '',

        init() {
            this.bindKeyboardShortcuts();
        },

        bindKeyboardShortcuts() {
            // ⌘K opens the palette on every page, the home's included (lot 7 of « Projets »).

            // Escape stays a plain listener: it is shared with the modal and
            // preview controllers and deliberately sits outside the registry,
            // where it could otherwise be switched off.
            window.addEventListener('keydown', (e) => {
                if (e.key === 'Escape') {
                    this.$refs.input.blur();
                    this.showResults = false;
                }
            });
        },

        enter(e) {
            if (e.key === 'Enter' && !e.shiftKey && !this.processing && this.prompt && this.prompt.trim() !== '') {
                e.preventDefault();
                this.processing = true;
                this.$refs.form.submit();
            }
        },
    }));

    Alpine.data('dashboard', () => ({
        usageDataset: [],
        recentFolders: [],
        recentFoldersLoading: true,

        init() {
            this.checkPendingRedirection();
            this.getUsageDataset();
            this.getRecentFolders();
        },

        checkPendingRedirection() {
            let path = helper.getRedirectPath();
            if (path) {
                // Remove the redirect path from local storage
                helper.clearRedirectPath();

                // Redirect the user to the path
                window.location.href = path;
            }
        },

        getUsageDataset() {
            api.get('/workspaces/' + this.$store.workspace.id + '/datasets/usage', {
                limit: 30
            })
                .then(response => response.json())
                .then(list => {
                    this.usageDataset = list;
                });
        },

        // « Projets récents » (sections/dashboard/work-folders.twig, lot 7 of « Projets »): the projects one worked
        // on last, « Personnel » apart.
        getRecentFolders() {
            api.get('/work-folders', { root: 1, type: 'project', limit: 8, sort: 'recent:desc' }, { errorHandler: false })
                .then(response => this.recentFolders = recentProjects(response.data.data, this.$store.user?.id).slice(0, 6))
                .catch(() => this.recentFolders = [])
                .finally(() => this.recentFoldersLoading = false);
        }
    }));
}
