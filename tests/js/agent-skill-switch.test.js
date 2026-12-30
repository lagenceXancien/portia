// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { describe, it, expect } from 'vitest';

const page = readFileSync('resources/views/templates/admin/agent.twig', 'utf8');

/** The row of one skill as the browser gets it, its bindings resolved. */
const row = () => {
    const [, html] = page.match(/x-for="resource in resources\('skill'\)"[^>]*>(<label[\s\S]*?<\/label>)/);
    const box = document.createElement('div');
    box.innerHTML = html.replace(/ :(for|id)="`agent-skill-\$\{resource\.id\}`"/g, ' $1="agent-skill-1"');
    document.body.replaceChildren(box);
    return box.querySelector('label');
};

describe('The skills of an Agent', () => {
    it('are switched by a press on their row, not caught by « Use the new version »', () => {
        const label = row();
        const box = label.querySelector('input[type=checkbox]');
        expect(label.querySelector('button')).not.toBeNull();
        label.querySelector('.label').click();
        expect(box.checked).toBe(true);
    });
});
