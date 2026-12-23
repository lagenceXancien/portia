import api from './agent-api.js';
import { __ } from '../base/translate.js';
import sidebar from '../base/sidebar.js';
import { opensAlone } from './chat-sheets.js';
import { resizablePanel } from '../base/panel-resize.js';

/** What the server refused, in plain words. */
export function refusal(code) {
    return ({
        agent_cap_reached: __('Your plan’s number of Agents is reached.'),
        agent_budget_required: __('Give a budget per run: an Agent that works alone always has one.'),
        agent_template_not_found: __('This starting model is no longer offered. Choose another.'),
        agent_definition_changed: __('This Agent was changed elsewhere. Reload the page and try again.'),
        invalid_agent_definition: __('Give the Agent a name and instructions.'),
        agent_model_not_available: __('Choose a model your plan offers.'),
        agent_base_required: __('Agents made from scratch are not offered yet. Start from a model.'),
        agent_tool_unavailable: __('One of the chosen actions is no longer offered. Untick it.'),
        workspace_owner_required: __('Only the owner of a shared workspace makes Agents.'),
        insufficient_credits: __('Your workspace has no credits left for this.'),
    })[code] || __('The Agent couldn’t be saved. Reload the page and try again.');
}

/** Why the Agent's page could not load (17/11): not the owner (403), else the network or the server. */
export function loadFailure(error) {
    const status = error?.response?.status;
    return status === 401 || status === 403 || error?.response?.data?.code === 'workspace_owner_required' ? 'owner' : 'network';
}

/** How many more Agents the plan allows: null = no limit. */
export function left(cap, count) {
    return cap === null || cap === undefined ? null : Math.max(0, cap - count);
}

/** The title of a connector action (17/11): its description, else its code in words (GMAIL_SEND_EMAIL → « Send email »). */
export function actionTitle(action, toolkit = '') {
    if (action?.description) return action.description;
    const prefix = `${toolkit}_`.toUpperCase();
    const slug = String(action?.slug || '');
    const words = (slug.toUpperCase().startsWith(prefix) && slug.length > prefix.length ? slug.slice(prefix.length) : slug).replace(/_/g, ' ').toLowerCase();
    return words.charAt(0).toUpperCase() + words.slice(1);
}

/** What an Agent made from scratch may do in Portia until the owner says otherwise: everything, like the platform's. */
export function accessDefaults() {
    return { folders: 'write', pages: 'write', library: 'write', documents: 'write', media: 'write', documents_scope: 'workspace' };
}

/** What only an Agent made from scratch carries (14/11, step 2): the owner sets it all, the engine aside. */
export function scratchOf(agent, scratch) {
    return {
        // None ticked for a new one (14/11, seen on screen: sixteen media actions ticked ahead, and each one costs at every run).
        model: agent?.model || scratch?.models?.[0]?.id || '', tools: agent ? (agent.tools ?? null) : [],
        gestures: [...(agent?.gestures || [])], gestures_ask: [...(agent?.gestures_ask || [])],
        connectors: [...(agent?.connectors || [])], connector_actions: { ...(agent?.connector_actions || {}) },
        portia_access: { ...accessDefaults(), ...(agent?.portia_access || {}) }, mcp: agent?.mcp === true, run_budget: agent?.run_budget ?? '',
    };
}

/**
 * The form of an Agent: a new one, made from scratch when the platform offers it (14/11: the owner is not
 * limited to the administrator's models), else on the first starting model; or one already made.
 */
export function draftOf(agent, models, scratch = null) {
    if (agent) {
        return {
            id: agent.id, revision: agent.revision, template_id: agent.template_id, name: agent.name, role: agent.role, usage: agent.usage,
            instructions: agent.instructions, automation: agent.automation, max_credits: agent.max_credits ?? '', status: agent.status,
            ...(agent.template_id ? {} : scratchOf(agent, scratch)),
        };
    }

    const fromScratch = (scratch?.models || []).length > 0;
    if (!fromScratch && models[0]?.sheet) return copyOf(models[0], scratch);
    return {
        id: null, key: crypto.randomUUID(), template_id: fromScratch ? '' : models[0]?.id || '', copy_of: '', name: '', role: '', usage: '', instructions: '',
        automation: false, max_credits: '', status: true, ...(fromScratch ? scratchOf(null, scratch) : {}),
    };
}

/**
 * A starting model copied into a new sheet (14/11, step 3): everything it says becomes the owner's to change,
 * and the Agent keeps the engine of the model.
 */
export function copyOf(model, scratch) {
    const sheet = model.sheet || {};
    return {
        id: null, key: crypto.randomUUID(), template_id: '', copy_of: model.id,
        name: sheet.name || '', role: sheet.role || '', usage: sheet.usage || '', instructions: sheet.instructions || '',
        automation: sheet.automation === true, max_credits: sheet.max_credits ?? '', status: true,
        ...scratchOf(sheet, scratch),
    };
}

/** A sheet the chat wrote (agent_sheet), as a new one on this page (14/11). */
export function sketched(sheet, scratch) {
    return {
        id: null, key: crypto.randomUUID(), template_id: '', copy_of: '',
        name: sheet.name || '', role: sheet.role || '', usage: sheet.usage || '', instructions: sheet.instructions || '',
        automation: sheet.automation === true, max_credits: sheet.run_budget ?? '', status: true,
        ...scratchOf({ ...sheet, connector_actions: {} }, scratch),
    };
}

/** Where the chat's card leaves its sheet for this page: the same tab, read once. */
export const CHAT_SHEET = 'agent-sheet-from-chat';

/** The sheet the chat's card left, with the conversation to go back to; null when none (or unreadable). */
export function takeChatSheet(storage = window.sessionStorage) {
    try {
        const kept = JSON.parse(storage.getItem(CHAT_SHEET) || 'null');
        storage.removeItem(CHAT_SHEET);
        return kept?.sheet ? kept : null;
    } catch (_) {
        return null;
    }
}

/**
 * A link from elsewhere (the Processes chat, lot 4) asks for a new Agent: ?agent=new, with a name, what
 * it is for, and « alone » when a process needs it to work unattended. Null when the link asks nothing.
 */
export function asked(search) {
    const params = new URLSearchParams(search || '');
    if (params.get('agent') !== 'new') return null;

    return {
        name: (params.get('name') || '').trim().slice(0, 120),
        usage: (params.get('usage') || '').trim().slice(0, 500),
        alone: params.get('alone') === '1',
    };
}

/** What is sent: where the Agent lives and what it runs on are never the owner's to say. */
export function bodyOf(draft) {
    return {
        template_id: draft.template_id, name: draft.name.trim(), role: draft.role.trim(), usage: draft.usage.trim(),
        instructions: draft.instructions.trim(), status: draft.status,
        automation: { enabled: draft.automation, max_credits: draft.automation ? Number(draft.max_credits) || null : null },
        ...(draft.id ? { revision: draft.revision } : {}),
        ...(draft.template_id ? {} : {
            ...(draft.copy_of && !draft.id ? { copy_of: draft.copy_of } : {}),
            model: draft.model, ...(draft.tools === null ? {} : { tools: draft.tools }),
            gestures: draft.gestures, gestures_ask: draft.gestures_ask.filter((name) => draft.gestures.includes(name)),
            connectors: draft.connectors, connector_actions: draft.connector_actions, portia_access: draft.portia_access,
            mcp: { accepts: draft.mcp }, ...(Number(draft.run_budget) > 0 ? { run_budget: Number(draft.run_budget) } : {}),
        }),
    };
}

/**
 * The « Agents » tab of the workspace page (11/11, lot 3): the owner's own Agents beside the others, opened to
 * members there. Making or changing one happens on its own page since 14/11 (agentBuilder below).
 */
export function ownedAgents() {
    return {
        loaded: false,
        available: false,
        agents: [],
        models: [],
        scratch: { models: [], connectors: [] },
        cap: 0,

        async load() {
            try {
                this.apply((await api.get('/missions/owned-agents')).data);
                this.available = true;
            } catch (_) {
                this.available = false;
            }
            this.loaded = true;
            this.openAsked();
        },

        /** A link from the Processes chat (?agent=new&name=…) goes on to the Agent's page, with what it asked. */
        openAsked() {
            // Back from the Agent's page: say it is done, once.
            const back = new URLSearchParams(window.location.search).get('agent');
            if (back === 'made' || back === 'saved') {
                window.history.replaceState({}, '', window.location.pathname + window.location.hash);
                window.toast?.success(back === 'made' ? __('The Agent is made. Open it to members below.') : __('The Agent is saved.'));
                return;
            }
            const link = asked(window.location.search);
            if (!link || !this.available || !this.canCreate) return;
            const params = new URLSearchParams({ name: link.name, usage: link.usage, ...(link.alone ? { alone: '1' } : {}) });
            window.location.href = `/app/workspace/agents/new?${params}`;
        },

        apply(data) {
            this.agents = data.agents || [];
            this.models = data.models || [];
            this.scratch = data.scratch || { models: [], connectors: [] };
            this.cap = data.cap ?? null;
        },

        get left() { return left(this.cap, this.agents.length); },
        get canCreate() { return (this.models.length > 0 || this.scratch.models.length > 0) && this.left !== 0; },
        /** The owner's own Agent of that id, or null: its card then offers to change and remove it. */
        mine(id) { return this.agents.find((agent) => agent.id === id) || null; },
        /** On pause, an Agent is offered to nobody, so it has no card: it is listed apart. */
        get paused() { return this.agents.filter((agent) => !agent.status); },

        /** The Agent the delete window asks about (17/11): it takes its routines with it, and the window says so. */
        removing: null,
        async remove(agent) {
            this.removing = null;
            if (!agent) return;
            try {
                this.apply((await api.post(`/missions/owned-agents/${agent.id}/delete`)).data);
                window.Alpine?.store('agentAccess')?.load();
            } catch (error) {
                window.toast?.error(refusal(error?.response?.data?.code || error?.code));
            }
        },
    };
}

/**
 * The Portia actions by kind (14/11, Yves: « classe les outils par catégorie »), in the order the sheet shows
 * them; an action not listed here falls in « Other ».
 */
export const TOOL_GROUPS = [
    ['documents', ['read_selected_document', 'render_deliverable']],
    ['media', ['list_media_models', 'generate_image', 'generate_video', 'generate_voice', 'generate_music', 'render_card']],
    ['montage', ['mount_takes', 'keep_output', 'render_timeline', 'review_cut', 'read_timeline']],
    ['production', ['estimate_production', 'choose_tier']],
    ['work', ['read_work']],
];

/** The actions of a model, grouped by kind; empty kinds left out. */
export function groupTools(tools) {
    const known = new Set(TOOL_GROUPS.flatMap(([, names]) => names));
    const groups = TOOL_GROUPS.map(([key, names]) => ({ key, tools: names.map((name) => tools.find((tool) => tool.name === name)).filter(Boolean) }));
    groups.push({ key: 'other', tools: tools.filter((tool) => !known.has(tool.name)) });
    return groups.filter((group) => group.tools.length);
}

/** The first sentence of an action's description, without the note written for the engine. */
export function shortDescription(text) {
    return String(text || '').replace(/^Agent Claude seulement\s*:\s*/i, '').split(/(?<=\.)\s/)[0];
}

/** The gestures, in the order the sheet lists them. */
export const GESTURES = ['folder_give_task', 'folder_request_approval', 'folder_notify', 'folder_create_subfolders'];

/** Open the sheet on the Agent's page (« Edit in detail », or where the chat has no right pane). */
export function openOnPage(sheet) {
    try {
        window.sessionStorage.setItem(CHAT_SHEET, JSON.stringify({ sheet, back: window.location.pathname }));
    } catch (_) {
        window.toast?.error(__('The sheet couldn’t be opened. Try again.'));
        return;
    }
    window.location.href = '/app/workspace/agents/new?from=chat';
}

/** Instructions as the pane lists them: numbered steps keep their number, Markdown marks go. */
export function stepsOf(text) {
    return String(text || '').split(/\r?\n/).map((line) => line.trim()).filter(Boolean).map((line) => {
        const numbered = line.match(/^(\d+)[.)]\s+(.*)$/);
        const said = (numbered ? numbered[2] : line.replace(/^[-*•]\s+/, '')).replace(/\*\*|__|`/g, '');
        return { n: numbered ? numbered[1] : null, text: said };
    });
}

/** How each level of access reads in the pane, with the icon of the permission choice (permission-choice.twig). */
export const ACCESS_LEVELS = {
    write: { icon: 'ti-circle-check', tone: 'text-success', label: () => __('Can change') },
    read: { icon: 'ti-eye', tone: 'text-content', label: () => __('Read only') },
    ask: { icon: 'ti-hand-stop', tone: 'text-content', label: () => __('With approval') },
    none: { icon: 'ti-ban', tone: 'text-content-dimmed', label: () => __('No access') },
};

/**
 * The chat's card of a sheet it wrote (agent_sheet, 14/11): name, use, and « See the sheet », which opens the right
 * pane. The first time a card shows, the pane opens by itself (Yves: « dès que l'agent propose des configs la barre
 * de droite s'ouvre »). The chat never makes the Agent itself.
 */
export function agentSheetCard(part, live = true) {
    let result = null;
    try { result = JSON.parse(part?.result || 'null'); } catch (_) { result = null; }
    return {
        sheet: result?.status === 'prepared' ? result.sheet : null,
        reason: result?.status === 'unavailable' ? __('No AI model of your plan can run an Agent yet: an administrator sets it up.') : '',
        init() {
            if (this.sheet && opensAlone(live)) this.$store.agentSheet?.offer(this.sheet, part?.call_id || part?.id || JSON.stringify(this.sheet));
        },
        open(sheet = this.sheet) {
            if (!this.$store.agentSheet?.show(sheet)) openOnPage(sheet);
        },
        /** Its connectors by name (« Google Drive, Outlook »), as the pane shows them; the code until the pane has loaded. */
        get connectorNames() {
            return (this.sheet?.connectors || []).map((toolkit) => this.$store.agentSheet?.connector?.(toolkit)?.label || toolkit).join(', ');
        },
    };
}

/**
 * The right pane of the Chat with the sheet the chat wrote (14/11): read it whole, set the credits a run may
 * spend, make the Agent, or open it on its page to change it in detail. Changes are asked in the chat.
 */
export function agentSheetPane() {
    return {
        sheet: null,
        draft: null,
        scratch: { models: [], connectors: [] },
        agents: [],
        loaded: false,
        failed: false,
        saving: false,
        made: null,
        readAll: false,
        offered: new Set(),
        resizable: false,

        // The panel reopens the last pane it showed: this one has nothing to show until the chat writes a sheet (14/11).
        init() {
            if (sidebar.isOpen('agent-sheet') && !this.sheet) sidebar.close();
        },

        /** A card showed: the pane opens once for each sheet the chat wrote. */
        async offer(sheet, key) {
            if (this.offered.has(key)) return;
            this.offered.add(key);
            // An Agent already made from this sheet (the page reloaded): no pane by itself, no second « Make » (14/11).
            await this.load();
            if (!this.existing(sheet)) this.show(sheet);
        },
        show(sheet) {
            if (!sidebar.hasPane('agent-sheet')) return false;
            // Wider on demand (14/11, Yves: « rend la panel agrandissable »): the panel's shared handle, as Meetings.
            if (!this.resizable) {
                this.resizable = true;
                resizablePanel({ handle: document.getElementById('sidebar-resizer'), property: '--sidebar-width', key: 'avatawork:agent-sheet:width',
                    min: 360, free: 560, initial: 440, active: () => sidebar.isOpen('agent-sheet') });
            }
            this.sheet = sheet;
            this.made = null;
            this.readAll = false;
            this.prepare();
            sidebar.open('agent-sheet');
            return true;
        },
        async load() {
            if (this.loaded) return;
            try {
                const data = (await api.get('/missions/owned-agents')).data;
                this.scratch = data.scratch || { models: [], connectors: [] };
                this.agents = data.agents || [];
            } catch (_) {
                this.failed = true;
            }
            this.loaded = true;
        },
        /** The owner's Agent of the same name, if this sheet was already made. */
        existing(sheet) {
            const name = String(sheet?.name || '').trim().toLowerCase();
            return name ? this.agents.find((agent) => String(agent.name || '').trim().toLowerCase() === name) || null : null;
        },
        async prepare() {
            await this.load();
            const made = this.existing(this.sheet);
            this.made = made ? { id: made.id, name: made.name, already: true } : null;
            this.draft = this.sheet ? sketched(this.sheet, this.scratch) : null;
        },

        get model() { return this.scratch.models.find((model) => model.id === this.draft?.model) || null; },
        get actions() { return (this.model?.tools || []).filter((tool) => (this.draft?.tools || []).includes(tool.name)); },
        connector(toolkit) {
            return this.scratch.connectors.find((item) => item.toolkit === toolkit) || { toolkit, label: toolkit, logo: null, connected: false };
        },
        level(domain) { return ACCESS_LEVELS[this.draft?.portia_access?.[domain]] || ACCESS_LEVELS.write; },
        asks(gesture) { return (this.draft?.gestures_ask || []).includes(gesture); },
        /** Its job as steps: « 1. … » lines numbered, any other line as it is. */
        get steps() { return stepsOf(this.draft?.instructions); },
        get budgetMissing() { return !!this.draft?.automation && !(Number(this.draft.run_budget) > 0); },

        async make() {
            if (this.saving || !this.draft || this.budgetMissing) return;
            this.saving = true;
            const draft = { ...this.draft, max_credits: this.draft.automation ? this.draft.run_budget : '' };
            const before = new Set(this.agents.map((agent) => agent.id));
            try {
                const data = (await api.post('/missions/owned-agents', bodyOf(draft), { headers: { 'Idempotency-Key': draft.key } })).data;
                this.agents = data.agents || [];
                this.made = this.agents.find((agent) => !before.has(agent.id)) || { id: null, name: draft.name };
            } catch (error) {
                window.toast?.error(refusal(error?.response?.data?.code || error?.code));
            } finally {
                this.saving = false;
            }
        },
        editOnPage() { openOnPage({ ...this.sheet, run_budget: this.draft?.run_budget || null }); },
    };
}

/**
 * The page where the owner makes or changes an Agent (14/11, after Claude Console): « What do you want to
 * build? » (describe it, or pick a model), then the sheet in sections. Everything is the owner's within the
 * plan; where it runs never shows.
 */
export function agentBuilder(agentId = null) {
    return {
        loaded: false,
        failed: false,
        step: agentId ? 'sheet' : 'start',
        agents: [],
        models: [],
        scratch: { models: [], connectors: [] },
        cap: null,
        draft: null,
        saving: false,
        // The conversation the sheet came from (14/11: Agents are made by talking in the Chat).
        chatBack: null,
        connectorActions: {},
        connectorQuery: {},
        connectorOpen: {},
        adding: false,
        gestures: GESTURES,

        async init() {
            try {
                this.apply((await api.get('/missions/owned-agents')).data);
            } catch (error) {
                this.failed = loadFailure(error);
                this.loaded = true;
                return;
            }
            if (agentId) {
                const agent = this.agents.find((row) => row.id === agentId);
                if (agent) this.draft = draftOf(agent, this.models, this.scratch);
                else this.failed = 'missing';
            } else {
                this.fromChat() || this.fromLink();
            }
            this.loaded = true;
        },

        /** Opened from the chat's card (« Review and make »): its sheet, ready to read and make. */
        fromChat() {
            if (new URLSearchParams(window.location.search).get('from') !== 'chat') return false;
            window.history.replaceState({}, '', window.location.pathname);
            const kept = takeChatSheet();
            if (!kept || !this.scratch.models.length) return false;
            this.draft = sketched(kept.sheet, this.scratch);
            this.chatBack = /^\/app\/chat\/[0-9a-f-]{36}$/.test(kept.back || '') ? kept.back : null;
            this.step = 'sheet';
            return true;
        },

        /** Asked from the Processes chat: a blank sheet with the name and use it gave. */
        fromLink() {
            const params = new URLSearchParams(window.location.search);
            if (!params.get('name') && !params.get('usage')) return;
            window.history.replaceState({}, '', window.location.pathname);
            if (!this.blank()) return;
            this.draft.name = (params.get('name') || '').slice(0, 120);
            this.draft.usage = (params.get('usage') || '').slice(0, 500);
            this.draft.automation = params.get('alone') === '1';
        },

        apply(data) {
            this.agents = data.agents || [];
            this.models = data.models || [];
            this.scratch = data.scratch || { models: [], connectors: [] };
            this.cap = data.cap ?? null;
        },

        get left() { return left(this.cap, this.agents.length); },
        get full() { return !agentId && this.left === 0; },
        get own() { return this.draft !== null && !this.draft.template_id; },

        // The ways in on this page: blank, a model (a description goes to the Chat).
        blank() {
            if (!this.scratch.models.length) return false;
            this.draft = { ...draftOf(null, [], this.scratch), copy_of: '' };
            this.step = 'sheet';
            return true;
        },
        fromModel(model) {
            this.draft = copyOf(model, this.scratch);
            this.step = 'sheet';
            window.scrollTo({ top: 0 });
        },
        // The model, and what it can do in Portia.
        modelChoices() {
            const models = this.scratch.models;
            const mine = this.draft?.model;
            return mine && !models.some((model) => model.id === mine) ? [...models, { id: mine, label: mine, tools: [] }] : models;
        },
        toolList() { return this.modelChoices().find((model) => model.id === this.draft?.model)?.tools || []; },
        toolOn(name) { return this.draft.tools === null || this.draft.tools.includes(name); },
        toolCount() { return this.draft.tools === null ? this.toolList().length : this.toolList().filter((tool) => this.draft.tools.includes(tool.name)).length; },
        toggleTool(name, on) {
            const all = this.toolList().map((tool) => tool.name);
            const current = this.draft.tools === null ? all : this.draft.tools;
            this.draft.tools = on ? [...new Set([...current, name])] : current.filter((value) => value !== name);
        },
        short(text) { return shortDescription(text); },
        toolGroups() { return groupTools(this.toolList()); },
        groupLabel(key) {
            return ({
                documents: __('Documents'), media: __('Images, videos and sounds'), montage: __('Film editing'),
                production: __('Production'), work: __('Follow-up of the work'), other: __('Other'),
            })[key] || key;
        },
        groupAllOn(group) { return group.tools.every((tool) => this.toolOn(tool.name)); },
        toggleGroup(group) {
            const on = !this.groupAllOn(group);
            group.tools.forEach((tool) => this.toggleTool(tool.name, on));
        },

        // With the team.
        gestureMode(name) { return !this.draft.gestures.includes(name) ? 'off' : (this.draft.gestures_ask.includes(name) ? 'ask' : 'on'); },
        setGestureMode(name, mode) {
            this.draft.gestures = mode === 'off' ? this.draft.gestures.filter((value) => value !== name) : [...new Set([...this.draft.gestures, name])];
            this.draft.gestures_ask = mode === 'ask' ? [...new Set([...this.draft.gestures_ask, name])] : this.draft.gestures_ask.filter((value) => value !== name);
        },

        // The connectors' permission choice (snippets/permission-choice.twig) speaks always / ask / never (/ read).
        gesturePermission(name) { return { off: 'never', on: 'always', ask: 'ask' }[this.gestureMode(name)]; },
        setGesturePermission(name, choice) { this.setGestureMode(name, { never: 'off', always: 'on', ask: 'ask' }[choice]); },
        accessPermission(domain) { return { none: 'never', read: 'read', ask: 'ask', write: 'always' }[this.draft.portia_access[domain]] || 'always'; },
        setAccessPermission(domain, choice) { this.draft.portia_access[domain] = { never: 'none', read: 'read', ask: 'ask', always: 'write' }[choice]; },

        // Connectors, each with its actions; none ticked means all of them.
        connector(toolkit) { return this.scratch.connectors.find((row) => row.toolkit === toolkit) || { toolkit, label: toolkit, logo: null }; },
        addable() { return this.scratch.connectors.filter((row) => !this.draft.connectors.includes(row.toolkit)); },
        addConnector(toolkit) {
            this.draft.connectors = [...new Set([...this.draft.connectors, toolkit])];
            this.adding = false;
        },
        removeConnector(toolkit) {
            this.draft.connectors = this.draft.connectors.filter((value) => value !== toolkit);
            const actions = { ...this.draft.connector_actions };
            delete actions[toolkit];
            this.draft.connector_actions = actions;
        },
        async toggleConnectorOpen(toolkit) {
            this.connectorOpen = { ...this.connectorOpen, [toolkit]: !this.connectorOpen[toolkit] };
            if (!this.connectorOpen[toolkit] || this.connectorActions[toolkit]) return;
            try { this.connectorActions = { ...this.connectorActions, [toolkit]: (await api.get('/missions/owned-agents', { toolkit })).data.data || [] }; }
            catch (_) { this.connectorActions = { ...this.connectorActions, [toolkit]: [] }; }
        },
        shownConnectorActions(toolkit) {
            const needle = (this.connectorQuery[toolkit] || '').trim().toLowerCase();
            return (this.connectorActions[toolkit] || []).filter((action) => !needle || `${action.slug} ${action.description}`.toLowerCase().includes(needle));
        },
        actionTitle,
        connectorActionOn(toolkit, slug) {
            const chosen = this.draft.connector_actions?.[toolkit];
            return !Array.isArray(chosen) || chosen.includes(slug);
        },
        toggleConnectorAction(toolkit, slug, on) {
            const all = (this.connectorActions[toolkit] || []).map((action) => action.slug);
            const current = Array.isArray(this.draft.connector_actions?.[toolkit]) ? this.draft.connector_actions[toolkit] : all;
            this.draft.connector_actions = { ...this.draft.connector_actions, [toolkit]: on ? [...new Set([...current, slug])] : current.filter((value) => value !== slug) };
        },
        setConnectorActions(toolkit, which) {
            const all = this.connectorActions[toolkit] || [];
            const actions = { ...this.draft.connector_actions };
            if (which === 'all') delete actions[toolkit];
            else actions[toolkit] = which === 'reads' ? all.filter((action) => action.read_only).map((action) => action.slug) : [];
            this.draft.connector_actions = actions;
        },
        connectorSummary(toolkit) {
            const chosen = this.draft.connector_actions?.[toolkit];
            if (!Array.isArray(chosen)) return __('All its actions');
            const total = this.connectorActions[toolkit]?.length;
            return __(':count actions').replace(':count', total ? `${chosen.length} / ${total}` : chosen.length);
        },

        async submit() {
            if (this.saving || !this.draft) return;
            this.saving = true;
            const draft = this.draft;
            try {
                const url = draft.id ? `/missions/owned-agents/${draft.id}` : '/missions/owned-agents';
                await api.post(url, bodyOf(draft), draft.id ? {} : { headers: { 'Idempotency-Key': draft.key } });
                window.location.href = `/app/workspace?agent=${draft.id ? 'saved' : 'made'}#agents`;
            } catch (error) {
                window.toast?.error(refusal(error?.response?.data?.code || error?.code));
                this.saving = false;
            }
        },
    };
}
