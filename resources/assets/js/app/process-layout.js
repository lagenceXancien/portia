'use strict';

// The drawing of a process, laid out on its own from top to bottom (07/11): each block below the
// one before it, the ways out of a yes / no, a choice, « the first to come » or « at the same
// time » side by side, a « + » wherever a block may go, and « Go to » where an arrow leads back
// to a block already drawn. The process itself (blocks and arrows) is unchanged: only its look.

export const CARD = { width: 264, height: 92 };
export const LEAF = { width: 280, height: 36 };
const COLUMN = 300;
const GAP = 64;

/** The blocks that go on through several ways at once, each drawn as a branch. */
const FORKS = ['race', 'together'];

/** The way a block mostly goes on: the arrow an inserted block takes over. */
export function mainPort(type) {
    if (type === 'approval' || type === 'client' || type === 'if') return 'yes';
    if (type === 'choice') return 'option-0';
    if (type === 'together' || type === 'each') return 'after';
    return 'next';
}

/** True when a block may be moved or copied alone: it has a single way on. */
export const isLinear = (type) => !['approval', 'client', 'if', 'choice', 'race', 'together', 'each', 'start', 'end'].includes(type);

/** The ways out of a block, in order: each with where it leads, if anywhere. */
export function slotsOf(node, edges) {
    return ways(node, edges).map((slot, index) => ({ ...slot, index }));
}

function ways(node, edges) {
    const out = edges.filter((edge) => edge.from === node.id);
    const to = (port) => out.find((edge) => edge.port === port)?.to ?? null;
    if (node.type === 'end') return [];
    // The client may also refuse (11/11): a third way beside yes and no.
    if (node.type === 'client') return [{ port: 'yes', to: to('yes') }, { port: 'no', to: to('no') }, { port: 'refused', to: to('refused') }];
    if (node.type === 'approval' || node.type === 'if') {
        return [{ port: 'yes', to: to('yes') }, { port: 'no', to: to('no') }];
    }
    if (node.type === 'choice') {
        return (node.config?.options || []).map((option, index) => ({ port: `option-${index}`, to: to(`option-${index}`), option }));
    }
    // « For each » (08/11): the blocks it repeats, beside, then « Then ».
    if (node.type === 'each') return [{ port: 'next', to: to('next'), branch: true }, { port: 'after', to: to('after'), after: true }];
    const nexts = out.filter((edge) => edge.port === 'next');
    if (FORKS.includes(node.type) || nexts.length > 1) {
        // Each branch, then always one more « + » to add a branch; never fewer than two for a fork.
        const branches = nexts.map((edge) => ({ port: 'next', to: edge.to, branch: true }));
        const wanted = FORKS.includes(node.type) ? Math.max(2, branches.length + 1) : branches.length;
        while (branches.length < wanted) branches.push({ port: 'next', to: null, branch: true });
        return node.type === 'together' ? [...branches, { port: 'after', to: to('after'), after: true }] : branches;
    }
    return [{ port: 'next', to: to('next') }];
}

/** The tree drawn from the start: a block reached a second time is a « Go to » leaf. */
function grow(nodes, edges) {
    const byId = Object.fromEntries(nodes.map((node) => [node.id, node]));
    const seen = new Set();
    const tree = (id) => {
        seen.add(id);
        const node = byId[id];
        const slots = slotsOf(node, edges);
        const item = { kind: 'node', id, node, branches: [], next: null, after: null };
        const leaf = (slot) => {
            if (slot.to === null) return { kind: 'add', from: id, port: slot.port, slot };
            if (seen.has(slot.to) || !byId[slot.to]) return { kind: 'jump', from: id, port: slot.port, to: slot.to, slot };
            return null;
        };
        const child = (slot) => leaf(slot) || { ...tree(slot.to), slot };
        // « Then » first, so that a branch leading to the same block goes to it rather than taking it.
        const after = slots.find((slot) => slot.after);
        if (after) item.after = child(after);
        const others = slots.filter((slot) => !slot.after);
        if (others.length === 1 && !others[0].branch && others[0].port === 'next') {
            item.next = child(others[0]);
        } else {
            item.branches = others.map(child);
        }
        return item;
    };
    const roots = [tree('start')];
    // Blocks no arrow reaches yet are drawn apart, to the right.
    nodes.forEach((node) => { if (!seen.has(node.id)) roots.push(tree(node.id)); });
    return roots;
}

const leafWidth = 1;
function width(item) {
    if (item.kind !== 'node') return leafWidth;
    const own = item.next ? width(item.next) : item.branches.reduce((sum, branch) => sum + width(branch), 0);
    return Math.max(1, own, item.after ? width(item.after) : 0);
}

function height(item) {
    if (item.kind !== 'node') return LEAF.height;
    const card = item.node.type === 'end' ? LEAF.height : CARD.height;
    const below = item.next ? GAP + height(item.next)
        : item.branches.length ? GAP + Math.max(...item.branches.map(height)) : 0;
    return card + below + (item.after ? GAP + height(item.after) : 0);
}

/** The deepest items of a branch: where its lines join « Then ». */
function ends(item) {
    if (item.kind !== 'node') return [item];
    if (item.after) return ends(item.after);
    if (item.next) return ends(item.next);
    if (item.branches.length) return item.branches.flatMap(ends);
    return [item];
}

/**
 * Where everything goes. Returns the blocks, the « + » and « Go to » leaves, the « + » between two
 * blocks, and the lines between them, each with its top-left corner.
 */
export function layout(process) {
    const { nodes, edges } = process;
    const cards = [];
    const adds = [];
    const jumps = [];
    const lines = [];
    const keyOf = (item) => (item.kind === 'node' ? item.id : `${item.kind}:${item.from}:${item.slot.index}`);

    const place = (item, left, top) => {
        const center = left + (width(item) * COLUMN) / 2;
        if (item.kind === 'add') {
            const key = keyOf(item);
            adds.push({ key, x: center - 14, y: top + 4, slot: { from: item.from, port: item.port, to: null } });
            return key;
        }
        if (item.kind === 'jump') {
            const key = keyOf(item);
            jumps.push({ key, x: center - LEAF.width / 2, y: top, from: item.from, port: item.port, to: item.to });
            return key;
        }
        const end = item.node.type === 'end';
        cards.push({ id: item.id, x: center - (end ? LEAF.width : CARD.width) / 2, y: top, node: item.node, compact: end });
        let below = top + (end ? LEAF.height : CARD.height) + GAP;
        const join = (child, label, dashed = false) => {
            const target = place(child.item || child, child.left, child.top);
            lines.push({ from: item.id, to: target, port: child.slot.port, label, dashed });
            // A « + » on the line, just above what it leads to, inserts a block there.
            if (child.kind !== 'add') {
                adds.push({ key: `between:${item.id}:${child.slot.index}`, x: child.left + (width(child) * COLUMN) / 2 - 14, y: child.top - 34, slot: { from: item.id, port: child.slot.port, to: child.kind === 'jump' ? child.to : child.id } });
            }
            return target;
        };
        if (item.next) {
            const next = item.next;
            join({ ...next, left: left + ((width(item) - width(next)) * COLUMN) / 2, top: below }, null);
            below += height(next) + GAP;
        } else if (item.branches.length) {
            let cursor = left + ((width(item) - item.branches.reduce((sum, branch) => sum + width(branch), 0)) * COLUMN) / 2;
            item.branches.forEach((branch) => {
                join({ ...branch, left: cursor, top: below }, branch.slot.port);
                cursor += width(branch) * COLUMN;
            });
            below += Math.max(...item.branches.map(height)) + GAP;
        }
        if (item.after) {
            const after = item.after;
            const target = join({ ...after, left: left + ((width(item) - width(after)) * COLUMN) / 2, top: below }, 'after', true);
            // The branches join « Then »: drawn from their last blocks, not from the fork itself.
            lines.pop();
            // An empty branch is only the « + » that adds one: it joins nothing.
            const lasts = item.branches.filter((branch) => branch.kind !== 'add').flatMap(ends);
            lasts.forEach((last) => lines.push({ from: keyOf(last), to: target, port: 'after', label: null, dashed: true }));
            if (!lasts.length) lines.push({ from: item.id, to: target, port: 'after', label: 'after', dashed: true });
        }
        return item.id;
    };

    let left = 0;
    grow(nodes, edges).forEach((root) => {
        place(root, left, 0);
        left += width(root) * COLUMN + COLUMN / 2;
    });
    // In reading order, top to bottom then left to right: for the keyboard and for screen readers.
    adds.sort((one, other) => one.y - other.y || one.x - other.x);
    return { cards, adds, jumps, lines };
}

/** A new block's settings: those it cannot start without are left for the panel (shown as « to set »). */
export function blankConfig(kind) {
    // « Who » starts as whoever launches, as the panel shows it: never left out for the server to refuse.
    const launcher = { who: { type: 'launcher' } };
    return {
        wait: { days: 1, hours: 0 },
        task: launcher,
        meeting: launcher,
        document: launcher,
        present: launcher,
        ask: { ...launcher, questions: [{ label: '', type: 'text' }] },
        approval: launcher,
        notify: launcher,
        choice: { ...launcher, options: ['', ''] },
        designate: { ...launcher, among: [{ type: 'launcher' }], becomes: '' },
        share: { ...launcher, among: [] },
        if: { question: '', op: '=', value: '' },
        each: { list: '', mode: 'together' },
    }[kind] || {};
}

/** A block put where a « + » is: it takes over the arrow there, and goes on to where it led. */
export function insert(process, slot, kind, id, existing = null) {
    const node = existing || { id, type: kind, label: '', config: blankConfig(kind) };
    const edges = process.edges.filter((edge) => !(edge.from === slot.from && edge.port === slot.port && edge.to === slot.to));
    edges.push({ from: slot.from, to: node.id, port: slot.port });
    if (slot.to && node.type !== 'end') {
        edges.push({ from: node.id, to: slot.to, port: mainPort(node.type) });
    }
    return { ...process, nodes: existing ? process.nodes : [...process.nodes, node], edges };
}

/** An arrow from a « + » left open to a block already drawn: « Go to ». */
export function goTo(process, slot, target) {
    return { ...process, edges: [...process.edges, { from: slot.from, to: target, port: slot.port }] };
}

export function removeArrow(process, from, port, to) {
    return { ...process, edges: process.edges.filter((edge) => !(edge.from === from && edge.port === port && edge.to === to)) };
}

/** Takes a block out: what led to it leads to where it mostly went on. */
function unlink(process, id) {
    const node = process.nodes.find((one) => one.id === id);
    const on = process.edges.find((edge) => edge.from === id && edge.port === mainPort(node.type))
        || process.edges.find((edge) => edge.from === id);
    const goal = on && on.to !== id ? on.to : null;
    const edges = [];
    process.edges.forEach((edge) => {
        if (edge.from === id) return;
        if (edge.to !== id) edges.push(edge);
        else if (goal && edge.from !== goal) edges.push({ ...edge, to: goal });
    });
    // Two arrows may now be the same: keep one.
    const unique = edges.filter((edge, index) => edges.findIndex((other) => other.from === edge.from && other.port === edge.port && other.to === edge.to) === index);
    return { ...process, edges: unique };
}

function reachable(process) {
    const reached = new Set(['start']);
    const queue = ['start'];
    while (queue.length) {
        const id = queue.pop();
        process.edges.forEach((edge) => {
            if (edge.from === id && !reached.has(edge.to)) {
                reached.add(edge.to);
                queue.push(edge.to);
            }
        });
    }
    return reached;
}

/** The block removed, and with it the blocks only its other ways reached. */
export function remove(process, id) {
    const unlinked = unlink(process, id);
    const before = reachable(process);
    const after = reachable(unlinked);
    const dropped = process.nodes.filter((node) => node.id !== id && before.has(node.id) && !after.has(node.id)).map((node) => node.id);
    const gone = new Set([id, ...dropped]);
    return {
        process: {
            ...unlinked,
            nodes: unlinked.nodes.filter((node) => !gone.has(node.id)),
            edges: unlinked.edges.filter((edge) => !gone.has(edge.from) && !gone.has(edge.to)),
        },
        dropped,
    };
}

/** The same block, right after itself. */
export function copy(process, id, newId) {
    const node = process.nodes.find((one) => one.id === id);
    const twin = { ...node, id: newId, config: JSON.parse(JSON.stringify(node.config || {})) };
    const on = process.edges.find((edge) => edge.from === id && edge.port === 'next');
    return insert({ ...process, nodes: [...process.nodes, twin] }, { from: id, port: 'next', to: on?.to ?? null }, null, null, twin);
}

/** A block with a single way on, taken out and put where a « + » is. */
export function move(process, id, slot) {
    if (slot.from === id || slot.to === id) return process;
    const node = process.nodes.find((one) => one.id === id);
    return insert(unlink(process, id), slot, null, null, node);
}

/** Blocks that cannot run as they are: shown hatched, « to set ». */
/** The blocks whose « No » leads nowhere (11/11): allowed, the process stops there, but said before publishing. */
export function deadNo(process) {
    const edges = process.edges || [];
    return (process.nodes || []).filter((node) => ['approval', 'client', 'if'].includes(node.type)
        && !edges.some((edge) => edge.from === node.id && edge.port === 'no'));
}

export function unfinished(node) {
    const config = node.config || {};
    const nobody = (who) => who && (who.type === 'position' || who.type === 'user' || who.type === 'role') && !who.id;
    switch (node.type) {
    case 'todo': return true;
    case 'agent': return !config.agent_id;
    case 'choice': return (config.options || []).filter((option) => option.trim()).length < 2 || nobody(config.who);
    case 'designate': return !config.becomes || nobody(config.who);
    case 'if': return !config.question;
    case 'each': return !config.list;
    case 'task': case 'meeting': case 'document': case 'present': case 'ask': case 'approval': case 'notify': case 'share': return nobody(config.who);
    default: return false;
    }
}

/**
 * A phase folded on the drawing (08/11): its blocks shown as one card, to read a long process phase by phase.
 * Only a phase that runs straight (one way out) folds; null otherwise. The process itself is never changed.
 */
export function fold(process, name) {
    const key = name.trim().toLowerCase();
    const inside = new Set(process.nodes.filter((node) => (node.config?.phase || '').trim().toLowerCase() === key).map((node) => node.id));
    if (!inside.size) return null;
    const leaving = process.edges.filter((edge) => inside.has(edge.from) && !inside.has(edge.to));
    const straight = process.nodes.every((node) => !inside.has(node.id) || isLinear(node.type))
        && leaving.length <= 1 && leaving.every((edge) => edge.port === 'next');
    if (!straight) return null;
    const id = `fold:${key}`;
    const edges = [];
    const seen = new Set();
    for (const edge of process.edges) {
        if (inside.has(edge.from) && inside.has(edge.to)) continue;
        const next = { ...edge, from: inside.has(edge.from) ? id : edge.from, to: inside.has(edge.to) ? id : edge.to };
        const mark = `${next.from}|${next.to}|${next.port}`;
        if (!seen.has(mark)) {
            seen.add(mark);
            edges.push(next);
        }
    }
    const first = process.nodes.find((node) => inside.has(node.id));
    return {
        nodes: process.nodes.flatMap((node) => {
            if (!inside.has(node.id)) return [node];
            return node === first ? [{ id, type: 'phase', label: first.config.phase.trim(), config: { count: inside.size } }] : [];
        }),
        edges,
    };
}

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

/**
 * Where the canvas looks: the zoom and the point at its centre. « See all » shows the whole drawing.
 * On opening, a drawing that fits in width shrinks to stay whole (10/11); one too wide for that stays
 * readable instead, from its start at the top (11/11): forty-five blocks shrunk to fit could not be read.
 */
export function framing(bounds, box, whole, startX = null) {
    const { left, right, top, bottom } = bounds;
    const all = Math.min(box.width / ((right - left) * 1.2), box.height / ((bottom - top) * 1.2));
    const wide = box.width / ((right - left) * 1.1);
    const tooWide = !whole && wide < READABLE;
    const floor = whole ? 0.2 : (tooWide ? READABLE : Math.max(0.2, Math.min(0.75, wide)));
    const zoom = Math.min(1, Math.max(floor, all));
    const y = whole || (bottom - top + 80) * zoom <= box.height ? (top + bottom) / 2 : top - 40 + box.height / 2 / zoom;
    return { zoom, x: tooWide && startX !== null ? startX : (left + right) / 2, y };
}

/** The smallest zoom at which a card's words are still read. */
const READABLE = 0.6;
