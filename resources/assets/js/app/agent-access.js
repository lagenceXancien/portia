import api from './agent-api.js';
import { __ } from '../base/translate.js';

/**
 * The workspace owner's positions and who sees which Agent (trou n°3).
 * One store, read by the « Positions » and « Agents » blocks and by the
 * position menu of each member. Every change saves the whole setting.
 */
export function agentAccess() {
    return {
        loaded: false,
        failed: false,
        positions: [],
        members: {},
        agents: {},
        agentList: [],
        memberList: [],
        draft: null,
        open: null,
        saving: Promise.resolve(),
        turn: 0,

        async load() {
            try {
                this.apply((await api.get('/missions/agent-access')).data);
                this.failed = false;
            } catch (_) {
                this.failed = true;
            }
            this.loaded = true;
        },

        apply(data) {
            this.positions = data.positions || [];
            this.members = Array.isArray(data.members) ? {} : (data.members || {});
            this.agents = Array.isArray(data.agents) ? {} : (data.agents || {});
            this.agentList = data.agent_list || [];
            this.memberList = data.member_list || [];
        },

        save() {
            // A later change is already on screen: an earlier answer must not undo it.
            const turn = ++this.turn;
            this.saving = this.saving.then(() => api.post('/missions/agent-access', {
                positions: this.positions, members: this.members, agents: this.agents,
            })).then(
                (response) => { if (turn === this.turn) this.apply(response.data); },
                () => {
                    window.toast?.error(__('The change couldn’t be saved. Reload the page and try again.'));
                    return this.load();
                },
            );
            return this.saving;
        },

        edit(position = null) {
            this.draft = position ? { ...position } : { id: crypto.randomUUID(), name: '', description: '', isNew: true };
        },

        submitDraft() {
            const name = this.draft.name.trim();
            if (!name) return;
            const position = { id: this.draft.id, name, description: this.draft.description.trim() };
            const index = this.positions.findIndex((item) => item.id === position.id);
            if (index === -1) this.positions.push(position);
            else this.positions.splice(index, 1, position);
            this.draft = null;
            this.save();
        },

        remove(position) {
            this.positions = this.positions.filter((item) => item.id !== position.id);
            for (const [userId, positionId] of Object.entries(this.members)) {
                if (positionId === position.id) delete this.members[userId];
            }
            for (const audience of Object.values(this.agents)) {
                audience.positions = (audience.positions || []).filter((id) => id !== position.id);
            }
            this.save();
        },

        positionOf(userId) {
            return this.members[userId] || '';
        },

        setPosition(userId, positionId) {
            if (positionId) this.members[userId] = positionId;
            else delete this.members[userId];
            this.save();
        },

        member(userId) {
            return this.memberList.find((m) => m.id === userId) || {};
        },

        /** Trou n°5 : the owner changes a member's role; it saves at once. */
        async setRole(userId, role) {
            try {
                this.apply((await api.post('/missions/agent-access/role', { user_id: userId, role })).data);
            } catch (_) {
                window.toast?.error(__('The change couldn’t be saved. Reload the page and try again.'));
                await this.load();
            }
        },

        has(agentId, kind, id) {
            return (this.agents[agentId]?.[kind] || []).includes(id);
        },

        toggle(agentId, kind, id) {
            const audience = this.agents[agentId] || { positions: [], users: [] };
            audience[kind] = this.has(agentId, kind, id)
                ? audience[kind].filter((item) => item !== id)
                : [...(audience[kind] || []), id];
            this.agents[agentId] = { all: audience.all === true, positions: audience.positions || [], users: audience.users || [] };
            this.save();
        },

        /** Open to every member, present and future. */
        isAll(agentId) {
            return this.agents[agentId]?.all === true;
        },

        toggleAll(agentId) {
            const audience = this.agents[agentId] || { positions: [], users: [] };
            this.agents[agentId] = { ...audience, all: !this.isAll(agentId) };
            this.save();
        },

        /** « Media buyer, Bob Martin » or null when the Agent is hidden from every member. */
        audienceOf(agentId) {
            const audience = this.agents[agentId] || {};
            if (audience.all === true) return __('All members');
            const names = [
                ...this.positions.filter((p) => (audience.positions || []).includes(p.id)).map((p) => p.name),
                ...this.memberList.filter((m) => (audience.users || []).includes(m.id)).map((m) => m.name || m.email),
            ];
            return names.length ? names.join(', ') : null;
        },

        countIn(positionId) {
            return Object.values(this.members).filter((id) => id === positionId).length;
        },
    };
}
