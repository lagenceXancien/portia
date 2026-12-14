// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { describe, expect, it } from 'vitest';

import { AvatarElement, avatarInitials } from '../../resources/assets/js/base/avatar-element.js';

if (!customElements.get('x-avatar')) {
    customElements.define('x-avatar', AvatarElement);
}

// 27/10: one rule for every name shown as initials, decided by the avatar, not by each screen.
describe('avatar initials', () => {
    it.each([
        ['Yann N\'DOUFFOU', 'YN'],
        ['Yves Sieni', 'YS'],
        ['Marc-Aurèle AGLEBE', 'MA'],
        ['Jean Pierre Dupont', 'JD'],
        ['Yves (client d\'essai)', 'YD'],
        ['Analyste marché', 'AM'],
        ['Florencia', 'F'],
        ['daniel.pahi@lagencex.com', 'DP'],
        ['  ', null],
        ['Élodie ébène', 'ÉÉ'],
    ])('%s → %s', (title, expected) => {
        expect(avatarInitials(title)).toBe(expected);
    });

    it('gives one letter when only one fits', () => {
        expect(avatarInitials('Yann N\'DOUFFOU', 1)).toBe('Y');
    });

    it('is no longer forced to one letter screen by screen', () => {
        const files = execFileSync('git', ['ls-files', 'resources/views'], { encoding: 'utf8' }).split('\n').filter((file) => file.endsWith('.twig'));
        const forced = files.filter((file) => /<x-avatar[^>]*\slength=/.test(readFileSync(file, 'utf8')));
        expect(forced).toEqual([]);
    });

    it('renders initials underneath a Gravatar ?d=blank overlay and strips native title without recursing', () => {
        const el = document.createElement('x-avatar');
        el.setAttribute('title', 'Yves Sieni');
        el.setAttribute('src', 'https://www.gravatar.com/avatar/5d9b80a78f3861f5e1ebbb044014bcc7?d=blank');
        document.body.appendChild(el);

        expect(el.hasAttribute('title')).toBe(false);
        expect(el.dataset.title).toBe('Yves Sieni');
        expect(el.querySelector('span')?.textContent).toBe('YS');
        expect(el.querySelector('img')?.getAttribute('src')).toContain('gravatar.com/avatar/');
        el.remove();
    });
});
