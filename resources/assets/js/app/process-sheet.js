import api from './agent-api.js';
import { __ } from '../base/translate.js';
import sidebar from '../base/sidebar.js';
import { resizablePanel } from '../base/panel-resize.js';

/**
 * A process set up by talking (lot 1 of « Workflows Portia : une seule expérience », 15/11). The chat writes the
 * sheet (process_sheet); its card opens the right pane, where the owner reads it as a sentence (what starts it,
 * the steps in order, who does each) and makes it, with the Agents and the method it needs, in one click.
 */

/** The card under the chat's answer: the process's name, how it starts, and « See the sheet ». */
export function processSheetCard(part) {
    let result = null;
    try { result = JSON.parse(part?.result || 'null'); } catch (_) { result = null; }
    return {
        sheet: result?.status === 'prepared' ? result.sheet : null,
        init() {
            if (this.sheet) this.$store.processSheet?.offer(this.sheet, part?.call_id || part?.id || JSON.stringify(this.sheet));
        },
        open() {
            this.$store.processSheet?.show(this.sheet);
        },
    };
}

/** The right pane: the sheet whole, then « Make the process », which makes its Agents and method with it. */
export function processSheetPane() {
    return {
        sheet: null,
        saving: false,
        made: null,
        error: '',
        offered: new Set(),
        resizable: false,
        // The trial on a real folder (lot 3, 15/11): nothing is written or sent, the Agents really work.
        folders: [],
        folderId: '',
        trial: null,
        trying: false,
        // « Automatique la prochaine fois » (lot 6, 16/11): the work just done, offered on the Chat's home. Not named
        // `offer`: that is the method below, which a same-named field replaced (17/11).
        automateOffer: null,

        async loadOffer() {
            try { this.automateOffer = (await api.get('/missions/process-sheet/offer')).data.offer || null; } catch (_) { this.automateOffer = null; }
        },
        // The message the Chat sends for « Yes »: what was done, for the sheet to write it as a process.
        offerMessage() {
            const offer = this.automateOffer;
            if (!offer) return '';
            return [
                __('Make it a process, so that it happens on its own next time. What was done:'),
                ...offer.did.map((what) => '- ' + what),
                // Its own paragraph: right after the list, it read as the list's last item.
                offer.agent ? '\n' + __('By the Agent :name, asked: “:prompt”', { ':name': offer.agent, ':prompt': offer.prompt }) : '',
            ].filter(Boolean).join('\n');
        },
        answerOffer() {
            const id = this.automateOffer?.mission_id;
            this.automateOffer = null;
            if (id) api.post(`/missions/process-sheet/offer/${id}`, {}).catch(() => {});
        },

        // The panel reopens the last pane it showed: this one has nothing until the chat writes a sheet.
        init() {
            if (sidebar.isOpen('process-sheet') && !this.sheet) sidebar.close();
        },
        offer(sheet, key) {
            if (this.offered.has(key)) return;
            this.offered.add(key);
            this.show(sheet);
        },
        show(sheet) {
            if (!sidebar.hasPane('process-sheet')) return false;
            if (!this.resizable) {
                this.resizable = true;
                resizablePanel({ handle: document.getElementById('sidebar-resizer'), property: '--sidebar-width', key: 'avatawork:agent-sheet:width',
                    min: 360, free: 560, initial: 440, active: () => sidebar.isOpen('process-sheet') });
            }
            // A newer version of the same sheet starts over; the one already made stays made.
            if (this.sheet?.text !== sheet?.text) { this.made = null; this.trial = null; this.recall(sheet); }
            this.sheet = sheet;
            this.error = '';
            sidebar.open('process-sheet');
            return true;
        },
        // After a reload the pane forgets: the server tells whether this sheet was already made.
        async recall(sheet) {
            try {
                const made = (await api.post('/missions/process-sheet/made', { sheet })).data.made || null;
                if (made && this.sheet?.text === sheet?.text && !this.made) { this.made = made; this.loadFolders(); }
            } catch (_) { /* the sheet stays to make; making it again gives the same process */ }
        },
        async make() {
            if (this.saving || !this.sheet || this.made) return;
            this.saving = true;
            this.error = '';
            try {
                const data = (await api.post('/missions/process-sheet', { sheet: this.sheet },
                    { headers: { 'Idempotency-Key': crypto.randomUUID() } })).data;
                this.made = data.made || null;
                if (this.made) this.loadFolders();
            } catch (error) {
                this.error = error?.response?.data?.message || __('The process could not be made. Try again.');
            } finally {
                this.saving = false;
            }
        },
        async loadFolders() {
            try {
                this.folders = ((await api.get('/work-folders', { limit: 100, sort: 'name:asc', status: 'active', root: 1 })).data.data || []);
            } catch (_) { this.folders = []; }
        },
        async tryOn() {
            if (this.trying || !this.made || !this.folderId) return;
            this.trying = true;
            this.error = '';
            try {
                this.trial = (await api.post(`/processes/${this.made.process.id}/dry-run`, { folder_id: this.folderId })).data;
                this.follow();
            } catch (error) {
                this.error = error?.response?.data?.message || __('The trial could not start. Try again.');
            } finally {
                this.trying = false;
            }
        },
        // The Agents work for a minute or two: the trial is read again until none is still at work.
        follow() {
            if (!this.trial?.running) return;
            setTimeout(async () => {
                try { this.trial = (await api.get(`/processes/dry-runs/${this.trial.id}`)).data; } catch (_) { /* read again next time */ }
                this.follow();
            }, 5000);
        },
    };
}
