'use strict';

/**
 * « My tasks », A.1.2 (22/11/2026): the Chat's Agents waiting for me, an answer,
 * an approval or credits, each one opened in its conversation where its card is.
 */

import Alpine from 'alpinejs';
import api from './api';
import { __ } from '../base/translate';

export function agentsWaitingView() {
    Alpine.data('agentsWaiting', () => ({
        agents: [],

        async init() {
            try {
                const response = await api.get('/missions?waiting=1');
                this.agents = response.data?.data ?? [];
            } catch {
                this.agents = [];
            }
        },

        why(agent) {
            return {
                waiting_approval: __('Waits for your approval to go on.'),
                waiting_user: __('Waits for your answer to go on.'),
                waiting_budget: __('Has used its whole budget: add credits for it to go on.'),
            }[agent.status] || '';
        },

        href(agent) {
            return agent.conversation_id ? `/app/chat/${agent.conversation_id}` : `/app/missions?mission_id=${agent.id}`;
        },
    }));
}
