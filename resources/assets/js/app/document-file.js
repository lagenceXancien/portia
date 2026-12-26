'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { deliverableTitle, deliverableType } from './agent-message.js';
import { __ } from '../base/translate';
import { toast } from '../base/toast';

const PICTURES = ['png', 'jpg', 'jpeg', 'webp', 'gif'];

/** A phone shows no PDF inside a page: its words are read there instead. */
export function previewKind(extension, showsPdf = navigator.pdfViewerEnabled === true) {
    const kind = String(extension || '').toLowerCase();
    if (PICTURES.includes(kind)) return 'picture';
    return kind === 'pdf' && showsPdf ? 'pdf' : 'words';
}

/** A document that is a file, a Word, an Excel, a PDF (25/12): what it says, its versions, the way back to one. */
export function documentFileView() {
    Alpine.data('documentFile', (document = {}, folder = null) => ({
        document: { ...document, work_folder: folder },
        deliverableTitle,
        versions: [],
        older: null,
        /** The former version on screen; null for today's. */
        shown: null,
        /** null while it is being read, '' when nothing of it can be shown. */
        words: null,
        cut: false,
        pdf: null,
        restoring: false,
        isRemoving: false,

        init() {
            this.look();
            this.loadVersions();
        },

        get file() { return this.shown?.file || this.document.file; },
        get type() { return deliverableType({ extension: this.file?.extension }); },
        get kind() { return previewKind(this.file?.extension); },
        get canEdit() { return this.document.access?.capabilities?.edit !== false; },

        async look() {
            const file = this.file;
            if (this.pdf) URL.revokeObjectURL(this.pdf);
            Object.assign(this, { words: null, cut: false, pdf: null });
            if (!file || this.kind === 'picture') return;
            try {
                if (this.kind === 'pdf') {
                    const response = await fetch(file.url);
                    if (!response.ok) throw new Error(String(response.status));
                    const pdf = new Blob([await response.arrayBuffer()], { type: 'application/pdf' });
                    if (this.file.id === file.id) this.pdf = URL.createObjectURL(pdf);
                    return;
                }
                const response = await api.get(file.url.replace(/^\/api/, '').replace(/content$/, 'text'), {}, { errorHandler: false });
                if (this.file.id !== file.id) return;
                this.words = response.data?.data?.text || '';
                this.cut = response.data?.data?.more === true;
            } catch {
                if (this.file?.id === file.id) this.words = '';
            }
        },

        async loadVersions(more = false) {
            try {
                const response = await api.get(`/editor/documents/${this.document.id}/revisions`, more ? { offset: this.older } : {}, { errorHandler: false });
                const page = (response.data?.data || []).filter(version => version.file);
                this.versions = more ? this.versions.concat(page) : page;
                this.older = response.data?.next_offset ?? null;
            } catch { /* The file stays readable without its history. */ }
        },

        isShown(version) { return this.shown ? this.shown.id === version.id : version === this.versions[0]; },

        show(version) {
            this.shown = version === this.versions[0] ? null : version;
            this.look();
        },

        origin(version) {
            const name = [version.user?.first_name, version.user?.last_name].filter(Boolean).join(' ') || __('Collaborator');
            return {
                agent: __('Assistant · authorized by :name'),
                routine: __('Routine · authorized by :name'),
                restore: __('Restored by :name'),
            }[version.reason]?.replace(':name', name) || name;
        },

        /** Nothing is lost by it: the version left stays in the list. */
        async restore() {
            if (!this.shown || this.restoring) return;
            this.restoring = true;
            try {
                await api.post(`/editor/documents/${this.document.id}/revisions/${this.shown.id}/restore`);
                const response = await api.get(`/library/documents/${this.document.id}`);
                this.document = { ...response.data, work_folder: this.document.work_folder };
                this.shown = null;
                await Promise.all([this.look(), this.loadVersions()]);
                toast.success(__('Version restored.'));
            } catch {
                toast.error(__('Could not restore version.'));
            } finally {
                this.restoring = false;
            }
        },

        async removeDocument(item) {
            this.isRemoving = true;
            try {
                await api.delete(`/library/documents/${item.id}`);
                toast.defer(__('Item has been deleted successfully.'));
                window.location.href = item.work_folder?.href || '/app/library/documents';
            } catch {
                this.isRemoving = false;
            }
        },
    }));
}
