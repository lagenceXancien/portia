import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { expect, it } from 'vitest';

// A change on the person's computer that could not go out ends the turn without the model saying a word (lot 5b,
// review of 14/12): the message card says why, in the person's language.
const template = readFileSync(resolve(process.cwd(), 'resources/views/snippets/cards/message.twig'), 'utf8');

function computerUnsent() {
    const source = template.match(/const computerUnsent = \(part\) => \{[\s\S]*?\n\t{6}\};/);
    expect(source, 'the card reads why a change did not go out').not.toBeNull();

    return new Function(`${source[0]}; return computerUnsent;`)();
}

it('reads why a change on the computer did not go out, and nothing else', () => {
    const unsent = computerUnsent();
    const change = result => ({ name: 'on_my_computer_change', result: JSON.stringify(result) });

    expect(unsent(change({ status: 'offline', result: 'The computer is not connected right now, so nothing was done.' }))).toBe('offline');
    expect(unsent(change({ status: 'failed' }))).toBe('failed');
    expect(unsent(change({ status: 'invalid' }))).toBe('invalid');
    expect(unsent(change({ status: 'done', result: '{}' }))).toBeNull();
    expect(unsent(change({ status: 'stopped', declined: true }))).toBeNull();
    expect(unsent({ name: 'on_my_computer_change', result: null })).toBeNull();
    expect(unsent({ name: 'on_my_computer', result: JSON.stringify({ status: 'offline' }) })).toBeNull();
});

it('gives that reason its own line, before the waiting card would take the part', () => {
    const unsentBranch = template.indexOf("type === 'tool' && computerUnsent(part)");
    const waitingBranch = template.indexOf("part.name === 'on_my_computer_change' && !part.result");
    expect(unsentBranch).toBeGreaterThan(-1);
    expect(unsentBranch).toBeLessThan(waitingBranch);

    const card = template.slice(template.indexOf("group.type === 'computer_unsent'"));
    for (const reason of ['offline:', 'failed:', 'invalid:']) {
        expect(card.slice(0, 900)).toContain(reason);
    }
    expect(card.slice(0, 900)).toContain('[group.reason]');
});
