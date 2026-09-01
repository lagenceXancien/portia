'use strict';

import Alpine from 'alpinejs';
import api from './api.js';

export function initState() {
    Alpine.store('user', window.state.user);
    Alpine.store('workspace', window.state.workspace);
}

/**
 * @param {string} [id] Workspace id; defaults to the current Alpine store workspace.
 * @returns {Promise<void>}
 */
export async function refreshWorkspace(id) {
    const workspaceId = id ?? Alpine.store('workspace')?.id;

    if (!workspaceId) {
        return;
    }

    try {
        const response = await api.get(
            `/workspaces/${workspaceId}`,
            {},
            { errorHandler: false }
        );

        Alpine.store('workspace', response.data);
    } catch {
        // Background refresh — keep stale store data on failure.
    }
}
