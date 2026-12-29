import api from './agent-api.js';
import { __, p__ } from '../base/translate.js';
import sidebar from '../base/sidebar.js';
import { opensAlone } from './chat-sheets.js';
import { resizablePanel } from '../base/panel-resize.js';
import { processSimulation } from './process-simulation.js';

/**
 * A process set up by talking (lot 1 of « Workflows Portia : une seule expérience », 15/11). The chat writes the
 * sheet (process_sheet); its card opens the right pane, where the owner reads it as a sentence (what starts it,
 * the steps in order, who does each) and makes it, with the Agents and the method it needs, in one click.
 */

/** The card under the chat's answer: the process's name, how it starts, and « See the sheet ». */
export function processSheetCard(part, live = true) {
    let result = null;
    try { result = JSON.parse(part?.result || 'null'); } catch (_) { result = null; }
    return {
        sheet: result?.status === 'prepared' ? result.sheet : null,
        init() {
            if (this.sheet && opensAlone(live)) this.$store.processSheet?.offer(this.sheet, part?.call_id || part?.id || JSON.stringify(this.sheet));
        },
        open(sheet = this.sheet) {
            this.$store.processSheet?.show(sheet);
        },
    };
}

/** The settings an « Action » tag holds that its menus write (08/12); the others (rend, si échec…) stay. */
const ACTION_KEYS = ['outil', 'logiciel', 'tool', 'avec', 'with', 'accord', "demander l'accord", 'approval', 'ask approval'];
const plainKey = (text) => (text || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/’/g, "'").trim();

/** « OUTLOOK_CREATE_DRAFT » of Outlook → « Create draft »: until its name in the reader's language comes. */
export function plainAction(action, app) {
    const name = String(action || '');
    // « Google Drive » is GOOGLEDRIVE_ in some action names, GOOGLE_DRIVE_ in others (29/12).
    const letters = String(app || '').replace(/[^a-z0-9]+/gi, '');
    const words = (letters ? name.replace(new RegExp(`^${[...letters].join('_?')}_`, 'i'), '') : name).replace(/[_\-.]+/g, ' ').trim().toLowerCase();
    return words ? words[0].toUpperCase() + words.slice(1) : name;
}

/** An « Action » tag written again with the application, the action, its fields and the approval chosen in the menus. */
export function actionTag(tag, { app, action, values, approve }) {
    const inside = tag.trim().replace(/^\[/, '').replace(/\]$/, '');
    const parts = inside.split(/;(?![^«]*»)/).map((part) => part.trim()).filter(Boolean);
    const kept = parts.filter((part, index) => index === 0 || !ACTION_KEYS.includes(plainKey(part.split(':')[0])));
    const fields = Object.entries(values).filter(([, value]) => String(value).trim() !== '')
        .map(([name, value]) => `${name} = « ${String(value).replace(/[«»]/g, '"')} »`);
    const added = [`${p__('process-tag', 'tool')} : ${app} / ${action}`];
    if (fields.length) added.push(`${p__('process-tag', 'with')} : ${fields.join(' | ')}`);
    if (approve) added.push(`${p__('process-tag', 'approval')} : ${p__('process-tag', 'yes')}`);
    return `[${[kept[0], ...added, ...kept.slice(1)].join(' ; ')}]`;
}

/** An « Agent » tag given to another Agent (28/12); all the rest of it stays. */
export function agentTag(tag, name) {
    const parts = tag.trim().replace(/^\[/, '').replace(/\]$/, '').split(/;(?![^«]*»)/).map((part) => part.trim()).filter(Boolean);
    const kept = parts.filter((part, index) => index === 0 || plainKey(part.split(':')[0]) !== 'agent');
    return `[${[kept[0], `${p__('process-tag', 'agent')} : ${name}`, ...kept.slice(1)].join(' ; ')}]`;
}

/** The sheet with the tag of one step written again: that one, even when another step has the very same tag. */
export function withStep(sheet, index, values) {
    const { tag } = sheet.steps[index];
    let at = sheet.text.indexOf(tag);
    for (const one of sheet.steps.slice(0, index)) if (one.tag === tag) at = sheet.text.indexOf(tag, at + tag.length);
    return { ...sheet, text: at < 0 ? sheet.text : sheet.text.slice(0, at) + values.tag + sheet.text.slice(at + tag.length),
        steps: sheet.steps.map((one, place) => place === index ? { ...one, ...values } : one) };
}

/** Everything a sheet asks for (28/12): its text alone told two different sheets the same. */
const contentOf = (sheet) => JSON.stringify([sheet?.text, sheet?.process_id || null, sheet?.new_agents || [], sheet?.savoir_faire || null]);

/** The changes made in the pane, kept while the tab lives: a reload, or a detour to connect an application, loses none. */
const EDITS = 'avatawork:process-sheets';
const readEdits = () => { try { return JSON.parse(sessionStorage.getItem(EDITS) || '[]'); } catch (_) { return []; } };
const keepEdit = (source, sheet) => {
    const others = readEdits().filter(([key]) => key !== source);
    try { sessionStorage.setItem(EDITS, JSON.stringify(sheet ? [...others.slice(-9), [source, sheet]] : others)); } catch (_) { /* no storage: the pane works without it */ }
};

/** The state of an application, as the pane says it (28/12). */
const appStates = () => ({
    connected: { text: p__('app', 'Connected'), tone: 'badge-success' },
    to_connect: { text: p__('app', 'To connect'), tone: 'badge-alert' },
    expired: { text: p__('app', 'To sign in again'), tone: 'badge-alert' },
    refused: { text: p__('app', 'You refused this action'), tone: 'badge-failure' },
    plan: { text: p__('app', 'Not open to this workspace'), tone: 'badge-failure' },
    unknown: { text: p__('app', 'Unknown action'), tone: 'badge-failure' },
});

/** The right pane: the sheet whole, then « Make the process », which makes its Agents and method with it. */
export function processSheetPane() {
    return {
        ...processSimulation(contentOf),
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
        // The menus of an « Action » step (08/12): one step at a time, written back into the sheet's text.
        acting: null,
        // The actions' names in the reader's language, by « app/action » (08/12), for the steps' line.
        names: {},
        // What the server says of this sheet for this person (28/12): who acts, with which application, what stops it.
        checked: null,
        checking: 0,
        // The sheet as the chat wrote it, whatever is changed here.
        source: '',
        // The step whose Agent is being chosen, and the new Agent whose actions are, with « its name/application ».
        choosing: null,
        actionsOf: {},
        openApp: '',

        appState(state) { return appStates()[state] || { text: '', tone: '' }; },
        toConnect(state) { return ['to_connect', 'expired'].includes(state); },
        async check() {
            const asking = ++this.checking;
            const asked = contentOf(this.sheet);
            try {
                const data = (await api.post('/missions/process-sheet/check', { sheet: this.sheet })).data;
                if (asking !== this.checking || asked !== contentOf(this.sheet)) return;
                this.checked = data;
                // Read again by the server: its steps, its notes, and the Agents still to make.
                if (data.sheet) this.sheet = data.sheet;
            } catch (_) { if (asking === this.checking) this.checked = null; }
        },
        // A change made here: kept, no longer the one already made, and checked again.
        change(sheet) {
            this.sheet = sheet;
            this.made = null;
            this.error = '';
            keepEdit(this.source, sheet);
            return this.check();
        },
        chooseAgent(index, name) {
            const step = this.sheet.steps[index];
            this.choosing = null;
            if (!name || name === step.who) return;
            const sheet = withStep(this.sheet, index, { who: name, tag: agentTag(step.tag, name) });
            const named = sheet.steps.filter((one) => one.type === 'agent').map((one) => plainKey(one.who));
            // An Agent no step asks for any more is not made.
            return this.change({ ...sheet, new_agents: sheet.new_agents.filter((agent) => named.includes(plainKey(agent.name))) });
        },
        setAgent(index, values) {
            return this.change({ ...this.sheet, new_agents: this.sheet.new_agents.map((agent, at) => at === index ? { ...agent, ...values } : agent) });
        },
        appOf(toolkit) {
            return (this.checked?.apps || []).find((app) => app.toolkit === toolkit) || { toolkit, label: toolkit, logo: null, connected: false };
        },
        addableApps(agent) { return (this.checked?.apps || []).filter((app) => !(agent.connectors || []).includes(app.toolkit)); },
        addApp(index, toolkit) {
            if (toolkit) return this.setAgent(index, { connectors: [...(this.sheet.new_agents[index].connectors || []), toolkit] });
        },
        removeApp(index, toolkit) {
            const { [toolkit]: gone, ...actions } = this.sheet.new_agents[index].connector_actions || {};
            return this.setAgent(index, { connectors: this.sheet.new_agents[index].connectors.filter((one) => one !== toolkit), connector_actions: actions });
        },
        async openActions(index, toolkit) {
            const key = `${index}/${toolkit}`;
            this.openApp = this.openApp === key ? '' : key;
            if (!this.openApp || this.actionsOf[toolkit]) return;
            try { this.actionsOf[toolkit] = (await api.get('/missions/owned-agents', { toolkit })).data.data || []; } catch (_) { this.actionsOf[toolkit] = []; }
        },
        // None ticked: all are offered, as on the Agent's own sheet.
        toggleAction(index, toolkit, slug, on) {
            const all = this.sheet.new_agents[index].connector_actions || {};
            const chosen = on ? [...(all[toolkit] || []), slug] : (all[toolkit] || []).filter((one) => one !== slug);
            const { [toolkit]: before, ...others } = all;
            return this.setAgent(index, { connector_actions: chosen.length ? { ...others, [toolkit]: chosen } : others });
        },

        actionName(step) {
            const tool = step.tool || {};
            return this.names[`${tool.app}/${tool.action}`] || tool.label || plainAction(tool.action, tool.app);
        },
        async nameActions(sheet) {
            for (const step of sheet?.steps || []) {
                const tool = step.tool || {};
                const key = `${tool.app}/${tool.action}`;
                if (step.type !== 'action' || !tool.app || !tool.action || key in this.names) continue;
                this.names[key] = '';
                try { this.names[key] = (await api.get('/processes/actions', { app: tool.app, action: tool.action })).data.data.label || ''; } catch (_) { /* its name made readable */ }
            }
        },

        async editAction(index) {
            const step = this.sheet.steps[index];
            this.acting = { index, apps: [], actions: [], fields: [], app: step.tool?.app || '', action: step.tool?.action || '',
                values: { ...(step.with || {}) }, approve: !!step.approve, error: '', label: '', description: '', more: false, loading: false,
                finding: {}, found: {}, fileNames: {} };
            try { this.acting.apps = (await api.get('/processes/actions')).data.data || []; } catch (_) { this.acting.error = __('Your applications could not be read.'); }
            const known = this.acting.apps.find((one) => plainKey(one.app) === plainKey(this.acting.app) || plainKey(one.label) === plainKey(this.acting.app));
            if (known) { this.acting.app = known.app; await this.loadActions(true); }
        },
        async loadActions(keep = false) {
            const acting = this.acting;
            if (!keep) { acting.action = ''; acting.fields = []; }
            acting.actions = [];
            if (!acting.app) return;
            acting.loading = true;
            try { acting.actions = (await api.get('/processes/actions', { app: acting.app })).data.data || []; } catch (error) { acting.error = error?.response?.data?.message || ''; }
            acting.loading = false;
            if (acting.action) await this.loadFields();
        },
        async loadFields() {
            const acting = this.acting;
            acting.fields = [];
            acting.more = false;
            if (!acting.action) return;
            acting.loading = true;
            try {
                const found = (await api.get('/processes/actions', { app: acting.app, action: acting.action })).data.data;
                Object.assign(acting, { fields: found.fields || [], label: found.label || '', description: found.description || '' });
                // A setting already written stays in sight, even a rare one.
                acting.more = acting.fields.some((field) => field.advanced && String(acting.values[field.name] || '').trim());
                this.nameFiles();
            } catch (error) { acting.error = error?.response?.data?.message || ''; }
            acting.loading = false;
        },
        // A yes / no field, written « oui » / « non » in the tag (the step reads either language).
        isOn(name) {
            return ['oui', 'yes', 'true', '1', 'vrai'].includes(plainKey(this.acting.values[name]));
        },
        // A file field (08/12): documents of the Library by their id, or {Question} for one an earlier step gave.
        picked(name) {
            return String(this.acting.values[name] || '').split(',').map((one) => one.trim()).filter(Boolean);
        },
        fileName(one) {
            return one.startsWith('{') ? __('The file of :name', { ':name': one.replace(/[{}]/g, '') }) : (this.acting.fileNames[one] || __('A document of the Library'));
        },
        pick(name, id, title) {
            const field = this.acting.fields.find((one) => one.name === name);
            const kept = field?.input === 'files' ? this.picked(name).filter((one) => one !== id) : [];
            this.acting.values[name] = [...kept, id].join(', ');
            this.acting.fileNames[id] = title;
            this.acting.finding[name] = '';
            this.acting.found[name] = [];
        },
        unpick(name, id) {
            this.acting.values[name] = this.picked(name).filter((one) => one !== id).join(', ');
        },
        async findFiles(name) {
            const acting = this.acting;
            const text = String(acting.finding[name] || '').trim();
            // « {Devis} »: the file an earlier step handed on.
            const asked = text.match(/^\{?([^{}]+)\}$/) || (text.startsWith('{') ? [text, text.slice(1)] : null);
            if (asked) { acting.found[name] = [{ id: `{${asked[1].trim()}}`, title: __('The file of :name', { ':name': asked[1].trim() }) }]; return; }
            // Only the last search answers: an earlier, slower one must not replace it.
            const asking = (acting.asking = (acting.asking || 0) + 1);
            try {
                const params = { limit: 20, sort: 'updated_at:desc' };
                if (text) params.query = text;
                const found = (await api.get('/library/documents', params)).data.data || [];
                if (asking !== acting.asking) return;
                acting.found[name] = found.map((doc) => ({ id: doc.id, title: doc.title || __('Untitled') }));
            } catch (_) { acting.found[name] = []; }
        },
        // The names of the documents already chosen, read once when the menus open.
        async nameFiles() {
            const acting = this.acting;
            for (const field of acting.fields.filter((one) => one.input === 'file' || one.input === 'files')) {
                for (const id of this.picked(field.name).filter((one) => !one.startsWith('{') && !(one in acting.fileNames))) {
                    try { acting.fileNames[id] = (await api.get(`/library/documents/${id}`)).data.title || ''; } catch (_) { /* « A document of the Library » */ }
                }
            }
        },
        applyAction() {
            const acting = this.acting;
            const step = this.sheet.steps[acting.index];
            if (!acting.app || !acting.action) return;
            const missing = acting.fields.filter((field) => field.required && !String(acting.values[field.name] || '').trim());
            if (missing.length) { acting.error = __('Fill in: :fields', { ':fields': missing.map((field) => field.label || field.name).join(', ') }); return; }
            const values = Object.fromEntries(Object.entries(acting.values).filter(([name]) => acting.fields.some((field) => field.name === name)));
            const tag = actionTag(step.tag, { app: acting.app, action: acting.action, values, approve: acting.approve });
            if (acting.label) this.names[`${acting.app}/${acting.action}`] = acting.label;
            this.acting = null;
            return this.change(withStep(this.sheet, acting.index,
                { tag, tool: { app: acting.app, action: acting.action, label: acting.label }, with: values, approve: acting.approve }));
        },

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
            // Back from connecting an application in another tab: its state is read again.
            window.addEventListener('focus', () => {
                if (this.sheet && !this.made && !this.saving && sidebar.isOpen('process-sheet')) this.check();
            });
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
            // A newer version of the same sheet starts over, with what was changed in it here; the one already made stays made.
            const source = contentOf(sheet);
            if (this.source !== source) {
                this.source = source;
                this.sheet = readEdits().find(([key]) => key === source)?.[1] || sheet;
                Object.assign(this, { made: null, trial: null, checked: null, acting: null, choosing: null, openApp: '' });
                this.forgetTrial();
                // Made already, its Agents are no longer to make: asked before the check, which would leave them out.
                this.recall(this.sheet).then(() => { if (!this.made) this.check(); });
            } else if (!this.made) this.check();
            this.error = '';
            this.nameActions(this.sheet);
            sidebar.open('process-sheet');
            return true;
        },
        // After a reload the pane forgets: the server tells whether this sheet was already made.
        async recall(sheet) {
            try {
                const made = (await api.post('/missions/process-sheet/made', { sheet })).data.made || null;
                if (made && contentOf(this.sheet) === contentOf(sheet) && !this.made) { this.made = made; this.loadFolders(); }
            } catch (_) { /* the sheet stays to make; making it again gives the same process */ }
        },
        async make() {
            if (this.saving || !this.sheet || this.made) return;
            this.saving = true;
            this.error = '';
            try {
                // Sent twice (a double click, a second tab), the server answers with what the first one made.
                const data = (await api.post('/missions/process-sheet', { sheet: this.sheet })).data;
                this.made = data.made || null;
                if (this.made) this.loadFolders();
            } catch (error) {
                this.error = error?.response?.data?.message || __('The process could not be made. Try again.');
                // A right or an application may have changed since the sheet was opened: nothing typed here is lost.
                this.check();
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
