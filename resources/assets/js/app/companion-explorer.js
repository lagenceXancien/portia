import api from './api.js';

/**
 * Choosing a folder of the person's computer, in Portia (Yves, 24/11: no Windows window). One window, used by
 * « My computers » and by a project (Create › Add › « A folder of my computer »).
 *
 * Opened by the window event `companion-explorer-open` with `{ device_id?, project_id? }`. It lists the computers,
 * asks which one when several are online, then walks that computer's folders through the Portia app, which never
 * lists nor adds a system folder. On « Authorize this folder » the computer adds it (a click here is the
 * approval), then the window emits `companion-folder-picked` with `{ device_id, path, label, project_id }` and closes.
 * « Already authorized » counts as picked: a project may file a folder the computer already has.
 */
export function companionExplorer(strings) {
    return {
        strings,
        open: false,
        step: 'loading', // loading | choose | browse | none
        devices: [],
        device: null,
        projectId: null,
        path: null,
        parent: null,
        entries: [],
        busy: false,
        error: null,
        filter: '',

        /** Technical folders (a name starting with a dot) are not where a person keeps their work. */
        visible() {
            return this.entries.filter(entry => !String(entry.name || entry.label || '').startsWith('.'));
        },

        shown() {
            const words = this.filter.trim().toLowerCase();
            return words === ''
                ? this.visible()
                : this.visible().filter(entry => String(entry.name || entry.label || '').toLowerCase().includes(words));
        },

        async start(detail = {}) {
            Object.assign(this, { open: true, step: 'loading', device: null, path: null, parent: null, entries: [], error: null });
            this.projectId = detail.project_id || null;
            window.modal?.open('companion-explorer');

            const response = await api.get('/companion/devices', {}, { errorHandler: false }).catch(() => null);
            this.devices = (response?.data?.data || []).filter(d => d.online);
            const wanted = detail.device_id ? this.devices.find(d => d.id === detail.device_id) : null;
            if (wanted || this.devices.length === 1) {
                await this.choose(wanted || this.devices[0]);
            } else {
                this.step = this.devices.length === 0 ? 'none' : 'choose';
            }
        },

        close() {
            this.open = false;
            window.modal?.close();
        },

        async choose(device) {
            this.device = device;
            this.step = 'browse';
            await this.browse(null);
        },

        /** Ask the computer and wait for its answer (it is usually there within a second). */
        async ask(kind, params) {
            const created = await api.post(`/companion/devices/${this.device.id}/requests`, { kind, params }, { errorHandler: false });
            const until = Date.now() + 30000;
            while (Date.now() < until) {
                await new Promise(resolve => setTimeout(resolve, 700));
                const outcome = (await api.get(`/companion/requests/${created.data.id}`, {}, { errorHandler: false })).data;
                if (!['pending', 'claimed'].includes(outcome.status)) {
                    return outcome;
                }
            }
            return null;
        },

        async browse(path) {
            this.filter = '';
            this.busy = true;
            this.error = null;
            try {
                const outcome = await this.ask('browse', path ? { path } : {});
                if (outcome?.status === 'done') {
                    this.path = outcome.output.path;
                    this.parent = outcome.output.parent;
                    this.entries = outcome.output.entries || [];
                } else {
                    this.error = outcome?.error || this.strings.no_answer;
                }
            } catch (_) {
                this.error = this.strings.no_answer;
            } finally {
                this.busy = false;
            }
        },

        async authorize() {
            if (!this.path) { return; }
            this.busy = true;
            this.error = null;
            try {
                const outcome = await this.ask('add_folder', { path: this.path });
                const already = outcome?.status === 'failed' && /déjà autorisé|already authorized/i.test(outcome.error || '');
                if (outcome?.status === 'done' || already) {
                    const label = outcome.output?.label || this.path.split(/[\\/]/).filter(Boolean).pop();
                    window.dispatchEvent(new CustomEvent('companion-folder-picked', {
                        detail: { device_id: this.device.id, path: outcome.output?.path || this.path, label, project_id: this.projectId },
                    }));
                    window.toast?.success(this.strings.folder_added);
                    this.close();
                } else {
                    this.error = outcome?.error || this.strings.no_answer;
                }
            } catch (_) {
                this.error = this.strings.no_answer;
            } finally {
                this.busy = false;
            }
        },
    };
}
