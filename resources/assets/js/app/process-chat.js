/**
 * The side chat of the Processes page (12/11): what the editor hands the assistant with each message,
 * and what it reads back from an answer. The chat itself is the app's own panel (brainstorm.js).
 */

/** Opens « Your Agents » on a new Agent that may work alone, as a block of a process needs. */
export const MAKE_AGENT = '/app/workspace?agent=new&alone=1';

const names = (list) => (list || []).map((one) => (typeof one === 'string' ? one : one?.name)).filter(Boolean).join(', ') || '—';

/** The names the workspace has, then the process as it stands: the assistant uses only these. */
export function chatQuote(text, choices = {}, agents = []) {
    return [
        `Positions: ${names(choices.positions)}`,
        `People: ${names(choices.people)}`,
        `Teams: ${names(choices.teams)}`,
        `AI Agents that may work alone: ${names(agents)}`,
        // Lot 4 (11/11): only the owner of a shared workspace with room in its plan is offered to make one.
        choices.canMakeAgents ? `The person may make an Agent of their own. Address: ${MAKE_AGENT}` : 'The person may not make an Agent themself.',
        '',
        text.trim() ? `The process as it stands:\n${text.trim()}` : 'The process is empty: nothing is drawn yet.',
    ].join('\n');
}

/**
 * The process an answer carries: its fenced block, or, when the fences were lost on the way, what
 * runs from the head tag to the last bracket. Empty when the answer only talks.
 */
export function answerText(content) {
    const answer = String(content || '');
    const fenced = [...answer.matchAll(/```[^\n`]*\n([\s\S]*?)```/g)].map((match) => match[1].trim()).filter((block) => block.includes('['));
    if (fenced.length) return fenced[fenced.length - 1];
    const head = answer.search(/\[\s*(?:processus|process)\s*:/i);
    const end = answer.lastIndexOf(']');

    return head >= 0 && end > head ? answer.slice(head, end + 1).trim() : '';
}

/** The blocks an answer changed or added: those the drawing did not hold before, whatever their id. */
export function freshIds(before, after) {
    const sign = (node) => `${node.type}|${node.label || ''}|${JSON.stringify(node.config || {})}`;
    const known = new Set((before || []).map(sign));

    return (after || []).filter((node) => node.type !== 'start' && node.type !== 'end' && !known.has(sign(node))).map((node) => node.id);
}
