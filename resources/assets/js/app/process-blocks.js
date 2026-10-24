'use strict';

// The blocks of a process (trou n°13), shared by the editor and a folder's « Processes » tab.

import { __, p__ } from '../base/translate';

export const BLOCKS = {
    start: { icon: 'player-play', help: () => __('Where the process begins, once launched on a folder.') },
    task: { icon: 'checkbox', help: () => __('A task given to a person. The process goes on when it is done.') },
    agent: { icon: 'sparkles', help: () => __('An Agent works on the folder with this instruction. The process goes on when it has finished.') },
    approval: { icon: 'circle-check', help: () => __('A person approves or refuses, with a reason. Each answer has its own arrow.') },
    client: { icon: 'message-circle', help: () => __('Waits for the client’s answer to a presentation of the folder: approved, or changes asked for.') },
    notify: { icon: 'bell', help: () => __('Tells a person, in the bell and by e-mail, then goes on at once.') },
    wait: { icon: 'clock', help: () => __('Waits the time set, then goes on.') },
    end: { icon: 'flag', help: () => __('The process ends here.') },
};

export function blockTitle(kind) {
    return {
        start: p__('process-block', 'Start'),
        task: p__('process-block', 'Task'),
        agent: p__('process-block', 'Agent'),
        approval: p__('process-block', 'Approval'),
        client: p__('process-block', 'Client’s answer'),
        notify: p__('process-block', 'Notify'),
        wait: p__('process-block', 'Wait'),
        end: p__('process-block', 'End'),
    }[kind] || kind;
}

/** « Who » in words: the position's or the person's name, or whoever launches. */
export function whoText(who, choices) {
    if (!who?.type) return null;
    if (who.type === 'launcher') return __('Whoever launches the process');
    const list = who.type === 'position' ? choices.positions : choices.people;
    return list.find((item) => item.id === who.id)?.name || null;
}
