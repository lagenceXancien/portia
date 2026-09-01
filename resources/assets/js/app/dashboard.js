'use strict';

import Alpine from 'alpinejs';
import api from './api';
import helper from '../redirect';
import { __ } from '../base/translate';

export function dashboardView() {
    Alpine.data('quickAccess', () => ({
        processing: false,
        showResults: false,
        results: [],
        prompt: '',
        recentFolders: [],
        recentFoldersLoading: true,
        recentFoldersError: false,

        init() {
            this.bindKeyboardShortcuts();
            this.getRecentFolders();
        },

        bindKeyboardShortcuts() {
            window.addEventListener('keydown', (e) => {
                if (e.metaKey && e.key === 'k') {
                    e.preventDefault();
                    this.$refs.input.focus();
                } else if (e.key === 'Escape') {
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

        getRecentFolders() {
            this.recentFoldersLoading = true;
            this.recentFoldersError = false;

            api.get('/work-folders', {
                limit: 6,
                sort: 'created_at:desc',
            }, {
                errorHandler: false,
            })
                .then((response) => {
                    this.recentFolders = response.data.data || [];
                })
                .catch(() => {
                    this.recentFolders = [];
                    this.recentFoldersError = true;
                })
                .finally(() => {
                    this.recentFoldersLoading = false;
                });
        },

        folderIcon(folder) {
            return folder?.type === 'client' ? 'ti ti-building' : 'ti ti-folders';
        },
    }));

    Alpine.data('dashboard', () => ({
        documents: [],
        documentsFetched: false,
        usageDataset: [],

        init() {
            this.checkPendingRedirection();
            this.getRecentDocuments();
            this.getUsageDataset();
        },

        getRecentDocuments() {
            let params = {
                limit: 5,
                sort: 'created_at:desc'
            }

            api.get('/library/documents', params)
                .then(response => response.json())
                .then(list => {
                    this.documentsFetched = true;
                    this.documents = list.data;
                });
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

        formatDate(value, fallback = 'No date') {
            if (!value) {
                return fallback;
            }

            return new Intl.DateTimeFormat(
                document.documentElement.lang || undefined,
                { dateStyle: 'medium' }
            ).format(new Date(value * 1000));
        },

        attentionPriorityLabel(priority) {
            return {
                high: __('High'),
                medium: __('Medium'),
                low: __('Low'),
            }[priority] || __('Medium');
        },

        attentionPriorityClass(priority) {
            return {
                high: 'border-failure/30 bg-failure/10 text-failure',
                medium: 'border-warning/30 bg-warning/10 text-warning',
                low: 'border-line text-content-dimmed',
            }[priority] || 'border-line text-content-dimmed';
        },

        attentionIcon(type) {
            return {
                reminder: 'ti ti-bell',
                follow_up: 'ti ti-calendar-time',
                draft: 'ti ti-send',
                risk: 'ti ti-alert-triangle',
                opportunity: 'ti ti-target-arrow',
            }[type] || 'ti ti-activity';
        }
    }));
}
