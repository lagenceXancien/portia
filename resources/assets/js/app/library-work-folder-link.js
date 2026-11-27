'use strict';

import api from './api';
import { toast } from '../base/toast';
import { __ } from '../base/translate';
import { accessSummary } from './access-summary.js';
import { folderTreeRows, recentPlaces, rememberPlace } from './folder-tree.js';

/**
 * « Ranger dans un projet » (lot 2 of « Projets », 18/11; « Lier à un dossier » before): a Library item or a
 * conversation goes in a project. It is moved there (the folder that rights and credits read), its link follows
 * it, and who gains or loses access is said before. The one implementation, spread into the Library list
 * (list.js), the media Studios and the transcriber; the window is snippets/library/work-folder-link-modal.twig.
 */
export function libraryWorkFolderLinkBindings() {
    return {
        currentResource: null,
        // Filed with it (a chat message's creations, « Ranger ailleurs »).
        otherResources: [],
        workFoldersForLink: [],
        workFolderEntriesForLink: [],
        workFolderLinkOpen: {},
        workFoldersForLinkLoaded: false,
        isLoadingWorkFoldersForLink: false,
        isLinkingWorkFolder: false,
        libraryWorkFolderLink: {
            folder: null,
            query: '',
            preview: null,
            previewing: false,
        },

        resourceTitle(resource) {
            return resource?.title
                || resource?.params?.prompt
                || resource?.content?.title
                || __('Untitled resource');
        },

        filteredWorkFoldersForLink() {
            const query = (this.libraryWorkFolderLink.query || '').trim().toLocaleLowerCase();

            return query
                ? this.workFoldersForLink.filter((folder) => `${folder.name} ${folder.path}`.toLocaleLowerCase().includes(query))
                : this.workFoldersForLink;
        },

        openWorkFolderLinkModal(resource, others = []) {
            if (!resource?.id) {
                return;
            }

            this.currentResource = resource;
            this.otherResources = others.filter((other) => other?.id && other.id !== resource.id);
            this.libraryWorkFolderLink = { folder: null, query: '', preview: null, previewing: false };
            this.fetchWorkFoldersForLink();
            window.modal.open('library-work-folder-link-modal');
        },

        // Every project and folder with its path; a team holds no item.
        fetchWorkFoldersForLink() {
            if (this.workFoldersForLinkLoaded || this.isLoadingWorkFoldersForLink) {
                return;
            }

            this.isLoadingWorkFoldersForLink = true;

            api.get('/work-folders/paths')
                .then((response) => {
                    this.workFolderEntriesForLink = response.data.data || [];
                    this.workFoldersForLink = this.workFolderEntriesForLink.filter((folder) => folder.type !== 'team');
                    this.workFoldersForLinkLoaded = true;
                })
                .finally(() => {
                    this.isLoadingWorkFoldersForLink = false;
                });
        },

        async chooseFolderForLink(folder) {
            const resource = this.currentResource;
            if (!resource?.id || this.isLinkingWorkFolder) {
                return;
            }

            this.libraryWorkFolderLink = { ...this.libraryWorkFolderLink, folder, preview: null, previewing: true };
            try {
                const preview = (await api.post(`/access/library_item/${resource.id}/move-preview`, { folder_id: folder.id }, { errorHandler: false })).data;
                if (this.libraryWorkFolderLink.folder?.id === folder.id) {
                    this.libraryWorkFolderLink.preview = preview;
                }
            } catch {
                this.libraryWorkFolderLink.folder = null;
                toast.error(__('This item can’t go in this project.'));
            } finally {
                this.libraryWorkFolderLink.previewing = false;
            }
        },

        /** The one picker's tree (mockup « Ranger dans… »). */
        workFolderLinkRows() {
            const me = window.Alpine?.store('user')?.id || '';
            return folderTreeRows(this.workFolderEntriesForLink, { me, query: this.libraryWorkFolderLink.query, open: this.workFolderLinkOpen, recent: recentPlaces() });
        },

        toggleWorkFolderLinkRow(row) {
            this.workFolderLinkOpen = { ...this.workFolderLinkOpen, [row.id]: !this.workFolderLinkOpen[row.id] };
        },

        chooseWorkFolderLinkRow(row) {
            return this.chooseFolderForLink(row.folder);
        },

        workFolderLinkHere() {
            return false;
        },

        workFolderLinkSummary() {
            const preview = this.libraryWorkFolderLink.preview;
            if (!preview) {
                return '';
            }

            return preview.from_folder_id === preview.to_folder_id
                ? __('It is already in this project.')
                : accessSummary(preview);
        },

        async linkCurrentResourceToWorkFolder() {
            const { folder, preview } = this.libraryWorkFolderLink;
            if (this.isLinkingWorkFolder || !this.currentResource?.id || !folder || !preview) {
                return;
            }

            if (preview.from_folder_id === preview.to_folder_id) {
                window.modal.close('library-work-folder-link-modal');
                return;
            }

            this.isLinkingWorkFolder = true;
            try {
                await api.post(`/access/library_item/${this.currentResource.id}/move`, {
                    folder_id: folder.id,
                    fingerprint: preview.fingerprint,
                }, { errorHandler: false });
                // The others go with it, each after its own preview.
                for (const other of this.otherResources) {
                    const its = (await api.post(`/access/library_item/${other.id}/move-preview`, { folder_id: folder.id }, { errorHandler: false })).data;
                    if (its.from_folder_id !== its.to_folder_id) {
                        await api.post(`/access/library_item/${other.id}/move`, { folder_id: folder.id, fingerprint: its.fingerprint }, { errorHandler: false });
                    }
                }
                this.otherResources = [];
                window.modal.close('library-work-folder-link-modal');
                toast.success(__('Filed in « :name ».').replace(':name', folder.name));
                rememberPlace(folder.id);
                this.currentResource = null;
            } catch {
                // Access changed since it was shown: choose the project again to see it as it is now.
                this.libraryWorkFolderLink.preview = null;
                this.libraryWorkFolderLink.folder = null;
                toast.error(__('Access changed in the meantime, or the move was refused. Try again.'));
            } finally {
                this.isLinkingWorkFolder = false;
            }
        },
    };
}
