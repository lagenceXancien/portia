'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { getCategoryList, getPlanList } from './helpers';
import { toast } from '../base/toast';
import { __ } from '../base/translate';
import { getBillingCycleLabel } from '../helpers';
import { pins } from '../base/pin';
import { cleanModelKeyLabel } from './model-workflows';
export function listView() {
    Alpine.data('lc', (filters = [], sort = []) => ({
        filters: filters,
        sort: sort,

        orderby: null,
        dir: null,

        params: {
            query: null,
            sort: null
        },

        // total: null,

        init() {
            this.filters.forEach(filter => this.params[filter.model] = null);
            this.getCategories();
            this.getPlans();

            let sortparams = ['orderby', 'dir'];
            sortparams.forEach(param => {
                this.$watch(param, () => {
                    this.params.sort = null;
                    if (this.orderby) {
                        this.params.sort = this.orderby;

                        if (this.dir) {
                            this.params.sort += `:${this.dir}`;
                        }
                    }
                })
            });

            this.$watch('params', (params) => {
                this.$dispatch('lc.filtered', params)
                this.updateUrl();
            });

            this.parseUrl();

            window.addEventListener('lc.reset', () => this.resetFilters());
        },

        resetFilters() {
            for (const key in this.params) {
                if (key != 'sort') {
                    this.params[key] = null;
                }
            }
        },

        getCategories() {
            let filter = this.filters.find(filter => filter.model == 'category');

            if (!filter) {
                return;
            }

            getCategoryList()
                .then(categories => {
                    categories.forEach(category => {
                        filter.options.push({
                            value: category.id,
                            label: category.title
                        });

                        this.parseUrl();
                    });
                });
        },

        getPlans() {
            let filter = this.filters.find(filter => filter.model == 'plan');
            if (!filter) {
                return;
            }

            let cycles = filter.billing_cycle || [];

            getPlanList()
                .then(plans => {
                    plans.forEach(plan => {
                        if (cycles.length == 0 || cycles.includes(plan.billing_cycle)) {
                            filter.options.push({
                                value: plan.id,
                                label: plan.title + ' / ' + getBillingCycleLabel(plan.billing_cycle)
                            });
                        }
                    });

                    this.parseUrl();
                });
        },

        parseUrl() {
            let url = new URL(window.location.href);
            let params = new URLSearchParams(url.search.slice(1));

            for (const key in this.params) {
                if (!params.has(key)) {
                    continue;
                }

                if (key == 'query') {
                    this.params.query = params.get(key);
                    continue;
                }

                let filter = this.filters.find(f => f.model == key);

                if (!filter) {
                    continue;
                }

                let option = filter.options?.find(o => o.value == params.get(key));

                if (!option && !filter.hidden) {
                    continue;
                }

                this.params[key] = params.get(key);
            }

            if (this.params.sort) {
                let sort = this.params.sort.split(':');
                this.orderby = sort[0];
                this.dir = sort[1] || 'asc';
            }
        },

        updateUrl() {
            let url = new URL(window.location.href);
            let params = new URLSearchParams(url.search.slice(1));

            for (const key in this.params) {
                if (this.params[key]) {
                    params.set(key, this.params[key]);
                } else {
                    params.delete(key);
                }
            }

            window.history.pushState({}, '', `${url.origin}${url.pathname}?${params}`);
        }
    }));

    Alpine.data('list', (basePath, strings = [], limit = 25, count = true, namespace = null) => ({
        state: 'initial',

        params: {},
        total: null,
        all: null,
        cursor: null,
        resources: [],
        isLoading: false,
        hasMore: true,
        isFiltered: false,
        currentResource: null,
        isDeleting: false,
        transcriptionActionResourceId: null,
        transcriptionAction: null,
        workFoldersForLink: [],
        workFoldersForLinkLoaded: false,
        isLoadingWorkFoldersForLink: false,
        isLinkingWorkFolder: false,
        libraryWorkFolderLink: {
            folder_id: '',
            title: '',
        },

        init() {
            this.loadMore();

            if (count) {
                this.getTotalCount();
            }

            let timer = null;
            timer = setTimeout(() => this.retrieveResources(), 200);

            window.addEventListener('lc.filtered', (e) => {
                clearTimeout(timer);
                timer = setTimeout(() => {
                    this.params = e.detail;
                    this.retrieveResources(true);
                }, 200);
            });

            window.addEventListener('source-added', (e) => {
                this.resources.unshift(e.detail);
            });
        },

        isConversationList() {
            return namespace === 'conversation' || basePath === '/library/conversations';
        },

        hydrateResource(item) {
            if (this.isConversationList()) {
                item.is_pinned = Boolean(item.is_pinned);
                item.pinned = item.is_pinned;
                item.pinned_at = item.pinned_at || null;
                return item;
            }

            item.pinned = pins.isPinned(item.id, namespace);
            return item;
        },

        publicModelName(value = '') {
            return cleanModelKeyLabel(value);
        },

        compareConversationResources(a, b) {
            const pinnedDelta = Number(Boolean(b?.is_pinned)) - Number(Boolean(a?.is_pinned));
            if (pinnedDelta !== 0) {
                return pinnedDelta;
            }

            const pinnedAtDelta = (b?.pinned_at || 0) - (a?.pinned_at || 0);
            if (pinnedAtDelta !== 0) {
                return pinnedAtDelta;
            }

            const activityDelta = (b?.updated_at || b?.created_at || 0) - (a?.updated_at || a?.created_at || 0);
            if (activityDelta !== 0) {
                return activityDelta;
            }

            return String(b?.id || '').localeCompare(String(a?.id || ''));
        },

        applyQueryParams(params) {
            // Append the current query to the params (get from the URL)
            let url = new URL(window.location.href);
            let searchParams = new URLSearchParams(url.search.slice(1));

            // Append all the query params to the params object
            searchParams.forEach((value, key) => {
                params[key] = value;
            });
        },

        getTotalCount() {
            let params = {};
            this.applyQueryParams(params);

            api.get(`${basePath}/count`, params)
                .then(response => response.json())
                .then(response => this.total = response.count);

            // Count all resources
            if (!params.hasOwnProperty('all')) {
                params.all = true;
                api.get(`${basePath}/count`, params)
                    .then(response => response.json())
                    .then(response => this.all = response.count);
            }
        },

        retrieveResources(reset = false) {
            this.isLoading = true;
            let params = {
                limit: limit
            };
            let isFiltered = false;

            if (!reset) {
                this.applyQueryParams(params);
            }

            for (const key in this.params) {
                if (this.params[key]) {
                    if (key != 'sort') {
                        isFiltered = true;
                    }

                    params[key] = this.params[key];
                }
            }

            this.isFiltered = isFiltered;

            if (!reset && this.cursor) {
                params.starting_after = this.cursor;
            }

            api.get(basePath, params)
                .then(response => response.json())
                .then(list => {
                    this.state = 'loaded';

                    let data = list.data.map(item => this.hydrateResource(item));
                    const nextCursor = data.length > 0
                        ? data[data.length - 1].id
                        : null;

                    this.resources = reset
                        ? data
                        : this.resources.concat(data);

                    this.sortResources();

                    if (nextCursor) {
                        this.cursor = nextCursor;
                    } else {
                        this.state = 'empty';
                    }

                    this.isLoading = false;
                    this.hasMore = data.length >= limit;
                });
        },

        loadMore() {
            const el = document.getElementById('content');

            el.addEventListener('scroll', () => {
                if (
                    this.hasMore
                    && !this.isLoading
                    && (el.clientHeight + el.scrollTop + 500) >= el.scrollHeight
                ) {
                    this.retrieveResources();
                }
            });
        },

        toggleStatus(resource) {
            resource.status = resource.status == 1 ? 0 : 1;

            api.post(`${basePath}/${resource.id}`, {
                status: resource.status
            });
        },

        deleteResource(resource) {
            this.isDeleting = true;

            api.delete(`${basePath}/${resource.id}`)
                .then(() => {
                    this.resources.splice(this.resources.indexOf(resource), 1);
                    window.modal.close();

                    this.currentResource = null;
                    toast.show(strings.delete_success || 'Resource has been deleted successfully.', 'ti ti-trash')

                    this.isDeleting = false;
                })
                .catch(error => { this.isDeleting = false; });
        },

        resourceTitle(resource) {
            return resource?.title
                || resource?.params?.prompt
                || resource?.content?.title
                || resource?.id
                || 'Untitled resource';
        },

        linkTypeForResource() {
            return this.isConversationList() ? 'conversation' : 'library_item';
        },

        folderLabel(folder) {
            if (!folder) {
                return '';
            }

            return folder.parent
                ? `${folder.parent.name} / ${folder.name}`
                : folder.name;
        },

        filteredWorkFoldersForLink() {
            const query = (this.libraryWorkFolderLink.query || '').trim().toLowerCase();

            if (!query) {
                return this.workFoldersForLink;
            }

            return this.workFoldersForLink.filter(folder => {
                return this.folderLabel(folder).toLowerCase().includes(query)
                    || (folder.type_label || '').toLowerCase().includes(query)
                    || (folder.summary || '').toLowerCase().includes(query);
            });
        },

        openWorkFolderLinkModal(resource) {
            if (!resource?.id) {
                return;
            }

            this.currentResource = resource;
            this.libraryWorkFolderLink = {
                folder_id: '',
                title: this.resourceTitle(resource),
                query: '',
            };

            this.fetchWorkFoldersForLink();
            window.modal.open('library-work-folder-link-modal');
        },

        fetchWorkFoldersForLink() {
            if (this.workFoldersForLinkLoaded || this.isLoadingWorkFoldersForLink) {
                return;
            }

            this.isLoadingWorkFoldersForLink = true;

            api.get('/work-folders', { limit: 100, sort: 'name:asc', status: 'active' })
                .then((response) => {
                    this.workFoldersForLink = response.data.data || [];
                    this.workFoldersForLinkLoaded = true;
                })
                .finally(() => {
                    this.isLoadingWorkFoldersForLink = false;
                });
        },

        linkCurrentResourceToWorkFolder() {
            if (
                this.isLinkingWorkFolder
                || !this.currentResource?.id
                || !this.libraryWorkFolderLink.folder_id
                || !this.libraryWorkFolderLink.title
            ) {
                return;
            }

            this.isLinkingWorkFolder = true;

            api.post(`/work-folders/${this.libraryWorkFolderLink.folder_id}/links`, {
                type: this.linkTypeForResource(),
                resource_id: this.currentResource.id,
                title: this.libraryWorkFolderLink.title,
            }, { errorHandler: false })
                .then(() => {
                    window.modal.close('library-work-folder-link-modal');
                    toast.success(__('Objet lié au dossier.'));
                    this.currentResource = null;
                })
                .catch((error) => {
                    toast.error(error?.message || __('Impossible de lier cet objet au dossier.'));
                })
                .finally(() => {
                    this.isLinkingWorkFolder = false;
                });
        },

        openTranscriptionInEditor(resource) {
            if (!resource?.id) {
                return;
            }

            api.post('/editor/documents/from-transcription', {
                transcription_id: resource.id,
            }, { errorHandler: false })
                .then((response) => {
                    if (response.data?.id) {
                        window.location.href = `/app/editor/${response.data.id}`;
                        return;
                    }

                    toast.error(__('Unable to open transcription in editor.'));
                })
                .catch(() => {
                    toast.error(__('Unable to open transcription in editor.'));
                });
        },

        runTranscriptionAction(resource, action) {
            if (!resource?.id || this.transcriptionActionResourceId) {
                return;
            }

            this.transcriptionActionResourceId = resource.id;
            this.transcriptionAction = action;

            api.post(`/library/transcriptions/${resource.id}/actions`, {
                action,
            }, { errorHandler: false })
                .then((response) => {
                    if (response.data?.id) {
                        window.location.href = `/app/editor/${response.data.id}`;
                        return;
                    }

                    toast.error(__('Unable to create transcript workspace document.'));
                })
                .catch(() => {
                    toast.error(__('Unable to create transcript workspace document.'));
                })
                .finally(() => {
                    this.transcriptionActionResourceId = null;
                    this.transcriptionAction = null;
                });
        },

        getBillingCycleLabel(cycle) {
            return getBillingCycleLabel(cycle);
        },

        sortResources() {
            if (this.isConversationList()) {
                this.resources.sort((a, b) => this.compareConversationResources(a, b));
                return;
            }

            // Sort adapters by granted first, then by pinned status and order
            this.resources.sort((a, b) => {
                const grantedA = a.granted || false;
                const grantedB = b.granted || false;

                // First sort by granted status (granted models first)
                if (grantedA !== grantedB) {
                    return grantedB - grantedA; // Sort granted models first (true values come before false)
                }

                // If granted status is the same, sort by pinned status
                const pinnedA = a.pinned || false;
                const pinnedB = b.pinned || false;

                if (pinnedA !== pinnedB) {
                    return pinnedB - pinnedA; // Sort pinned models first
                }

                // If both are pinned, sort by pin order (most recently pinned first)
                if (pinnedA && pinnedB) {
                    const orderA = pins.getPinOrder(a.id, namespace);
                    const orderB = pins.getPinOrder(b.id, namespace);
                    return orderA - orderB; // Lower index (earlier pinned) comes first
                }

                return 0; // Both unpinned, maintain original order
            });
        },

        async togglePin(object) {
            if (this.isConversationList()) {
                const previous = {
                    is_pinned: Boolean(object.is_pinned),
                    pinned_at: object.pinned_at || null,
                };
                object.is_pinned = !previous.is_pinned;
                object.pinned = object.is_pinned;
                object.pinned_at = object.is_pinned
                    ? Math.floor(Date.now() / 1000)
                    : null;
                this.sortResources();

                try {
                    const response = await api.post(`/library/conversations/${object.id}`, {
                        is_pinned: object.is_pinned,
                    });
                    Object.assign(object, this.hydrateResource(response.data));
                    this.sortResources();
                } catch (error) {
                    object.is_pinned = previous.is_pinned;
                    object.pinned = previous.is_pinned;
                    object.pinned_at = previous.pinned_at;
                    this.sortResources();
                    toast.error(__('Impossible de mettre à jour l’épinglage de la conversation.'));
                    console.error(error);
                }
                return;
            }

            pins.toggle(object.id, namespace);
            object.pinned = !object.pinned;
            this.sortResources();
        },
    }));

    Alpine.data('masonry', () => ({
        set: [],
        columnCount: 2,

        init() {
            this.updateColumnCount();
            this.distributeItems();

            const resizeObserver = new ResizeObserver(entries => {
                this.updateColumnCount();
            });

            resizeObserver.observe(this.$el);

            this.$watch('resources', () => {
                this.distributeItems();
            });
        },

        updateColumnCount() {
            const container = this.$el;
            const style = window.getComputedStyle(container);
            let columns;

            // First try to get grid columns
            if (style.display === 'grid') {
                const gridColumns = style.gridTemplateColumns;
                columns = gridColumns.split(' ').length;
            }
            // If not grid, try to get CSS columns
            else {
                columns = parseInt(style.columnCount) ||
                    parseInt(style.columns) ||
                    parseInt(style.WebkitColumnCount) ||
                    parseInt(style.MozColumnCount);
            }

            // Fallback to default if we couldn't detect
            columns = columns || 2;

            if (this.columnCount !== columns) {
                this.columnCount = columns;
                this.distributeItems();
            }
        },

        distributeItems() {
            // Create column arrays with IDs regardless of resources
            const newSet = Array.from({ length: this.columnCount }, (_, index) => ({
                id: `column-${index}`,
                items: [],
                height: 0 // Track estimated height
            }));

            if (this.resources?.length) {
                this.resources.forEach((item) => {
                    // Estimate item height (fallback to 1 if missing data)
                    let aspect = 1;
                    if (item.output_file && item.output_file?.height && item.output_file?.width) {
                        aspect = item.output_file.height / item.output_file.width;
                    }

                    // Find the column with the smallest height
                    let minCol = newSet[0];
                    for (const col of newSet) {
                        if (col.height < minCol.height) minCol = col;
                    }

                    minCol.items.push(item);
                    minCol.height += aspect;
                });
            }

            // Remove the height property before setting
            this.set = newSet.map(({ id, items }) => ({ id, items }));
        }
    }));
}
