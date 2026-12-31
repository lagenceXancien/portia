'use strict';

// The blocks of a process (trou n°13), shared by the editor and a folder's « Processes » tab.

import { __, p__ } from '../base/translate';

export const BLOCKS = {
    start: { icon: 'player-play', help: () => __('Where the process begins, once launched on a folder.') },
    task: { icon: 'circle-check', help: () => __('A task given to a person. The process goes on when it is done.') },
    // 08/11: a task the folder's meeting transcript, or a document, brings to an end.
    meeting: { icon: 'calendar-event', help: () => __('A person holds a meeting. The process goes on once its transcript is in the folder, from Meetings; a meeting held elsewhere is closed by hand.') },
    document: { icon: 'file-upload', help: () => __('A person attaches a document to the folder, from its Documents. The process goes on once it is there; a task closed without one stops it.') },
    present: { icon: 'presentation', help: () => __('A person sends a presentation of the folder to the client for review. The process goes on once it is sent; nothing leaves on its own.') },
    ask: { icon: 'forms', help: () => __('A person answers questions on the way. Later blocks use the answers like those of the start: « If », « For each », {question}.') },
    // A phase folded on the drawing (08/11): not a block of the process.
    phase: { icon: 'layers-subtract', help: () => '' },
    milestone: { icon: 'flag-3', help: () => __('A marker in the process, such as « Interviews over ». Reached, it is ticked; nothing to do.') },
    folder: { icon: 'folders', help: () => __('Acts on the folder: makes its subfolders, puts it in a team.') },
    agent: { icon: 'sparkles', help: () => __('An Agent works on the folder with this instruction. The process goes on when it has finished.') },
    approval: { icon: 'circle-check', help: () => __('One or several people approve or refuse, with a reason. Each answer has its own arrow.') },
    choice: { icon: 'arrows-split', help: () => __('A person picks one of the answers you name. Each answer has its own arrow.') },
    designate: { icon: 'user-check', help: () => __('A person picks who does what follows, among the people you name. The blocks given to the role then go to that person.') },
    // 11/11: a person hands tasks to people chosen on the way; what follows waits for all of them.
    share: { icon: 'users', help: () => __('A person hands out tasks to people chosen on the way. The process goes on once all of them are done.') },
    // 07/11: yes or no, decided alone from an answer of the form at launch.
    if: { icon: 'git-branch', help: () => __('Decides alone, from an answer of the form at launch: « Yes » or « No », each with its own arrow.') },
    client: { icon: 'message-circle', help: () => __('Waits for an answer from someone you name (a client, an insurer, a supplier…): approved, changes asked for, or refused.') },
    notify: { icon: 'bell', help: () => __('Tells one or several people, in the bell and by e-mail, then goes on at once.') },
    wait: { icon: 'clock', help: () => __('Waits the time set, or an event in the folder, then goes on.') },
    // 06/11: two waits racing, for example a signed document or seven days, whichever comes first.
    race: { icon: 'run', help: () => __('Starts at once every block its arrows lead to. The first one to end goes on; the others close.') },
    // 07/11: several blocks at once, then « Then » once they are all over.
    together: { icon: 'git-fork', help: () => __('Starts at once every block its arrows lead to. Its « Then » arrow goes on once they are all over.') },
    // 08/11: the same blocks for each item of a list answered at launch.
    each: { icon: 'repeat', help: () => __('Repeats the blocks of its first arrow for each item of a list answered at launch: at the same time, or one after the other. Its « Then » arrow goes on once they are all over.') },
    end: { icon: 'flag', help: () => __('The process ends here.') },
    // Written as a tag the engine cannot run yet (05/11): kept, in red, launching refused.
    todo: { icon: 'hammer', help: () => __('This block is not built yet. Change it in the text, or remove it, before launching the process.') },
};

/**
 * The « + » menu (lot 5 of the redesign, 09/11): the blocks in five families, each said in a few words.
 * The end comes last, where a line may stop.
 */
export function blockFamilies() {
    return [
        [__('People do'), ['task', 'meeting', 'document', 'ask']],
        [__('Someone decides'), ['approval', 'choice', 'designate', 'share', 'client']],
        [__('Portia does'), ['agent', 'notify', 'folder']],
        [__('Chain'), ['if', 'each', 'together', 'race', 'wait']],
        [__('Organise'), ['milestone', 'end']],
    ];
}

/** What a block does, in a few words, under its name in the « + » menu. */
export function blockHint(kind) {
    return {
        task: __('A person does something'),
        meeting: __('Meet, with a date'),
        document: __('Write or attach a document'),
        present: __('Send a presentation to the client'),
        ask: __('Ask questions on the way'),
        approval: __('Yes or no, before going on'),
        choice: __('Pick one of several ways on'),
        designate: __('Pick who does what follows'),
        share: __('Hand out tasks on the way'),
        client: __('Someone answers'),
        agent: __('An Agent does the work'),
        notify: __('Send a message'),
        folder: __('Make subfolders, file the folder'),
        if: __('A way on set by an answer'),
        each: __('Repeat for each item of a list'),
        together: __('Several blocks at once'),
        race: __('Goes on with the first to end'),
        wait: __('A length of time or an event'),
        milestone: __('Mark a step reached'),
        end: __('The process ends here'),
    }[kind] || '';
}

/** A block named after an answer (« {Besoin} = recommandation ») reads without the braces (recette 08/12). */
export function stepName(node) {
  return (node.label || '').replace(/\{([^{}]+)\}/g, '$1') || blockTitle(node.type);
}

export function blockTitle(kind) {
    return {
        start: p__('process-block', 'Start'),
        task: p__('process-block', 'Task'),
        meeting: p__('process-block', 'Meeting'),
        document: p__('process-block', 'Document'),
        present: p__('process-block', 'Client presentation'),
        folder: p__('process-block', 'Folder'),
        milestone: p__('process-block', 'Milestone'),
        phase: p__('process-block', 'Phase'),
        ask: p__('process-block', 'Ask'),
        agent: p__('process-block', 'Agent'),
        action: p__('process-block', 'Action'),
        approval: p__('process-block', 'Approval'),
        choice: p__('process-block', 'Choice'),
        designate: p__('process-block', 'Designate'),
        share: p__('process-block', 'Share out'),
        if: p__('process-block', 'If'),
        client: p__('process-block', 'Awaited answer'),
        notify: p__('process-block', 'Notify'),
        wait: p__('process-block', 'Wait'),
        race: p__('process-block', 'The first to come'),
        together: p__('process-block', 'At the same time'),
        each: p__('process-block', 'For each'),
        end: p__('process-block', 'End'),
        todo: p__('process-block', 'Not built yet'),
    }[kind] || kind;
}

/** What a « Wait » block may wait for besides time: the events the routines hear (trou n°12). */
export function waitEvents() {
    return [
        ['folder.document_added', __('A document added to the folder')],
        ['meeting.transcribed', __('A meeting transcribed')],
        ['task.completed', __('A task completed')],
        ['folder.created', __('A folder created inside')],
    ];
}

const launcher = { type: 'launcher' };

/**
 * « From a new lead to the project's kick-off » (trou n°13, lot 4): a starting drawing,
 * written in the person's language. The Agent is the first that may work alone, if any.
 */
export function leadStarter(agents = []) {
    // Two rows, each read left to right, so the whole drawing stays legible on one screen.
    const at = (x, y) => ({ x: x * 290, y: y * 200 });
    const node = (id, type, label, config, x, y) => ({ id, type, label, config, ...at(x, y) });
    return {
        name: p__('process-starter', 'From a new lead to the project’s kick-off'),
        description: __('Qualify the lead, prepare and approve the proposal, wait for the client’s answer, then launch the project.'),
        nodes: [
            node('start', 'start', '', {}, 0, 0),
            node('qualify', 'task', __('Qualify the lead'), { who: launcher, due_days: 2 }, 1, 0),
            node('brief', 'agent', __('Prepare the discovery note'), {
                agent_id: agents[0]?.id || '',
                prompt: __('Read what the folder holds about this lead and write a one-page discovery note: what they do, their stakes, what they need from us, and the questions to ask at the next meeting.'),
                credit_cap: null,
            }, 2, 0),
            node('proposal', 'task', __('Write the proposal'), { who: launcher, due_days: 5 }, 3, 0),
            node('check', 'approval', __('Approve the proposal internally'), { who: launcher, due_days: 2 }, 4, 0),
            node('client', 'client', __('The client’s answer'), {}, 1, 1),
            node('won', 'notify', __('Announce the project is won'), { who: launcher, message: __('The client approved the proposal: the project starts.') }, 2, 1),
            node('kickoff', 'task', __('Organise the kick-off meeting'), { who: launcher, due_days: 7 }, 3, 1),
            node('end', 'end', '', {}, 4, 1),
        ],
        edges: [
            { from: 'start', to: 'qualify', port: 'next' },
            { from: 'qualify', to: 'brief', port: 'next' },
            { from: 'brief', to: 'proposal', port: 'next' },
            { from: 'proposal', to: 'check', port: 'next' },
            { from: 'check', to: 'client', port: 'yes' },
            { from: 'check', to: 'proposal', port: 'no' },
            { from: 'client', to: 'won', port: 'yes' },
            { from: 'client', to: 'proposal', port: 'no' },
            { from: 'won', to: 'kickoff', port: 'next' },
            { from: 'kickoff', to: 'end', port: 'next' },
        ],
    };
}

/**
 * A process by instruction (lot 5 of « Processus par consigne », 14/11): one Agent follows the whole workflow,
 * written as one instruction, with the gestures its sheet allows; the process gives it its launch modes.
 */
export function instructionStarter(agentId, prompt, name = '') {
    return {
        name,
        description: '',
        nodes: [
            { id: 'start', type: 'start', label: '', config: {}, x: 0, y: 0 },
            { id: 'agent', type: 'agent', label: p__('process-starter', 'Follow the instruction'), config: { agent_id: agentId, prompt, credit_cap: null }, x: 290, y: 0 },
            { id: 'end', type: 'end', label: '', config: {}, x: 580, y: 0 },
        ],
        edges: [
            { from: 'start', to: 'agent', port: 'next' },
            { from: 'agent', to: 'end', port: 'next' },
        ],
    };
}

/** What starts a process alone (07/11), as « event|folder type »; empty: by hand. */
export function startsChoices() {
    return [
        ['', __('By hand, from the Chat')],
        ['folder.created|top', __('When a project is created')],
        ['folder.created|', __('When a folder is created')],
        ['folder.document_added|', __('When a document is added to the folder')],
        ['meeting.transcribed|', __('When a meeting is transcribed')],
        ['schedule|', __('On a date, or every week or month')],
    ];
}

export const startsKey = (starts) => (starts?.event ? `${starts.event}|${starts.folder_type || ''}` : '');

/** « When a project is created »: what starts it, in words; empty when launched by hand. */
export function startsText(starts) {
    // At its call address (08/12): a form or another tool starts it.
    if (starts?.event === 'call') {
        const folder = (starts.on || '').trim();
        return folder ? __('At its call address, on :folder', { ':folder': folder }) : __('At its call address');
    }
    if (starts?.event === 'schedule') {
        // On a date (08/11), written as the server reads it back.
        const date = __(':date at :time', { ':date': (starts.at || '').split('-').reverse().join('/'), ':time': starts.time || '08:00' });
        const folder = (starts.on || '').trim();
        // Recette 09/11: the folder not written yet read « on  ».
        if (!folder) {
            if (starts.every === 'week') return __('Every week from :date', { ':date': date });
            if (starts.every === 'month') return __('Every month from :date', { ':date': date });
            return __('On :date', { ':date': date });
        }
        if (starts.every === 'week') return __('Every week from :date, on :folder', { ':date': date, ':folder': folder });
        if (starts.every === 'month') return __('Every month from :date, on :folder', { ':date': date, ':folder': folder });
        return __('On :date, on :folder', { ':date': date, ':folder': folder });
    }
    const key = startsKey(starts);
    const text = key ? Object.fromEntries(startsChoices())[key] || '' : '';
    // Only in one folder (08/11).
    return text && starts.in?.trim() ? __(':when in :folder', { ':when': text, ':folder': starts.in.trim() }) : text;
}

/** How « If » compares (07/11): the sign shown, as the server writes it. */
export function operators() {
    return { '=': '=', '!=': '≠', '>': '>', '>=': '≥', '<': '<', '<=': '≤', has: __('contains') };
}

/** « {digital} = oui »: the condition of an « If » block, its name on the card and in the text. */
export function conditionText(config) {
    if (!config?.question) return '';
    return `{${config.question}} ${operators()[config.op] || '='} ${config.value || ''}`.trim();
}

/** How « For each » goes through its list (08/11). */
export function eachModes() {
    return { together: __('All at the same time'), one_by_one: __('One after the other') };
}

/** How several people answer an approval (06/11): its short name, and what it does. */
export function approvalModes() {
    return {
        one: [__('One person'), ''],
        chain: [__('In turn'), __('One after the other: the next one gets it after a yes. A refusal stops everything.')],
        all: [__('Everyone'), __('All get it at once: yes when everyone said yes, no at the first refusal.')],
        first: [__('The first answer'), __('All get it at once: the first answer decides, the other tasks close.')],
    };
}

/** « Who » in words: the position's or the person's name, or whoever launches. */
export function whoText(who, choices) {
    if (!who?.type) return null;
    if (who.type === 'launcher') return __('Whoever launches the process');
    if (who.type === 'role') return who.id ? '@' + who.id : null;
    const list = who.type === 'position' ? choices.positions : choices.people;
    return list.find((item) => item.id === who.id)?.name || null;
}
