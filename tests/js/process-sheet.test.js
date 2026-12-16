// @vitest-environment jsdom
import { describe, expect, it, vi } from 'vitest';

vi.mock('../../resources/assets/js/base/translate', () => {
    const fill = (text, values = {}) => Object.entries(values).reduce((out, [key, value]) => out.replace(key, value), text);
    return { __: fill, p__: (context, text, values) => fill(text, values), noop__: (text) => text };
});

vi.mock('../../resources/assets/js/base/sidebar.js', () => ({ default: { isOpen: () => false, hasPane: () => false, open() {}, close() {} } }));
vi.mock('../../resources/assets/js/base/panel-resize.js', () => ({ resizablePanel() {} }));
vi.mock('../../resources/assets/js/app/agent-api.js', () => ({ default: { get: async () => ({ data: {} }), post: async () => ({ data: {} }) } }));

import { processSheetPane } from '../../resources/assets/js/app/process-sheet.js';

// « Automatique la prochaine fois » (lot 6, 16/11): « Yes » hands the Chat what was done, one line each.
describe('the offer of the work just done', () => {
    it('writes what was done, then the Agent and what it was asked', () => {
        const pane = processSheetPane();
        pane.automateOffer = { mission_id: 'm1', agent: 'Assistant', did: ['Créer le dossier', 'Ajouter le contact'], prompt: 'Traite le prospect' };

        expect(pane.offerMessage().split('\n')).toEqual([
            'Make it a process, so that it happens on its own next time. What was done:',
            '- Créer le dossier',
            '- Ajouter le contact',
            '',
            'By the Agent Assistant, asked: “Traite le prospect”',
        ]);
    });

    // 17/11: the offer had the name of the method that opens a sheet; loading it removed the method.
    it('leaves the method that opens a sheet in place once loaded', async () => {
        const pane = processSheetPane();
        await pane.loadOffer();

        expect(typeof pane.offer).toBe('function');
        expect(pane.automateOffer).toBeNull();
    });
});

describe('stepName (recette 08/12)', () => {
  it('reads a block named after an answer without its braces', async () => {
    const { stepName } = await import('../../resources/assets/js/app/process-blocks.js');
    expect(stepName({ type: 'if', label: '{Besoin} = recommandation' })).toBe('Besoin = recommandation');
    expect(stepName({ type: 'folder', label: '' })).not.toBe('');
  });
});
