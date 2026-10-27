'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { __ } from '../base/translate.js';
import { createIdempotencyKey } from './chat-utils.js';

/**
 * « Ranger dans SharePoint » (AX Brain and SharePoint, lot 6). A Studio
 * output, a page of the editor or a film goes to the SharePoint folder
 * bound to its work folder. An item without a folder asks which bound
 * folder to use. The write runs on the server; the screen follows it.
 */
const PENDING = ['pending', 'authorized', 'running'];

function workspaceId() {
    return Alpine.store('workspace')?.id;
}

function folderOf(item) {
    return item?.work_folder?.id || item?.meta?.work_folder_id || item?.work_folder_id || null;
}

function refusal(error) {
    const code = error?.response?.data?.code;
    return {
        ITEM_NOT_IN_FOLDER: __('Put the item in a folder first.'),
        FOLDER_NOT_BOUND: __('This folder is not bound to a SharePoint folder.'),
        DELEGATED_IDENTITY_REQUIRED: __('Link your Microsoft account in this workspace first.'),
        ITEM_HAS_NO_FILE: __('This item has no file to send yet.'),
        SHAREPOINT_WRITE_REFUSED: __('SharePoint refused the write. Check the site allows writing and your Microsoft account.'),
    }[code] || error?.response?.data?.message || __('The file can’t be sent to SharePoint right now.');
}

async function follow(operation) {
    let current = operation;
    for (let attempt = 0; attempt < 60 && PENDING.includes(current.state); attempt++) {
        await new Promise(resolve => window.setTimeout(resolve, 1000));
        const response = await api.get(`/workspaces/${workspaceId()}/microsoft/writes/${operation.id}`, {}, { errorHandler: false });
        current = { ...current, ...response.data };
    }
    return current;
}

async function send(item, folderId) {
    const toast = window.toast;
    toast?.show?.(__('Sending to SharePoint…'), 'ti ti-loader-2 animate-spin');
    try {
        const response = await api.post(
            `/workspaces/${workspaceId()}/microsoft/library/${item.id}/file`,
            { work_folder_id: folderId || null, idempotency_key: createIdempotencyKey() },
            { errorHandler: false },
        );
        const operation = await follow(response.data);
        if (operation.state === 'succeeded') {
            toast?.success(__('%s is in SharePoint.', operation.name || item.title || ''));
            return operation;
        }
        if (operation.state === 'conflict') {
            toast?.error(__('SharePoint kept its own file: the name is already taken.'));
            return operation;
        }
        toast?.error(operation.state === 'unknown_outcome'
            ? __('SharePoint did not confirm. Check the folder before sending again.')
            : __('SharePoint refused the file.'));
        return operation;
    } catch (error) {
        toast?.error(refusal(error));
        return null;
    }
}

/** The entry point of every « Ranger dans SharePoint » menu item. */
export function fileIntoSharePoint(item, options = {}) {
    if (!item?.id) return Promise.resolve(null);
    const folderId = options.folderId || folderOf(item);
    if (folderId) {
        return send(item, folderId);
    }
    const modal = document.querySelector('modal-element[name="sharepoint-filing"]');
    if (!modal) {
        window.toast?.error(__('Put the item in a folder first.'));
        return Promise.resolve(null);
    }
    window.dispatchEvent(new CustomEvent('sharepoint-filing:choose', { detail: { item } }));
    window.modal?.open('sharepoint-filing');
    return Promise.resolve(null);
}

/** The modal that asks which bound folder takes an item that has none. */
export function sharePointFilingModal() {
    return {
        item: null,
        targets: [],
        loading: false,
        chosen: '',
        busy: false,

        init() {
            window.addEventListener('sharepoint-filing:choose', (event) => {
                this.item = event.detail.item;
                this.chosen = '';
                this.load();
            });
        },

        async load() {
            this.loading = true;
            try {
                const response = await api.get(`/workspaces/${workspaceId()}/microsoft/filing-targets`, {}, { errorHandler: false });
                this.targets = response.data.data || [];
            } catch (_) {
                this.targets = [];
            } finally {
                this.loading = false;
            }
        },

        async confirm() {
            if (!this.item || !this.chosen || this.busy) return;
            this.busy = true;
            window.modal?.close();
            try {
                await send(this.item, this.chosen);
            } finally {
                this.busy = false;
            }
        },
    };
}
