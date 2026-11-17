'use strict';

/**
 * The statuses of the folders (17/11): one list per workspace, in its order, open ones first and the
 * finished ones (won, lost) apart. The board, the list, the folder page and the window that manages them
 * read it through these few rules.
 */
export const STATUS_COLORS = ['gray', 'blue', 'purple', 'orange', 'yellow', 'green', 'red'];

const plain = (name) => String(name || '').trim().toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');

export const isDone = (status) => status?.group === 'won' || status?.group === 'lost';

/** The status a name stands for, by its name then by an old name; one the list does not know reads as open and gray. */
export function statusOf(statuses, name) {
    if (!name) return null;
    const key = plain(name);

    return statuses.find((status) => plain(status.name) === key)
        || statuses.find((status) => (status.aliases || []).some((alias) => plain(alias) === key))
        || { id: '', name, color: 'gray', group: 'open', aliases: [] };
}

/** The menu's two sections, narrowed to what is typed. */
export function statusSections(statuses, query = '') {
    const typed = plain(query);
    const shown = statuses.filter((status) => !typed || plain(status.name).includes(typed));

    return { open: shown.filter((status) => !isDone(status)), done: shown.filter(isDone) };
}

/**
 * The board's columns: the open statuses in the list's order (a stage the list does not hold after them),
 * then the finished ones, shown together as the last column.
 */
export function boardColumns(statuses, stages, folders) {
    const names = statuses.map((status) => status.name);
    const stray = (stages || []).filter((name) => !names.includes(name)).map((name) => statusOf([], name));
    const column = (status) => ({ key: 'stage:' + status.name, status, stage: status.name, folders: folders.filter((folder) => folder.stage === status.name) });

    return { open: [...statuses.filter((status) => !isDone(status)), ...stray].map(column), done: statuses.filter(isDone).map(column) };
}

/**
 * Where the clients of the removed statuses go, as the server takes it: each to the status picked, following
 * it when that one is removed too, to none when the trail ends outside the list kept.
 *
 * @param {Object<string, ?string>} targets removed id => the id picked for its clients, or null
 * @param {string[]} kept the ids of the statuses kept
 */
export function statusMoves(targets, kept) {
    const moves = {};
    for (const id of Object.keys(targets)) {
        let target = targets[id];
        const seen = new Set([id]);
        while (target && !kept.includes(target) && !seen.has(target)) {
            seen.add(target);
            target = targets[target] ?? null;
        }
        moves[id] = target && kept.includes(target) ? target : null;
    }

    return moves;
}

/** Whole days since a time in seconds. */
export function daysSince(at, now = Date.now()) {
    return at ? Math.max(0, Math.floor((now / 1000 - Number(at)) / 86400)) : null;
}

/**
 * The way of a client (17/11): the statuses it went through with their dates, the one it holds, then the
 * open ones still ahead in the list's order. A finished status ends the way.
 *
 * @return {{status: object, at: ?number, state: 'past'|'current'|'next'}[]}
 */
export function statusJourney(statuses, history = [], current = '') {
    const steps = [];
    const push = (status, at) => {
        if (steps.at(-1)?.status.name !== status.name) steps.push({ status, at, state: 'past' });
    };
    for (const mark of history || []) {
        if (mark?.stage) push(statusOf(statuses, mark.stage), mark.at || null);
    }
    if (!current) return steps;
    push(statusOf(statuses, current), null);
    const now = steps.at(-1);
    now.state = 'current';
    if (isDone(now.status)) return steps;

    const seen = new Set(steps.map((step) => step.status.name));
    const open = statuses.filter((status) => !isDone(status));
    const after = open.findIndex((status) => status.name === now.status.name) + 1;
    open.slice(after).filter((status) => !seen.has(status.name)).forEach((status) => steps.push({ status, at: null, state: 'next' }));

    return steps;
}
