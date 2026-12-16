'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { __ } from '../base/translate.js';
import { createIdempotencyKey } from './chat-utils.js';

/**
 * « Ranger dans SharePoint » (24/11). A Studio output, a page of the editor
 * or a film goes to a folder the person picks in a library the workspace
 * owner connected. The folders come from SharePoint, read with the
 * person's own Microsoft account: they only see what they may open. The
 * picker opens on the default folder of the item's Projet, if it has one,
 * and can remember the folder chosen. The write runs on the server; the
 * screen follows it.
 */
const PENDING = ['pending', 'authorized', 'running'];

function base() {
    return `/workspaces/${Alpine.store('workspace')?.id}/microsoft`;
}

function folderOf(item) {
    return item?.work_folder?.id || item?.meta?.work_folder_id || item?.work_folder_id || null;
}

function refusal(error) {
    const code = error?.response?.data?.code;
    return {
        DELEGATED_IDENTITY_REQUIRED: __('Link your Microsoft account in this workspace first.'),
        ITEM_HAS_NO_FILE: __('This item has no file to send yet.'),
        LIBRARY_UNAVAILABLE: __('This SharePoint library is not available for filing.'),
        SHAREPOINT_FOLDER_REFUSED: __('You cannot open this SharePoint folder.'),
        SHAREPOINT_WRITE_REFUSED: __('SharePoint refused the write. Check you may add files to this folder.'),
    }[code] || error?.response?.data?.message || __('The file can’t be sent to SharePoint right now.');
}

async function follow(operation) {
    let current = operation;
    for (let attempt = 0; attempt < 60 && PENDING.includes(current.state); attempt++) {
        await new Promise(resolve => window.setTimeout(resolve, 1000));
        const response = await api.get(`${base()}/writes/${operation.id}`, {}, { errorHandler: false });
        current = { ...current, ...response.data };
    }
    return current;
}

async function send(item, driveId, folderItemId) {
    const toast = window.toast;
    toast?.show?.(__('Sending to SharePoint…'), 'ti ti-loader-2 animate-spin');
    try {
        const response = await api.post(
            `${base()}/library/${item.id}/file`,
            { drive_id: driveId, folder_item_id: folderItemId, idempotency_key: createIdempotencyKey() },
            { errorHandler: false },
        );
        const operation = await follow(response.data);
        if (operation.state === 'succeeded') {
            toast?.success(__('%s is in SharePoint.', operation.name || item.title || ''));
        } else if (operation.state === 'conflict') {
            toast?.error(__('SharePoint kept its own file: the name is already taken.'));
        } else {
            toast?.error(operation.state === 'unknown_outcome'
                ? __('SharePoint did not confirm. Check the folder before sending again.')
                : __('SharePoint refused the file.'));
        }
        return operation;
    } catch (error) {
        toast?.error(refusal(error));
        return null;
    }
}

/** The entry point of every « Ranger dans SharePoint » menu item: opens the picker. */
export function fileIntoSharePoint(item) {
    if (!item?.id) return Promise.resolve(null);
    window.dispatchEvent(new CustomEvent('sharepoint-filing:choose', { detail: { item } }));
    window.modal?.open('sharepoint-filing');
    return Promise.resolve(null);
}

/** The picker: a library, then its folders, as SharePoint shows them to this person. */
export function sharePointFilingModal() {
    return {
        item: null,
        projectFolderId: null,
        loading: false,
        linked: true,
        libraries: [],
        drive: null,
        folderId: null,
        folders: [],
        breadcrumbs: [],
        browsing: false,
        refused: '',
        defaultFolder: null,
        remember: false,
        busy: false,

        init() {
            window.addEventListener('sharepoint-filing:choose', (event) => this.open(event.detail.item));
        },

        async open(item) {
            Object.assign(this, {
                item, projectFolderId: folderOf(item), loading: true, libraries: [], drive: null,
                folderId: null, folders: [], breadcrumbs: [], refused: '', defaultFolder: null, remember: false,
            });
            try {
                const query = this.projectFolderId ? { work_folder_id: this.projectFolderId } : {};
                const response = await api.get(`${base()}/filing`, query, { errorHandler: false });
                this.linked = response.data.linked;
                this.libraries = response.data.libraries || [];
                this.defaultFolder = response.data.default;
            } catch (_) {
                this.libraries = [];
            } finally {
                this.loading = false;
            }
            const start = this.defaultFolder;
            if (start && this.libraries.some(library => library.id === start.drive_id)) {
                await this.openLibrary(start.drive_id, start.folder_item_id, true);
            } else if (this.libraries.length === 1) {
                await this.openLibrary(this.libraries[0].id);
            }
        },

        library() {
            return this.libraries.find(library => library.id === this.drive) || null;
        },

        async openLibrary(driveId, folderId = null, fallBackToRoot = false) {
            this.drive = driveId;
            await this.browse(folderId);
            // The default folder may be one this person cannot open: start at the library.
            if (this.refused && fallBackToRoot && folderId) {
                await this.browse(null);
            }
        },

        async browse(folderId) {
            this.browsing = true;
            this.refused = '';
            try {
                const query = folderId ? { parent_id: folderId } : {};
                const response = await api.get(`${base()}/filing/drives/${this.drive}/folders`, query, { errorHandler: false });
                this.folderId = response.data.folder_id;
                this.folders = response.data.folders || [];
                this.breadcrumbs = response.data.breadcrumbs || [];
            } catch (error) {
                this.refused = refusal(error);
                this.folders = [];
            } finally {
                this.browsing = false;
            }
        },

        back() {
            this.drive = null;
            this.folderId = null;
            this.folders = [];
            this.breadcrumbs = [];
            this.refused = '';
        },

        path() {
            const library = this.library();
            const trail = this.breadcrumbs.map(crumb => crumb.name).filter(Boolean);
            return [library?.name, ...trail].filter(Boolean).join(' / ');
        },

        isDefault() {
            return this.defaultFolder?.drive_id === this.drive && this.defaultFolder?.folder_item_id === this.folderId;
        },

        async confirm() {
            if (!this.item || !this.drive || !this.folderId || this.busy) return;
            this.busy = true;
            const item = this.item;
            const [driveId, folderId, path] = [this.drive, this.folderId, this.path()];
            if (this.remember && this.projectFolderId && !this.isDefault()) {
                try {
                    await api.put(
                        `${base()}/work-folders/${this.projectFolderId}/filing-default`,
                        { drive_id: driveId, folder_item_id: folderId, display_path: path },
                        { errorHandler: false },
                    );
                } catch (_) {
                    window.toast?.error(__('The folder could not be kept for this project.'));
                }
            }
            window.modal?.close();
            try {
                await send(item, driveId, folderId);
            } finally {
                this.busy = false;
            }
        },
    };
}
