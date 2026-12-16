import api from './api.js';
import { __ } from '../base/translate';

/**
 * The project's folders on the person's computers (Yves 24/11: « les dossiers de l'ordinateur dans les projets »).
 * Personal: each member sees only the folders of their own computers. One is opened here, inside Portia: its
 * files are listed by the computer (list_folder), folder by folder. Hidden, but kept, while the computer is off.
 */
export function projectLocalFolders(projectId) {
    return {
        projectId,
        folders: [],
        loaded: false,
        /** The open folder: { folder, path, entries, truncated, loading, error } */
        view: null,

        async init() {
            await this.load();
            window.addEventListener('companion-folder-picked', (event) => this.attach(event.detail));
        },

        async load() {
            const response = await api.get(`/companion/projects/${this.projectId}/local-folders`, {}, { errorHandler: false }).catch(() => null);
            this.folders = response?.data?.data || [];
            this.loaded = true;
        },

        /** After the explorer authorized a folder on the computer: file it in this project. */
        async attach(picked) {
            if (!picked?.device_id || !picked?.path) return;
            if (picked.project_id && String(picked.project_id) !== String(this.projectId)) return;
            try {
                await api.post(`/companion/projects/${this.projectId}/local-folders`, { device_id: picked.device_id, path: picked.path }, { errorHandler: false });
                await this.load();
                window.toast?.success(__('The folder is in the project.'));
            } catch (_) {
                window.toast?.error(__('The folder could not be added to the project.'));
            }
        },

        async detach(folder) {
            await api.delete(`/companion/projects/${this.projectId}/local-folders/${folder.id}`, {}, { errorHandler: false }).catch(() => null);
            this.folders = this.folders.filter((one) => one.id !== folder.id);
            if (this.view?.folder?.id === folder.id) this.close();
        },

        open(folder) {
            if (!folder.available) return;
            this.view = { folder, path: folder.path, entries: [], truncated: false, loading: true, error: null };
            window.modal?.open('project-local-folder');
            this.browse(folder.path);
        },

        close() {
            this.view = null;
            window.modal?.close();
        },

        /** The way back up, never above the folder filed in the project. */
        trail() {
            if (!this.view) return [];
            const root = this.view.folder.path;
            const rest = this.view.path.slice(root.length).split(/[\\/]/).filter(Boolean);
            const steps = [{ name: this.view.folder.label, path: root }];
            rest.forEach((name, index) => steps.push({ name, path: root + '\\' + rest.slice(0, index + 1).join('\\') }));
            return steps;
        },

        async browse(path) {
            const view = this.view;
            if (!view) return;
            this.view = { ...view, path, loading: true, error: null };
            const outcome = await this.ask(view.folder.device_id, 'list_folder', { path });
            if (this.view?.folder?.id !== view.folder.id) return;
            if (outcome?.status === 'done') {
                const entries = [...(outcome.output?.entries || [])]
                    .sort((a, b) => (a.kind === b.kind ? a.name.localeCompare(b.name) : a.kind === 'folder' ? -1 : 1));
                this.view = { ...this.view, entries, truncated: Boolean(outcome.output?.truncated), loading: false };
            } else {
                this.view = { ...this.view, entries: [], loading: false, error: outcome?.error || __('Your computer did not answer. Is it on?') };
            }
        },

        /** Ask the computer and wait for its answer (about a second), as « My computers » does. */
        async ask(deviceId, kind, params) {
            try {
                const created = await api.post(`/companion/devices/${deviceId}/requests`, { kind, params }, { errorHandler: false });
                const until = Date.now() + 30000;
                while (Date.now() < until) {
                    await new Promise((resolve) => setTimeout(resolve, 800));
                    const outcome = (await api.get(`/companion/requests/${created.data.id}`, {}, { errorHandler: false })).data;
                    if (!['pending', 'claimed'].includes(outcome.status)) return outcome;
                }
            } catch (_) {
                // No answer: said in the view.
            }
            return null;
        },

        size(bytes) {
            if (bytes === null || bytes === undefined) return '';
            const units = ['o', 'Ko', 'Mo', 'Go'];
            let value = Number(bytes);
            let unit = 0;
            while (value >= 1024 && unit < units.length - 1) { value /= 1024; unit += 1; }
            return `${new Intl.NumberFormat(document.documentElement.lang || undefined, { maximumFractionDigits: unit ? 1 : 0 }).format(value)} ${units[unit]}`;
        },

        day(iso) {
            if (!iso) return '';
            return new Intl.DateTimeFormat(document.documentElement.lang || undefined, { day: 'numeric', month: 'short' }).format(new Date(iso));
        },

        icon(entry) {
            if (entry.kind === 'folder') return 'ti-folder';
            const ext = String(entry.name).split('.').pop().toLowerCase();
            if (ext === 'pdf') return 'ti-file-type-pdf';
            if (['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg'].includes(ext)) return 'ti-photo';
            if (['mp4', 'mov', 'avi', 'mkv', 'webm'].includes(ext)) return 'ti-movie';
            if (['mp3', 'wav', 'm4a', 'ogg'].includes(ext)) return 'ti-music';
            if (['doc', 'docx', 'odt', 'txt', 'md', 'rtf'].includes(ext)) return 'ti-file-text';
            if (['xls', 'xlsx', 'csv', 'ods'].includes(ext)) return 'ti-table';
            return 'ti-file';
        },
    };
}
