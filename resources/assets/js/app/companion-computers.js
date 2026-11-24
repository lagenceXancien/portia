import api from './api.js';

/**
 * « My computers » (settings): confirm a computer's code, then drive everything from here. Since 24/11 the Portia
 * app on the computer shows nothing but its status (Yves: « le pilotage complet dans Portia »).
 *
 * A folder is added by the person's own pick on the computer (the page only opens the picker there), so Portia's
 * server can never widen what the computer lets it reach. Dropping a folder or a rule, undoing a write and showing
 * a file are asked the same way, through the computer's queue, and read back here.
 */
export function companionComputers(strings) {
    return {
        strings,
        code: new URLSearchParams(location.search).get('code') || '',
        pairing: null,
        decided: null,
        deciding: false,
        devices: [],
        activity: {},
        loaded: false,
        /** Per computer, what is being asked of it right now: { [deviceId]: 'pick_folder' | ... } */
        asking: {},
        timer: null,

        async init() {
            if (this.code) {
                try {
                    const response = await api.get('/companion/pairings/lookup', { code: this.code }, { errorHandler: false });
                    this.pairing = response.data;
                } catch (_) {
                    this.decided = 'expired';
                }
            }
            await this.load();
            this.timer = setInterval(() => this.load(), 10000);
        },

        destroy() {
            clearInterval(this.timer);
        },

        async load() {
            const response = await api.get('/companion/devices', {}, { errorHandler: false }).catch(() => null);
            if (response) {
                this.devices = response.data.data;
                await Promise.all(this.devices.map(d => this.loadActivity(d)));
            }
            this.loaded = true;
        },

        async loadActivity(device) {
            const response = await api.get(`/companion/devices/${device.id}/activity`, {}, { errorHandler: false }).catch(() => null);
            if (response) {
                this.activity = { ...this.activity, [device.id]: response.data.data };
            }
        },

        async decide(approve) {
            this.deciding = true;
            try {
                await api.post('/companion/pairings/decide', { code: this.code, approve }, { errorHandler: false });
                this.decided = approve ? 'linked' : 'refused';
                history.replaceState(null, '', location.pathname);
                setTimeout(() => this.load(), 4000);
            } catch (_) {
                this.decided = 'expired';
            } finally {
                this.deciding = false;
            }
        },

        async unlink(device) {
            if (!confirm(this.strings.unlink_confirm)) { return; }
            await api.delete('/companion/devices/' + device.id);
            this.devices = this.devices.filter(d => d.id !== device.id);
            window.toast?.success(this.strings.unlinked);
        },

        /**
         * Ask the computer, then wait for its answer (up to two minutes: a folder picker waits for the person).
         * Resolves with the outcome, or null when the computer did not answer.
         */
        async ask(device, kind, params = {}) {
            this.asking = { ...this.asking, [device.id]: kind };
            try {
                const created = await api.post(`/companion/devices/${device.id}/requests`, { kind, params }, { errorHandler: false });
                const id = created.data.id;
                const until = Date.now() + 130000;
                while (Date.now() < until) {
                    await new Promise(resolve => setTimeout(resolve, 1200));
                    const outcome = (await api.get(`/companion/requests/${id}`, {}, { errorHandler: false })).data;
                    if (!['pending', 'claimed'].includes(outcome.status)) {
                        return outcome;
                    }
                }
                return null;
            } catch (_) {
                return null;
            } finally {
                const { [device.id]: _, ...rest } = this.asking;
                this.asking = rest;
                await this.load();
            }
        },

        /**
         * The explorer (Yves, 24/11: folders are chosen in Portia). It walks the computer's folders through the
         * app, which never lists nor adds a system folder, whatever is asked.
         */
        explorer: null,

        async addFolder(device) {
            this.explorer = { deviceId: device.id, path: null, parent: null, entries: [], loading: true, error: null };
            await this.browse(device, null);
        },

        closeExplorer() {
            this.explorer = null;
        },

        async browse(device, path) {
            this.explorer = { ...this.explorer, loading: true, error: null };
            const outcome = await this.ask(device, 'browse', path ? { path } : {});
            if (!this.explorer) { return; }
            if (outcome?.status === 'done') {
                this.explorer = {
                    ...this.explorer,
                    loading: false,
                    path: outcome.output.path,
                    parent: outcome.output.parent,
                    entries: outcome.output.entries || [],
                };
            } else {
                this.explorer = { ...this.explorer, loading: false, error: outcome?.error || this.strings.no_answer };
            }
        },

        async addHere(device) {
            const path = this.explorer?.path;
            if (!path) { return; }
            this.explorer = { ...this.explorer, loading: true, error: null };
            const outcome = await this.ask(device, 'add_folder', { path });
            if (outcome?.status === 'done') {
                window.toast?.success(this.strings.folder_added);
                this.explorer = null;
            } else if (this.explorer) {
                this.explorer = { ...this.explorer, loading: false, error: outcome?.error || this.strings.no_answer };
            }
        },

        async removeFolder(device, folder) {
            await this.ask(device, 'remove_folder', { path: folder.path });
        },

        async removeRule(device, rule) {
            await this.ask(device, 'remove_rule', { path: rule.path });
        },

        async undo(device, entry) {
            if (!confirm(this.strings.undo_confirm)) { return; }
            const outcome = await this.ask(device, 'undo', { action_id: entry.id });
            if (outcome?.status === 'done') {
                window.toast?.success(this.strings.undone);
            } else {
                window.toast?.error(outcome?.error || this.strings.no_answer);
            }
        },

        async reveal(device, entry) {
            await this.ask(device, 'reveal', { path: entry.path });
        },

        hasRule(device, folder) {
            return (device.rules || []).some(rule => rule.path.toLowerCase() === folder.path.toLowerCase());
        },

        when(datetime) {
            const date = new Date(String(datetime).replace(' ', 'T'));
            return isNaN(date) ? '' : date.toLocaleString(undefined, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
        },
    };
}
