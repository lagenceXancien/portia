import api from './agent-api.js';
import base from './api.js';
import { __ } from '../base/translate.js';
import sidebar from '../base/sidebar.js';
import { opensAlone } from './chat-sheets.js';
import { resizablePanel } from '../base/panel-resize.js';
import { stepsOf } from './owned-agents.js';

/**
 * Savoir-faire made by talking (lot 7 of « la porte Portia », 15/11, Yves: « les utilisateurs doivent aussi créer
 * des savoir-faire comme pour les agents »). The chat writes the sheet (savoir_faire_sheet); its card opens the right
 * pane, where the person reads it, chooses who it serves and makes it. Same pattern as the Agent's sheet.
 */

/** The card under the chat's answer: what the savoir-faire will be, and « See the sheet ». */
export function savoirFaireCard(part, live = true) {
    let result = null;
    try { result = JSON.parse(part?.result || 'null'); } catch (_) { result = null; }
    return {
        sheet: result?.status === 'prepared' ? result.sheet : null,
        init() {
            if (this.sheet && opensAlone(live)) this.$store.savoirFaire?.offer(this.sheet, part?.call_id || part?.id || JSON.stringify(this.sheet));
        },
        open(sheet = this.sheet) {
            this.$store.savoirFaire?.show(sheet);
        },
    };
}

/** The Agents this person may work with; none when the list cannot be read: the savoir-faire then serves them all. */
const loadAgents = async () => {
    try { return (await api.get('/missions/catalogue')).data.agents || []; } catch (_) { return []; }
};

/** The right pane: the sheet whole, its reach (for me / for the workspace), and « Make the savoir-faire ». */
export function savoirFairePane() {
    return {
        sheet: null,
        shared: false,
        agent: '',
        agents: [],
        known: [],
        loaded: false,
        saving: false,
        made: null,
        error: '',
        readAll: false,
        offered: new Set(),
        resizable: false,

        // The panel reopens the last pane it showed: this one has nothing until the chat writes a sheet.
        init() {
            if (sidebar.isOpen('savoir-faire') && !this.sheet) sidebar.close();
        },
        async offer(sheet, key) {
            if (this.offered.has(key)) return;
            this.offered.add(key);
            await this.load();
            // Already made from this sheet (the page reloaded): no pane by itself, no second « Make ».
            if (!this.existing(sheet)) this.show(sheet);
        },
        show(sheet) {
            if (!sidebar.hasPane('savoir-faire')) return false;
            if (!this.resizable) {
                this.resizable = true;
                resizablePanel({ handle: document.getElementById('sidebar-resizer'), property: '--sidebar-width', key: 'avatawork:agent-sheet:width',
                    min: 360, free: 560, initial: 440, active: () => sidebar.isOpen('savoir-faire') });
            }
            this.sheet = sheet;
            this.shared = sheet?.shared === true;
            this.agent = '';
            loadAgents().then((agents) => { this.agents = agents; });
            this.error = '';
            this.readAll = false;
            const made = this.existing(sheet);
            this.made = made ? { ...made, already: true } : null;
            sidebar.open('savoir-faire');
            return true;
        },
        async load() {
            if (this.loaded) return;
            try { this.known = (await api.get('/missions/savoir-faire')).data.savoir_faire || []; } catch (_) { this.known = []; }
            this.loaded = true;
        },
        existing(sheet) {
            const name = String(sheet?.name || '').trim().toLowerCase();
            return name ? this.known.find((one) => one.mine && String(one.name || '').trim().toLowerCase() === name) || null : null;
        },
        get steps() {
            return stepsOf(this.sheet?.steps || '');
        },
        async make() {
            if (this.saving || !this.sheet) return;
            this.saving = true;
            this.error = '';
            try {
                const data = (await api.post('/missions/savoir-faire', { sheet: { ...this.sheet, shared: this.shared, agent: this.agent } },
                    { headers: { 'Idempotency-Key': crypto.randomUUID() } })).data;
                this.known = data.savoir_faire || this.known;
                this.made = data.made || null;
            } catch (error) {
                this.error = error?.response?.data?.message || __('The savoir-faire could not be made. Try again.');
            } finally {
                this.saving = false;
            }
        },
    };
}

/** The workspace's savoir-faire, in the Agents tab: open one in the editor, or delete it as the Library does. */
export function savoirFaireList() {
    return {
        items: [],
        agents: [],
        loaded: false,
        removing: null,
        armed: null,
        async init() {
            try { this.items = (await api.get('/missions/savoir-faire')).data.savoir_faire || []; } catch (_) { this.items = []; }
            this.loaded = true;
            if (this.items.some((one) => one.agent)) this.agents = await loadAgents();
        },
        /** The Agent it is kept for; '' when it serves all of them, or when that Agent is not this person's to see. */
        agentName(item) {
            return this.agents.find((agent) => agent.id === item.agent)?.name || '';
        },
        // A first click arms, a second deletes (the share panel's pattern): nothing goes on a slip.
        async remove(item) {
            if (this.removing) return;
            if (this.armed !== item.id) { this.armed = item.id; return; }
            this.armed = null;
            this.removing = item.id;
            try {
                await base.delete('/library/documents/' + item.id);
                this.items = this.items.filter((one) => one.id !== item.id);
            } catch (_) {
                window.toast?.error?.(__('The savoir-faire could not be deleted.'));
            } finally {
                this.removing = null;
            }
        },
    };
}
