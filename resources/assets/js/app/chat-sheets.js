'use strict';

const wide = () => window.matchMedia?.('(min-width: 1024px)').matches !== false;

const sheetOf = part => {
    try {
        const result = JSON.parse(part?.result || 'null');
        return result?.status === 'prepared' ? result.sheet : null;
    } catch {
        return null;
    }
};

const nameOf = sheet => (sheet?.name || '').trim().toLocaleLowerCase();

/** A sheet opens its pane by itself only as it is written, on a wide screen: not at each visit (audit 22/12). */
export const opensAlone = live => Boolean(live) && wide();

/** The last version of the same sheet written after this one in the conversation, or null when this one is the last. */
export function laterSheet(messages, part) {
    const mine = sheetOf(part);
    if (!mine || !nameOf(mine)) return null;
    const parts = (messages || []).flatMap(message => message.parts || []).filter(one => one.name === part.name && one.result);
    const at = parts.findIndex(one => one === part || (one.call_id && one.call_id === part.call_id));
    if (at < 0) return null;
    return parts.slice(at + 1).map(sheetOf).filter(sheet => nameOf(sheet) === nameOf(mine)).pop() || null;
}
