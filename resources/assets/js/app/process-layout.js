'use strict';

// The blocks of a process in reading order (11/11): the folder's steps and the list's process window read it.

/**
 * The blocks in the order a person reads them (11/11): from the start along the arrows, each phase
 * kept in one piece. Following the arrows alone mixed the blocks of two ways side by side, one of
 * each in turn.
 */
export function readingOrder(process) {
    const order = [];
    const queue = [process.nodes.find((node) => node.type === 'start')?.id];
    while (queue.length) {
        const current = queue.shift();
        if (!current || order.includes(current)) continue;
        order.push(current);
        // The blocks started together come before what follows them, « Then » (11/11).
        const leaving = process.edges.filter((edge) => edge.from === current);
        [...leaving.filter((edge) => edge.port !== 'after'), ...leaving.filter((edge) => edge.port === 'after')].forEach((edge) => queue.push(edge.to));
    }
    const listed = order
        .map((id) => process.nodes.find((node) => node.id === id))
        .filter((node) => node && node.type !== 'start' && node.type !== 'end');
    const phases = new Map();
    listed.forEach((node) => {
        const key = (node.config?.phase || '').trim().toLowerCase();
        phases.set(key, [...(phases.get(key) || []), node]);
    });
    return [...phases.values()].flat();
}
