import api from './agent-api.js';
import { __ } from '../base/translate.js';

/** What the server refused, in plain words. */
export function refusal(code) {
    return ({
        agent_cap_reached: __('Your plan’s number of Agents is reached.'),
        agent_budget_required: __('Give a budget per run: an Agent that works alone always has one.'),
        agent_template_not_found: __('This starting model is no longer offered. Choose another.'),
        agent_definition_changed: __('This Agent was changed elsewhere. Reload the page and try again.'),
        invalid_agent_definition: __('Give the Agent a name, and keep its instructions under 8,000 characters.'),
        workspace_owner_required: __('Only the owner of a shared workspace makes Agents.'),
    })[code] || __('The Agent couldn’t be saved. Reload the page and try again.');
}

/** How many more Agents the plan allows: null = no limit. */
export function left(cap, count) {
    return cap === null || cap === undefined ? null : Math.max(0, cap - count);
}

/** The form of an Agent: a new one from a starting model, or one already made. */
export function draftOf(agent, models) {
    if (agent) {
        return {
            id: agent.id, revision: agent.revision, template_id: agent.template_id, name: agent.name, role: agent.role, usage: agent.usage,
            instructions: agent.instructions, automation: agent.automation, max_credits: agent.max_credits ?? '', status: agent.status,
        };
    }

    return {
        id: null, key: crypto.randomUUID(), template_id: models[0]?.id || '', name: '', role: '', usage: '', instructions: '',
        automation: false, max_credits: '', status: true,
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
            this.draft.automation = link.alone && this.modelOf(this.draft.template_id)?.automation === true;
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
            this.cap = data.cap ?? null;
        },

        get left() { return left(this.cap, this.agents.length); },
        get canCreate() { return this.models.length > 0 && this.left !== 0; },
        modelOf(id) { return this.models.find((model) => model.id === id) || null; },
        /** The owner's own Agent of that id, or null: its card then offers to change and remove it. */
        mine(id) { return this.agents.find((agent) => agent.id === id) || null; },
        /** On pause, an Agent is offered to nobody, so it has no card: it is listed apart. */
        get paused() { return this.agents.filter((agent) => !agent.status); },

        edit(agent = null) { this.draft = draftOf(agent, this.models); },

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
