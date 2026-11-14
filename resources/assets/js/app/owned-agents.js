import api from './agent-api.js';
import { __ } from '../base/translate.js';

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
    })[code] || __('The Agent couldn’t be saved. Reload the page and try again.');
}

/** How many more Agents the plan allows: null = no limit. */
export function left(cap, count) {
    return cap === null || cap === undefined ? null : Math.max(0, cap - count);
}

/** What an Agent made from scratch may do in Portia until the owner says otherwise: everything, like the platform's. */
export function accessDefaults() {
    return { folders: 'write', pages: 'write', library: 'write', documents: 'write', media: 'write', documents_scope: 'workspace' };
}

/** What only an Agent made from scratch carries (14/11, step 2): the owner sets it all, the engine aside. */
function scratchOf(agent, scratch) {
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
 * The Agents the owner of a shared workspace makes (11/11, lot 3): one store for the « Your Agents »
 * block of the workspace page. A member, or a personal workspace, is refused by the server: the
 * block then stays hidden.
 */
export function ownedAgents() {
    return {
        loaded: false,
        available: false,
        agents: [],
        models: [],
        scratch: { models: [], connectors: [] },
        cap: 0,
        draft: null,
        saving: false,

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

        /** Once: the form opens on what the link asked, and the address is cleaned so a reload asks nothing. */
        openAsked() {
            const link = asked(window.location.search);
            if (!link) return;
            window.history.replaceState({}, '', window.location.pathname + window.location.hash);
            if (!this.available || !this.canCreate) return;
            // The form lives in the « Agents » tab of the page.
            window.dispatchEvent(new CustomEvent('workspace-tab', { detail: 'agents' }));
            this.edit();
            this.draft.name = link.name;
            this.draft.usage = link.usage;
            this.draft.automation = link.alone && (!this.draft.template_id || this.modelOf(this.draft.template_id)?.automation === true);
            this.reveal();
        },

        /**
         * Brings the block into view once it is drawn: it sits far down the page, and is still hidden
         * at the moment the link is read (seen on screen, 12/11: the page stayed at its top).
         */
        reveal(tries = 20) {
            const block = document.querySelector('[data-testid="owned-agents"]');
            if (block?.offsetParent) {
                block.scrollIntoView({ block: 'start', behavior: 'smooth' });
                document.getElementById('owned-agent-name')?.focus({ preventScroll: true });
            } else if (tries > 0) {
                setTimeout(() => this.reveal(tries - 1), 150);
            }
        },

        apply(data) {
            this.agents = data.agents || [];
            this.models = data.models || [];
            this.scratch = data.scratch || { models: [], connectors: [] };
            this.cap = data.cap ?? null;
        },

        // An Agent made from scratch (14/11, step 2): the sheet's own choices.
        get fromScratch() { return this.draft !== null && !this.draft.template_id; },
        /** The plan's models; a copied model's own one too when the platform has no base for it yet. */
        modelChoices() {
            const models = this.scratch.models;
            const own = this.draft?.model;
            return own && !models.some((model) => model.id === own) ? [...models, { id: own, label: own, tools: [] }] : models;
        },
        scratchModel() { return this.modelChoices().find((model) => model.id === this.draft?.model) || null; },
        startFromScratch() {
            Object.assign(this.draft, { template_id: '', copy_of: '', ...scratchOf(null, this.scratch) });
        },
        startFromModel(model) {
            const copy = copyOf(model, this.scratch);
            Object.assign(this.draft, { ...copy, key: this.draft.key });
        },
        actionOn(name) { return this.draft.tools === null || this.draft.tools.includes(name); },
        toggleTool(name, on) {
            const all = (this.scratchModel()?.tools || []).map((tool) => tool.name);
            const current = this.draft.tools === null ? all : this.draft.tools;
            this.draft.tools = on ? [...new Set([...current, name])] : current.filter((value) => value !== name);
        },
        gestureMode(name) { return !this.draft.gestures.includes(name) ? 'off' : (this.draft.gestures_ask.includes(name) ? 'ask' : 'on'); },
        setGestureMode(name, mode) {
            this.draft.gestures = mode === 'off' ? this.draft.gestures.filter((value) => value !== name) : [...new Set([...this.draft.gestures, name])];
            this.draft.gestures_ask = mode === 'ask' ? [...new Set([...this.draft.gestures_ask, name])] : this.draft.gestures_ask.filter((value) => value !== name);
        },
        toggleConnector(toolkit, on) {
            this.draft.connectors = on ? [...new Set([...this.draft.connectors, toolkit])] : this.draft.connectors.filter((value) => value !== toolkit);
        },
        // A connector's actions, as on the platform's sheet: none ticked means all of them.
        connectorActions: {},
        connectorQuery: {},
        async loadConnectorActions(toolkit) {
            if (this.connectorActions[toolkit]) return;
            try { this.connectorActions = { ...this.connectorActions, [toolkit]: (await api.get('/missions/owned-agents', { toolkit })).data.data || [] }; }
            catch (_) { this.connectorActions = { ...this.connectorActions, [toolkit]: [] }; }
        },
        shownConnectorActions(toolkit) {
            const needle = (this.connectorQuery[toolkit] || '').trim().toLowerCase();
            return (this.connectorActions[toolkit] || []).filter((action) => !needle || `${action.slug} ${action.description}`.toLowerCase().includes(needle));
        },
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
        connectorCount(toolkit) {
            const chosen = this.draft.connector_actions?.[toolkit];
            return Array.isArray(chosen) ? `${chosen.length}${this.connectorActions[toolkit] ? ' / ' + this.connectorActions[toolkit].length : ''}` : null;
        },

        get left() { return left(this.cap, this.agents.length); },
        get canCreate() { return (this.models.length > 0 || this.scratch.models.length > 0) && this.left !== 0; },
        modelOf(id) { return this.models.find((model) => model.id === id) || null; },
        /** The owner's own Agent of that id, or null: its card then offers to change and remove it. */
        mine(id) { return this.agents.find((agent) => agent.id === id) || null; },
        /** On pause, an Agent is offered to nobody, so it has no card: it is listed apart. */
        get paused() { return this.agents.filter((agent) => !agent.status); },

        edit(agent = null) { this.draft = draftOf(agent, this.models, this.scratch); },

        async submit() {
            if (this.saving || !this.draft) return;
            this.saving = true;
            const draft = this.draft;
            try {
                const url = draft.id ? `/missions/owned-agents/${draft.id}` : '/missions/owned-agents';
                this.apply((await api.post(url, bodyOf(draft), draft.id ? {} : { headers: { 'Idempotency-Key': draft.key } })).data);
                this.draft = null;
                window.toast?.success(draft.id ? __('The Agent is saved.') : __('The Agent is made. Open it to members below.'));
                // The « Agents » block under it lists who sees which Agent: the new one joins it.
                window.Alpine?.store('agentAccess')?.load();
            } catch (error) {
                window.toast?.error(refusal(error?.response?.data?.code || error?.code));
            } finally {
                this.saving = false;
            }
        },

        /** Asked twice: an Agent removed takes its routines with it. */
        removing: null,
        async remove(agent) {
            if (this.removing !== agent.id) {
                this.removing = agent.id;
                return;
            }
            this.removing = null;
            try {
                this.apply((await api.post(`/missions/owned-agents/${agent.id}/delete`)).data);
                window.Alpine?.store('agentAccess')?.load();
            } catch (error) {
                window.toast?.error(refusal(error?.response?.data?.code || error?.code));
            }
        },
    };
}
