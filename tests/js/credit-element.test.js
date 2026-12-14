// @vitest-environment jsdom

import { expect, it, vi } from 'vitest';

let loaded;
const arrived = new Promise((resolve) => { loaded = resolve; });

vi.mock('../../resources/assets/js/base/translate.js', () => ({
    __: (text) => globalThis.locale?.messages?.[text] ?? text,
    loadLocaleCatalog: () => arrived,
}));

import { CreditElement } from '../../resources/assets/js/base/credit-element.js';

customElements.define('x-credit', CreditElement);

it('says « Unlimited » in the user\'s language once the catalogue has arrived', async () => {
    document.body.innerHTML = '<x-credit></x-credit><x-credit data-value="1500"></x-credit>';
    const [unlimited, amount] = document.querySelectorAll('x-credit');
    expect(unlimited.textContent).toBe('Unlimited');

    globalThis.locale = { messages: { Unlimited: 'Illimité' } };
    loaded();
    await arrived;
    await Promise.resolve();

    expect(unlimited.textContent).toBe('Illimité');
    expect(amount.textContent).toMatch(/^1.?500$/);
});
