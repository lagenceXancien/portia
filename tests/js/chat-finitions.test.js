import { expect, it, vi } from 'vitest';

vi.mock('alpinejs', () => ({ default: { store: vi.fn(), data: vi.fn() } }));
vi.mock('../../resources/assets/js/base/translate.js', () => ({ __: text => text, p__: (_, text) => text }));
vi.mock('../../resources/assets/js/base/toast.js', () => ({ toast: { error: vi.fn(), success: vi.fn() } }));
vi.mock('../../resources/assets/js/base/sidebar.js', () => ({ default: { hasPane: () => true, open: vi.fn() } }));
vi.mock('../../resources/assets/js/app/api.js', () => ({ default: {} }));

vi.hoisted(() => { globalThis.document = { addEventListener() {}, documentElement: { dataset: {} } }; });

import { mailDraft, mailTargetsFor } from '../../resources/assets/js/app/canvas.js';
import { quoteText } from '../../resources/assets/js/app/agent-message.js';
import { modelLabel } from '../../resources/assets/js/app/media-card.js';
import { isFigure } from '../../resources/assets/js/app/markdown.js';
import { unbreak } from '../../resources/assets/js/base/helpers.js';

it('takes the subject written in an e-mail out of its body', () => {
    expect(mailDraft('mail-client.md', '**Objet : Votre devis**\n\nBonjour,')).toEqual({ subject: 'Votre devis', body: 'Bonjour,' });
    expect(mailDraft('Votre devis', 'Bonjour,')).toEqual({ subject: 'Votre devis', body: 'Bonjour,' });
});

it('opens the company Outlook, and pastes a text too long for a link', () => {
    const outlook = body => mailTargetsFor('Devis', body).find(t => t.key === 'outlook');
    expect(outlook('Bonjour').url).toContain('https://outlook.office.com/');
    expect(outlook('Bonjour').paste).toBe(false);
    expect(outlook('é'.repeat(20000)).paste).toBe(true);
    expect(mailTargetsFor('Devis', 'é'.repeat(20000))).toHaveLength(3);
});

it('quotes the words of a message, not its Markdown signs', () => {
    expect(quoteText('## Bilan\n\n- **Chiffre** : `12` [voir](https://x.test)\n\n| Poste | Prix |\n| --- | ---: |\n| Hôtel | 3 * 2 |'))
        .toBe('Bilan Chiffre : 12 voir Poste Prix Hôtel 3 * 2');
    expect(quoteText('le fichier mon_rapport_final.pdf')).toBe('le fichier mon_rapport_final.pdf');
});

it('names a model instead of showing its key', () => {
    expect(modelLabel('fal-ai/nano-banana-pro')).toBe('Nano Banana Pro');
    expect(modelLabel('fal-ai/bytedance/seedream/v5/lite/edit')).toBe('Seedream 5 Lite');
    expect(modelLabel('openai/gpt-image-2/edit')).toBe('GPT Image 2');
    expect(modelLabel(null)).toBe('');
});

it('keeps an amount whole and tells a figure from a text', () => {
    expect(unbreak('1 250 000 FCFA')).toBe('1\u00a0250\u00a0000\u00a0FCFA');
    expect(unbreak('Le projet « Ventes » : créé !')).toBe('Le projet «\u00a0Ventes\u00a0»\u00a0: créé\u00a0!');
    expect(unbreak('voir :smile: ou ?a=1')).toBe('voir :smile: ou ?a=1');
    expect(isFigure('1\u00a0250\u00a0000\u00a0FCFA')).toBe(true);
    expect(isFigure('12 mars')).toBe(false);
});
