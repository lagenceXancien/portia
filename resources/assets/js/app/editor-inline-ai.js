'use strict';

/**
 * Normalize legacy Chunk events and the structured stream-part protocol used
 * by current completion providers.
 */
export function inlineAiStreamDelta(event, rawData = '') {
    if (!['token', 'reasoning-token', 'text-delta', 'reasoning-delta'].includes(event)) {
        return '';
    }

    let payload;
    try {
        payload = JSON.parse(rawData || '{}');
    } catch {
        return '';
    }

    if (event === 'token' || event === 'reasoning-token') {
        return typeof payload?.data === 'string' ? payload.data : '';
    }

    return typeof payload?.delta === 'string' ? payload.delta : '';
}
